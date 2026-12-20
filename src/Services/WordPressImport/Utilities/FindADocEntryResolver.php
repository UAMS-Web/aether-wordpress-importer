<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Closure;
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
     * The entries found, by collection, site and post id.
     *
     * @var array<string, string>
     */
    private array $hits = [];

    /**
     * Create the resolver.
     *
     * @param  (Closure(string, string, string): list<string>)|null  $find  Finds the entry ids carrying a post id, by collection, site and post id; reads Statamic when null
     */
    public function __construct(?Closure $find = null)
    {
        $this->find = $find ?? ProviderRelationshipMapper::hostEntries(...);
    }

    /**
     * The entry a post was imported as.
     *
     * More than one entry can carry one post id (a duplicate made in the Control Panel, or a
     * post re-imported under a changed slug). The lowest entry id is used, which is stable
     * though not necessarily the one intended, and the tie is reported.
     *
     * @param  string  $postType  The WordPress post type: `provider`, `location` or `expertise`
     * @param  string  $postId  The raw post id from the block
     * @param  string  $site  The site the page is imported into
     * @return string|null The entry id, or null when the id is malformed, the type is not read, or no entry carries it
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

        if ($found === []) {
            return null;
        }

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

        return $this->hits[$key] = $found[0];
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
