<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Illuminate\Support\Collection;
use Statamic\Entries\Entry;

/**
 * Keeps the references an invocation could not resolve on the entry that holds them (#998).
 *
 * A run imports one content type per invocation, so a page can name a location, provider, expertise or term
 * that a later invocation imports. Each field with a reference still open is one record under {@see self::KEY}:
 * the block (`set`) and `field` it belongs to, the WordPress type it names, and the field's whole `order`, so a
 * reference resolved later goes where WordPress had it. An `order` item is either the `value` written to the
 * field, or the `source` still waited for, as `wordpress_source` names it ({@see WordPressSource}), with the
 * placeholder the field holds meanwhile, if it holds one, as its `value`.
 *
 * A record with no `set` is for a field of the entry itself. It names the Statamic site its targets are on
 * under `statamic_site` when that is not the entry's own, as for a provider imported by another site's run (#955).
 *
 * A block is parsed before its entry is saved, so a parser holds its records here by block id, and the save
 * stamps onto the entry the ones whose block it writes.
 *
 * @phpstan-import-type Source from WordPressSource
 *
 * @phpstan-type Slot array{value?: string, source?: Source}
 * @phpstan-type Record array{set: ?string, field: string, wordpress_type: string, order: non-empty-list<Slot>, statamic_site?: string}
 */
final class UnresolvedReferenceMarkers
{
    /**
     * The entry key holding the references that are still unresolved.
     */
    public const string KEY = 'wordpress_unresolved_references';

    /**
     * The records of the blocks parsed so far, by block id.
     *
     * @var array<int|string, list<Record>>
     */
    private static array $held = [];

    /**
     * Hold a parsed block's records until the entry that holds the block is saved.
     *
     * @param  string  $set  The block's id
     * @param  list<Record>  $records  The records
     */
    public static function hold(
        string $set,
        array $records
    ): void {
        self::$held[$set] = $records;
    }

    /**
     * Forget the held records.
     */
    public static function clear(): void
    {
        self::$held = [];
    }

    /**
     * Put the held records of the blocks an entry's data holds into that data.
     *
     * @param  array<int|string, mixed>  $data  The data about to be saved
     * @return array<int|string, mixed> The data, with the marker when one of its blocks has an open reference
     */
    public static function stamp(
        array $data
    ): array {
        $records = self::heldIn($data);

        // A marker from before this import describes blocks this save replaces
        unset($data[self::KEY]);

        return $records === [] ? $data : [...$data, self::KEY => $records];
    }

    /**
     * The entries of a site that carry a marker, in WordPress post id order (#1238).
     *
     * Saving an entry can add it to the lists of the entries it links to, so the order given here becomes the
     * order of those links, and it has to be the same for every import of the same content.
     *
     * @param  string  $site  The Statamic site handle
     * @return list<Entry> The entries
     */
    public static function carriedBy(
        string $site
    ): array {
        $entries = self::markedOn($site);
        // Any default-site collection names the same site
        // @pest-mutate-ignore: IncrementInteger
        $default = DefaultSiteCollections::for(DefaultSiteCollections::HANDLES[0], $site);

        // An entry of a default-site collection can wait for targets on the run's site
        if ($default !== $site) {
            foreach (self::markedOn($default) as $entry) {
                foreach (self::records($entry->get(self::KEY)) as $record) {
                    if (($record['statamic_site'] ?? null) === $site) {
                        $entries[] = $entry;

                        break;
                    }
                }
            }
        }

        \usort($entries, static fn (Entry $a, Entry $b): int => \strcmp(self::sortKey($a), self::sortKey($b)));

        return $entries;
    }

    /**
     * What an entry is ordered by: its WordPress id, then its source site, collection and slug.
     *
     * None of them is generated for a run, as an entry id is. An entry that names no WordPress object goes last.
     *
     * @param  Entry  $entry  The entry
     * @return string The key, to compare as text
     */
    private static function sortKey(
        Entry $entry
    ): string {
        $source = WordPressSource::read($entry->get(WordPressSource::KEY));

        return \json_encode([
            // Padded, so the ids compare as numbers do
            \sprintf('%020d', $source['id'] ?? \PHP_INT_MAX),
            $source['site'] ?? null,
            $entry->collectionHandle(),
            $entry->slug(),
        ], \JSON_THROW_ON_ERROR);
    }

    /**
     * The entries whose own site is the given one that carry a marker.
     *
     * @param  string  $site  The Statamic site handle
     * @return list<Entry> The entries
     */
    private static function markedOn(
        string $site
    ): array {
        $query = EntryQueryHelper::query();
        $query->where('locale', $site);
        $query->whereNotNull(self::KEY);

        $found = $query->get();

        // An entry query answers with a collection of entries; the checks only narrow the types
        // @pest-mutate-ignore: InstanceOfToTrue
        $entries = $found instanceof Collection ? $found->all() : [];

        // The query's entries are keyed from zero already, and every one passes the filter
        // @pest-mutate-ignore: UnwrapArrayFilter, UnwrapArrayValues, InstanceOfToTrue
        return \array_values(\array_filter($entries, static fn (mixed $entry): bool => $entry instanceof Entry));
    }

    /**
     * Read the records a stored marker holds, leaving out anything that is not one.
     *
     * @param  mixed  $value  The stored value
     * @return list<Record> The well-formed records
     */
    public static function records(
        mixed $value
    ): array {
        $records = [];

        foreach (\is_array($value) ? $value : [] as $stored) {
            $record = \is_array($stored) ? self::record($stored) : null;

            if ($record !== null) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * Read one stored record.
     *
     * @param  array<mixed>  $stored  The stored record
     * @return ?Record The record, or null when a required value is missing
     */
    private static function record(
        array $stored
    ): ?array {
        $set = $stored['set'] ?? null;
        $field = $stored['field'] ?? null;
        $type = $stored['wordpress_type'] ?? null;
        $items = $stored['order'] ?? null;

        if (! \is_string($field) || ! \is_string($type) || ! \is_array($items)) {
            return null;
        }

        $order = [];

        foreach ($items as $item) {
            if (! \is_array($item)) {
                continue;
            }

            $slot = [];
            $value = $item['value'] ?? null;
            $source = WordPressSource::read($item['source'] ?? null);

            if (\is_string($value)) {
                $slot['value'] = $value;
            }

            if ($source !== null) {
                $slot['source'] = $source;
            }

            if ($slot !== []) {
                $order[] = $slot;
            }
        }

        if ($order === []) {
            return null;
        }

        $site = $stored['statamic_site'] ?? null;

        return [
            'set' => \is_string($set) ? $set : null,
            'field' => $field,
            'wordpress_type' => $type,
            'order' => $order,
            ...(\is_string($site) ? ['statamic_site' => $site] : []),
        ];
    }

    /**
     * The held records of every block in a piece of entry data, in the order the blocks appear.
     *
     * @param  array<int|string, mixed>  $node  The data
     * @return list<Record> The records
     */
    private static function heldIn(
        array $node
    ): array {
        $id = $node['id'] ?? null;
        $records = \is_string($id) ? self::$held[$id] ?? [] : [];

        foreach ($node as $child) {
            if (\is_array($child)) {
                $records = [...$records, ...self::heldIn($child)];
            }
        }

        return $records;
    }
}
