<?php

declare(strict_types=1);

/**
 * Tests the edges of how the location brand matcher labels a brand, indexes
 * organizations and compares names (#710).
 *
 * @command  php vendor/bin/pest tests/Unit/Locations/LocationBrandMatcherEdgesTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationBrandMatcher;

/**
 * A matcher over the given organizations.
 *
 * @param  list<mixed>  $organizations  The organizations as the lookup lists them
 * @return LocationBrandMatcher The matcher
 */
function edgeBrandMatcher(array $organizations): LocationBrandMatcher
{
    return new LocationBrandMatcher(static fn (): array => $organizations);
}

it('labels the brand with the first term carrying its slug', function (): void {
    expect(edgeBrandMatcher([])->map(['schema_brandorg' => 'x'], [['slug' => 'x', 'name' => 'First'], ['slug' => 'x', 'name' => 'Second']])['unreadable'])
        ->toBe(["schema_brandorg 'x' (First) is set while schema_brandorg_query is off, so it is not linked"]);
});

it('skips an organization without a string id or slug, and indexes no blank title', function (mixed $organization, string $name): void {
    $matcher = edgeBrandMatcher(['not an organization', $organization, ['id' => 'o-good', 'slug' => 'good', 'title' => 'Good']]);
    $terms = [['slug' => 'x', 'name' => $name]];

    expect($matcher->map(['schema_brandorg_query' => '1', 'schema_brandorg' => 'x'], $terms)['unreadable'])
        ->toBe([$name === '' ? "brand_organization 'x' has no third_party brand organization" : "brand_organization 'x' ({$name}) has no third_party brand organization"])
        ->and($matcher->map(['schema_brandorg_query' => '1', 'schema_brandorg' => 'good'], [])['data'])
        ->toBe(['brand_organization' => 'o-good']);
})->with([
    'no string id' => [['id' => null, 'slug' => 'y', 'title' => 'Named'], 'Named'],
    'no string slug' => [['id' => 'o-9', 'slug' => null, 'title' => 'Named'], 'Named'],
    'no title' => [['id' => 'o-9', 'slug' => 'y'], ''],
    'an empty title' => [['id' => 'o-9', 'slug' => 'y', 'title' => ''], ''],
    'a blank title' => [['id' => 'o-9', 'slug' => 'y', 'title' => '  '], ''],
]);

it('straightens every curly quote, decodes entities and trims, on both sides', function (string $name): void {
    expect(edgeBrandMatcher([['id' => 'o-1', 'slug' => 'y', 'title' => "'A' \"B\" O'Neal & Sons"]])->map(['schema_brandorg_query' => '1', 'schema_brandorg' => 'x'], [['slug' => 'x', 'name' => $name]])['data'])
        ->toBe(['brand_organization' => 'o-1']);
})->with([
    'curly quotes' => ["\u{2018}A\u{2019} \u{201C}B\u{201D} O'Neal & Sons"],
    'entities' => ['&#039;A&#039; &quot;B&quot; O&apos;Neal &amp; Sons'],
    'padding' => ["  'A' \"B\" O'Neal & Sons  "],
]);
