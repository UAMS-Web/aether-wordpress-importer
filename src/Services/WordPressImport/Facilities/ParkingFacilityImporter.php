<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Taxonomy as TaxonomyFacade;
use Statamic\Facades\Term as TermFacade;
use Statamic\Fields\Blueprint;
use Statamic\Fieldtypes\RowId;
use Statamic\Taxonomies\LocalizedTerm;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\BardParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WpAutoP;

/**
 * Writes the Find-a-Doc `parking` terms to Parking Facility entries in `facilities` (#56).
 *
 * Each term is matched to the parking entry whose slug equals its slug, then to the one
 * whose title equals its name, and a `parking_facility` entry is created only when neither
 * exists. A matched entry keeps its blueprint, so a Parking Division stays one, and a value
 * is written only where that blueprint has the field. An entry is saved only when a value
 * changed, so a re-run that reads the same values writes nothing.
 *
 * The import owns only the entries it imports: a parking entry no term matches is not read
 * or written. The parking side's `areas_served_for_parking` is computed by `aether-campus`
 * from each building's `parking_facility`, so it is not written here either.
 */
final class ParkingFacilityImporter
{
    /**
     * The collection the facilities live in.
     */
    public const string COLLECTION = 'facilities';

    /**
     * The blueprint a new parking entry is created on.
     */
    public const string BLUEPRINT = 'parking_facility';

    /**
     * The taxonomy holding the Arkansas regions a facility names.
     */
    public const string REGIONS = 'regions';

    /**
     * The replicator fields the import writes, with the column each row's text sits in.
     *
     * @var array<string, string>
     */
    private const array ROW_FIELDS = [
        'alternate_name' => 'text',
        'same_as' => 'url',
        'additional_type' => 'uri',
    ];

