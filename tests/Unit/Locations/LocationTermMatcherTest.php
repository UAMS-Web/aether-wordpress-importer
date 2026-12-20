<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationTermMatcher;

/**
 * A matcher over fixed Statamic terms, shaped like the host's.
 *
 * @return LocationTermMatcher The matcher
 */
function termMatcher(): LocationTermMatcher
{
    $terms = [
        'regions' => ['central-arkansas' => 'Central Arkansas', 'northeast-arkansas' => 'Northeast Arkansas'],
        'portals' => ['uams-health-mychart' => "UAMS\u{00A0}Health MyChart", 'ach-mychart' => "Arkansas Children's MyChart", '_none' => 'None'],
        'location_types' => ['hospital' => 'Hospital', 'covid-19-vaccines' => 'COVID-19 Vaccines', 'clinic' => 'Clinic', 'clinic-2' => 'Clinic'],
        'google_business_profile_categories' => ['hospital' => 'Hospital'],
    ];

    return new LocationTermMatcher(static fn (string $taxonomy): ?array => $terms[$taxonomy] ?? null);
}

/**
 * A `<category>` element as the creator reads it.
 *
 * @param  string  $taxonomy  The WordPress taxonomy
 * @param  string  $slug  The term slug
 * @param  string  $name  The term name
 * @return array{taxonomy: string, slug: string, name: string} The category
 */
function termCategory(string $taxonomy, string $slug, string $name): array
{
    return ['taxonomy' => $taxonomy, 'slug' => $slug, 'name' => $name];
}

it('matches by slug, then by title with case, spacing and quotes set aside', function (): void {
    expect(termMatcher()->map([
        termCategory('location_type', 'hospital', 'Hospital'),
        termCategory('location_type', 'covid-19-vaccine-clinic', 'covid-19  vaccines'),
        termCategory('portal', 'uams-mychart', 'UAMS Health MyChart'),
        termCategory('region', 'central', 'Central Arkansas'),
        termCategory('gmb_cat_location', 'hospital', 'Hospital'),
        termCategory('category', 'news', 'News'),
    ]))->toBe([
        'data' => [
            'location_types' => ['hospital', 'covid-19-vaccines'],
            'portals' => 'uams-health-mychart',
            'regions' => 'central-arkansas',
            'google_business_profile_categories' => ['hospital'],
        ],
        'unreadable' => [],
    ]);
});

it('matches a curly apostrophe to a straight one, and the reverse', function (): void {
    expect(termMatcher()->map([termCategory('portal', 'ach', "Arkansas Children\u{2019}s MyChart")])['data'])
        ->toBe(['portals' => 'ach-mychart']);
});

it('reports a term with no match, or a title matching more than one, and creates nothing', function (): void {
    expect(termMatcher()->map([
        termCategory('gmb_cat_location', 'physical-therapy-clinic', 'Physical Therapy Clinic'),
        termCategory('location_type', 'outpatient', 'Clinic'),
    ]))->toBe([
        'data' => [],
        'unreadable' => [
            "gmb_cat_location 'physical-therapy-clinic' (Physical Therapy Clinic) has no matching term in google_business_profile_categories",
            "location_type 'outpatient' (Clinic) matches more than one term ('clinic', 'clinic-2') in location_types",
        ],
    ]);
});

it('adds the given detail to the report of a term with no match, and only to that term', function (): void {
    expect(termMatcher()->map([
        termCategory('gmb_cat_location', 'physical-therapy-clinic', 'Physical Therapy Clinic'),
        termCategory('location_type', 'outpatient', 'Clinic'),
    ], [
        'gmb_cat_location:physical-therapy-clinic' => "portal_url 'https://example.test/'",
        'location_type:other' => 'unused',
    ])['unreadable'])->toBe([
        "gmb_cat_location 'physical-therapy-clinic' (Physical Therapy Clinic) has no matching term in google_business_profile_categories; portal_url 'https://example.test/'",
        "location_type 'outpatient' (Clinic) matches more than one term ('clinic', 'clinic-2') in location_types",
    ]);
});

it('keeps the first of several terms for a one-term field, reporting the rest, and drops repeats', function (): void {
    expect(termMatcher()->map([
        termCategory('region', 'central', 'Central Arkansas'),
        termCategory('region', 'central-arkansas', 'Central Arkansas'),
        termCategory('region', 'northeast', 'Northeast Arkansas'),
    ]))->toBe([
        'data' => ['regions' => 'central-arkansas'],
        'unreadable' => ["region: kept 'central-arkansas', and left out 'northeast-arkansas', because regions holds one term"],
    ]);
});

