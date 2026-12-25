<?php

declare(strict_types=1);

/**
 * Tests that the certification mapper reads its board flags and certifications from the host's
 * `certifications` taxonomy when it is given no lookups (#708).
 *
 * @command  php vendor/bin/pest tests/Integration/ProviderCertificationBoardsTest.php
 */

use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy as TaxonomyFacade;
use Statamic\Facades\Term as TermFacade;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Taxonomy;
use Statamic\Taxonomies\Term;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderCertificationMapper;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    config(['statamic.search.indexes' => []]);
    Site::setSites(['default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/']]);
});

/**
 * Save a `certifications` term, creating the taxonomy when it is missing.
 *
 * @param  string  $slug  The slug
 * @param  string  $title  The title
 * @param  array<string, mixed>  $data  The term's other values
 */
function providerCertificationTerm(string $slug, string $title, array $data = []): void
{
    if (TaxonomyFacade::find('certifications') === null) {
        $taxonomy = TaxonomyFacade::make('certifications');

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

    $term->taxonomy('certifications');
    $term->slug($slug);
    $term->in('default');
    $term->set('title', $title);

    foreach ($data as $key => $value) {
        $term->set($key, $value);
    }

    $term->save();
}

it('flags a board certification unless its kind is not a board one', function (): void {
    providerCertificationTerm('board', 'Board', ['board_certification_query' => true]);
    providerCertificationTerm('focused', 'Focused', ['board_certification_query' => true, 'credential_kind' => 'focused_practice_designation']);
    providerCertificationTerm('assessment', 'Assessment', ['board_certification_query' => true, 'credential_kind' => 'assessment_based_certificate']);
    providerCertificationTerm('other', 'Other', ['board_certification_query' => false]);
    providerCertificationTerm('unset', 'Unset');
    providerCertificationTerm('flagged', 'Flagged', ['board_certification_query' => true, 'credential_kind' => true]);

    $boards = ProviderCertificationMapper::hostBoards();
    ksort($boards);

    expect($boards)->toBe(['assessment' => false, 'board' => true, 'flagged' => true, 'focused' => false, 'other' => false, 'unset' => false]);
});

it('keeps the flag the default site holds when a second site of the taxonomy has no data (#1145)', function (): void {
    // A taxonomy lists more than one site only with multisite on, as the host runs it
    config(['statamic.system.multisite' => true]);
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'health' => ['name' => 'Health', 'locale' => 'en_US', 'url' => '/health/'],
    ]);
    $taxonomy = TaxonomyFacade::make('certifications');

    if (! $taxonomy instanceof Taxonomy) {
        throw new RuntimeException('Could not make a taxonomy.');
    }

    // The terms hold data for the default site only, as the host's term files do
    $taxonomy->sites(['default', 'health']);
    $taxonomy->save();
    providerCertificationTerm('board', 'Board', ['board_certification_query' => true]);
    providerCertificationTerm('focused', 'Focused', ['board_certification_query' => true, 'credential_kind' => 'focused_practice_designation']);
    providerCertificationTerm('assessment', 'Assessment', ['board_certification_query' => true, 'credential_kind' => 'assessment_based_certificate']);
    providerCertificationTerm('unset', 'Unset');

    // Each term now yields a localization with data and one without
    $sites = [];

    foreach (TermFacade::whereTaxonomy('certifications') as $term) {
        $locale = $term instanceof LocalizedTerm ? $term->locale() : null;

        if (\is_string($locale)) {
            $sites[] = $locale;
        }
    }

    sort($sites);

    expect(array_values(array_unique($sites)))->toBe(['default', 'health']);

    $boards = ProviderCertificationMapper::hostBoards();
    ksort($boards);

    expect($boards)->toBe(['assessment' => false, 'board' => true, 'focused' => false, 'unset' => false]);
});

it('reads nothing when the host has no certifications taxonomy', function (): void {
    expect(ProviderCertificationMapper::hostBoards())->toBe([]);
});

it("matches every board to the host's certifications by default", function (): void {
    providerCertificationTerm('board', 'Board One', ['board_certification_query' => true]);
    providerCertificationTerm('other', 'Other Two');

    $terms = static fn (string $taxonomy): array => $taxonomy === 'board' ? ['1' => ['slug' => 'x', 'name' => 'Board One'], '2' => ['slug' => 'y', 'name' => 'Other Two']] : [];
    $mapped = new ProviderCertificationMapper(rowId: static fn (): string => 'row')->map(['physician_boards' => serialize(['1', '2'])], $terms);

    expect($mapped)->toBe(['data' => ['certifications' => [
        ['id' => 'row', 'type' => 'board_certification', 'enabled' => true, 'activity' => 'board'],
        ['id' => 'row', 'type' => 'other_certification', 'enabled' => true, 'activity' => 'other'],
    ]], 'unreadable' => []]);
});
