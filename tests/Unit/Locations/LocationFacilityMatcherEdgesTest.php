<?php

declare(strict_types=1);

/**
 * Tests the edges of how the location facility matcher picks buildings,
 * indexes entries and compares names (#710).
 *
 * @command  php vendor/bin/pest tests/Unit/Locations/LocationFacilityMatcherEdgesTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationFacilityMatcher;

/**
 * A matcher over the given entries.
 *
 * @param  list<mixed>  $entries  The entries as the lookup lists them
 * @return LocationFacilityMatcher The matcher
 */
function edgeFacilityMatcher(array $entries): LocationFacilityMatcher
{
    return new LocationFacilityMatcher(static fn (): array => $entries);
}

/**
 * A `<category>` element as the creator reads it.
 *
 * @param  string  $slug  The term slug
 * @param  string  $name  The term name
 * @param  string  $taxonomy  The WordPress taxonomy
 * @return array{taxonomy: string, slug: string, name: string} The category
 */
function edgeFacilityCategory(string $slug, string $name, string $taxonomy = 'building'): array
{
    return ['taxonomy' => $taxonomy, 'slug' => $slug, 'name' => $name];
}

it('reads the no-building term behind a term of another taxonomy', function (): void {
    expect(edgeFacilityMatcher([])->map([edgeFacilityCategory('central', 'Central', 'region'), edgeFacilityCategory('_none', 'None')]))
        ->toBe(['data' => ['facility' => null], 'unreadable' => [], 'notes' => []]);
});

it('carries on past the no-building term, and reports every building after the first', function (): void {
    $entries = [
        ['id' => 'e-a', 'slug' => 'a', 'title' => 'A', 'blueprint' => 'building'],
        ['id' => 'e-b', 'slug' => 'b', 'title' => 'B', 'blueprint' => 'building'],
        ['id' => 'e-c', 'slug' => 'c', 'title' => 'C', 'blueprint' => 'building'],
    ];

    expect(edgeFacilityMatcher($entries)->map([edgeFacilityCategory('_none', 'None'), edgeFacilityCategory('a', 'A'), edgeFacilityCategory('b', 'B'), edgeFacilityCategory('c', 'C')]))->toBe([
        'data' => ['facility' => 'e-a'],
        'unreadable' => [
            "building 'b' (B): left out, because facility holds one entry",
            "building 'c' (C): left out, because facility holds one entry",
        ],
        'notes' => [],
    ]);
});

it('matches each building-family blueprint, noting the one the field does not offer', function (string $blueprint, array $notes): void {
    expect(edgeFacilityMatcher([['id' => 'e-a', 'slug' => 'a', 'title' => 'A', 'blueprint' => $blueprint]])->map([edgeFacilityCategory('a', 'A')]))
        ->toBe(['data' => ['facility' => 'e-a'], 'unreadable' => [], 'notes' => $notes]);
})->with([
    'a building' => ['building', []],
    'a division' => ['building_division', []],
    'a complex' => ['building_complex', ["building 'a' (A) is a building_complex entry, which the facility field's choices do not offer"]],
]);

it('reads the entries once', function (): void {
    $reads = 0;
    $matcher = new LocationFacilityMatcher(static function () use (&$reads): array {
        $reads++;

        return [['id' => 'e-a', 'slug' => 'a', 'title' => 'A', 'blueprint' => 'building']];
    });

    $matcher->map([edgeFacilityCategory('a', 'A')]);
    $matcher->map([edgeFacilityCategory('a', 'A')]);

    expect($reads)->toBe(1);
});

it('skips an entry without a string id or slug, or a building-family blueprint, and indexes no blank title', function (mixed $entry, string $name): void {
    $matcher = edgeFacilityMatcher(['not an entry', $entry, ['id' => 'e-good', 'slug' => 'good', 'title' => 'Good', 'blueprint' => 'building']]);

    expect($matcher->map([edgeFacilityCategory('x', $name), edgeFacilityCategory('good', 'Good')]))->toBe([
        'data' => ['facility' => 'e-good'],
        'unreadable' => ["building 'x' ({$name}) has no facilities entry"],
        'notes' => [],
    ]);
})->with([
    'no string id' => [['id' => null, 'slug' => 'y', 'title' => 'Named', 'blueprint' => 'building'], 'Named'],
    'no string slug' => [['id' => 'e-9', 'slug' => null, 'title' => 'Named', 'blueprint' => 'building'], 'Named'],
    'another blueprint' => [['id' => 'e-9', 'slug' => 'y', 'title' => 'Named', 'blueprint' => 'parking_facility'], 'Named'],
    'a blueprint that is not a string' => [['id' => 'e-9', 'slug' => 'y', 'title' => 'Named', 'blueprint' => true], 'Named'],
    'no title' => [['id' => 'e-9', 'slug' => 'y', 'blueprint' => 'building'], ''],
    'an empty title' => [['id' => 'e-9', 'slug' => 'y', 'title' => '', 'blueprint' => 'building'], ''],
    'a blank title' => [['id' => 'e-9', 'slug' => 'y', 'title' => '  ', 'blueprint' => 'building'], ''],
]);

it('straightens every curly quote, decodes entities and trims, on both sides', function (string $name): void {
    expect(edgeFacilityMatcher([['id' => 'e-1', 'slug' => 'y', 'title' => "'A' \"B\" O'Neal & Sons", 'blueprint' => 'building']])->map([edgeFacilityCategory('x', $name)])['data'])
        ->toBe(['facility' => 'e-1']);
})->with([
    'curly quotes' => ["\u{2018}A\u{2019} \u{201C}B\u{201D} O'Neal & Sons"],
    'entities' => ['&#039;A&#039; &quot;B&quot; O&apos;Neal &amp; Sons'],
    'padding' => ["  'A' \"B\" O'Neal & Sons  "],
]);
