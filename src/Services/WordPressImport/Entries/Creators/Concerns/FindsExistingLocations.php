<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\Concerns;

use RuntimeException;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Stache\Query\EntryQueryBuilder;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\LocationEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationEntryWriter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;

/**
 * Finds the entry a location import overwrites, and saves the imported one.
 *
 * Part of {@see LocationEntryCreator}, split out so that each file's mutation run
 * fits the CI limit (#903). The methods run on the creator and use its properties.
 */
trait FindsExistingLocations
{
    /**
     * Find the original import within the destination site and collection, even after a rename.
     *
     * A location is found by its `wordpress_source`. One imported before that key existed holds only the bare
     * `wordpress_post_id`, so it is found by that until the backfill or this import stamps it (#990).
     */
    private function findExistingLocation(
        string $collectionHandle,
        string $site,
        ?int $postId,
        ?string $sourceSite,
        string $link
    ): ?Entry {
        if ($postId === null && $link === '') {
            return null;
        }

        if ($postId === null) {
            $query = self::locationQuery($collectionHandle, $site);
            $query->where('original_wordpress_url', $link);
            $matches = self::entries($query);
        } else {
            $stamped = self::locationQuery($collectionHandle, $site);
            WordPressSource::constrain($stamped, $postId, WordPressSource::POST, $sourceSite);

            // A stamped entry's bare id says nothing the key does not, so only an unstamped one is taken by it
            $bare = self::locationQuery($collectionHandle, $site);
            $bare->where('wordpress_post_id', $postId);
            $unstamped = \array_filter(
                self::entries($bare),
                static fn (Entry $entry): bool => WordPressSource::read($entry->get(WordPressSource::KEY)) === null
            );

            $matches = [...self::entries($stamped), ...$unstamped];
        }

        $original = null;

        foreach ($matches as $match) {
            // Imports made with "Create an additional file" are intentionally separate
            if (! self::isOriginalFromSource($match, $sourceSite, $link)) {
                continue;
            }

            if ($original instanceof Entry) {
                throw new RuntimeException("More than one location in '{$collectionHandle}' on site '{$site}' matches '{$link}'. Resolve the duplicate before reimporting it.");
            }

            $original = $match;
        }

        return $original;
    }

    /**
     * A query over one collection's entries on one site.
     */
    private static function locationQuery(
        string $collectionHandle,
        string $site
    ): EntryQueryBuilder {
        $query = EntryQueryHelper::query();
        $query->where('collection', $collectionHandle);
        $query->where('site', $site);

        return $query;
    }

    /**
     * The entries a query finds.
     *
     * @return list<Entry>
     */
    private static function entries(
        EntryQueryBuilder $query
    ): array {
        $matches = $query->get();

        // A query answers a collection; the assertion only states the type
        // @pest-mutate-ignore: RemoveFunctionCall
        \assert(\is_iterable($matches));
        $entries = [];

        foreach ($matches as $match) {
            // An entry query answers only entries, so the type check only narrows the type
            // @pest-mutate-ignore: InstanceOfToTrue
            if ($match instanceof Entry) {
                $entries[] = $match;
            }
        }

        return $entries;
    }

    private static function isOriginalFromSource(
        Entry $entry,
        ?string $sourceSite,
        string $link
    ): bool {
        $slug = $entry->slug();
        if (\is_string($slug) && \preg_match('/_copy-\d+$/D', $slug) === 1) {
            return false;
        }

        $source = WordPressSource::read($entry->get(WordPressSource::KEY));
        if ($source !== null && $sourceSite !== null) {
            return $source['site'] === $sourceSite;
        }

        $storedSite = $entry->get('wordpress_source_site');
        if (\is_string($storedSite) && $sourceSite !== null) {
            return $storedSite === $sourceSite;
        }

        // Older imports only saved the page URL. Find-a-Doc's route starts with /location/ on its own blog.
        $storedUrl = $entry->get('original_wordpress_url');
        if (! \is_string($storedUrl)) {
            return false;
        }

        $storedPath = self::sourceUrlKey($storedUrl);

        return $storedUrl === $link || (
            $sourceSite !== null && $storedPath !== null && \str_starts_with($storedPath, $sourceSite.'/location/')
        );
    }

    /**
     * Keep the blog path to distinguish subdirectory sites with overlapping post IDs.
     *
     * This is the site key `wordpress_source` names its site by, so the two always agree (#942).
     */
    private static function sourceUrlKey(string $url): ?string
    {
        return WordPressSource::siteKey($url);
    }

    /**
     * The creator has already resolved source identity. The save must only use that exact ID.
     */
    protected function findExistingEntry(
        string $collectionHandle,
        string $site,
        string $entryId,
        string $entrySlug
    ): ?Entry {
        $entry = EntryFacade::find($entryId);

        return $entry instanceof Entry && $entry->collectionHandle() === $collectionHandle && $entry->locale() === $site
            ? $entry
            : null;
    }

    /**
     * Apply changes to a copy so a save listener that refuses the update leaves the live entry intact.
     */
    protected function prepareEntryForOverwrite(Entry $existingEntry): Entry
    {
        return clone $existingEntry;
    }

    /**
     * Save through the location writer, which throws when the save is refused.
     */
    protected function persistImportedEntry(Entry $entry): bool
    {
        LocationEntryWriter::save($entry);

        return true;
    }
}
