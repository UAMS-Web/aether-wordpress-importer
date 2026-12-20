<?php

declare(strict_types=1);

/**
 * Tests that the location service-line matcher reads the host's service-line
 * organizations when it is given no lookup (#710).
 *
 * @command  php vendor/bin/pest tests/Integration/LocationServiceLineMatcherHostTest.php
 */

use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationServiceLineMatcher;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    config(['statamic.search.indexes' => []]);
    Site::setSites(['default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'], 'other' => ['name' => 'Other', 'locale' => 'en_US', 'url' => '/other/']]);
});

/**
 * Save an entry, and optionally a localized copy of it in the other site.
 *
 * @param  string  $collection  The collection handle, created when missing
 * @param  string  $id  The entry id
 * @param  string  $slug  The slug
 * @param  array<string, mixed>  $data  The entry's values
 * @param  bool  $copy  Whether to save a localized copy, with the same values as its own
 */
function serviceLineHostEntry(string $collection, string $id, string $slug, array $data, bool $copy = false): void
{
    if (CollectionFacade::find($collection) === null) {
        $made = CollectionFacade::make($collection);
        $made->sites(['default', 'other']);
        $made->save();
    }

    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $entry->collection($collection);
    $entry->locale('default');
    $entry->id($id);
    $entry->slug($slug);
    $entry->data($data);
    $entry->save();

    if ($copy) {
        $localized = $entry->makeLocalization('other');

        if (! $localized instanceof Entry) {
            throw new RuntimeException('Could not make a localized entry.');
        }

        $localized->id("{$id}-other");
        $localized->data($data);
        $localized->save();
    }
}

it('matches the origin service-line organizations, and nothing else', function (): void {
    serviceLineHostEntry('pages', 'a-page', 'pages-heart', ['title' => 'Page Heart', 'organization_role' => 'service_line']);
    serviceLineHostEntry('organizations', 'b-unit', 'unit-heart', ['title' => 'Unit Heart', 'organization_role' => 'academic_unit']);
    serviceLineHostEntry('organizations', 'c-copied', 'lung-sl', ['title' => 'Lung Service Line', 'organization_role' => 'service_line'], copy: true);
    serviceLineHostEntry('organizations', 'd-heart', 'heart-service-line', ['title' => 'Heart', 'organization_role' => 'service_line']);

    expect(new LocationServiceLineMatcher()->map(serialize(['1', '2', '3', '4']), [
        '1' => ['slug' => 'heart', 'name' => 'Heart'],
        '2' => ['slug' => 'lung', 'name' => 'Lung'],
        '3' => ['slug' => 'pages-heart', 'name' => 'Page Heart'],
        '4' => ['slug' => 'unit-heart', 'name' => 'Unit Heart'],
    ]))->toBe([
        'data' => ['service_line_query' => true, 'service_line' => ['d-heart', 'c-copied']],
        'unreadable' => [
            "service_line 'pages-heart' (Page Heart) has no service-line organization",
            "service_line 'unit-heart' (Unit Heart) has no service-line organization",
        ],
    ]);
});

it('matches nothing when the host has no organizations', function (): void {
    expect(new LocationServiceLineMatcher()->map('1', ['1' => ['slug' => 'heart', 'name' => 'Heart']])['unreadable'])
        ->toBe(["service_line 'heart' (Heart) has no service-line organization"]);
});

it('takes the entry chosen for a college, whatever its role (#1037)', function (): void {
    serviceLineHostEntry('organizations', 'f26c8fc0-1674-5eb9-ba0c-818c78c6297b', 'college-of-medicine', ['title' => 'College of Medicine', 'organization_role' => 'college']);

    expect(new LocationServiceLineMatcher()->map('1', ['1' => ['slug' => 'college-of-medicine', 'name' => 'College of Medicine']]))->toBe([
        'data' => ['service_line_query' => true, 'service_line' => ['f26c8fc0-1674-5eb9-ba0c-818c78c6297b']],
        'unreadable' => [],
    ]);
});

it('reports the college when the chosen id is not an organization (#1037)', function (?string $collection): void {
    if ($collection !== null) {
        serviceLineHostEntry($collection, 'f26c8fc0-1674-5eb9-ba0c-818c78c6297b', 'college-of-medicine', ['title' => 'College of Medicine']);
    }

    expect(new LocationServiceLineMatcher()->map('1', ['1' => ['slug' => 'college-of-medicine', 'name' => 'College of Medicine']]))->toBe([
        'data' => [],
        'unreadable' => ["service_line 'college-of-medicine' (College of Medicine) has no service-line organization"],
    ]);
})->with([null, 'pages']);
