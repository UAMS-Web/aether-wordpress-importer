<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

use Closure;
use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\DefaultSiteCollections;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;

/**
 * Maps a Find-a-Doc provider's links to other Find-a-Doc posts onto the `person`
 * blueprint (wordpress-importer#8).
 *
 * Each field is a list of WordPress post ids. Each id is resolved to the entry an
 * import made of that post, the one carrying it as `wordpress_source` in the target
 * collection (#929), and the field holds those entries in WordPress order. A provider is
 * written to the default site whatever site the run targets, and the posts it links to are
 * not, so each is looked up on the site the run targets (#891); a link into a collection
 * whose entries belong to the default site, such as `people`, is looked up there.
 * A post no entry carries yet is returned under `missing` rather than written: its own
 * import has not run, or the post no longer exists, which UnresolvedFindADocLinks tells
 * apart once the run is over (#816). The host keeps each field in two-way sync with the
 * target's provider field, so the link need only be written from one side.
 */
final class ProviderRelationshipMapper
{
    /**
     * Each relationship: its meta key, as its `person` field and target collection.
     *
     * @var array<string, array{field: string, collection: string}>
     */
    public const array RELATIONSHIPS = [
        'physician_locations' => ['field' => 'clinical_locations', 'collection' => 'clinical_locations'],
        'physician_expertise' => ['field' => 'expertise', 'collection' => 'clinical_expertise'],
        'physician_conditions_cpt' => ['field' => 'conditions', 'collection' => 'clinical_conditions'],
        'physician_treatments_cpt' => ['field' => 'treatments', 'collection' => 'clinical_services'],
        'physician_clinical_resources' => ['field' => 'clinical_resources', 'collection' => 'clinical_resources'],
    ];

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
     * @param  (Closure(string, string, string): list<string>)|null  $find  Finds the entry ids carrying a post id, by collection, site and post id; reads Statamic when null
     * @param  array<string, array{field: string, collection: string}>  $relationships  Each link: its meta key, as its entry field and target collection
     */
    public function __construct(
        ?Closure $find = null,
        private readonly array $relationships = self::RELATIONSHIPS
    ) {
        $this->find = $find ?? self::hostEntries(...);
    }

    /**
     * Map a provider's links.
     *
     * @param  array<string, string>  $meta  The provider's postmeta, one value per key
     * @param  string  $runSite  The Statamic site the run targets, which holds the linked posts' entries; not the site the provider is written to
     * @return array{data: array<string, list<string>>, unreadable: list<string>, missing: list<array{key: string, collection: string, posts: non-empty-list<string>, field: string, slots: list<array{entry: string}|array{post: string}>}>} The fields, each value left out, and each field's posts no entry carries
     */
    public function map(array $meta, string $runSite): array
    {
        $data = [];
        $unreadable = [];
        $missingLinks = [];

        foreach ($this->relationships as $key => ['field' => $field, 'collection' => $collection]) {
            $value = trim($meta[$key] ?? '');

            if ($value === '') {
                continue;
            }

            // A serialized list of post ids, or one bare id
            $postIds = match (true) {
                ctype_digit($value) => [$value],
                preg_match('/^a:\d+:\{.*\}$/sD', $value) === 1 => @unserialize($value, ['allowed_classes' => false]),
                // Anything else reads as no list; true would be refused the same way below
                // @pest-mutate-ignore: FalseToTrue
                default => false,
            };

            if (! \is_array($postIds)) {
                $unreadable[] = "{$key}: '{$value}' is not a list of post ids";

                continue;
            }

            $site = DefaultSiteCollections::for($collection, $runSite);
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

                // A post more than one entry carries is reported already
                if ($entryId === false) {
                    continue;
                }

                if ($entryId === null) {
                    $missing[] = $postId;
                    $slots[] = ['post' => $postId];
                } elseif (! \in_array($entryId, $entryIds, true)) {
                    $entryIds[] = $entryId;
                    $slots[] = ['entry' => $entryId];
                }
            }

            if ($missing !== []) {
                $missingLinks[] = ['key' => $key, 'collection' => $collection, 'posts' => $missing, 'field' => $field, 'slots' => $slots];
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
     * @param  string  $site  The Statamic site
     * @param  string  $postId  The WordPress post id
     * @param  list<string>  $unreadable  Each value left out, added to
     * @return string|false|null The entry id; false when more than one entry carries the post, which is reported; null when none does
     */
    private function resolve(string $key, string $collection, string $site, string $postId, array &$unreadable): string|false|null
    {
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
     * @param  ?string  $sourceSite  The source site the post is on, or null for the site the run imports
     * @return list<string> The entry ids, sorted
     */
    public static function hostEntries(string $collection, string $site, string $postId, ?string $sourceSite = null): array
    {
        $query = EntryQueryHelper::query();
        $query->where('collection', $collection);
        $query->where('locale', $site);
        // The post id is stored as an integer. The Stache compares loosely, so the string
        // finds the same entries there; the cast keeps a stricter driver matching
        // @pest-mutate-ignore: RemoveIntegerCast
        WordPressSource::constrain($query, (int) $postId, WordPressSource::POST, $sourceSite ?? ProcessingContext::getSourceSite());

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
