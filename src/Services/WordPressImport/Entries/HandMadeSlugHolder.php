<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries;

use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;

/**
 * Finds an entry made in the Control Panel that holds the slug of an imported one (#1302).
 *
 * The import recognizes only entries it wrote, so it saves a second entry beside one made by
 * hand. Both then have the same address, which opens only one of them.
 */
final class HandMadeSlugHolder
{
    /**
     * The end of an ID the import gives an entry: the WordPress post ID and a random part.
     */
    private const string IMPORTED_ID = '/-\d+-[A-Za-z0-9]{16}$/D';

    /**
     * Find an entry with no WordPress ID that holds the slug of an imported entry, in the same collection and site.
     *
     * An entry an early release wrote stores no WordPress ID of its own, so the ID the import
     * gave the entry is read too.
     *
     * @param  Entry  $imported  The imported entry
     * @return ?Entry The entry made by hand, or null when there is none
     */
    public static function find(Entry $imported): ?Entry
    {
        $query = EntryQueryHelper::query();
        $query->where('collection', $imported->collectionHandle());
        $query->where('site', $imported->locale());
        $query->where('slug', $imported->slug());

        $entries = $query->get();
        // A query's get() returns a collection of entries; the checks only narrow the types
        // owner: @joshdaugherty, review: 2027-03-30
        // @pest-mutate-ignore: InstanceOfToTrue
        $isHandMade = static fn (mixed $entry): bool => $entry instanceof Entry && $entry->id() !== $imported->id() && ! self::isImported($entry);

        // owner: @joshdaugherty, review: 2027-03-30
        // @pest-mutate-ignore: InstanceOfToTrue
        $holder = $entries instanceof Collection ? $entries->first($isHandMade) : null;

        // owner: @joshdaugherty, review: 2027-03-30
        // @pest-mutate-ignore: InstanceOfToTrue
        return $holder instanceof Entry ? $holder : null;
    }

    /**
     * Describe the shared slug for the run's summary.
     *
     * @param  Entry  $imported  The imported entry
     * @param  Entry  $holder  The entry made by hand
     */
    public static function describe(Entry $imported, Entry $holder): string
    {
        $state = $imported->published() === true && $holder->published() === true
            ? 'both are published, so their address opens only one of them'
            : 'they are not both published';

        return \sprintf("the slug '%s' is also held by entry %s, which was not imported; %s", self::text($imported->slug()), self::text($holder->id()), $state);
    }

    /**
     * Whether the import gave an entry its ID. An entry made by hand keeps its own when the import fills it in (#1303).
     *
     * @param  Entry  $entry  The entry
     */
    public static function hasImportedId(Entry $entry): bool
    {
        return preg_match(self::IMPORTED_ID, self::text($entry->id())) === 1;
    }

    /**
     * Whether an entry came from WordPress.
     *
     * @param  Entry  $entry  The entry
     */
    private static function isImported(Entry $entry): bool
    {
        return WordPressSource::read($entry->get(WordPressSource::KEY)) !== null
            || $entry->get('wordpress_post_id') !== null
            || self::hasImportedId($entry);
    }

    /**
     * Read a value an entry accessor returns as text.
     *
     * @param  mixed  $value  The value
     */
    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }
}
