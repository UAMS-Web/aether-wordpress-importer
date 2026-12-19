<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Tests\Support;

use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;

/**
 * Reads which slug each WordPress post was imported under.
 */
final class SlugsByPostId
{
    /**
     * The slug of every entry in a collection, keyed and ordered by the WordPress
     * post ID in its `slug-postId-random` entry ID.
     *
     * @param  string  $collectionHandle  The collection handle
     * @return array<int, string> The slugs
     */
    public static function in(string $collectionHandle): array
    {
        $slugs = [];

        foreach (EntryFacade::all() as $entry) {
            if ($entry instanceof Entry && $entry->collectionHandle() === $collectionHandle) {
                $id = $entry->id();
                $slug = $entry->slug();
                $parts = \explode('-', \is_string($id) ? $id : '');
                $slugs[(int) ($parts[\count($parts) - 2] ?? 0)] = \is_string($slug) ? $slug : '';
            }
        }

        \ksort($slugs);

        return $slugs;
    }
}
