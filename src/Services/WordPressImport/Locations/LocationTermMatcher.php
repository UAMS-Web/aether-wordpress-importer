<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations;

use Closure;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;
use Statamic\Taxonomies\LocalizedTerm;

/**
 * Matches a WordPress location's taxonomy terms to existing Statamic terms (wordpress-importer#7).
 *
 * The policy is match only: no term is created. A WordPress term matches the
 * Statamic term with its slug, and failing that the one whose title reads the
 * same once case, non-breaking spaces and curly quotes are set aside. The two
 * sides were seeded separately, so most slugs differ (`central` against
 * `central-arkansas`) while the titles agree. A term neither finds is looked up
 * in `ALIASES`. A term with no match, or whose title matches more than one term,
 * is left out and reported, as is every term of a taxonomy that does not exist
 * in Statamic. A term of a taxonomy a location carries in WordPress but no
 * location field holds, `patient_type` among them, is reported too rather than
 * left out unseen (wordpress-importer#36).
 */
final class LocationTermMatcher
{
    /**
     * The WordPress taxonomies read, with the Statamic field and taxonomy each fills and whether it holds one term.
     *
     * @var array<string, array{field: string, taxonomy: string, single: bool}>
     */
    public const array TAXONOMIES = [
        'location_type' => ['field' => 'location_types', 'taxonomy' => 'location_types', 'single' => false],
        'portal' => ['field' => 'portals', 'taxonomy' => 'portals', 'single' => true],
        'region' => ['field' => 'regions', 'taxonomy' => 'regions', 'single' => true],
        'gmb_cat_location' => ['field' => 'google_business_profile_categories', 'taxonomy' => 'google_business_profile_categories', 'single' => false],
    ];

    /**
     * The Statamic slug for a WordPress slug that names the same term in other words, by Statamic taxonomy.
     *
     * Listed one by one rather than matched by spelling, because the host's
     * categories hold both `-center` and `-centre` slugs (wordpress-importer#1027).
     * The WordPress recognition `best-doctors-in-arkansas-2020` is the list the
     * host titles with its publisher's prefix under another slug (#1069).
     *
     * @var array<string, array<string, string>>
     */
    public const array ALIASES = [
        'google_business_profile_categories' => ['community-health-centre' => 'community-health-center'],
        'recognition_lists' => ['best-doctors-in-arkansas-2020' => 'best-doctors-in-america-2020'],
    ];

    /**
     * The WordPress taxonomies a location carries that no location field holds, so each term is reported.
     *
     * @var list<string>
     */
    public const array UNPLACED = ['patient_type'];

    /**
     * Lists a Statamic taxonomy's terms as slug to title, or returns null when the taxonomy does not exist.
     */
    private readonly Closure $termsFor;

    /**
     * Each Statamic taxonomy's terms, once read: the slugs, and the slugs by normalized title.
     *
     * @var array<string, ?array{slugs: array<string, string>, titles: array<string, list<string>>}>
     */
    private array $terms = [];

    /**
     * Create the matcher.
     *
     * @param  ?Closure  $termsFor  Lists a taxonomy's terms as slug to title, or returns null when it does not exist; reads Statamic when null
     * @param  array<string, array{field: string, taxonomy: string, single: bool}>  $taxonomies  The WordPress taxonomies read, each with its field, its Statamic taxonomy and whether the field holds one term
     * @param  list<string>  $unplaced  The WordPress taxonomies no location field holds, whose terms are reported
     */
    public function __construct(
        ?Closure $termsFor = null,
        private readonly array $taxonomies = self::TAXONOMIES,
        private readonly array $unplaced = self::UNPLACED
    ) {
        $this->termsFor = $termsFor ?? self::hostTerms(...);
    }

    /**
     * A Statamic taxonomy's terms, as slug to title.
     *
     * @param  string  $taxonomy  The taxonomy handle
     * @return ?array<string, string> The terms, or null when the taxonomy does not exist
     */
    public static function hostTerms(string $taxonomy): ?array
    {
        // `whereTaxonomy()` throws for a missing taxonomy; report it instead
        if (Taxonomy::find($taxonomy) === null) {
            return null;
        }

        $terms = [];

        foreach (Term::whereTaxonomy($taxonomy) as $term) {
            // The query yields localized terms, which carry the titles
            // @pest-mutate-ignore: InstanceOfToTrue
            if (! $term instanceof LocalizedTerm) {
                // @pest-mutate-ignore: ContinueToBreak
                continue;
            }

            $slug = $term->slug();
            $title = $term->title();

            if (\is_string($slug)) {
                $terms[$slug] = \is_string($title) ? $title : $slug;
            }
        }

        return $terms;
    }

