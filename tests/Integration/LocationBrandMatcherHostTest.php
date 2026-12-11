<?php

declare(strict_types=1);

/**
 * Tests that the location brand matcher reads the host's third-party brand
 * organizations when it is given no lookup (#710).
 *
 * @command  php vendor/bin/pest tests/Integration/LocationBrandMatcherHostTest.php
 */

use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationBrandMatcher;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    config(['statamic.search.indexes' => []]);
    Site::setSites(['default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'], 'other' => ['name' => 'Other', 'locale' => 'en_US', 'url' => '/other/']]);
});

/**
 * Save an entry, and optionally a localized copy of it, with the same values, in the other site.
 *
 * @param  string  $collection  The collection handle, created when missing
 * @param  string  $id  The entry id
 * @param  string  $slug  The slug
 * @param  array<string, mixed>  $data  The entry's values
 * @param  bool  $copy  Whether to save a localized copy
 */
function brandHostEntry(string $collection, string $id, string $slug, array $data, bool $copy = false): void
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

it('matches only an origin third-party brand organization', function (string $slug, string $name, array $expected): void {
    $brand = ['provenance' => 'third_party', 'organization_role' => 'brand'];
    brandHostEntry('pages', 'a-page', 'page-brand', ['title' => 'Page Brand', ...$brand]);
    brandHostEntry('organizations', 'b-owned', 'owned-brand', ['title' => 'Owned Brand', 'provenance' => 'uams', 'organization_role' => 'brand']);
    brandHostEntry('organizations', 'c-unit', 'unit-brand', ['title' => 'Unit Brand', 'provenance' => 'third_party', 'organization_role' => 'service_line']);
    brandHostEntry('organizations', 'd-copied', 'copied-brand', ['title' => 'Copied Brand', ...$brand], copy: true);
    brandHostEntry('organizations', 'e-brand', 'the-brand', ['title' => 'The Brand', ...$brand]);

    $mapped = new LocationBrandMatcher()->map(['schema_brandorg_query' => '1', 'schema_brandorg' => $slug], [['slug' => $slug, 'name' => $name]]);

    expect($mapped)->toBe($expected);
})->with([
    'a brand' => ['brand', 'The Brand', ['data' => ['brand_organization' => 'e-brand'], 'unreadable' => []]],
    'a localized brand' => ['copied', 'Copied Brand', ['data' => ['brand_organization' => 'd-copied'], 'unreadable' => []]],
    'another collection' => ['page', 'Page Brand', ['data' => [], 'unreadable' => ["brand_organization 'page' (Page Brand) has no third_party brand organization"]]],
    'another provenance' => ['owned', 'Owned Brand', ['data' => [], 'unreadable' => ["brand_organization 'owned' (Owned Brand) has no third_party brand organization"]]],
    'another role' => ['unit', 'Unit Brand', ['data' => [], 'unreadable' => ["brand_organization 'unit' (Unit Brand) has no third_party brand organization"]]],
]);
