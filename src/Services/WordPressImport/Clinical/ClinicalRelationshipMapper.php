<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical;

use Closure;
use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;

/**
 * Maps a Find-a-Doc post's links to other Find-a-Doc posts onto entry fields
 * (wordpress-importer#3, wordpress-importer#4).
 *
 * Each link is an ACF relationship or post object field, stored as a serialized list of
 * WordPress post ids or one bare id. Each id is resolved to the entry an import made of
 * that post, the one carrying it as `wordpress_post_id` in the target collection on the
 * same site, and the field holds those entries in WordPress order. Nothing is created:
 * every Find-a-Doc relationship field is `create: false`. A post no entry carries yet is
 * reported rather than written, as its own import has not run or the post no longer
 * exists. A post carried by more than one entry is reported and left out, as either
 * choice could be the wrong one.
 *
 * Each post type passes its own table, keyed by the meta key the value is stored under.
 * For a field cloned with `prefix_name` on, that is the long key (the clone's name, an
 * underscore, then the cloned field's name), not the cloned field's own name.
 */
final class ClinicalRelationshipMapper
{
    /**
     * Finds the entries carrying a WordPress post id in a collection on a site.
     *
     * @var Closure(string, string, string): list<string>
     */
    private readonly Closure $find;

    /**
     * Resolved posts, by collection, site and post id; a miss is asked again, as the
     * entry can be imported later in the run.
     *
     * @var array<string, string>
     */
    private array $hits = [];

    /**
     * Create the mapper.
     *
     * @param  array<string, array{field: string, collection: string}>  $relationships  Each link: its meta key, as its entry field and target collection
     * @param  (Closure(string, string, string): list<string>)|null  $find  Finds the entry ids carrying a post id, by collection, site and post id; reads Statamic when null
     */
    public function __construct(
        private readonly array $relationships,
        ?Closure $find = null
    ) {
        $this->find = $find ?? self::hostEntries(...);
    }

    /**
     * Map a post's links.
     *
     * @param  array<string, string>  $meta  The post's postmeta, one value per key
     * @param  string  $site  The Statamic site the post is imported into
     * @return array{data: array<string, list<string>>, unreadable: list<string>} The fields, and a description of each value left out
     */
    public function map(
        array $meta,
        string $site
    ): array {
        $data = [];
        $unreadable = [];

        foreach ($this->relationships as $key => ['field' => $field, 'collection' => $collection]) {
            $value = trim($meta[$key] ?? '');

            if ($value === '') {
                continue;
            }

            // A serialized list of post ids, or one bare id
            $postIds = match (true) {
                ctype_digit($value) => [$value],
                preg_match('/^a:\d+:\{.*\}$/sD', $value) === 1 => self::unserialize($value),
                // Anything else reads as no list; true would be refused the same way below
                // @pest-mutate-ignore: FalseToTrue
                default => false,
            };

            if (! \is_array($postIds)) {
                $unreadable[] = "{$key}: '{$value}' is not a list of post ids";

                continue;
            }

            $entryIds = [];
            $missing = [];

            // Resolve each post in WordPress order, once each
            foreach ($postIds as $postId) {
                if (! \is_int($postId) && (! \is_string($postId) || ! ctype_digit($postId))) {
                    $unreadable[] = "{$key}: ".var_export($postId, true).' is not a post id';

                    continue;
                }

                $postId = (string) $postId;
                $entryId = $this->resolve($key, $collection, $site, $postId, $unreadable);

                if ($entryId === null) {
                    $missing[] = $postId;
                } elseif (! \in_array($entryId, $entryIds, true)) {
                    $entryIds[] = $entryId;
                }
            }

            if ($missing !== []) {
                $unreadable[] = "{$key}: ".(\count($missing) === 1 ? 'post '.$missing[0].' has' : 'posts '.implode(', ', $missing).' have')." no {$collection} entry";
            }

            if ($entryIds !== []) {
                $data[$field] = $entryIds;
            }
        }

        return ['data' => $data, 'unreadable' => $unreadable];
    }

    /**
     * Resolve one post to the entry carrying it.
     *
     * @param  string  $key  The meta key, for a report
     * @param  string  $collection  The target collection
     * @param  string  $site  The Statamic site
     * @param  string  $postId  The WordPress post id
     * @param  list<string>  $unreadable  Each value left out, added to
     * @return string|null The entry id, or null when no single entry carries the post
     */
    private function resolve(
        string $key,
        string $collection,
        string $site,
        string $postId,
        array &$unreadable
    ): ?string {
        $cacheKey = "{$collection}::{$site}::{$postId}";

        if (isset($this->hits[$cacheKey])) {
            return $this->hits[$cacheKey];
        }

        $found = ($this->find)($collection, $site, $postId);

        if (\count($found) > 1) {
            $unreadable[] = "{$key}: post {$postId} is carried by more than one {$collection} entry ('".implode("', '", $found)."')";

            return null;
        }

        if ($found === []) {
            return null;
        }

        return $this->hits[$cacheKey] = $found[0];
    }

    /**
     * Unserialize a stored value without rebuilding objects or raising a warning.
     *
     * A damaged value raises a warning that `@` hides from PHP but not from an error
     * handler, so a handler that drops it is set for the one call; the caller reports the
     * value through the `false` it returns.
     *
     * @param  string  $value  The stored value
     * @return mixed The value, or false when it cannot be read
     */
    private static function unserialize(
        string $value
    ): mixed {
        set_error_handler(static fn (): bool => true);

        try {
            return unserialize($value, ['allowed_classes' => false]);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Find the host's entries carrying a WordPress post id.
     *
     * @param  string  $collection  The collection handle
     * @param  string  $site  The Statamic site
     * @param  string  $postId  The WordPress post id
     * @return list<string> The entry ids, sorted
     */
    public static function hostEntries(
        string $collection,
        string $site,
        string $postId
    ): array {
        $query = EntryQueryHelper::query();
        $query->where('collection', $collection);
        $query->where('locale', $site);
        // The post id is stored as an integer. The Stache compares loosely, so the string
        // finds the same entries there; the cast keeps a stricter driver matching
        // @pest-mutate-ignore: RemoveIntegerCast
        $query->where('wordpress_post_id', (int) $postId);

        $found = $query->get();
        $ids = [];

        // An entry query answers with a collection of entries; the checks only narrow the types
        // @pest-mutate-ignore: InstanceOfToTrue
        $entries = $found instanceof Collection ? $found->all() : [];

        foreach ($entries as $entry) {
            // @pest-mutate-ignore: InstanceOfToTrue
            $id = $entry instanceof Entry ? $entry->id() : null;

            if (\is_string($id)) {
                $ids[] = $id;
            }
        }

        sort($ids);

        return $ids;
    }
}
