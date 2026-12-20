<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical;

use Closure;
use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\DefaultSiteCollections;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;

/**
 * Maps a Find-a-Doc post's links to other Find-a-Doc posts onto entry fields
 * (wordpress-importer#3, wordpress-importer#4).
 *
 * Each link is an ACF relationship or post object field, stored as a serialized list of
 * WordPress post ids or one bare id. Each id is resolved to the entry an import made of
 * that post, the one carrying it as `wordpress_source` in the target collection on the
 * same site (#929), and the field holds those entries in WordPress order. Nothing is created:
 * every Find-a-Doc relationship field is `create: false`. A post no entry carries yet is
 * returned under `missing` rather than written, as its own import has not run or the post
 * no longer exists; the caller hands it to UnresolvedFindADocLinks, which tells the two
 * apart once the run is over (#816). A post carried by more than one entry is reported
 * and left out, as either choice could be the wrong one.
 *
 * A caller that resolves the links again later in the run constructs the mapper with
 * `$deferMissing` on: a post no entry carries yet is then left out of `missing` and
 * returned under `pending`, the field's posts in WordPress order with each one already
 * resolved replaced by its entry, for `complete()` to finish (#795).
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
     * @param  bool  $deferMissing  Whether a post no entry carries yet is returned as pending rather than reported
     */
    public function __construct(
        private readonly array $relationships,
        ?Closure $find = null,
        // PCOV records no line for a promoted parameter's default, so the mutant reads as
        // uncovered; the tests that build a mapper without the flag pin it
        // @pest-mutate-ignore: FalseToTrue
        private readonly bool $deferMissing = false
    ) {
        $this->find = $find ?? self::hostEntries(...);
    }

    /**
     * Map a post's links.
     *
     * @param  array<string, string>  $meta  The post's postmeta, one value per key
     * @param  string  $site  The Statamic site the post is imported into
     * @return array{data: array<string, list<string>>, unreadable: list<string>, missing: list<array{key: string, collection: string, posts: non-empty-list<string>, field: string, slots: list<array{entry: string}|array{post: string}>}>, pending: array<string, array{field: string, collection: string, slots: list<array{entry: string}|array{post: string}>}>} The fields, a description of each value left out, each field's posts no entry carries, and, with `$deferMissing` on, each field still waiting on a post by its meta key
     */
    public function map(
        array $meta,
        string $site
    ): array {
        $data = [];
        $unreadable = [];
        $missingLinks = [];
        $pending = [];

        foreach ($this->relationships as $key => ['field' => $field, 'collection' => $collection]) {
            $value = trim($meta[$key] ?? '');

            if ($value === '') {
                continue;
            }

            // A serialized list of post ids, or one bare id
            $postIds = match (true) {
                ctype_digit($value) => [$value],
                preg_match('/^a:\d+:\{.*\}$/sD', $value) === 1 => StoredValue::unserialize($value),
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
            $slots = [];

            // Resolve each post in WordPress order, once each
            foreach ($postIds as $postId) {
                if (! \is_int($postId) && (! \is_string($postId) || ! ctype_digit($postId))) {
                    $unreadable[] = "{$key}: ".var_export($postId, true).' is not a post id';

                    continue;
                }

                $postId = (string) $postId;
                $entryId = $this->resolve($key, $collection, $site, $postId, $unreadable);

                // A post more than one entry carries is reported already, and is not also missing
                if ($entryId === false) {
                    continue;
                }

                if (! \is_string($entryId)) {
                    $missing[] = $postId;
                    $slots[] = ['post' => $postId];
                } elseif (! \in_array($entryId, $entryIds, true)) {
                    $entryIds[] = $entryId;
                    $slots[] = ['entry' => $entryId];
                }
            }

            // A post no entry carries yet waits for complete(), or is returned as missing
            if ($missing !== [] && $this->deferMissing) {
                $pending[$key] = ['field' => $field, 'collection' => $collection, 'slots' => $slots];
            } elseif ($missing !== []) {
                $missingLinks[] = ['key' => $key, 'collection' => $collection, 'posts' => $missing, 'field' => $field, 'slots' => $slots];
            }

            if ($entryIds !== []) {
                $data[$field] = $entryIds;
            }
        }

        return ['data' => $data, 'unreadable' => $unreadable, 'missing' => $missingLinks, 'pending' => $pending];
    }

    /**
     * Finish the fields `map()` left waiting on a post (#795).
     *
     * Each waiting post is resolved again, now that more of the run's entries exist. A
     * field holds its entries in WordPress order, each once, those `map()` resolved kept
     * where they were; a post still no entry carries is returned as `map()` returns it.
     *
     * @param  array<string, array{field: string, collection: string, slots: list<array{entry: string}|array{post: string}>}>  $pending  The fields `map()` returned as pending, by meta key
     * @param  string  $site  The Statamic site the post is imported into
     * @return array{data: array<string, list<string>>, unreadable: list<string>, missing: list<array{key: string, collection: string, posts: non-empty-list<string>, field: string, slots: list<array{entry: string}|array{post: string}>}>} The fields, a description of each value left out, and each field's posts no entry carries
     */
    public function complete(
        array $pending,
        string $site
    ): array {
        $data = [];
        $unreadable = [];
        $missingLinks = [];

        foreach ($pending as $key => ['field' => $field, 'collection' => $collection, 'slots' => $slots]) {
            $entryIds = [];
            $missing = [];
            $order = [];

            // Keep each resolved entry in its place, and resolve each waiting post there
            foreach ($slots as $slot) {
                if (isset($slot['entry'])) {
                    $entryId = $slot['entry'];
                } else {
                    $entryId = $this->resolve($key, $collection, $site, $slot['post'], $unreadable);

                    // A post more than one entry carries is reported already; one with none is missing
                    if (! \is_string($entryId)) {
                        if ($entryId === null) {
                            $missing[] = $slot['post'];
                            $order[] = $slot;
                        }

                        continue;
                    }
                }

                if (! \in_array($entryId, $entryIds, true)) {
                    $entryIds[] = $entryId;
                    $order[] = ['entry' => $entryId];
                }
            }

            if ($missing !== []) {
                $missingLinks[] = ['key' => $key, 'collection' => $collection, 'posts' => $missing, 'field' => $field, 'slots' => $order];
            }

            if ($entryIds !== []) {
                $data[$field] = $entryIds;
            }
        }

        return ['data' => $data, 'unreadable' => $unreadable, 'missing' => $missingLinks];
    }

    /**
     * Resolve one post to the entry carrying it.
     *
     * @param  string  $key  The meta key, for a report
     * @param  string  $collection  The target collection
     * @param  string  $site  The Statamic site the post is imported into; an entry in a default-site collection such as `people` is looked up on the default site, where every one is written (#887)
     * @param  string  $postId  The WordPress post id
     * @param  list<string>  $unreadable  Each value left out, added to
     * @return string|false|null The entry id; false when more than one entry carries the post, which is reported; null when none does
     */
    private function resolve(
        string $key,
        string $collection,
        string $site,
        string $postId,
        array &$unreadable
    ): string|false|null {
        $site = DefaultSiteCollections::for($collection, $site);
        $cacheKey = "{$collection}::{$site}::{$postId}";

        if (isset($this->hits[$cacheKey])) {
            return $this->hits[$cacheKey];
        }

        $found = ($this->find)($collection, $site, $postId);

        if (\count($found) > 1) {
            $unreadable[] = "{$key}: post {$postId} is carried by more than one {$collection} entry ('".implode("', '", $found)."')";

            return false;
        }

        if ($found === []) {
            return null;
        }

        return $this->hits[$cacheKey] = $found[0];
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
        WordPressSource::constrain($query, (int) $postId, WordPressSource::POST, ProcessingContext::getSourceSite());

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
