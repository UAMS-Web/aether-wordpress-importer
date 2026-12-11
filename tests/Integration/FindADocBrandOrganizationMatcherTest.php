<?php

declare(strict_types=1);

/**
 * Tests that a Find-a-Doc default brand organization is matched to an `organizations` entry
 * (#692): by the term's slug, then by the term's name, among the first-party brand
 * organizations only, with a missing or shared match reported rather than guessed.
 *
 * @command  php vendor/bin/pest tests/Integration/FindADocBrandOrganizationMatcherTest.php
 */

use Statamic\Entries\Entry as ConcreteEntry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators\FindADocBrandOrganizationMatcher;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Save an organization entry.
 *
 * @param  string  $id  The entry id, also its slug
 * @param  string  $title  The title
 * @param  array<string, string>  $data  The provenance and role, or anything else to store
 * @param  string  $locale  The site the entry is saved in
 */
function fadBrandOrganization(string $id, string $title, array $data = ['provenance' => 'first_party', 'organization_role' => 'brand'], string $locale = 'default'): ConcreteEntry
{
    $entry = EntryFacade::make();

    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->id($id);
    $entry->collection('organizations');
    $entry->locale($locale);
    $entry->slug($id);
    $entry->data(['title' => $title, ...$data]);
    $entry->save();

    return $entry;
}

beforeEach(function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'second' => ['name' => 'Second', 'locale' => 'en_US', 'url' => '/second/'],
    ]);

    $collection = CollectionFacade::make('organizations');
    $collection->sites(['default', 'second']);
    $collection->save();
});

it('reads the term names a terms read holds, keyed by slug', function (): void {
    expect(FindADocBrandOrganizationMatcher::termsFromRecords([
        ['id' => 7, 'slug' => 'uams', 'name' => 'University of Arkansas for Medical Sciences'],
        ['id' => 8, 'slug' => 'uams-health', 'name' => 'UAMS Health &amp; Example'],
        ['id' => 9, 'slug' => '', 'name' => 'No slug'],
        ['id' => 10, 'name' => 'Missing slug'],
        ['id' => 11, 'slug' => 'no-name'],
        ['id' => 12, 'slug' => 'not-a-name', 'name' => 12],
        'not a record',
    ]))->toBe([
        'uams' => 'University of Arkansas for Medical Sciences',
        'uams-health' => 'UAMS Health & Example',
    ]);
});

it('matches an entry by the term slug', function (): void {
    fadBrandOrganization('uams-health', 'UAMS Health');

    expect(new FindADocBrandOrganizationMatcher()->match('uams-health', []))
        ->toBe(['id' => 'uams-health', 'name' => null, 'reason' => null]);
});

it('matches an entry by the term name, folding case and whitespace', function (string $name): void {
    fadBrandOrganization('university-of-arkansas-for-medical-sciences', "University of Arkansas for\u{00A0}Medical Sciences");

    expect(new FindADocBrandOrganizationMatcher()->match('uams', ['uams' => $name]))
        ->toBe(['id' => 'university-of-arkansas-for-medical-sciences', 'name' => $name, 'reason' => null]);
})->with([
    'the same title' => ['University of Arkansas for Medical Sciences'],
    'another case and spacing' => ['  university of arkansas  for medical SCIENCES '],
]);

it('prefers the slug match over a title another entry carries', function (): void {
    fadBrandOrganization('uams', 'Something Else');
    fadBrandOrganization('university-of-arkansas-for-medical-sciences', 'University of Arkansas for Medical Sciences');

    expect(new FindADocBrandOrganizationMatcher()->match('uams', ['uams' => 'University of Arkansas for Medical Sciences'])['id'])->toBe('uams');
});

it('reports a slug no entry carries and no entry is titled with', function (?string $name): void {
    fadBrandOrganization('uams-health', 'UAMS Health');

    expect(new FindADocBrandOrganizationMatcher()->match('example-brand', $name === null ? [] : ['example-brand' => $name]))
        ->toBe(['id' => null, 'name' => $name, 'reason' => 'no_match']);
})->with([
    'a term with another name' => ['Example Brand'],
    'no term for the slug' => [null],
]);

