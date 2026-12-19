<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Tests\Support;

use RuntimeException;
use Statamic\Facades\Blink;
use Statamic\Facades\Stache;
use Statamic\Stache\Indexes\Index;
use Statamic\Stache\Stores\EntriesStore;
use Statamic\Stache\Stores\Store;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSourceIndex;

/**
 * Reaches the indexes the `wordpress_source` lookups read (#907).
 */
final class SourceIndexes
{
    /**
     * The index a collection's lookup reads for one column.
     *
     * @param  string  $collection  The collection handle
     * @param  string  $column  The queried column
     */
    public static function of(string $collection, string $column): Index
    {
        $entries = Stache::store('entries');
        $store = $entries instanceof EntriesStore ? $entries->store($collection) : null;
        $index = $store instanceof Store ? $store->index($column) : null;

        return $index instanceof Index ? $index : throw new RuntimeException("No {$column} index for {$collection}.");
    }

    /**
     * Drop a collection's indexes and what its saves left in memory, as a new process finds one never looked up.
     *
     * @param  string  $collection  The collection handle
     */
    public static function forget(string $collection): void
    {
        foreach (array_keys(WordPressSourceIndex::columns()) as $column) {
            self::of($collection, $column)->clear();
        }

        Blink::flush();
    }
}
