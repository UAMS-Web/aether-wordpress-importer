<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationFacilityMatcher;

/**
 * A matcher over fixed facilities entries.
 *
 * @return LocationFacilityMatcher The matcher
 */
function facilityMatcher(): LocationFacilityMatcher
{
    return new LocationFacilityMatcher(static fn (): array => [
        ['id' => 'e-ed2', 'slug' => 'education-building-ii', 'title' => 'Education Building II', 'blueprint' => 'building'],
        ['id' => 'e-cancer', 'slug' => 'cancer-institute', 'title' => 'Winthrop P. Rockefeller Cancer Institute', 'blueprint' => 'building'],
        ['id' => 'e-village', 'slug' => 'butterfield-trail-village', 'title' => 'Butterfield Trail Village', 'blueprint' => 'building_complex'],
        ['id' => 'e-twin-a', 'slug' => 'twin-a', 'title' => 'Twin', 'blueprint' => 'building'],
        ['id' => 'e-twin-b', 'slug' => 'twin-b', 'title' => 'Twin', 'blueprint' => 'building_division'],
    ]);
}

/**
 * A `building` category as the creator reads it.
 *
 * @param  string  $slug  The term slug
 * @param  string  $name  The term name
 * @return array{taxonomy: string, slug: string, name: string} The category
 */
function buildingCategory(string $slug, string $name): array
{
    return ['taxonomy' => 'building', 'slug' => $slug, 'name' => $name];
}

it('matches a building by slug, then by title', function (): void {
    expect(facilityMatcher()->map([buildingCategory('education-building-ii', 'Ed II')])['data'])->toBe(['facility' => 'e-ed2'])
        ->and(facilityMatcher()->map([buildingCategory('winthrop-p-rockefeller-cancer-institute', 'Winthrop P. Rockefeller Cancer Institute')])['data'])->toBe(['facility' => 'e-cancer']);
});

it('takes neither the no-building term nor another taxonomy for a building', function (): void {
    $region = ['taxonomy' => 'region', 'slug' => 'central', 'name' => 'Central'];
    $building = buildingCategory('education-building-ii', 'Ed II');

    expect(facilityMatcher()->map([buildingCategory('_none', 'None'), $region]))->toBe(['data' => [], 'unreadable' => []])
        ->and(LocationFacilityMatcher::buildings([buildingCategory('_none', 'None'), $region]))->toBe([])
        ->and(LocationFacilityMatcher::buildings([$region, buildingCategory('_none', 'None'), $building]))->toBe([$building]);
});

it('reports a building with no entry, or a title matching more than one', function (): void {
    expect(facilityMatcher()->map([buildingCategory('doctors-building', 'Doctors Building'), buildingCategory('twin', 'Twin')]))->toBe([
        'data' => [],
        'unreadable' => [
            "building 'doctors-building' (Doctors Building) has no facilities entry",
            "building 'twin' (Twin) matches more than one facilities entry by title",
        ],
    ]);
});

it('writes a building complex with no note', function (): void {
    expect(facilityMatcher()->map([buildingCategory('butterfield-trail-village', 'Butterfield Trail Village')]))
        ->toBe(['data' => ['facility' => 'e-village'], 'unreadable' => []]);
});

it('keeps the first of two buildings and reports the second', function (): void {
    expect(facilityMatcher()->map([buildingCategory('education-building-ii', 'Education Building II'), buildingCategory('cancer-institute', 'Cancer')]))->toBe([
        'data' => ['facility' => 'e-ed2'],
        'unreadable' => ["building 'cancer-institute' (Cancer): left out, because facility holds one entry"],
    ]);
});