it('reports a name two entries are titled with', function (): void {
    fadBrandOrganization('first', 'UAMS Health');
    fadBrandOrganization('second-one', 'uams health');

    expect(new FindADocBrandOrganizationMatcher()->match('uams-health', ['uams-health' => 'UAMS Health']))
        ->toBe(['id' => null, 'name' => 'UAMS Health', 'reason' => 'ambiguous']);
});

it('matches only first-party brand organizations', function (string $provenance, string $role): void {
    fadBrandOrganization('uams-health', 'UAMS Health', \array_filter(['provenance' => $provenance, 'organization_role' => $role], static fn (string $value): bool => $value !== ''));

    expect(new FindADocBrandOrganizationMatcher()->match('uams-health', ['uams-health' => 'UAMS Health'])['reason'])->toBe('no_match');
})->with([
    'a third-party brand' => ['third_party', 'brand'],
    'a first-party service line' => ['first_party', 'service_line'],
    'no provenance' => ['', 'brand'],
]);

it('does not count a localized copy as a second entry with the same title', function (): void {
    $origin = fadBrandOrganization('uams-health', 'UAMS Health');
    $copy = $origin->makeLocalization('second');

    if (! $copy instanceof ConcreteEntry) {
        throw new RuntimeException('makeLocalization() did not return a concrete entry.');
    }

    $copy->id('uams-health-second');
    $copy->save();

    expect(new FindADocBrandOrganizationMatcher()->match('another-slug', ['another-slug' => 'UAMS Health']))
        ->toBe(['id' => 'uams-health', 'name' => 'UAMS Health', 'reason' => null]);
});

it('does not match an untitled entry by an empty name', function (): void {
    $matcher = new FindADocBrandOrganizationMatcher(static fn (): array => [['id' => 'blank', 'slug' => 'blank-slug', 'title' => ' ']]);

    expect($matcher->match('uams', ['uams' => ' '])['reason'])->toBe('no_match');
});

it('reads the organizations once for several matches', function (): void {
    $reads = 0;
    $matcher = new FindADocBrandOrganizationMatcher(static function () use (&$reads): array {
        $reads++;

        return [['id' => 'org', 'slug' => 'uams', 'title' => 'UAMS']];
    });

    $matcher->match('uams', []);
    $matcher->match('uams', []);

    expect($reads)->toBe(1);
});

it('reads only the organizations collection', function (): void {
    $collection = CollectionFacade::make('things');
    $collection->sites(['default']);
    $collection->save();

    $entry = EntryFacade::make();

    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->id('thing');
    $entry->collection('things');
    $entry->locale('default');
    $entry->slug('uams-health');
    $entry->data(['title' => 'UAMS Health', 'provenance' => 'first_party', 'organization_role' => 'brand']);
    $entry->save();

    expect(new FindADocBrandOrganizationMatcher()->match('uams-health', ['uams-health' => 'UAMS Health'])['reason'])->toBe('no_match');
});

it('reads every origin past the copies and other organizations it skips', function (): void {
    fadBrandOrganization('a-third', 'Third', ['provenance' => 'third_party', 'organization_role' => 'brand']);
    $origin = fadBrandOrganization('m-origin', 'Origin');
    $copy = $origin->makeLocalization('second');

    if (! $copy instanceof ConcreteEntry) {
        throw new RuntimeException('makeLocalization() did not return a concrete entry.');
    }

    $copy->id('b-copy');
    $copy->slug('copy-slug');
    $copy->data(['title' => 'Copy', 'provenance' => 'first_party', 'organization_role' => 'brand']);
    $copy->save();
    fadBrandOrganization('c-third', 'Third Again', ['provenance' => 'first_party', 'organization_role' => 'service_line']);
    fadBrandOrganization('z-other', 'Other');

    $matcher = new FindADocBrandOrganizationMatcher;

    expect($matcher->match('m-origin', [])['id'])->toBe('m-origin')
        ->and($matcher->match('z-other', [])['id'])->toBe('z-other')
        ->and($matcher->match('copy-slug', ['copy-slug' => 'Copy'])['reason'])->toBe('no_match');
});

it('decodes a quote escaped in a term name', function (): void {
    expect(FindADocBrandOrganizationMatcher::termsFromRecords([['slug' => 'childrens', 'name' => 'Children&#039;s &quot;Care&quot;']]))
        ->toBe(['childrens' => 'Children\'s "Care"']);
});
