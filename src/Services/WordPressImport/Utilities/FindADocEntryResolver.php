<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Closure;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\RevisionParents;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRelationshipMapper;

/**
 * Resolves the WordPress post ids a Find-a-Doc page block names to the entries those posts became (#914).
 *
 * A `fad-providers` or `fad-locations` block holds raw post ids. The block's fields hold
 * entries, and an imported entry's id is `{slug}-{post id}-{random}`, so no value built
 * from the post alone can name one. What links the two is `wordpress_source` (#929), which
 * every provider, location and expertise entry carries in its data
 * ({@see WordPressSource}), so the id is looked up on the
 * entries already imported rather than read from the page's export. A page run exports
 * only pages, posts and the like, so the posts a block names are never in it.
 *
 * Only hits are remembered. A miss is asked again, because the post's own import can run
 * later in the same process.
 *
 * Some Find-a-Doc settings name a post by the id of one of its revisions. When no entry carries
 * an id, the migration API is asked which post the id belongs to ({@see RevisionParents}), and
 * the entry is looked up by that parent's id and type, published or not (#1068). Each reference
 * resolved that way is reported, naming the revision and the parent. An id that is a post
 * resolves or is dropped as before. An id the API says has no row names a post deleted since,
 * so the reference is skipped without a report and only counted in the summary (#1091).
 *
 * `people` lives on the default site whatever site a run targets, and the clinical
 * collections follow the run's site ({@see DefaultSiteCollections}).
 */
final class FindADocEntryResolver
{
    /**
     * The collection each Find-a-Doc post type is imported into. A block names the first three; a
     * relationship field can name any of them (#955).
     *
     * @var array<string, string>
     */
    public const array COLLECTIONS = [
        'provider' => 'people',
        'location' => 'clinical_locations',
        'expertise' => 'clinical_expertise',
        'condition' => 'clinical_conditions',
        'treatment' => 'clinical_services',
        'clinical-resource' => 'clinical_resources',
    ];

    /**
     * Finds the entry ids carrying a post id, by collection, site and post id.
     *
     * @var Closure(string, string, string): list<string>
     */
    private readonly Closure $find;

    /**
     * The summary's warning type for the references skipped because their post no longer exists (#1091).
     */
    public const string DELETED_POST_SKIPPED = 'find_a_doc_deleted_post_skipped';

    /**
     * The deleted-post references counted in the summary, by post type, id, site, page slug and page URL.
     *
     * @var array<string, string>
     */
    private static array $skipped = [];

    /**
     * The entries found, by collection, site and post id.
     *
     * @var array<string, string>
     */
    private array $hits = [];

    /**
     * Create the resolver.
     *
     * @param  (Closure(string, string, string): list<string>)|null  $find  Finds the entry ids carrying a post id, by collection, site and post id; reads Statamic when null
     * @param  string|null  $sourceSite  The source site key the ids belong to, or null for the site the run reads; a revision id is resolved only on the site the run reads
     */
    public function __construct(
        ?Closure $find = null,
        private readonly ?string $sourceSite = null
    ) {
        $this->find = $find ?? ProviderRelationshipMapper::hostEntries(...);
    }

    /**
     * The entry a post was imported as.
     *
     * More than one entry can carry one post id (a duplicate made in the Control Panel, or a
     * post re-imported under a changed slug). The lowest entry id is used, which is stable
     * though not necessarily the one intended. The tie is reported once per resolver, for the first
     * page that names the post: it is put right on the entries, not on each page (#1243).
     *
     * @param  string  $postType  The WordPress post type: `provider`, `location` or `expertise`
     * @param  string  $postId  The raw post id from the block
     * @param  string  $site  The site the page is imported into
     * @return string|null The entry id, or null when the id is malformed, the type is not read, or no entry carries it or its parent post
     */
    public function entryIdFor(
        string $postType,
        string $postId,
        string $site
    ): ?string {
        $collection = self::COLLECTIONS[$postType] ?? null;

        // A value that is not a post id, or a type no collection holds, names no entry
        if ($collection === null || ! NewsArticleResolver::isWellFormedId($postId)) {
            return null;
        }

        $lookupSite = DefaultSiteCollections::for($collection, $site);
        $key = "{$collection}::{$lookupSite}::{$postId}";

        if (isset($this->hits[$key])) {
            return $this->hits[$key];
        }

        $found = ($this->find)($collection, $lookupSite, $postId);

        // An id no entry carries may be a revision of a post that was imported
        if ($found === []) {
            return $this->throughRevision($postType, $postId, $site);
        }

        return $this->hits[$key] = $this->lowest($collection, $lookupSite, $postId, $found);
    }

    /**
     * The entry a revision's parent post was imported as, reported as a resolution through a revision.
     *
     * The revision is not remembered as a hit, so the report is made for every page that names it. Its
     * parent is, so the parent is looked up, and a tie between its entries reported, once.
     *
     * @param  string  $postType  The WordPress post type the setting names
     * @param  string  $postId  The id the setting names
     * @param  string  $site  The site the page is imported into
     * @return string|null The parent's entry id, or null when the id is not a revision or no entry carries its parent
     */
    private function throughRevision(
        string $postType,
        string $postId,
        string $site
    ): ?string {
        // Only the site the run reads can say what an id is; a reference carried from another site is left as it was
        if ($this->sourceSite !== null && $this->sourceSite !== ProcessingContext::getSourceSite()) {
            return null;
        }

        $parent = RevisionParents::parentOf($postId);
        $collection = $parent === null ? null : (self::COLLECTIONS[$parent['type']] ?? null);

        if ($parent === null || $collection === null) {
            return null;
        }

        $parentId = (string) $parent['id'];
        $lookupSite = DefaultSiteCollections::for($collection, $site);
        $key = "{$collection}::{$lookupSite}::{$parentId}";

        if (! isset($this->hits[$key])) {
            $found = ($this->find)($collection, $lookupSite, $parentId);

            if ($found === []) {
                return null;
            }

            $this->hits[$key] = $this->lowest($collection, $lookupSite, $parentId, $found);
        }

        $entryId = $this->hits[$key];

        ImportWarningManager::addWarning(
            'content',
            'find_a_doc_revision_resolved',
            [
                'site' => $site,
                'page_url' => ProcessingContext::getWordPressPageLink(),
                'post_type' => $postType,
                'revision_id' => $postId,
                'parent_post_id' => $parentId,
                'parent_post_type' => $parent['type'],
                'entry_id' => $entryId,
                'reason' => "WordPress post id {$postId} is a revision of {$parent['type']} {$parentId}, so the "
                    .'reference was resolved to the entry that post became.',
            ]
        );

        return $entryId;
    }

