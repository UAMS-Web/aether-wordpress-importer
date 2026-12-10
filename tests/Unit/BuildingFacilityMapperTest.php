<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\BuildingFacilityMapper;

/**
 * How a Find-a-Doc `building` term record maps to the building it describes (#55).
 *
 * Base class: bare `TestCase` (`tests/Unit`). The mapper reads arrays and nothing else.
 *
 * @command  php vendor/bin/pest tests/Unit/BuildingFacilityMapperTest.php
 */

/**
 * A building term record with the given `acf.names` view.
 *
 * @param  array<string, mixed>  $names  The `acf.names` members
 * @param  array<string, mixed>  $term  Members of the record to set
 * @return array<string, mixed> The record
 */
function bfmTerm(array $names, array $term = []): array
{
    return ['id' => 4, 'slug' => 'tower', 'name' => 'Tower', 'parent' => 0, 'acf' => ['names' => $names], ...$term];
}

it('titles the building with its facility name, then the term name, then the slug', function (): void {
    expect(BuildingFacilityMapper::map(bfmTerm(['facility_name' => 'North Tower &amp; Annex']))['title'])->toBe('North Tower & Annex')
        ->and(BuildingFacilityMapper::map(bfmTerm([]))['title'])->toBe('Tower')
        ->and(BuildingFacilityMapper::map(bfmTerm([], ['name' => '']))['title'])->toBe('tower');
});

it('reads no values from an acf view with no names group', function (): void {
    $building = BuildingFacilityMapper::map(['id' => 4, 'slug' => 'tower', 'name' => 'Tower', 'acf' => ['other' => ['facility_name' => 'Elsewhere']]]);

    expect($building['values'])->toBe(['title' => 'Tower', 'name' => 'Tower']);
});

it('writes a saved switch either way, and leaves out an unsaved one', function (): void {
    $saved = BuildingFacilityMapper::map(bfmTerm(['facility_google_cid_query' => '0', 'facility_brandorg_query' => '1']))['values'];
    $grouped = BuildingFacilityMapper::map(bfmTerm(['facility_brandorg_query' => ['schema_brandorg_query' => '1']]))['values'];
    $unsaved = BuildingFacilityMapper::map(bfmTerm(['facility_google_cid_query' => '', 'facility_brandorg_query' => '']))['values'];

    expect($saved['google_business_profile_cid_query'] ?? null)->toBeFalse()
        ->and($saved['brand_organization_query'] ?? null)->toBeTrue()
        ->and($grouped['brand_organization_query'] ?? null)->toBeTrue()
        ->and($unsaved)->not->toHaveKey('google_business_profile_cid_query')
        ->and($unsaved)->not->toHaveKey('brand_organization_query');
});

it('writes the sameAs and additionalType rows only when there are any', function (): void {
    $rows = BuildingFacilityMapper::map(bfmTerm([
        'facility_sameas' => ['schema_sameas' => [['schema_sameas_url' => 'https://example.test/tower']]],
        'facility_additionaltype' => ['schema_additionalType' => [['schema_additionalType_uri' => 'https://www.wikidata.org/wiki/Q41176']]],
    ]))['values'];
    $none = BuildingFacilityMapper::map(bfmTerm(['facility_sameas' => ['schema_sameas' => []]]))['values'];

    expect($rows['same_as'] ?? null)->toBe(['https://example.test/tower'])
        ->and($rows['additional_type'] ?? null)->toBe(['https://www.wikidata.org/wiki/Q41176'])
        ->and($none)->not->toHaveKey('same_as')
        ->and($none)->not->toHaveKey('additional_type');
});

it('reads the first region and the first parking term of a list', function (): void {
    $listed = BuildingFacilityMapper::map(bfmTerm(['facility_region' => [5629, 5625], 'facility_parking' => [7800, 7900]]));
    $bare = BuildingFacilityMapper::map(bfmTerm(['facility_region' => 5625, 'facility_parking' => '7900']));

    expect([$listed['regionId'], $listed['parkingId']])->toBe([5629, 7800])
        ->and([$bare['regionId'], $bare['parkingId']])->toBe([5625, 7900]);
});
