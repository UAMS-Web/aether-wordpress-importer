<?php

declare(strict_types=1);

/**
 * Tests the edges of how the location term matcher indexes and compares
 * terms: the order it reports in, padded and escaped titles, and slugs that
 * read as numbers (#710).
 *
 * @command  php vendor/bin/pest tests/Unit/Locations/LocationTermMatcherEdgesTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationTermMatcher;

/**
 * A matcher over the given `location_types` and `regions` terms.
 *
 * @param  array<array-key, string>  $types  The location types, slug to title
 * @param  array<array-key, string>|null  $regions  The regions, slug to title, or null for a missing taxonomy
 * @return LocationTermMatcher The matcher
 */
function edgeTermMatcher(array $types, ?array $regions = []): LocationTermMatcher
{
    return new LocationTermMatcher(static fn (string $taxonomy): ?array => match ($taxonomy) {
        'location_types' => $types,
        'regions' => $regions,
        default => null,
    });
}

it('carries on past a taxonomy it does not read, and past one that does not exist', function (): void {
    expect(edgeTermMatcher(['hospital' => 'Hospital'], null)->map([
        ['taxonomy' => 'category', 'slug' => 'news', 'name' => 'News'],
        ['taxonomy' => 'region', 'slug' => 'central', 'name' => 'Central'],
        ['taxonomy' => 'location_type', 'slug' => 'hospital', 'name' => 'Hospital'],
    ]))->toBe([
        'data' => ['location_types' => ['hospital']],
        'unreadable' => ["region 'central' (Central): the regions taxonomy does not exist"],
    ]);
});

it('keeps slugs that are equal only as numbers apart', function (): void {
    expect(edgeTermMatcher(['1' => 'One', '01' => 'Zero One'])->map([
        ['taxonomy' => 'location_type', 'slug' => '1', 'name' => 'One'],
        ['taxonomy' => 'location_type', 'slug' => '01', 'name' => 'Zero One'],
    ])['data'])->toBe(['location_types' => ['1', '01']]);
});

it('matches by slug whatever the title, and a numeric slug by title as a string', function (): void {
    expect(edgeTermMatcher(['hospital' => 'Hospital', '24' => 'Open All Day'])->map([
        ['taxonomy' => 'location_type', 'slug' => 'hospital', 'name' => 'Something Else'],
        ['taxonomy' => 'location_type', 'slug' => 'all-day', 'name' => 'Open All Day'],
    ])['data'])->toBe(['location_types' => ['hospital', '24']]);
});

it('does not match a blank name to a term whose title is blank', function (string $title): void {
    expect(edgeTermMatcher(['untitled' => $title])->map([['taxonomy' => 'location_type', 'slug' => 'x', 'name' => '']])['unreadable'])
        ->toBe(["location_type 'x' () has no matching term in location_types"]);
})->with(['empty' => [''], 'spaces' => ['  ']]);

it('straightens every curly quote, decodes entities and trims, on both sides', function (string $name): void {
    expect(edgeTermMatcher(['quoted' => "'A' \"B\" O'Neal & Sons"])->map([['taxonomy' => 'location_type', 'slug' => 'x', 'name' => $name]])['data'])
        ->toBe(['location_types' => ['quoted']]);
})->with([
    'curly quotes' => ["\u{2018}A\u{2019} \u{201C}B\u{201D} O'Neal & Sons"],
    'entities' => ['&#039;A&#039; &quot;B&quot; O&apos;Neal &amp; Sons'],
    'padding' => ["  'A' \"B\" O'Neal & Sons  "],
]);
