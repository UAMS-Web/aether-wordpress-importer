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
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;

/**
 * Writes mapped Find-a-Doc terms to entries in the `points_of_interest` collection (#55, #56).
 *
 * Each term is matched to the entry of its family whose slug equals its slug, then to the
 * one whose title equals its name, and an entry is created only when neither exists. A
 * matched entry keeps its blueprint, so a division stays one, and a value is written only
 * where that blueprint has the field. A field the import writes is replaced whole, and a field
 * it has no value for keeps the one the entry holds (#1294). A run that leaves existing items
 * alone only points at a matched entry (#819). An entry is saved only when its data changed, so a re-run that reads the same values
 * writes nothing. Each entry also records the term it came from in `wordpress_source` (#938). A
 * missing or different stamp counts as a change, so a re-run stamps an entry written before the
 * key existed; an entry left as it is (#819) is not stamped. The import owns only the entries it imports: an entry no term matches is not
 * read or written.
 *
 * @phpstan-type Facility array{id: int|null, slug: string, title: string, termName: string, regionId: int|null, values: array<string, mixed>, ...}
 * @phpstan-type Written array{created: int, updated: int, unchanged: int, unmatchedRegions: list<array{slug: string, region: string}>, failed: list<array{slug: string, term_id: int|null, error: string}>, written: array<int, Entry>, kept: array<int, Entry>}
 */
abstract class FacilityEntryWriter
{
    /**
     * The collection the facilities live in, `points_of_interest` in `uams-web/aether-campus`
     * from v0.7.0 (#1139). The one place the importer names the handle.
     */
    public const string COLLECTION = 'points_of_interest';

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
     * The keys the Control Panel writes to record an edit, which are not part of the content.
     *
     * @var list<string>
     */
    private const array EDIT_RECORD = ['updated_at', 'updated_by'];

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
     * @return array<string, mixed> The values to write. A field given null is cleared, and one left out keeps what the entry holds
     */
    protected function valuesFor(int $index, Entry $entry, array $values): array
    {
        return $values;
    }

