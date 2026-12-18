<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\Concerns;

use Statamic\Stache\Query\EntryQueryBuilder;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;

/**
 * Counts the entries a TablePress import can collide with.
 *
 * Holds the typed entry query and the two counts the unique-slug search reads.
 *
 * Carved out of `TablePressEntryCreator`, which uses it, so a change to one part is
 * mutated as its own file rather than with the whole class.
 */
trait CountsTablePressEntries
{
    /**
     * Creates a typed entry query builder for static analysis safety.
     *
     * @return EntryQueryBuilder Entry query builder instance
     */
    private function makeEntryQuery(): EntryQueryBuilder
    {
        // Create and return the typed query builder using the project helper
        return EntryQueryHelper::query();
    }

    /**
     * Counts the entries in a collection.
     *
     * @param  string  $collectionHandle  The collection handle
     * @return int The number of entries
     */
    private function countEntriesInCollection(
        string $collectionHandle
    ): int {
        $query = $this->makeEntryQuery();

        // Counting every collection only raises the bound on a search that stops at
        // the first free slug, so the criterion changes no slug chosen
        // @pest-mutate-ignore: RemoveMethodCall
        $query->where(
            'collection',
            $collectionHandle
        );

        $count = $query->count();

        // The Stache query counts a collection of keys, so the result is always an
        // integer and the fallback is for the type the builder declares
        // @pest-mutate-ignore: DecrementInteger, IncrementInteger
        return \is_int($count) ? $count : 0;
    }

    /**
     * Counts table entries by slug for duplicate handling.
     *
     * @param  string  $collectionHandle  Target Statamic collection handle
     * @param  string  $slug  Entry slug to count
     * @return int Number of entries matching the slug
     */
    private function countEntriesBySlug(
        string $collectionHandle,
        string $slug
    ): int {
        // Create a typed query for collection and slug criteria
        $query = $this->makeEntryQuery();

        $query->where(
            'collection',
            $collectionHandle
        );
        $query->where(
            'slug',
            $slug
        );

        $count = $query->count();

        // ---
        // The Stache query counts a collection of keys, so the result is always an
        // integer and the fallback is for the type the builder declares
        // ---
        // @pest-mutate-ignore: DecrementInteger, IncrementInteger
        return \is_int($count) ? $count : 0;
    }
}
