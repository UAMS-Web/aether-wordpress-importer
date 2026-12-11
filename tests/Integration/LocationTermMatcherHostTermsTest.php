<?php

declare(strict_types=1);

/**
 * Tests that the location term matcher reads the host's taxonomies when it is
 * given no lookup (#710).
 *
 * @command  php vendor/bin/pest tests/Integration/LocationTermMatcherHostTermsTest.php
 */

use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy as TaxonomyFacade;
use Statamic\Facades\Term as TermFacade;
use Statamic\Taxonomies\Taxonomy;
use Statamic\Taxonomies\Term;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationTermMatcher;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    config(['statamic.search.indexes' => []]);
    Site::setSites(['default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/']]);
});

/**
 * Save a `location_types` term, creating the taxonomy when it is missing.
 *
 * @param  string  $slug  The slug
 * @param  string  $title  The title
 */
function locationTypeTerm(string $slug, string $title): void
{
    if (TaxonomyFacade::find('location_types') === null) {
        $taxonomy = TaxonomyFacade::make('location_types');

        if (! $taxonomy instanceof Taxonomy) {
            throw new RuntimeException('Could not make a taxonomy.');
        }

        $taxonomy->sites(['default']);
        $taxonomy->save();
    }

    $term = TermFacade::make();

    if (! $term instanceof Term) {
        throw new RuntimeException('Could not make a term.');
    }

    $term->taxonomy('location_types');
    $term->slug($slug);
    $term->in('default');
    $term->set('title', $title);
    $term->save();
}

it("matches against the host taxonomy's terms by slug and by title", function (): void {
    locationTypeTerm('hospital', 'Hospital');
    locationTypeTerm('urgent-care', 'Urgent Care Clinic');

    expect(new LocationTermMatcher()->map([
        ['taxonomy' => 'location_type', 'slug' => 'hospital', 'name' => 'Something Else'],
        ['taxonomy' => 'location_type', 'slug' => 'urgent', 'name' => 'Urgent Care Clinic'],
        ['taxonomy' => 'location_type', 'slug' => 'clinic', 'name' => 'Clinic'],
    ]))->toBe([
        'data' => ['location_types' => ['hospital', 'urgent-care']],
        'unreadable' => ["location_type 'clinic' (Clinic) has no matching term in location_types"],
    ]);
});

it('reports a taxonomy the host does not have', function (): void {
    expect(new LocationTermMatcher()->map([['taxonomy' => 'region', 'slug' => 'central', 'name' => 'Central']]))
        ->toBe(['data' => [], 'unreadable' => ["region 'central' (Central): the regions taxonomy does not exist"]]);
});