    /**
     * Import the parking terms.
     *
     * @param  list<array<array-key, mixed>>  $terms  The term records, each with its `acf` view
     * @param  array<int, string>  $regionNames  The WordPress `region` term names, keyed by term id
     * @param  string  $site  The Statamic site the entries belong to
     * @return ParkingFacilityResult What was written
     */
    public function import(array $terms, array $regionNames, string $site): ParkingFacilityResult
    {
        $collection = CollectionFacade::findByHandle(self::COLLECTION);

        if (! $collection instanceof StatamicCollection) {
            return new ParkingFacilityResult(collectionMissing: true);
        }

        $existing = $this->existingEntries($site);
        $regionSlugs = $this->regionSlugsByTitle();
        $created = 0;
        $updated = 0;
        $unchanged = 0;
        $sentinels = 0;
        $unmatchedRegions = [];
        $photos = [];
        $failed = [];
        $facilities = [];

        foreach ($terms as $term) {
            // The building-adjacent sentinel says where parking is, not which facility
            if (ParkingFacilityMapper::isSentinel($term)) {
                $sentinels++;

                continue;
            }

            $facilities[] = ParkingFacilityMapper::map($term);
        }

        // An entry holding another term's slug is that term's, so no title can take it
        $termSlugs = \array_flip(\array_column($facilities, 'slug'));

        // The entries a term has written this run, which no later title can take
        /** @var \SplObjectStorage<Entry, null> $claimed */
        $claimed = new \SplObjectStorage;

        foreach ($facilities as $facility) {
            if ($facility['slug'] === '') {
                $failed[] = ['slug' => '(no slug)', 'term_id' => $facility['id'], 'error' => 'the term has no slug'];

                continue;
            }

            $values = $facility['values'];

            // A region is matched by title, because the WordPress and Statamic slugs differ
            if ($facility['regionId'] !== null) {
                $regionName = $regionNames[$facility['regionId']] ?? null;
                $regionSlug = $regionName === null ? null : ($regionSlugs[self::key($regionName)] ?? null);

                if ($regionSlug !== null) {
                    $values['regions'] = $regionSlug;
                } else {
                    $unmatchedRegions[] = ['slug' => $facility['slug'], 'region' => $regionName ?? "term {$facility['regionId']}"];
                }
            }

            try {
                $match = $this->match($facility, $existing, $termSlugs, $claimed);

                if (\is_string($match)) {
                    $failed[] = ['slug' => $facility['slug'], 'term_id' => $facility['id'], 'error' => $match];

                    continue;
                }

                $isNew = ! $match instanceof Entry;
                $entry = $match ?? $this->make($collection, $facility['slug'], $site);

                if (! $entry instanceof Entry) {
                    $failed[] = ['slug' => $facility['slug'], 'term_id' => $facility['id'], 'error' => 'the collection has no '.self::BLUEPRINT.' blueprint'];

                    continue;
                }

                $changed = $this->apply($entry, $values, $facility['instructions']);

                if ($isNew || $changed) {
                    $entry->save();
                    $isNew ? $created++ : $updated++;
                } else {
                    $unchanged++;
                }

                $claimed->attach($entry);

                // Only a written entry can take the photo by hand
                if ($facility['photo']) {
                    $photos[] = $facility['slug'];
                }

                // A created entry is a match for any later term with the same slug or title
                if ($isNew) {
                    $existing[] = $entry;
                }
            } catch (\RuntimeException|\InvalidArgumentException|\ErrorException $exception) {
                $failed[] = ['slug' => $facility['slug'], 'term_id' => $facility['id'], 'error' => $exception->getMessage()];

                Log::warning('ParkingFacilityImporter::import: a parking term could not be written', [
                    'slug' => $facility['slug'],
                    'term_id' => $facility['id'],
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return new ParkingFacilityResult(
            collectionMissing: false,
            created: $created,
            updated: $updated,
            unchanged: $unchanged,
            sentinels: $sentinels,
            unmatchedRegions: $unmatchedRegions,
            photos: $photos,
            failed: $failed,
        );
    }

    /**
     * Read the facilities entries in the site, once per import.
     *
     * @param  string  $site  The Statamic site
     * @return list<Entry> The entries
     */
    private function existingEntries(string $site): array
    {
        $query = EntryQueryHelper::query();
        $query->where('collection', self::COLLECTION);
        $query->where('locale', $site);

        $entries = [];

        $found = $query->get();

        // A query's get() always answers a collection, so the check only narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
        $found = $found instanceof Collection ? $found->all() : [];

        foreach ($found as $entry) {
            // An entry query answers only entries, so the check only narrows the type
            // @pest-mutate-ignore: InstanceOfToTrue
            if ($entry instanceof Entry) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * Find the entry a term writes to.
     *
     * @param  array{slug: string, title: string, termName: string, ...}  $facility  The mapped term
     * @param  list<Entry>  $existing  The facilities entries
     * @param  array<string, int>  $termSlugs  The slugs of every term in the run, as keys
     * @param  \SplObjectStorage<Entry, null>  $claimed  The entries terms have written this run
     * @return Entry|string|null The entry, null when there is none, or why the term cannot be written
     */
    private function match(array $facility, array $existing, array $termSlugs, \SplObjectStorage $claimed): Entry|string|null
    {
        // The slug first: it survived curation where the titles were edited by hand
        foreach ($existing as $entry) {
            if ($entry->slug() !== $facility['slug']) {
                continue;
            }

            $blueprint = self::blueprintHandle($entry);

            return self::isParking($blueprint)
                ? $entry
                : "the slug is held by a {$blueprint} entry, not a parking one";
        }

        // Then the title, among parking entries only, and only when one entry has it. An entry
        // another term holds by slug, or one a term wrote this run, is that term's
        $titles = \array_flip(\array_filter(
            [self::key($facility['title']), self::key($facility['termName'])],
            static fn (string $title): bool => $title !== ''
        ));
        $found = [];

        foreach ($existing as $entry) {
            $title = $entry->get('title');

            $slug = $entry->slug();

            if (\is_string($slug) && isset($termSlugs[$slug])) {
                continue;
            }

            if ($claimed->contains($entry)) {
                continue;
            }

            if (\is_string($title) && isset($titles[self::key($title)]) && self::isParking(self::blueprintHandle($entry))) {
                $found[] = $entry;
            }
        }

        if (\count($found) > 1) {
            return \count($found).' parking entries carry the title '.$facility['title'];
        }

        return $found[0] ?? null;
    }

    /**
     * Make a new parking facility entry, unsaved.
     *
     * @param  StatamicCollection  $collection  The facilities collection
     * @param  string  $slug  The term slug
     * @param  string  $site  The Statamic site
     * @return Entry|null The entry, or null when the collection has no parking facility blueprint
     */
    private function make(StatamicCollection $collection, string $slug, string $site): ?Entry
    {
        if (! $collection->entryBlueprint(self::BLUEPRINT) instanceof Blueprint) {
            return null;
        }

        $entry = EntryFacade::make();

        // The facade is typed to the contract, and the repository always makes the concrete
        // entry, so the check only narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue, RemoveEarlyReturn
        if (! $entry instanceof Entry) {
            return null;
        }

        $entry->collection($collection);
        $entry->blueprint(self::BLUEPRINT);
        $entry->locale($site);
        $entry->slug($slug);

        return $entry;
    }

    /**
     * Set each value the entry's blueprint has a field for, where it differs.
     *
     * @param  Entry  $entry  The entry
     * @param  array<string, mixed>  $values  The mapped values, keyed by field handle
     * @param  string  $instructions  The parking instructions as HTML
     * @return bool Whether any value changed
     */
    private function apply(Entry $entry, array $values, string $instructions): bool
    {
        $blueprint = $entry->blueprint();
        $changed = false;

        // The instructions are WYSIWYG HTML, stored in a Bard field; blank ones parse to nothing
        $bard = new BardParser()->parse(new WpAutoP()->process($instructions));

        if ($bard !== []) {
            $values['parking_instructions'] = $bard;
        }

        foreach ($values as $handle => $value) {
            // The title is the entry's own; every other field must be on the blueprint. An entry
            // in a collection with blueprints always resolves one, so the type check only narrows
            // @pest-mutate-ignore: InstanceOfToTrue
            if ($handle !== 'title' && (! $blueprint instanceof Blueprint || $blueprint->hasField($handle) !== true)) {
                continue;
            }

            $current = $entry->get($handle);

            if (isset(self::ROW_FIELDS[$handle]) && \is_array($value)) {
                $column = self::ROW_FIELDS[$handle];

                // Rows are compared by their text, so a re-run keeps each row's id
                if (self::rowTexts($current, $column) === $value) {
                    continue;
                }

                // The mapper writes these as lists of strings, so the filter only narrows the type
                // @pest-mutate-ignore: UnwrapArrayFilter, UnwrapArrayValues
                $value = \array_map(
                    static fn (string $text): array => ['id' => new RowId()->generate(), $column => $text, 'type' => 'new_set', 'enabled' => true],
                    \array_values(\array_filter($value, \is_string(...)))
                );
            } elseif ($handle === 'regions' && (\is_array($current) ? $current === [$value] : $current === $value)) {
                // A one-term field may hold its slug bare or in a one-item list
                continue;
            } elseif ($current === $value) {
                continue;
            }

            $entry->set($handle, $value);
            $changed = true;
        }

        return $changed;
    }

    /**
     * Read the text of each row a replicator field holds.
     *
     * @param  mixed  $rows  The stored rows
     * @param  string  $column  The column holding the text
     * @return list<string> The texts, in order
     */
    private static function rowTexts(mixed $rows, string $column): array
    {
        $texts = [];

        foreach (\is_array($rows) ? $rows : [] as $row) {
            $text = \is_array($row) ? ($row[$column] ?? null) : null;

            if (\is_string($text)) {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    /**
     * Read the `regions` term slugs, keyed by their title.
     *
     * @return array<string, string> The slugs, keyed by normalized title
     */
    private function regionSlugsByTitle(): array
    {
        // `whereTaxonomy()` throws for a taxonomy that does not exist
        if (TaxonomyFacade::findByHandle(self::REGIONS) === null) {
            return [];
        }

        $slugs = [];

        foreach (TermFacade::whereTaxonomy(self::REGIONS) as $term) {
            // A taxonomy's term query answers only localized terms, so the check only narrows the type
            // @pest-mutate-ignore: InstanceOfToTrue, ContinueToBreak
            if (! $term instanceof LocalizedTerm) {
                continue;
            }

            $slug = $term->slug();
            $title = $term->get('title');

            if (\is_string($slug)) {
                $slugs[self::key(\is_string($title) ? $title : $slug)] = $slug;
            }
        }

        return $slugs;
    }

    /**
     * The handle of an entry's blueprint.
     *
     * @param  Entry  $entry  The entry
     * @return string The handle, or '' when it has none
     */
    private static function blueprintHandle(Entry $entry): string
    {
        $blueprint = $entry->blueprint();

        // An entry in a collection with blueprints always resolves one with a handle, so the
        // check and the cast only narrow the type
        // @pest-mutate-ignore: InstanceOfToTrue, RemoveStringCast, EmptyStringToNotEmpty
        return $blueprint instanceof Blueprint ? (string) $blueprint->handle() : '';
    }

    /**
     * Whether a blueprint is one of the parking blueprints.
     *
     * @param  string  $handle  The blueprint handle
     */
    private static function isParking(string $handle): bool
    {
        return \str_starts_with($handle, 'parking_');
    }

    /**
     * Normalize a title for comparison.
     *
     * @param  string  $title  The title
     * @return string The title, trimmed and lowercased
     */
    private static function key(string $title): string
    {
        return \mb_strtolower(\trim($title));
    }
}
