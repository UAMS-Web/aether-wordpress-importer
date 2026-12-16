<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy as TaxonomyFacade;
use Statamic\Facades\Term as TermFacade;
use Statamic\Taxonomies\Taxonomy;
use Statamic\Taxonomies\Term;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Taxonomies\TermData;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * `TermData::replace()` gives an existing term exactly the data an import writes (#819).
 *
 * @command  php vendor/bin/pest tests/Integration/TermDataTest.php
 */
beforeEach(function (): void {
    config(['statamic.system.multisite' => true]);

    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'second' => ['name' => 'Second', 'locale' => 'en_US', 'url' => '/second/'],
    ]);

    $taxonomy = TaxonomyFacade::make('term_data_probe');

    if (! $taxonomy instanceof Taxonomy) {
        throw new RuntimeException('Expected a taxonomy.');
    }

    $taxonomy->sites(['default', 'second']);
    $taxonomy->save();
});

/**
 * A term holding the given data in each site.
 *
 * @param  array<string, mixed>  $default  The default site's data
 * @param  array<string, mixed>  $second  The second site's data
 */
function termDataTerm(array $default, array $second = []): Term
{
    $term = TermFacade::make('news');

    if (! $term instanceof Term) {
        throw new RuntimeException('Expected a term.');
    }

    $term->taxonomy('term_data_probe');
    $term->dataForLocale('default', $default);
    $term->dataForLocale('second', $second);

    return $term;
}

/**
 * What a term holds in a site.
 *
 * @return array<mixed> The data
 */
function termDataHeld(Term $term, string $site = 'default'): array
{
    $data = $term->dataForLocale($site);

    return $data instanceof Collection ? $data->all() : throw new RuntimeException('Expected a collection.');
}

it('replaces everything the term holds, in the order given', function (): void {
    $term = termDataTerm(['description' => 'Written by hand.', 'title' => 'Old']);

    expect(TermData::replace($term, ['title' => 'News', 'blueprint' => 'term_data_probe']))->toBeTrue()
        ->and(termDataHeld($term))->toBe(['title' => 'News', 'blueprint' => 'term_data_probe']);
});

it('empties every other site, even when the default one already matches', function (): void {
    $term = termDataTerm(['title' => 'News'], ['title' => 'Written by hand']);

    expect(TermData::replace($term, ['title' => 'News']))->toBeTrue()
        ->and(termDataHeld($term))->toBe(['title' => 'News'])
        ->and(termDataHeld($term, 'second'))->toBe([]);
});

it('changes nothing for a term that differs only in key order and the record of who edited it', function (): void {
    $held = ['updated_by' => 'an-editor', 'title' => 'News', 'updated_at' => 1700000000, 'blueprint' => 'term_data_probe'];
    $term = termDataTerm($held);

    expect(TermData::replace($term, ['blueprint' => 'term_data_probe', 'title' => 'News']))->toBeFalse()
        ->and(termDataHeld($term))->toBe($held);
});

it('gives a term it changes the blueprint the import writes', function (): void {
    $term = termDataTerm(['title' => 'News', 'blueprint' => 'other']);
    $term->blueprint('other');

    TermData::replace($term, ['title' => 'News', 'blueprint' => 'term_data_probe']);

    // The file is written from the term's own blueprint, not from its data
    $saved = $term->fileData();

    expect(is_array($saved) ? ($saved['blueprint'] ?? null) : null)->toBe('term_data_probe');
});

it('leaves the blueprint alone when the import writes none', function (): void {
    $term = termDataTerm(['title' => 'Old']);
    $term->blueprint('other');

    TermData::replace($term, ['title' => 'News']);
    $saved = $term->fileData();

    expect(is_array($saved) ? ($saved['blueprint'] ?? null) : null)->toBe('other');
});
