<?php

declare(strict_types=1);

use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy as TaxonomyFacade;
use Statamic\Facades\Term as TermFacade;
use Statamic\Taxonomies\Taxonomy;
use Statamic\Taxonomies\Term;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FindADocTermResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

/**
 * Tests that `FindADocTermResolver` finds the term a Find-a-Doc region or location type became by its
 * `wordpress_source`, and reports one no term carries (#914).
 *
 * Base class: `StatamicTestCase` (`tests/Integration`). A taxonomy and its terms are reachable under Testbench.
 *
 * @command  php vendor/bin/pest tests/Integration/FindADocTermResolverTest.php
 */
uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    config(['statamic.search.indexes' => []]);

    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
    ]);

    ImportWarningManager::clearWarnings();
    ProcessingContext::clearWordPressPageLink();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearWordPressPageLink();
});

/**
 * Save a term, stamped with a WordPress term when given an id.
 *
 * @param  string  $taxonomy  The taxonomy handle, made when absent
 * @param  string  $slug  The term slug
 * @param  mixed  $source  The stored `wordpress_source`, or null for none
 */
function resolverTerm(string $taxonomy, string $slug, mixed $source): void
{
    if (TaxonomyFacade::findByHandle($taxonomy) === null) {
        $made = TaxonomyFacade::make($taxonomy);

        if (! $made instanceof Taxonomy) {
            throw new RuntimeException('Could not make the taxonomy.');
        }

        $made->sites(['default']);
        $made->save();
    }

    $term = TermFacade::make($slug);

    if (! $term instanceof Term) {
        throw new RuntimeException('Term::make() did not return a concrete term.');
    }

    $term->taxonomy($taxonomy);
    $term->dataForLocale('default', ['title' => $slug] + ($source === null ? [] : [WordPressSource::KEY => $source]));
    $term->save();
}

it('finds the term stamped with a term id, in the taxonomy the WordPress one maps to', function (string $wordPress, string $taxonomy): void {
    resolverTerm($taxonomy, 'northwest', ['site' => 'uamshealth.com', 'id' => 5629, 'type' => 'term']);

    expect((new FindADocTermResolver)->slugFor($wordPress, '5629'))->toBe('northwest');
})->with([
    'a region' => ['region', 'regions'],
    'a location type' => ['location_type', 'location_types'],
]);

it('finds nothing for an id no term carries, or a term of another taxonomy or type', function (): void {
    resolverTerm('regions', 'northwest', ['site' => 'uamshealth.com', 'id' => 5629, 'type' => 'term']);
    resolverTerm('regions', 'a-post', ['site' => 'uamshealth.com', 'id' => 7, 'type' => 'post']);
    resolverTerm('regions', 'unstamped', null);
    resolverTerm('location_types', 'clinic', ['site' => 'uamshealth.com', 'id' => 5630, 'type' => 'term']);

    $resolver = new FindADocTermResolver;

    expect($resolver->slugFor('region', '5630'))->toBeNull()
        ->and($resolver->slugFor('region', '7'))->toBeNull()
        ->and($resolver->slugFor('region', '5628'))->toBeNull()
        ->and($resolver->slugFor('location_type', '5629'))->toBeNull();
});

it('finds nothing when the host has no such taxonomy', function (): void {
    expect((new FindADocTermResolver)->slugFor('region', '5629'))->toBeNull();
});

it('names no term for a malformed id or a taxonomy no block reads', function (string $wordPress, string $id): void {
    resolverTerm('regions', 'northwest', ['site' => 'uamshealth.com', 'id' => 5629, 'type' => 'term']);

    expect((new FindADocTermResolver)->slugFor($wordPress, $id))->toBeNull();
})->with([
    'a non-numeric id' => ['region', 'abc'],
    'a blank id' => ['region', ''],
    'a taxonomy that is not read' => ['portal', '5629'],
]);

it('reads a stamp whose id came back as text', function (): void {
    resolverTerm('regions', 'northwest', ['site' => 'uamshealth.com', 'id' => '5629', 'type' => 'term']);

    expect((new FindADocTermResolver)->slugFor('region', '5629'))->toBe('northwest');
});

it('uses the first slug in order and reports the tie when two terms carry one id', function (): void {
    resolverTerm('regions', 'zeta', ['site' => 'uamshealth.com', 'id' => 5629, 'type' => 'term']);
    resolverTerm('regions', 'alpha', ['site' => 'uamshealth.com', 'id' => 5629, 'type' => 'term']);

    $slug = (new FindADocTermResolver)->slugFor('region', '5629');
    $warnings = ImportWarningManager::getWarnings('content', 'ambiguous_wordpress_term_id');

    expect($slug)->toBe('alpha')
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0])->toMatchArray(['slugs' => ['alpha', 'zeta'], 'taxonomy' => 'regions']);
});

it('remembers a hit and asks again for a miss', function (): void {
    $asked = [];
    $answers = [[], ['northwest']];
    $resolver = new FindADocTermResolver(function (string $taxonomy, int $id) use (&$asked, &$answers): array {
        $asked[] = [$taxonomy, $id];

        return array_shift($answers) ?? ['northwest'];
    });

    expect($resolver->slugFor('region', '5629'))->toBeNull()
        ->and($resolver->slugFor('region', '5629'))->toBe('northwest')
        ->and($resolver->slugFor('region', '5629'))->toBe('northwest')
        ->and($asked)->toBe([['regions', 5629], ['regions', 5629]]);
});

it('reports a term no export or imported term carries, with the page and the id', function (): void {
    ProcessingContext::setWordPressPageLink('https://uamshealth.com/northwest/');

    FindADocTermResolver::reportUnresolved('region', '5629', 'default', 'northwest');

    $warnings = ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_term');

    expect($warnings)->toHaveCount(1)
        ->and($warnings[0])->toMatchArray(['term_id' => '5629', 'page_slug' => 'northwest', 'page_url' => 'https://uamshealth.com/northwest/'])
        ->and(json_encode($warnings[0]))->toContain('`regions` term carries WordPress term id 5629');
});
