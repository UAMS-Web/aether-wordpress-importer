<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\Stache as StacheFacade;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks\ImportedAddresses;

/**
 * Utility class for finding entries by various criteria.
 *
 * This class provides centralized methods for finding entries in both dated
 * and non-dated collections, handling the complexities of entry lookup
 * across different collection configurations.
 *
 * The class follows the Single Responsibility Principle by focusing solely
 * on entry finding operations, and the DRY principle by centralizing this
 * common pattern.
 */
class EntryFinder
{
    /**
     * Find an entry by ID using standard Statamic query syntax.
     *
     * This method provides a centralized way to find entries by their ID across
     * different collections and sites. It uses standard Statamic query patterns
     * and includes optional cache refresh functionality to ensure fresh data
     * when needed.
     *
     * The method supports both custom IDs (containing hyphens and WordPress IDs)
     * and Statamic's default IDs (UUIDs or simple strings). The cache refresh
     * functionality ensures that newly saved entries are immediately available
     * for querying, which is particularly important for dated collections where
     * the entry's date information needs to be properly cached.
     *
     * @param  string  $collectionHandle  The collection handle to search within
     * @param  string  $id  The entry ID to find (custom or default Statamic ID)
     * @param  bool  $forceFresh  Whether to force a fresh query by clearing cache (optional)
     * @param  ?string  $site  The site handle for explicit site filtering (optional)
     * @return ?Entry The found entry or null if not found
     */
    public static function findEntryById(
        string $collectionHandle,
        string $id,
        // A parameter default is not a covered line, so no test is run against it
        // @pest-mutate-ignore: FalseToTrue
        bool $forceFresh = false,
        ?string $site = null
    ): ?Entry {
        // Handle cache refresh if explicitly requested
        // This is useful when querying immediately after saving an entry
        // to ensure the Stache cache has been updated with the latest data
        if ($forceFresh) {
            // Clear the collection entry from Stache to force a fresh load
            self::forgetStacheEntry(
                $collectionHandle,
                $id
            );
        }

        // Build the base query using standard Statamic syntax
        // Start with Entry::query() and filter by collection handle
        $query = EntryQueryHelper::query();
        $query->where(
            'collection',
            $collectionHandle
        );

        // Add site filtering if a specific site is provided
        // This ensures we only search within the specified site/locale
        if ($site !== null && $site !== '') {
            $query->where(
                'site',
                $site
            );
        }

        // Execute the query to find the entry by ID
        // Returns the first matching entry or null if not found
        $query->where(
            'id',
            $id
        );
        $result = $query->first();

        // Return the resolved entry only when query returns an Entry instance. An
        // entry query's first() returns an Entry or null, and null passes through
        // either branch, so the check only narrows the type.
        // @pest-mutate-ignore: InstanceOfToTrue
        return $result instanceof Entry ? $result : null;
    }

    /**
     * Find an entry by slug using standard Statamic query syntax.
     *
     * This method provides a centralized way to find entries by their slug across
     * different collections and sites. It uses standard Statamic query patterns
     * and includes optional cache refresh functionality to ensure fresh data
     * when needed.
     *
     * The method supports both custom slugs and Statamic's default slugs.
     *
     * The Stache caches items by id, so a fresh read finds the entry first, forgets
     * the item cached under its id, and reads it again. It does nothing for a slug
     * the first read does not find.
     *
     * @param  string  $collectionHandle  The collection handle to search within
     * @param  string  $slug  The entry slug to find
     * @param  bool  $forceFresh  Whether to reload the found entry instead of using its cached item (optional)
     * @param  ?string  $site  The site handle for explicit site filtering (optional)
     * @return ?Entry The found entry or null if not found
     */
    public static function findEntryBySlug(
        string $collectionHandle,
        string $slug,
        // A parameter default is not a covered line, so no test is run against it
        // @pest-mutate-ignore: FalseToTrue
        bool $forceFresh = false,
        ?string $site = null
    ): ?Entry {
        $entry = self::queryEntryBySlug(
            $collectionHandle,
            $slug,
            $site
        );
        $entryId = $entry?->id();

        // Keep the entry as read unless a fresh read is asked for and its cached item
        // can be named (an entry file whose YAML reads `id: 123` loads with an integer id)
        if (! $forceFresh || ! \is_string($entryId)) {
            return $entry;
        }

        // Forget the cached item, so the second read loads the entry from its file
        self::forgetStacheEntry(
            $collectionHandle,
            $entryId
        );

        return self::queryEntryBySlug(
            $collectionHandle,
            $slug,
            $site
        );
    }

