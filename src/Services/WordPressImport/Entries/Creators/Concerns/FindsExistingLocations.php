<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\Concerns;

use RuntimeException;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\LocationEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationEntryWriter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;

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

        $query = EntryQueryHelper::query();
        $query->where('collection', $collectionHandle);
        $query->where('site', $site);
        if ($postId !== null) {
            $query->where('wordpress_post_id', $postId);
        } else {
            $query->where('original_wordpress_url', $link);
        }

        $matches = $query->get();

        // A query answers a collection; the assertion only states the type
        // @pest-mutate-ignore: RemoveFunctionCall
        \assert(\is_iterable($matches));
        $original = null;

        foreach ($matches as $match) {
            // Imports made with "Create an additional file" are intentionally separate. An entry query
            // answers only entries, so the type check only narrows the type
            // @pest-mutate-ignore: InstanceOfToTrue
            if (! $match instanceof Entry || ! self::isOriginalFromSource($match, $sourceSite, $link)) {
                continue;
            }

            if ($original instanceof Entry) {
                throw new RuntimeException("More than one location in '{$collectionHandle}' on site '{$site}' matches '{$link}'. Resolve the duplicate before reimporting it.");
            }

            $original = $match;
        }

        return $original;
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
     */
    private static function sourceUrlKey(string $url): ?string
    {
        $parts = \parse_url($url);
        if (! isset($parts['host'])) {
            return null;
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return \strtolower($parts['host']).$port.\rtrim($parts['path'] ?? '', '/');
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