it('reads each taxonomy once', function (): void {
    $reads = 0;
    $matcher = new LocationTermMatcher(static function () use (&$reads): array {
        $reads++;

        return ['hospital' => 'Hospital'];
    });

    $matcher->map([termCategory('location_type', 'hospital', 'Hospital')]);
    $matcher->map([termCategory('location_type', 'hospital', 'Hospital')]);

    expect($reads)->toBe(1);
});

it('reports every term of a taxonomy that does not exist', function (): void {
    expect(new LocationTermMatcher(static fn (): ?array => null)->map([termCategory('region', 'central', 'Central Arkansas')]))
        ->toBe(['data' => [], 'unreadable' => ["region 'central' (Central Arkansas): the regions taxonomy does not exist"]]);
});

it('reports each term of a taxonomy no location field holds, and imports none of it', function (): void {
    expect(termMatcher()->map([
        termCategory('patient_type', 'seniors', 'Seniors'),
        termCategory('region', 'central', 'Central Arkansas'),
        termCategory('patient_type', 'children', 'Children'),
        termCategory('category', 'news', 'News'),
    ]))->toBe([
        'data' => ['regions' => 'central-arkansas'],
        'unreadable' => [
            "patient_type 'seniors' (Seniors): no location field holds patient_type terms",
            "patient_type 'children' (Children): no location field holds patient_type terms",
        ],
    ]);
});

it('leaves a taxonomy out unreported when it is not named as unplaced', function (): void {
    expect(new LocationTermMatcher(static fn (): array => [], LocationTermMatcher::TAXONOMIES, [])->map([termCategory('patient_type', 'seniors', 'Seniors')]))
        ->toBe(['data' => [], 'unreadable' => []]);
});

it('names an unplaced taxonomy by its exact handle, not one that only compares equal as a number', function (): void {
    // `1e1` and `10` are equal under loose comparison, so only the exact handle is reported
    expect(new LocationTermMatcher(static fn (): array => [], LocationTermMatcher::TAXONOMIES, ['10'])->map([
        termCategory('1e1', 'seniors', 'Seniors'),
        termCategory('10', 'children', 'Children'),
    ]))->toBe(['data' => [], 'unreadable' => ["10 'children' (Children): no location field holds 10 terms"]]);
});

it('matches a category with another spelling to the term that names it', function (): void {
    $categories = [
        termCategory('gmb_cat_location', 'community-health-centre', 'Community Health Centre'),
        termCategory('gmb_cat_location', 'medical-centre', 'Medical Centre'),
    ];
    $matcher = static fn (array $terms): LocationTermMatcher => new LocationTermMatcher(static fn (): array => $terms);
    $missing = static fn (string $slug, string $name): string => "gmb_cat_location '{$slug}' ({$name}) has no matching term in google_business_profile_categories";
    $unmatched = $missing('medical-centre', 'Medical Centre');

    // The listed spelling is matched, and one that is not listed is still reported
    expect($matcher(['community-health-center' => 'Community health center', 'medical-center' => 'Medical center'])->map($categories))->toBe([
        'data' => ['google_business_profile_categories' => ['community-health-center']],
        'unreadable' => [$unmatched],
    ])
        // A term with the WordPress slug, or with its title, is matched before the alias
        ->and($matcher(['community-health-center' => 'Community health center', 'community-health-centre' => 'Other'])->map($categories)['data'])
        ->toBe(['google_business_profile_categories' => ['community-health-centre']])
        ->and($matcher(['community-health-center' => 'Community health center', 'chc' => 'Community health centre'])->map($categories)['data'])
        ->toBe(['google_business_profile_categories' => ['chc']])
        // A host without the aliased term gets the report, not a slug that names nothing
        ->and($matcher(['medical-center' => 'Medical center'])->map($categories))->toBe([
            'data' => [],
            'unreadable' => [$missing('community-health-centre', 'Community Health Centre'), $unmatched],
        ]);
});

it('applies an alias only in its own taxonomy', function (): void {
    expect(new LocationTermMatcher(static fn (): array => ['community-health-center' => 'Community health center'])->map([
        termCategory('location_type', 'community-health-centre', 'Community Health Centre'),
    ]))->toBe([
        'data' => [],
        'unreadable' => ["location_type 'community-health-centre' (Community Health Centre) has no matching term in location_types"],
    ]);
});
