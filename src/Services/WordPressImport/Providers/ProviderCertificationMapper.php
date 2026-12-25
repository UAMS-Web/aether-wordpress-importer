<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

use Closure;
use Illuminate\Support\Str;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;
use Statamic\Taxonomies\LocalizedTerm;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationTermMatcher;

/**
 * Maps a Find-a-Doc provider's board certifications onto the `person` blueprint
 * (wordpress-importer#8).
 *
 * `physician_boards` is a list of `board` term ids. Each term is matched to an existing
 * `certifications` term by slug or title, and none is created, so a board the host does
 * not have is reported. Each match becomes a `certifications` row, in stored order:
 * a `board_certification` row when the host term is a board certification, otherwise an
 * `other_certification` row, the set the host's validation accepts for it.
 *
 * A term is a board certification, as the host's `BoardCertifications` scope decides,
 * when its `board_certification_query` is `true` and its `credential_kind` is not a
 * focused practice designation or an assessment-based certificate.
 */
final class ProviderCertificationMapper
{
    /**
     * The `credential_kind` values that are never a board certification.
     *
     * @var list<string>
     */
    public const array NON_BOARD_KINDS = ['focused_practice_designation', 'assessment_based_certificate'];

    /**
     * Makes each row's id.
     *
     * @var Closure(): string
     */
    private readonly Closure $rowId;

    /**
     * Lists the `certifications` terms as slug to whether each is a board certification.
     *
     * @var Closure(): array<string, bool>
     */
    private readonly Closure $boards;

    /**
     * Each `certifications` term's board flag, read once.
     *
     * @var array<string, bool>|null
     */
    private ?array $boardFlags = null;

    /**
     * Create the mapper.
     *
     * @param  LocationTermMatcher  $matcher  Matches boards to `certifications` terms
     * @param  (Closure(): array<string, bool>)|null  $boards  Lists the `certifications` terms as slug to board flag; reads Statamic when null
     * @param  (Closure(): string)|null  $rowId  Makes each row's id; a random 8-character id when null
     */
    public function __construct(
        private readonly LocationTermMatcher $matcher = new LocationTermMatcher(null, ['board' => ['field' => 'certifications', 'taxonomy' => 'certifications', 'single' => false]]),
        ?Closure $boards = null,
        ?Closure $rowId = null
    ) {
        $this->boards = $boards ?? self::hostBoards(...);
        $this->rowId = $rowId ?? static fn (): string => Str::random(8);
    }

    /**
     * Map a provider's board certifications.
     *
     * @param  array<string, string>  $meta  The provider's postmeta, one value per key
     * @param  Closure(string): array<array-key, array{slug: string, name: string}>  $terms  Lists the export's terms in a WordPress taxonomy, by term id
     * @return array{data: array<string, mixed>, unreadable: list<string>} The fields, and each value left out
     */
    public function map(array $meta, Closure $terms): array
    {
        $unreadable = [];

        // Match each board to an existing certification, in stored order
        $matched = $this->matcher->map(array_map(
            static fn (array $term): array => ['taxonomy' => 'board', 'slug' => $term['slug'], 'name' => $term['name']],
            ProviderTermMapper::resolve($meta, 'physician_boards', $terms('board'), $unreadable)
        ));
        $unreadable = [...$unreadable, ...$matched['unreadable']];
        $slugs = $matched['data']['certifications'] ?? [];

        if (! \is_array($slugs) || $slugs === []) {
            return ['data' => [], 'unreadable' => $unreadable];
        }

        // Each certification becomes the set its board flag calls for
        $this->boardFlags ??= ($this->boards)();
        $rows = [];

        foreach ($slugs as $slug) {
            $rows[] = [
                'id' => ($this->rowId)(),
                'type' => ($this->boardFlags[$slug] ?? false) ? 'board_certification' : 'other_certification',
                'enabled' => true,
                'activity' => $slug,
            ];
        }

        return ['data' => ['certifications' => $rows], 'unreadable' => $unreadable];
    }

    /**
     * List the host's `certifications` terms with their board flags.
     *
     * The query yields one localization per site of the taxonomy, and a site the term holds
     * no data for reads every value as absent. A term is a board certification when any of
     * its localizations flags it, so an empty localization read after the one that holds the
     * flag cannot reset it (#1145).
     *
     * @return array<string, bool> Whether each term is a board certification, by slug
     */
    public static function hostBoards(): array
    {
        if (Taxonomy::find('certifications') === null) {
            return [];
        }

        $boards = [];

        foreach (Term::whereTaxonomy('certifications') as $term) {
            // The query yields localized terms, which carry the values
            // @pest-mutate-ignore: InstanceOfToTrue
            if (! $term instanceof LocalizedTerm) {
                // @pest-mutate-ignore: ContinueToBreak
                continue;
            }

            $slug = $term->slug();

            if (\is_string($slug)) {
                $flagged = $term->get('board_certification_query') === true
                    && ! \in_array($term->get('credential_kind'), self::NON_BOARD_KINDS, true);
                $boards[$slug] = ($boards[$slug] ?? false) || $flagged;
            }
        }

        return $boards;
    }
}
