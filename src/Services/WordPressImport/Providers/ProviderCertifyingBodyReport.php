<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationTermMatcher;

/**
 * Lists the export's `certifying_body` terms the host does not have (wordpress-importer#42).
 *
 * No provider field takes a certifying body, so nothing is written. Each WordPress term
 * is matched to an existing `certification_organizations` term by slug or title, as the
 * location import matches its terms, and one with no match, or with more than one, is
 * reported so an editor can seed it. No term is created and a matched term is left
 * unchanged (decided on #42, 2026-12-10).
 */
final class ProviderCertifyingBodyReport
{
    /**
     * The WordPress taxonomy read, and the Statamic taxonomy it is matched against.
     *
     * @var array<string, array{field: string, taxonomy: string, single: bool}>
     */
    public const array TAXONOMIES = [
        'certifying_body' => ['field' => 'certifying_body', 'taxonomy' => 'certification_organizations', 'single' => false],
    ];

    /**
     * Create the report.
     *
     * @param  LocationTermMatcher  $matcher  Matches each term to a `certification_organizations` term
     */
    public function __construct(
        private readonly LocationTermMatcher $matcher = new LocationTermMatcher(null, self::TAXONOMIES)
    ) {}

    /**
     * Describe each certifying body the host does not have.
     *
     * @param  array<array-key, array{slug: string, name: string}>  $terms  The export's `certifying_body` terms, by term id
     * @return list<string> A description of each term with no single match
     */
    public function unmatched(
        array $terms
    ): array {
        // Read every term as a category of the one taxonomy the matcher knows
        $categories = [];

        foreach ($terms as $term) {
            $categories[] = ['taxonomy' => 'certifying_body', 'slug' => $term['slug'], 'name' => $term['name']];
        }

        return $this->matcher->map($categories)['unreadable'];
    }
}