    /**
     * Run the entry query for a slug.
     *
     * @param  string  $collectionHandle  The collection handle to search within
     * @param  string  $slug  The entry slug to find
     * @param  ?string  $site  The site handle for explicit site filtering (optional)
     * @return ?Entry The found entry or null if not found
     */
    private static function queryEntryBySlug(
        string $collectionHandle,
        string $slug,
        ?string $site
    ): ?Entry {
        // Build the base query using standard Statamic syntax
        // Start with Entry::query() and filter by collection handle
        $query = EntryQueryHelper::query();
        $query->where(
            'collection',
            $collectionHandle
        );

        // Add site filtering if a specific site is provided
        // This ensures we only search within the specified site/locale
        if ($site !== null && $site !== '') {
            $query->where(
                'site',
                $site
            );
        }

        // Execute the query to find the entry by slug
        // Returns the first matching entry or null if not found
        $query->where(
            'slug',
            $slug
        );
        $result = $query->first();

        // Return the resolved entry only when query returns an Entry instance. An
        // entry query's first() returns an Entry or null, and null passes through
        // either branch, so the check only narrows the type.
        // @pest-mutate-ignore: InstanceOfToTrue
        return $result instanceof Entry ? $result : null;
    }

    /**
     * Find an entry by WordPress post ID using standard Statamic query syntax.
     *
     * This method provides a centralized way to find entries by their embedded
     * WordPress post ID across different collections and sites. It uses standard
     * Statamic query patterns and includes optional cache refresh functionality to
     *  ensure fresh data when needed.
     *
     * The method extracts the WordPress post ID from the entry ID format:
     * {slug}-{wordpress_id}-{randomString}. This is the standard format used
     * throughout the WordPress import system for maintaining WordPress-to-Statamic ID
     * relationships. An entry whose ID holds no post is found by its `wordpress_source`.
     *
     * @param  string  $collectionHandle  The collection handle to search within
     * @param  string  $wordPressId  The WordPress post ID to find
     * @param  bool  $forceFresh  Whether to force a fresh query by clearing cache (optional)
     * @param  ?string  $site  The site handle for explicit site filtering (optional)
     * @return ?Entry The found entry or null if not found
     */
    public static function findEntryByWordPressId(
        string $collectionHandle,
        string $wordPressId,
        // A parameter default is not a covered line, so no test is run against it
        // @pest-mutate-ignore: FalseToTrue
        bool $forceFresh = false,
        ?string $site = null
    ): ?Entry {
        // Build the base query using standard Statamic syntax
        // Start with Entry::query() and filter by collection handle
        $query = EntryQueryHelper::query();
        $query->where(
            'collection',
            $collectionHandle
        );

        // Add site filtering if a specific site is provided
        // This ensures we only search within the specified site/locale
        if ($site !== null && $site !== '') {
            $query->where(
                'site',
                $site
            );
        }

        // Load only the entries whose ID holds the WordPress ID between hyphens, so a
        // miss does not load the whole collection (#906). The pattern below decides
        // Only narrows what is loaded, so the result is the same without it
        // @pest-mutate-ignore: RemoveMethodCall
        $query->where(
            'id',
            'like',
            "%-{$wordPressId}-%"
        );
        $entries = $query->get();

        // Return null when query result is not iterable. An entry query's get()
        // returns a collection, so no test reaches this return.
        if (! \is_iterable($entries)) {
            // @pest-mutate-ignore: RemoveEarlyReturn
            return null;
        }

        // Build regex pattern for the WordPress ID suffix
        $pattern = '/-'.preg_quote($wordPressId, '/').'-[a-zA-Z0-9]+$/';

        // Find entry with matching WordPress ID in the entry ID
        // Entry IDs are formatted as: {slug}-{wordpress_id}-{randomString}
        foreach ($entries as $entry) {
            // Skip items that are not valid Entry instances. The query yields only
            // entries, so the check narrows the type and the skip is never taken.
            // @pest-mutate-ignore: InstanceOfToTrue
            if (! $entry instanceof Entry) {
                // @pest-mutate-ignore: ContinueToBreak
                continue;
            }

            // Extract WordPress ID from entry ID for pattern matching
            $entryId = $entry->id();

            // Skip entries with non-string IDs. The query above matches only hyphenated
            // IDs, which are strings, so the check narrows the type and is never taken
            if (! \is_string($entryId)) {
                // @pest-mutate-ignore: ContinueToBreak
                continue;
            }

            // Return the first entry whose ID contains the WordPress suffix
            if (
                \preg_match(
                    $pattern,
                    $entryId
                ) === 1
            ) {
                // The query already loaded the cached copy, so a fresh read forgets the
                // match's cached item and reads it again. Only the match: forgetting every
                // entry scanned made each miss reload the whole collection from disk (#906)
                if (! $forceFresh) {
                    return $entry;
                }

                self::forgetStacheEntry(
                    $collectionHandle,
                    $entryId
                );

                // The item was just forgotten, so a second forgetting would change nothing
                return self::findEntryById(
                    $collectionHandle,
                    $entryId,
                    // @pest-mutate-ignore: FalseToTrue
                    false,
                    $site
                );
            }
        }

        return self::findEntryBySource($collectionHandle, $wordPressId, $forceFresh, $site);
    }