    /**
     * Write each facility to its entry.
     *
     * @param  StatamicCollection  $collection  The `points_of_interest` collection
     * @param  list<Facility>  $facilities  The mapped terms
     * @param  array<int, string>  $regionNames  The WordPress `region` term names, keyed by term id
     * @param  string  $site  The Statamic site the entries belong to
     * @param  bool  $overwrite  Whether a matched entry's data is replaced. False leaves it as it is: a facility is
     *                           found by its slug, so an additional copy would never be used (#819)
     * @param  string  $sourceUrl  The `wp:base_blog_url` of the site the terms were read from, which names the site in
     *                             each entry's `wordpress_source`. Blank stamps nothing (#938)
     * @return Written What was written, with each written entry, and each one left as it is, keyed by the facility's index
     */
    protected function write(StatamicCollection $collection, array $facilities, array $regionNames, string $site, bool $overwrite, string $sourceUrl): array
    {
        $existing = $this->existingEntries($site);
        $regionSlugs = $this->regionSlugsByTitle();
        $created = 0;
        $updated = 0;
        $unchanged = 0;
        $unmatchedRegions = [];
        $failed = [];
        $written = [];
        $kept = [];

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

            try {
                $match = $this->match($facility, $existing, $termSlugs, $claimed);

                if (\is_string($match)) {
                    $failed[] = ['slug' => $facility['slug'], 'term_id' => $facility['id'], 'error' => $match];

                    continue;
                }

                $isNew = ! $match instanceof Entry;

                if (! $isNew && ! $overwrite) {
                    $claimed->attach($match);
                    $kept[$index] = $match;
                    $unchanged++;

                    continue;
                }

                $entry = $match ?? $this->make($collection, $this->blueprintFor($index), $facility['slug'], $site);

                if (! $entry instanceof Entry) {
                    $failed[] = ['slug' => $facility['slug'], 'term_id' => $facility['id'], 'error' => 'the collection has no '.$this->blueprintFor($index).' blueprint'];

                    continue;
                }

                $values = [...$facility['values'], ...$this->region($facility, $regionNames, $regionSlugs, $unmatchedRegions)];
                // A term with no id, or a site with no host, names no source, so nothing is stamped
                $stamp = $facility['id'] === null ? [] : WordPressSource::stamp($sourceUrl, $facility['id'], WordPressSource::TERM);
                $changed = $this->replace($entry, $this->valuesFor($index, $entry, $values), $stamp);

                if ($isNew || $changed || $entry->published() !== true) {
                    $entry->published(true);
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
            'kept' => $kept,
        ];
    }

    /**
     * The region a facility names, matched by title, because the WordPress and Statamic slugs differ.
     *
     * @param  Facility  $facility  The mapped term
     * @param  array<int, string>  $regionNames  The WordPress `region` term names, keyed by term id
     * @param  array<string, string>  $regionSlugs  The `regions` term slugs, keyed by normalized title
     * @param  list<array{slug: string, region: string}>  $unmatched  The regions with no term, added to
     * @return array{regions?: string} The value to write, or nothing when no region matches
     */
    private function region(array $facility, array $regionNames, array $regionSlugs, array &$unmatched): array
    {
        if ($facility['regionId'] === null) {
            return [];
        }

        $name = $regionNames[$facility['regionId']] ?? null;
        $slug = $name === null ? null : ($regionSlugs[self::key($name)] ?? null);

        if ($slug !== null) {
            return ['regions' => $slug];
        }

        $unmatched[] = ['slug' => $facility['slug'], 'region' => $name ?? "term {$facility['regionId']}"];

        return [];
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
     * @param  StatamicCollection  $collection  The `points_of_interest` collection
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
     * Write the values the entry's blueprint has a field for, and keep the ones it holds in the
     * other fields.
     *
     * A stored value stays when the import has nothing to replace it with (#1294). One in a field
     * the blueprint no longer has, such as the address fields before `address`, is dropped.
     *
     * @param  Entry  $entry  The entry
     * @param  array<string, mixed>  $values  The values, keyed by field handle, null for a field to clear
     * @param  array<string, array{site: string, id: int, type: string}>  $stamp  The `wordpress_source` to record, or nothing
     * @return bool Whether the entry held anything else, or a different source
     */
    private function replace(Entry $entry, array $values, array $stamp): bool
    {
        $blueprint = $entry->blueprint();
        $stored = $entry->data();

        // An entry always answers a collection, so the check only narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
        $stored = $stored instanceof Collection ? $stored->all() : [];

        // An entry read from its file holds its blueprint in its data as well as beside it, and
        // saves the one beside it, so the copy says nothing about the content
        unset($stored['blueprint']);

        // The source is not a field, so it is kept or stamped beside the values and compared on its own
        $source = $stored[WordPressSource::KEY] ?? null;
        unset($stored[WordPressSource::KEY]);
        $sourceChanged = $stamp !== [] && WordPressSource::read($source) !== $stamp[WordPressSource::KEY];
        $sourceData = $stamp !== [] ? $stamp : ($source === null ? [] : [WordPressSource::KEY => $source]);

        $record = \array_intersect_key($stored, \array_flip(self::EDIT_RECORD));
        $current = self::filled(\array_diff_key($stored, $record));
        $new = [];

        foreach (self::filled($values) as $handle => $value) {
            // The title is the entry's own; every other field must be on the blueprint
            if ($handle !== 'title' && ! self::hasField($blueprint, $handle)) {
                continue;
            }

            $new[$handle] = $this->toStore($entry, $handle, $value, $current[$handle] ?? null);
        }

        // A field the values name is the import's, null included; every other one is the entry's
        foreach (\array_diff_key($current, $values) as $handle => $value) {
            if (self::hasField($blueprint, $handle)) {
                $new[$handle] = $value;
            }
        }

        // The order the fields are stored in says nothing about the values
        \ksort($current);
        $sorted = $new;
        \ksort($sorted);

        if ($sorted === $current && ! $sourceChanged) {
            return false;
        }

        $entry->data([...$new, ...$sourceData, ...$record]);

        return true;
    }

    /**
     * Whether an entry's blueprint has a field.
     *
     * @param  mixed  $blueprint  The blueprint the entry answers
     * @param  string  $handle  The field
     */
    private static function hasField(mixed $blueprint, string $handle): bool
    {
        // An entry in a collection with blueprints always resolves one, so the check only narrows the type
        // owner: @joshdaugherty, review: 2027-03-30
        // @pest-mutate-ignore: InstanceOfToTrue
        return $blueprint instanceof Blueprint && $blueprint->hasField($handle) === true;
    }

    /**
     * The values that hold something. An empty field and an absent one say the same.
     *
     * @param  array<array-key, mixed>  $values  The values, keyed by field handle
     * @return array<string, mixed> The values that are not null, an empty string or an empty list
     */
    private static function filled(array $values): array
    {
        $filled = [];

        foreach ($values as $handle => $value) {
            if (\is_string($handle) && ! \in_array($value, [null, '', []], true)) {
                $filled[$handle] = $value;
            }
        }

        return $filled;
    }

    /**
     * The values that hold something, in the order of their handles.
     *
     * @param  array<array-key, mixed>  $values  The values, keyed by field handle
     * @return array<string, mixed> The filled values, sorted by handle
     */
    private static function sorted(array $values): array
    {
        $filled = self::filled($values);
        \ksort($filled);

        return $filled;
    }

    /**
     * The form of a value to store: the stored one where it already says the same.
     *
     * @param  Entry  $entry  The entry
     * @param  string  $handle  The field
     * @param  mixed  $value  The value the import writes
     * @param  mixed  $current  The value the entry holds
     */
    private function toStore(Entry $entry, string $handle, mixed $value, mixed $current): mixed
    {
        if (isset(self::ROW_FIELDS[$handle]) && \is_array($value)) {
            // The mapper writes these as lists of strings, so the filter only narrows the type
            // @pest-mutate-ignore: UnwrapArrayFilter, UnwrapArrayValues
            $texts = \array_values(\array_filter($value, \is_string(...)));
            $rows = self::rows($texts, self::ROW_FIELDS[$handle], \is_array($current) ? $current : []);

            return self::comparable($rows) === self::comparable($current) ? $current : $rows;
        }

        // A one-item relationship field may hold its value bare or in a one-item list. The
        // handle is never numeric, so a loose search finds the same as a strict one
        // @pest-mutate-ignore: TrueToFalse
        if (\in_array($handle, ['regions', 'parking_facility'], true) && $current === [$value]) {
            return $current;
        }

        if ($current === self::asStored($value)) {
            return $current;
        }

        // An address an editor saved may hold blank subfields, or the same ones in another order
        if ($handle === 'address' && \is_array($value) && \is_array($current) && self::sorted($current) === self::sorted($value)) {
            return $current;
        }

        // The host numbers a title another entry already holds, so the numbered one is current
        if ($handle === 'title' && \is_string($value) && \is_string($current) && $this->isDisambiguated($entry, $current, $value)) {
            return $current;
        }

        return $value;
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
     * The rows a replicator field holds after the import, one for each text.
     *
     * A row whose text the entry already holds in the same place keeps its id, and nothing else:
     * a row switched off or given another value by hand is written as the import writes it.
     *
     * @param  list<string>  $texts  The texts, in order
     * @param  string  $column  The column holding the text
     * @param  array<mixed>  $current  The rows the entry holds
     * @return list<array<string, mixed>> The rows
     */
    private static function rows(array $texts, string $column, array $current): array
    {
        $rows = [];

        foreach ($texts as $index => $text) {
            // The id of the row in this place, keyed by its text. Nothing when there is no such
            // row, or it has no id
            $ids = \array_column([$current[$index] ?? null], 'id', $column);

            $rows[] = ['id' => $ids[$text] ?? new RowId()->generate(), $column => $text, 'type' => 'new_set', 'enabled' => true];
        }

        return $rows;
    }

    /**
     * Rows ready to compare: each in key order, and switched on unless it says otherwise.
     *
     * @param  mixed  $rows  The rows
     * @return array<mixed>|null The rows, or null when the field holds none
     */
    private static function comparable(mixed $rows): ?array
    {
        return \is_array($rows) ? \array_map(static function (mixed $row): mixed {
            if (\is_array($row)) {
                $row += ['enabled' => true];
                \ksort($row);
            }

            return $row;
        }, $rows) : null;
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
