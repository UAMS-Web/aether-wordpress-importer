<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Taxonomy as TaxonomyFacade;
use Statamic\Facades\Term as TermFacade;
use Statamic\Fields\Blueprint;
use Statamic\Fieldtypes\RowId;
use Statamic\Taxonomies\LocalizedTerm;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;

/**
 * Writes mapped Find-a-Doc terms to entries in the `facilities` collection (#55, #56).
 *
 * Each term is matched to the entry of its family whose slug equals its slug, then to the
 * one whose title equals its name, and an entry is created only when neither exists. A
 * matched entry keeps its blueprint, so a division stays one, and a value is written only
 * where that blueprint has the field. An entry is saved only when a value changed, so a
 * re-run that reads the same values writes nothing. The import owns only the entries it
 * imports: an entry no term matches is not read or written.
 *
 * @phpstan-type Facility array{id: int|null, slug: string, title: string, termName: string, regionId: int|null, values: array<string, mixed>, ...}
 * @phpstan-type Written array{created: int, updated: int, unchanged: int, unmatchedRegions: list<array{slug: string, region: string}>, failed: list<array{slug: string, term_id: int|null, error: string}>, written: array<int, Entry>}
 */
abstract class FacilityEntryWriter
{
    /**
     * The collection the facilities live in.
     */
    public const string COLLECTION = 'facilities';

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
     * The blueprint handle prefix of this importer's family, and the word its reports use.
     */
    abstract protected function family(): string;

    /**
     * The blueprint a new entry for the facility is created on.
     *
     * @param  int  $index  The facility's position in the list written
     */
    abstract protected function blueprintFor(int $index): string;

    /**
     * The values to write to an entry, once it is known which entry the facility writes to.
     *
     * @param  int  $index  The facility's position in the list written
     * @param  Entry  $entry  The entry
     * @param  array<string, mixed>  $values  The mapped values, with the region resolved
     * @return array<string, mixed> The values to write
     */
    protected function valuesFor(int $index, Entry $entry, array $values): array
    {
        return $values;
    }

