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
    ProcessingContext::clearSourceSite();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearWordPressPageLink();
    ProcessingContext::clearSourceSite();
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

    expect((new FindADocTermResolver)->slugFor($wordPress, '5629'))->toBe('northwest')
        ->and(ImportWarningManager::getWarnings('content', 'ambiguous_wordpress_term_id'))->toBe([]);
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

it('names no term, and looks for none, for a malformed id or a taxonomy no block reads', function (string $wordPress, string $id): void {
    $asked = 0;
    $resolver = new FindADocTermResolver(function () use (&$asked): array {
        $asked++;

        return ['northwest'];
    });

    expect($resolver->slugFor($wordPress, $id))->toBeNull()
        ->and($asked)->toBe(0);
})->with([
    'a non-numeric id' => ['region', 'abc'],
    'a blank id' => ['region', ''],
    'a taxonomy that is not read' => ['patient_type', '5629'],
]);

it('looks past a term that does not match', function (): void {
    resolverTerm('regions', 'alpha', null);
    resolverTerm('regions', 'northwest', ['site' => 'uamshealth.com', 'id' => 5629, 'type' => 'term']);

    expect((new FindADocTermResolver)->slugFor('region', '5629'))->toBe('northwest');
});

it('matches the site the run imports from, so the same id on another site does not answer', function (): void {
    resolverTerm('regions', 'elsewhere', ['site' => 'other.example', 'id' => 5629, 'type' => 'term']);
    resolverTerm('regions', 'northwest-arkansas', ['site' => 'uamshealth.com', 'id' => 5629, 'type' => 'term']);

    ProcessingContext::setSourceSite('https://uamshealth.com/');
    expect((new FindADocTermResolver)->slugFor('region', '5629'))->toBe('northwest-arkansas')
        ->and(ImportWarningManager::getWarnings('content', 'ambiguous_wordpress_term_id'))->toBe([]);

    ProcessingContext::setSourceSite('https://third.example/');
    expect((new FindADocTermResolver)->slugFor('region', '5629'))->toBeNull();
});

it('takes the first slug in order, whatever order they are found in', function (): void {
    $resolver = new FindADocTermResolver(fn (): array => ['zeta', 'alpha']);

    expect($resolver->slugFor('region', '5629'))->toBe('alpha');
});

it('reads a stamp whose id came back as text', function (): void {
    resolverTerm('regions', 'northwest', ['site' => 'uamshealth.com', 'id' => '5629', 'type' => 'term']);

    expect((new FindADocTermResolver)->slugFor('region', '5629'))->toBe('northwest');
});

it('uses the first slug in order and reports the tie when two terms carry one id', function (): void {
    ProcessingContext::setWordPressPageLink('https://uamshealth.com/northwest/');
    resolverTerm('regions', 'zeta', ['site' => 'uamshealth.com', 'id' => 5629, 'type' => 'term']);
    resolverTerm('regions', 'alpha', ['site' => 'uamshealth.com', 'id' => 5629, 'type' => 'term']);

    $slug = (new FindADocTermResolver)->slugFor('region', '5629');
    $warnings = ImportWarningManager::getWarnings('content', 'ambiguous_wordpress_term_id');

    expect($slug)->toBe('alpha')
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0])->toMatchArray([
            'taxonomy' => 'regions',
            'wordpress_term_id' => '5629',
            'slugs' => ['alpha', 'zeta'],
            'page_url' => 'https://uamshealth.com/northwest/',
            'reason' => 'More than one `regions` term carries this WordPress term id, so a Find-a-Doc block that '
                .'names it is ambiguous. The first slug in order was used. Remove whichever term is the stale one.',
        ]);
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
        ->and($warnings[0])->toMatchArray([
            'site' => 'default',
            'page_slug' => 'northwest',
            'page_url' => 'https://uamshealth.com/northwest/',
            'taxonomy' => 'region',
            'term_id' => '5629',
            'reason' => "No `regions` term carries WordPress term id 5629, and the page's export does "
                .'not hold it. The term is not imported or seeded with its id yet, so run the term import, or the '
                .'content change that stamps the seeded terms, before pages. The block keeps the terms that did resolve.',
        ]);
});

it('reports a term once per page, however many blocks name it', function (): void {
    ProcessingContext::setWordPressPageLink('https://uamshealth.com/northwest/');
    FindADocTermResolver::reportUnresolved('region', '5629', 'default', 'northwest');
    FindADocTermResolver::reportUnresolved('region', '5629', 'default', 'northwest');
    FindADocTermResolver::reportUnresolved('region', '5630', 'default', 'northwest');
    FindADocTermResolver::reportUnresolved('location_type', '5629', 'default', 'northwest');
    ProcessingContext::setWordPressPageLink('https://uamshealth.com/other/');
    FindADocTermResolver::reportUnresolved('region', '5629', 'default', 'other');

    $warnings = ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_term');

    expect(array_column($warnings, 'term_id'))->toBe(['5629', '5630', '5629', '5629'])
        ->and(array_column($warnings, 'taxonomy'))->toBe(['region', 'region', 'location_type', 'region'])
        ->and(array_column($warnings, 'page_slug'))->toBe(['northwest', 'northwest', 'northwest', 'other']);
});

it('tells two pages apart whose slugs only compare equal loosely', function (): void {
    FindADocTermResolver::reportUnresolved('region', '5629', 'default', '1');
    FindADocTermResolver::reportUnresolved('region', '5629', 'default', '01');

    expect(array_column(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_term'), 'page_slug'))->toBe(['1', '01']);
});