    /**
     * The lowest of the entries carrying one post id, reporting more than one.
     *
     * @param  string  $collection  The collection the entries are in
     * @param  string  $lookupSite  The site they were looked up on
     * @param  string  $postId  The post id they carry
     * @param  non-empty-list<string>  $found  The entry ids
     * @return string The lowest entry id
     */
    private function lowest(
        string $collection,
        string $lookupSite,
        string $postId,
        array $found
    ): string {
        \sort($found);

        if (\count($found) > 1) {
            ImportWarningManager::addWarning(
                'content',
                'ambiguous_wordpress_post_id',
                [
                    'site' => $lookupSite,
                    'wordpress_post_id' => $postId,
                    'entry_ids' => $found,
                    'page_url' => ProcessingContext::getWordPressPageLink(),
                    'reason' => "More than one `{$collection}` entry carries this WordPress post id, so a "
                        .'Find-a-Doc block that names it is ambiguous. The lowest entry id was used. Remove '
                        .'whichever entry is the stale one.',
                ]
            );
        }

        return $found[0];
    }

    /**
     * Whether the source site has no row for an id this resolver could not resolve (#1091).
     *
     * @param  string  $postId  The id the setting names
     * @return bool True when the migration API said the id has no post or revision row
     */
    public function hasNoPost(
        string $postId
    ): bool {
        return self::noPostOn($postId, $this->sourceSite);
    }

    /**
     * Whether the run's source site has no row for an id, when the id belongs to that site.
     *
     * Only the site the run reads is asked about an id ({@see self::throughRevision()}), so an id
     * carried from another site is never taken for deleted.
     *
     * @param  string  $postId  The id the setting names
     * @param  string|null  $sourceSite  The source site key the id belongs to, or null for the site the run reads
     * @return bool True when the migration API said the id has no post or revision row
     */
    public static function noPostOn(
        string $postId,
        ?string $sourceSite
    ): bool {
        if ($sourceSite !== null && $sourceSite !== ProcessingContext::getSourceSite()) {
            return false;
        }

        return RevisionParents::hasNoRow($postId);
    }

    /**
     * Skip a reference to a deleted post, counting it in the summary's one line rather than reporting it (#1091).
     *
     * Each page, post and site is counted once, however many blocks or passes name it. The count
     * starts again when the run's warnings are cleared.
     *
     * @param  string  $postType  The WordPress post type
     * @param  string  $postId  The post id from the setting
     * @param  string  $site  The site the page is imported into
     * @param  ?string  $pageSlug  The page's slug
     */
    public static function skipDeleted(
        string $postType,
        string $postId,
        string $site,
        ?string $pageSlug
    ): void {
        // A run whose warnings were cleared starts its own count
        if (ImportWarningManager::getWarnings('content', self::DELETED_POST_SKIPPED) === []) {
            self::$skipped = [];
        }

        // Serialized rather than joined, so a missing slug or page address stays apart from an empty one
        $key = \serialize([$postType, $postId, $site, $pageSlug, ProcessingContext::getWordPressPageLink()]);

        // The keys are the count, so naming one already counted leaves it unchanged
        self::$skipped[$key] = $key;
        $count = \count(self::$skipped);

        // One line for the whole run, rewritten with each reference counted
        ImportWarningManager::clearWarningsByCategoryAndType('content', self::DELETED_POST_SKIPPED);
        ImportWarningManager::addWarning(
            'content',
            self::DELETED_POST_SKIPPED,
            [
                'references' => $count,
                'reason' => "{$count} Find-a-Doc ".($count === 1 ? 'reference names a WordPress post id' : 'references name WordPress post ids')
                    .' the source site has no row for, so the post was deleted. They were skipped and not '
                    .'reported one by one; remove them in WordPress.',
            ]
        );
    }

    /**
     * Report a post a block names that no imported entry carries.
     *
     * Reported once per page and post, however many blocks or passes read the same id.
     *
     * @param  string  $postType  The WordPress post type
     * @param  string  $postId  The post id from the block
     * @param  string  $site  The site the page is imported into
     * @param  ?string  $pageSlug  The page's slug
     */
    public static function reportUnresolved(
        string $postType,
        string $postId,
        string $site,
        ?string $pageSlug
    ): void {
        $collection = self::COLLECTIONS[$postType] ?? $postType;

        ImportWarningManager::addWarning(
            'content',
            'find_a_doc_unresolved_post',
            [
                'site' => $site,
                'page_slug' => $pageSlug,
                'page_url' => ProcessingContext::getWordPressPageLink(),
                'post_type' => $postType,
                'post_id' => $postId,
                'reason' => "No `{$collection}` entry carries WordPress post id {$postId}. The post is not "
                    .'imported yet, or it no longer exists. What did resolve is kept.',
            ]
        );
    }
}