    /**
     * Write each facility to its entry.
     *
     * @param  StatamicCollection  $collection  The facilities collection
     * @param  list<Facility>  $facilities  The mapped terms
     * @param  array<int, string>  $regionNames  The WordPress `region` term names, keyed by term id
     * @param  string  $site  The Statamic site the entries belong to
     * @return Written What was written, with each written entry keyed by the facility's index
     */
    protected function write(StatamicCollection $collection, array $facilities, array $regionNames, string $site): array
    {
        $existing = $this->existingEntries($site);
        $regionSlugs = $this->regionSlugsByTitle();
        $created = 0;
        $updated = 0;
        $unchanged = 0;
        $unmatchedRegions = [];
        $failed = [];
        $written = [];

        // An entry holding another term's slug is that term's, so no title can take it
        $termSlugs = \array_flip(\array_column($facilities, 'slug'));

        // The entries a term has written this run, which no later title can take
        /** @var \SplObjectStorage<Entry, null> $claimed */
        $claimed = new \SplObjectStorage;

        foreach ($facilities as $index => $facility) {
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
                $entry = $match ?? $this->make($collection, $this->blueprintFor($index), $facility['slug'], $site);

                if (! $entry instanceof Entry) {
                    $failed[] = ['slug' => $facility['slug'], 'term_id' => $facility['id'], 'error' => 'the collection has no '.$this->blueprintFor($index).' blueprint'];

                    continue;
                }

                $changed = $this->apply($entry, $this->valuesFor($index, $entry, $values));

                if ($isNew || $changed) {
                    $entry->save();
                    $isNew ? $created++ : $updated++;
                } else {
                    $unchanged++;
                }

                $claimed->attach($entry);
                $written[$index] = $entry;

                // A created entry is a match for any later term with the same slug or title
                if ($isNew) {
                    $existing[] = $entry;
                }
            } catch (\RuntimeException|\InvalidArgumentException|\ErrorException $exception) {
                $failed[] = ['slug' => $facility['slug'], 'term_id' => $facility['id'], 'error' => $exception->getMessage()];

                Log::warning(\class_basename(static::class).'::import: a '.$this->family().' term could not be written', [
                    'slug' => $facility['slug'],
                    'term_id' => $facility['id'],
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'unchanged' => $unchanged,
            'unmatchedRegions' => $unmatchedRegions,
            'failed' => $failed,
            'written' => $written,
        ];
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
     * @param  Facility  $facility  The mapped term
     * @param  list<Entry>  $existing  The facilities entries
     * @param  array<string, int>  $termSlugs  The slugs of every term in the run, as keys
     * @param  \SplObjectStorage<Entry, null>  $claimed  The entries terms have written this run
     * @return Entry|string|null The entry, null when there is none, or why the term cannot be written
     */
    private function match(array $facility, array $existing, array $termSlugs, \SplObjectStorage $claimed): Entry|string|null
    {
        $family = $this->family();

        // The slug first: it survived curation where the titles were edited by hand
        foreach ($existing as $entry) {
            if ($entry->slug() !== $facility['slug']) {
                continue;
            }

            $blueprint = self::blueprintHandle($entry);

            return \str_starts_with($blueprint, $family)
                ? $entry
                : "the slug is held by a {$blueprint} entry, not a {$family} one";
        }

        // Then the title, among this family's entries only, and only when one entry has it. An
        // entry another term holds by slug, or one a term wrote this run, is that term's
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

            if (\is_string($title) && isset($titles[self::key($title)]) && \str_starts_with(self::blueprintHandle($entry), $family)) {
                $found[] = $entry;
            }
        }

        if (\count($found) > 1) {
            return \count($found)." {$family} entries carry the title ".$facility['title'];
        }

        return $found[0] ?? null;
    }

    /**
     * Make a new entry, unsaved.
     *
     * @param  StatamicCollection  $collection  The facilities collection
     * @param  string  $blueprint  The blueprint handle
     * @param  string  $slug  The term slug
     * @param  string  $site  The Statamic site
     * @return Entry|null The entry, or null when the collection has no such blueprint
     */
    private function make(StatamicCollection $collection, string $blueprint, string $slug, string $site): ?Entry
    {
        if (! $collection->entryBlueprint($blueprint) instanceof Blueprint) {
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
        $entry->blueprint($blueprint);
        $entry->locale($site);
        $entry->slug($slug);

        return $entry;
    }

    /**
     * Set each value the entry's blueprint has a field for, where it differs.
     *
     * @param  Entry  $entry  The entry
     * @param  array<string, mixed>  $values  The values, keyed by field handle
     * @return bool Whether any value changed
     */
    private function apply(Entry $entry, array $values): bool
    {
        $blueprint = $entry->blueprint();
        $changed = false;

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
            } elseif ($value === null && \in_array($current, [[], ''], true)) {
                // A value written as null clears the field, and an empty field is already clear.
                // An absent field reads as null, which the last comparison below matches
                continue;
            } elseif (($handle === 'regions' || $handle === 'parking_facility') && (\is_array($current) ? $current === [$value] : $current === $value)) {
                // A one-item relationship field may hold its value bare or in a one-item list
                continue;
            } elseif ($current === $value || $current === self::asStored($value)) {
                continue;
            } elseif ($handle === 'title' && \is_string($value) && \is_string($current) && $this->isDisambiguated($entry, $current, $value)) {
                // The host numbers a title another entry already holds, so the numbered one is current
                continue;
            }

            $entry->set($handle, $value);
            $changed = true;
        }

        return $changed;
    }

    /**
     * Read a value as the stored entry gives it back.
     *
     * The Bard parser writes a non-breaking space as `\_`, which the saved YAML reads back as
     * U+00A0, so a Bard value is compared in that form or it never matches on a re-run (#698).
     *
     * @param  mixed  $value  The value the importer writes
     * @return mixed The value as a saved entry reads it
     */
    private static function asStored(mixed $value): mixed
    {
        if (\is_string($value)) {
            return \str_replace('\\_', "\u{00A0}", $value);
        }

        return \is_array($value) ? \array_map(self::asStored(...), $value) : $value;
    }

    /**
     * Whether a title is the one written with the number the host adds to tell it apart.
     *
     * The host's title listener appends ` (N)` on save when another entry in the collection
     * holds the same title, so writing the bare title again would be undone on every run.
     *
     * @param  Entry  $entry  The entry
     * @param  string  $current  The entry's title
     * @param  string  $title  The title the importer writes
     */
    private function isDisambiguated(Entry $entry, string $current, string $title): bool
    {
        if (\preg_match('/\A'.\preg_quote($title, '/').' \(\d+\)\z/u', $current) !== 1) {
            return false;
        }

        // Only a title another entry still holds is numbered; a lone one is the importer's to
        // restore. The entry itself holds the numbered title, so it is never among the matches
        $query = EntryQueryHelper::query();
        $query->where('collection', $entry->collectionHandle());
        $query->where('title', $title);

        return $query->count() > 0;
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
    protected static function blueprintHandle(Entry $entry): string
    {
        $blueprint = $entry->blueprint();

        // An entry in a collection with blueprints always resolves one with a handle, so the
        // check and the cast only narrow the type
        // @pest-mutate-ignore: InstanceOfToTrue, RemoveStringCast, EmptyStringToNotEmpty
        return $blueprint instanceof Blueprint ? (string) $blueprint->handle() : '';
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