    /**
     * Match a location's terms.
     *
     * @param  list<array{taxonomy: string, slug: string, name: string}>  $categories  The location's `<category>` elements
     * @param  array<string, string>  $details  What else to report about a term with no match, keyed `{taxonomy}:{slug}`
     * @return array{data: array<string, string|list<string>>, unreadable: list<string>} The term fields, and a description of each term left out
     */
    public function map(
        array $categories,
        array $details = []
    ): array {
        $matched = [];
        $unreadable = [];

        // Match each term in a taxonomy this matcher reads
        foreach ($categories as $category) {
            $target = $this->taxonomies[$category['taxonomy']] ?? null;

            if ($target === null) {
                // A taxonomy no location field holds is reported, so its terms are not lost unseen
                if (\in_array($category['taxonomy'], $this->unplaced, true)) {
                    $unreadable[] = "{$category['taxonomy']} '{$category['slug']}' ({$category['name']}): no location field holds {$category['taxonomy']} terms";
                }

                continue;
            }

            $slug = $this->match($target['taxonomy'], $category['slug'], $category['name']);

            if ($slug === null) {
                $unreadable[] = "{$category['taxonomy']} '{$category['slug']}' ({$category['name']}): the {$target['taxonomy']} taxonomy does not exist";

                continue;
            }

            if (\is_array($slug)) {
                $found = $slug === [] ? 'has no matching term' : "matches more than one term ('".implode("', '", $slug)."')";
                $detail = $details["{$category['taxonomy']}:{$category['slug']}"] ?? null;
                $unreadable[] = "{$category['taxonomy']} '{$category['slug']}' ({$category['name']}) {$found} in {$target['taxonomy']}".($detail === null ? '' : "; {$detail}");

                continue;
            }

            if (! \in_array($slug, $matched[$category['taxonomy']] ?? [], true)) {
                $matched[$category['taxonomy']][] = $slug;
            }
        }

        // A single-term field keeps the first and reports the rest
        $data = [];

        foreach ($matched as $taxonomy => $slugs) {
            $target = $this->taxonomies[$taxonomy];

            if (! $target['single']) {
                $data[$target['field']] = $slugs;

                continue;
            }

            $data[$target['field']] = $slugs[0];

            if (\count($slugs) > 1) {
                $unreadable[] = "{$taxonomy}: kept '{$slugs[0]}', and left out '".implode("', '", \array_slice($slugs, 1))."', because {$target['field']} holds one term";
            }
        }

        return ['data' => $data, 'unreadable' => $unreadable];
    }

    /**
     * Find the Statamic term a WordPress term matches.
     *
     * @param  string  $taxonomy  The Statamic taxonomy
     * @param  string  $slug  The WordPress term slug
     * @param  string  $name  The WordPress term name
     * @return string|list<string>|null The matched slug, the candidates when there is not exactly one, or null when the taxonomy does not exist
     */
    private function match(
        string $taxonomy,
        string $slug,
        string $name
    ): string|array|null {
        if (! \array_key_exists($taxonomy, $this->terms)) {
            $listed = ($this->termsFor)($taxonomy);
            $this->terms[$taxonomy] = \is_array($listed) ? $this->index($listed) : null;
        }

        $terms = $this->terms[$taxonomy];

        if ($terms === null) {
            return null;
        }

        if (isset($terms['slugs'][$slug])) {
            return $slug;
        }

        $candidates = $terms['titles'][self::normalize($name)] ?? [];

        if ($candidates !== []) {
            return \count($candidates) === 1 ? $candidates[0] : $candidates;
        }

        // An alias counts only where the host holds the term it names
        $alias = self::ALIASES[$taxonomy][$slug] ?? null;

        return $alias === null ? [] : $terms['slugs'][$alias] ?? [];
    }

    /**
     * Index a taxonomy's terms by slug and by normalized title.
     *
     * @param  array<array-key, mixed>  $terms  The terms, slug to title
     * @return array{slugs: array<string, string>, titles: array<string, list<string>>} The index
     */
    private function index(
        array $terms
    ): array {
        $index = [];
        $index['slugs'] = [];
        $index['titles'] = [];

        foreach ($terms as $slug => $title) {
            $slug = (string) $slug;
            $index['slugs'][$slug] = $slug;

            if (\is_string($title) && trim($title) !== '') {
                $index['titles'][self::normalize($title)][] = $slug;
            }
        }

        return $index;
    }

    /**
     * Normalize a title for comparison.
     *
     * @param  string  $title  The title
     * @return string The title in lower case, with curly quotes straightened and runs of space, non-breaking ones included, made one space
     */
    private static function normalize(
        string $title
    ): string {
        $title = str_replace(["\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}"], ["'", "'", '"', '"'], html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        // `preg_replace()` returns null only for a malformed pattern, and this one is fixed
        // @pest-mutate-ignore: RemoveStringCast
        return mb_strtolower(trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $title)));
    }
}