    /**
     * Find an entry by the WordPress post it stores, for one made by hand that an import filled in (#1303).
     *
     * Such an entry keeps its own ID, which does not hold the post's.
     *
     * @param  string  $collectionHandle  The collection handle to search within
     * @param  string  $wordPressId  The WordPress post ID
     * @param  bool  $forceFresh  Whether to reload the entry instead of using its cached item
     * @param  ?string  $site  The site handle, or null or '' for every site
     * @return ?Entry The entry, or null when there is none or the run names no WordPress site
     */
    private static function findEntryBySource(
        string $collectionHandle,
        string $wordPressId,
        bool $forceFresh,
        ?string $site
    ): ?Entry {
        $sourceSite = ProcessingContext::getSourceSite();
        $postId = WordPressSource::id($wordPressId);

        // A post ID alone could be another site's
        if ($sourceSite === null || $postId === null) {
            return null;
        }

        $query = EntryQueryHelper::query();
        $query->where('collection', $collectionHandle);

        if ($site !== null && $site !== '') {
            $query->where('site', $site);
        }

        WordPressSource::constrain($query, $postId, WordPressSource::POST, $sourceSite);
        $entry = $query->first();
        $entryId = $entry instanceof Entry ? $entry->id() : null;

        return \is_string($entryId) ? self::findEntryById($collectionHandle, $entryId, $forceFresh, $site) : null;
    }

    /**
     * Find the entry imported from a WordPress post that a link points to (#1285).
     *
     * The post's ID names one entry, and its slug can name several, so the ID is looked for first. The slug finds an
     * entry whose ID does not hold the post's, unless the entry came from another address than the link's.
     *
     * @param  string  $collectionHandle  The collection handle to search within
     * @param  string  $wordPressId  The WordPress post ID
     * @param  string  $slug  The post's slug, which can be empty
     * @param  string  $address  The address the link holds
     * @param  bool  $forceFresh  Whether to reload the entry found by the post's ID instead of using its cached item
     * @param  string  $site  The site handle
     * @return ?Entry The entry, or null when none can be told to be the post's
     */
    public static function findEntryForLink(
        string $collectionHandle,
        string $wordPressId,
        string $slug,
        string $address,
        bool $forceFresh,
        string $site
    ): ?Entry {
        $entry = self::findEntryByWordPressId($collectionHandle, $wordPressId, $forceFresh, $site);

        if ($entry instanceof Entry || $slug === '') {
            return $entry;
        }

        $query = EntryQueryHelper::query();
        $query->where('collection', $collectionHandle);
        $query->where('site', $site);
        $query->where('slug', $slug);

        /** @var Collection<int, Entry> $candidates */
        $candidates = $query->get();

        foreach ($candidates as $candidate) {
            $origin = $candidate->get('original_wordpress_url');

            // An entry with no address of its own cannot be told from the one meant
            if (\in_array($origin, [null, ''], true) || (\is_string($origin) && ImportedAddresses::isSamePage($origin, $address))) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Remove a specific entry key from the Stache entry store.
     *
     * @param  string  $collectionHandle  Collection handle for the entry store
     * @param  string  $entryKey  Entry key or identifier to forget
     */
    private static function forgetStacheEntry(
        string $collectionHandle,
        string $entryKey
    ): void {
        // Resolve the top-level Stache entries store
        $entriesStore = StacheFacade::store('entries');

        // Stop when the entries store object is unavailable. Statamic always
        // registers the entries store as an aggregate store, so neither half is true.
        // @pest-mutate-ignore: BooleanOrToBooleanAnd
        if (! \is_object($entriesStore) || ! \method_exists($entriesStore, 'store')) {
            // @pest-mutate-ignore: RemoveEarlyReturn
            return;
        }

        // Resolve the scoped store for the collection handle
        $collectionStore = $entriesStore->store($collectionHandle);

        // Stop when the collection store does not support entry invalidation. The
        // aggregate store always returns a child store with forgetItem().
        // @pest-mutate-ignore: BooleanOrToBooleanAnd
        if (! \is_object($collectionStore) || ! \method_exists($collectionStore, 'forgetItem')) {
            return;
        }

        // Forget the specific entry key from Stache cache
        $collectionStore->forgetItem($entryKey);
    }
}
