<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Closure;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;
use Statamic\Taxonomies\LocalizedTerm;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationTermMatcher;

/**
 * Resolves the WordPress term ids a Find-a-Doc page block names to the Statamic terms those terms became (#914).
 *
 * A `fad-providers` or `fad-locations` block holds raw term ids, and a page run exports only pages, posts
 * and the like, so the region and location type terms a block names are not in its export. What links an id
 * to a term is `wordpress_source` ({@see WordPressSource}), which an imported term carries in its data and
 * the host-seeded region and location type terms receive from a reviewed content change. The parsers ask
 * this resolver first, and take the export's slug only for a term nothing is stamped with (#931).
 *
 * Only hits are remembered, because a term's own import can run later in the same process.
 */
final class FindADocTermResolver
{
    /**
     * Finds the slugs of the terms carrying a WordPress term id, by Statamic taxonomy handle and id.
     *
     * @var Closure(string, int): list<string>
     */
    private readonly Closure $find;

    /**
     * The slugs found, by taxonomy and term id.
     *
     * @var array<string, string>
     */
    private array $hits = [];

    /**
     * Create the resolver.
     *
     * @param  (Closure(string, int): list<string>)|null  $find  Finds the slugs of the terms carrying a term id, by taxonomy handle and id; reads Statamic when null
     */
    public function __construct(?Closure $find = null)
    {
        $this->find = $find ?? self::hostTerms(...);
    }

    /**
     * The slug of the term a WordPress term was imported as.
     *
     * More than one term can carry one id (a duplicate made in the Control Panel). The first slug in
     * order is used, which is stable though not necessarily the one intended, and the tie is reported.
     *
     * @param  string  $wordPressTaxonomy  The WordPress taxonomy: `region` or `location_type`
     * @param  string  $termId  The raw term id from the block
     * @return string|null The slug, or null when the id is malformed, the taxonomy is not read, or no term carries it
     */
    public function slugFor(
        string $wordPressTaxonomy,
        string $termId
    ): ?string {
        $taxonomy = LocationTermMatcher::TAXONOMIES[$wordPressTaxonomy]['taxonomy'] ?? null;

        // A value that is not a term id, or a taxonomy no block reads, names no term
        if ($taxonomy === null || ! NewsArticleResolver::isWellFormedId($termId)) {
            return null;
        }

        $key = "{$taxonomy}::{$termId}";

        if (isset($this->hits[$key])) {
            return $this->hits[$key];
        }

        $found = ($this->find)($taxonomy, (int) $termId);

        if ($found === []) {
            return null;
        }

        \sort($found);

        if (\count($found) > 1) {
            ImportWarningManager::addWarning(
                'content',
                'ambiguous_wordpress_term_id',
                [
                    'taxonomy' => $taxonomy,
                    'wordpress_term_id' => $termId,
                    'slugs' => $found,
                    'page_url' => ProcessingContext::getWordPressPageLink(),
                    'reason' => "More than one `{$taxonomy}` term carries this WordPress term id, so a "
                        .'Find-a-Doc block that names it is ambiguous. The first slug in order was used. Remove '
                        .'whichever term is the stale one.',
                ]
            );
        }

        return $this->hits[$key] = $found[0];
    }

    /**
     * Report a term a block names that neither the export nor an imported term carries.
     *
     * @param  string  $wordPressTaxonomy  The WordPress taxonomy
     * @param  string  $termId  The term id from the block
     * @param  string  $site  The site the page is imported into
     * @param  ?string  $pageSlug  The page's slug
     */
    public static function reportUnresolved(
        string $wordPressTaxonomy,
        string $termId,
        string $site,
        ?string $pageSlug
    ): void {
        $taxonomy = LocationTermMatcher::TAXONOMIES[$wordPressTaxonomy]['taxonomy'] ?? $wordPressTaxonomy;

        ImportWarningManager::addWarning(
            'content',
            'find_a_doc_unresolved_term',
            [
                'site' => $site,
                'page_slug' => $pageSlug,
                'page_url' => ProcessingContext::getWordPressPageLink(),
                'taxonomy' => $wordPressTaxonomy,
                'term_id' => $termId,
                'reason' => "No `{$taxonomy}` term carries WordPress term id {$termId}, and the page's export does "
                    .'not hold it. The term is not imported or seeded with its id yet, or it no longer exists. The block keeps '
                    .'the terms that did resolve.',
            ]
        );
    }

    /**
     * Find the host's terms carrying a WordPress term id.
     *
     * @param  string  $taxonomy  The Statamic taxonomy handle
     * @param  int  $termId  The WordPress term id
     * @param  ?string  $sourceSite  The source site the term is on, or null for the site the run imports
     * @return list<string> The term slugs
     */
    public static function hostTerms(string $taxonomy, int $termId, ?string $sourceSite = null): array
    {
        // A host without the taxonomy has no term to find, which is not an error here
        if (Taxonomy::findByHandle($taxonomy) === null) {
            return [];
        }

        $slugs = [];
        $sourceSite ??= ProcessingContext::getSourceSite();

        foreach (Term::whereTaxonomy($taxonomy) as $term) {
            // A taxonomy query answers only localized terms, so the check only narrows the type
            // @pest-mutate-ignore: InstanceOfToTrue
            if ($term instanceof LocalizedTerm) {
                $source = WordPressSource::read($term->get(WordPressSource::KEY));

                if ($source === null || $source['type'] !== WordPressSource::TERM || $source['id'] !== $termId) {
                    continue;
                }

                // Another site's term can carry the same id; a run that names no site matches on id and type (#945)
                if ($sourceSite !== null && $source['site'] !== $sourceSite) {
                    continue;
                }

                $slug = $term->slug();

                if (\is_string($slug)) {
                    $slugs[] = $slug;
                }
            }
        }

        return $slugs;
    }
}
