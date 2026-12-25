<?php

declare(strict_types=1);

/**
 * Tests that the location facility matcher reads the host's building-family
 * `points_of_interest` entries when it is given no lookup (#710).
 *
 * @command  php vendor/bin/pest tests/Integration/LocationFacilityMatcherHostTest.php
 */

use Statamic\Entries\Entry;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationFacilityMatcher;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    config(['statamic.search.indexes' => []]);
    Site::setSites(['default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'], 'other' => ['name' => 'Other', 'locale' => 'en_US', 'url' => '/other/']]);

    foreach (['points_of_interest', 'pages'] as $handle) {
        $collection = CollectionFacade::make($handle);
        $collection->sites(['default', 'other']);
        $collection->save();
    }

    foreach (['points_of_interest' => ['building', 'parking_facility'], 'pages' => ['building']] as $collection => $handles) {
        foreach ($handles as $handle) {
            $blueprint = BlueprintFacade::make($handle);
            $blueprint->setNamespace("collections.{$collection}");
            $blueprint->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]);
            $blueprint->save();
        }
    }
});

afterEach(function (): void {
    // Blueprints are not Stache items, so their YAML outlives the process unless deleted
    foreach (['collections.points_of_interest.building', 'collections.points_of_interest.parking_facility', 'collections.pages.building'] as $handle) {
        $blueprint = BlueprintFacade::find($handle);

        if ($blueprint instanceof Blueprint) {
            $blueprint->delete();
        }
    }
});

/**
 * Save an entry, and optionally a localized copy of it, with the same values, in the other site.
 *
 * @param  string  $collection  The collection handle
 * @param  string  $blueprint  The blueprint handle
 * @param  string  $id  The entry id
 * @param  string  $slug  The slug
 * @param  string  $title  The title
 * @param  bool  $copy  Whether to save a localized copy
 */
function facilityHostEntry(string $collection, string $blueprint, string $id, string $slug, string $title, bool $copy = false): void
{
    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $entry->collection($collection);
    $entry->blueprint($blueprint);
    $entry->locale('default');
    $entry->id($id);
    $entry->slug($slug);
    $entry->data(['title' => $title]);
    $entry->save();

    if ($copy) {
        $localized = $entry->makeLocalization('other');

        if (! $localized instanceof Entry) {
            throw new RuntimeException('Could not make a localized entry.');
        }

        $localized->id("{$id}-other");
        $localized->data(['title' => $title]);
        $localized->save();
    }
}

it('matches only an origin building-family facilities entry', function (string $slug, string $name, array $expected): void {
    facilityHostEntry('pages', 'building', 'a-page', 'page-hall', 'Page Hall');
    facilityHostEntry('points_of_interest', 'parking_facility', 'b-deck', 'the-deck', 'The Deck');
    facilityHostEntry('points_of_interest', 'building', 'c-copied', 'copied-hall', 'Copied Hall', copy: true);
    facilityHostEntry('points_of_interest', 'building', 'd-hall', 'the-hall', 'The Hall');

    expect(new LocationFacilityMatcher()->map([['taxonomy' => 'building', 'slug' => $slug, 'name' => $name]]))->toBe($expected);
})->with([
    'a building' => ['hall', 'The Hall', ['data' => ['facility' => 'd-hall'], 'unreadable' => []]],
    'a localized building' => ['copied', 'Copied Hall', ['data' => ['facility' => 'c-copied'], 'unreadable' => []]],
    'another collection' => ['page', 'Page Hall', ['data' => [], 'unreadable' => ["building 'page' (Page Hall) has no facilities entry"]]],
    'another blueprint' => ['deck', 'The Deck', ['data' => [], 'unreadable' => ["building 'deck' (The Deck) has no facilities entry"]]],
]);
