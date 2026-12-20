<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\ParkingFacilityMapper;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

/**
 * Reads a Find-a-Doc `parking` term into Parking Facility values (#56).
 *
 * Every case starts from `tests/Fixtures/migration-api/terms/parking.json` and replaces
 * only the `acf.names` members it is about, so the record keeps the shape the API serves.
 *
 * Base class: bare `TestCase` (`tests/Unit`). The mapper is pure.
 *
 * @command  php vendor/bin/pest tests/Unit/ParkingFacilityMapperTest.php
 */

/**
 * The fixture's first parking term, with its `acf.names` view replaced.
 *
 * @param  array<string, mixed>  $names  The `acf.names` members
 * @param  array<string, mixed>  $overrides  Other record members to replace
 * @return array<string, mixed> The record
 */
function parkingMapperTerm(array $names, array $overrides = []): array
{
    return MigrationApiFixtures::record('terms/parking', ['acf' => ['names' => $names]] + $overrides);
}

it('maps every populated value the live terms carry onto its field', function (): void {
    $facility = ParkingFacilityMapper::map(parkingMapperTerm([
        'parking_name' => 'Parking 1',
        'parking_alternatename' => ['schema_alternatename' => [
            ['schema_alternatename_text' => 'Lot 1'],
            ['schema_alternatename_text' => 'P1 &amp; deck'],
        ]],
        'parking_place_subtype' => 'Wikidata_MultistoreyCarPark_Q13218805',
        'parking_streetaddress' => '4301 W Markham St',
        'parking_city' => 'Little Rock',
        'parking_state' => 'AR',
        'parking_zip' => '72205',
        'parking_region' => 5625,
        'parking_map' => ['lat' => 34.75023551138094, 'lng' => -92.32021212577821],
        'parking_google_cid_query' => '1',
        'parking_google_cid' => ['schema_google_cid' => '1234567890'],
        'parking_instructions' => '<p>Enter from Markham.</p>',
        'parking_photo' => false,
    ], ['id' => 7649, 'slug' => 'uams-medical-center-parking-1', 'name' => 'UAMS Medical Center, Parking 1']));

    expect($facility)->toBe([
        'id' => 7649,
        'slug' => 'uams-medical-center-parking-1',
        'title' => 'Parking 1',
        'termName' => 'UAMS Medical Center, Parking 1',
        'regionId' => 5625,
        'instructions' => '<p>Enter from Markham.</p>',
        'photo' => false,
        'values' => [
            'title' => 'Parking 1',
            'name' => 'Parking 1',
            'subtype' => 'Wikidata_MultistoreyCarPark_Q13218805',
            'address' => [
                'preset' => 'american',
                'street_address' => '4301 W Markham St',
                'city' => 'Little Rock',
                'state_province_region' => 'AR',
                'postal_code' => '72205',
            ],
            'alternate_name' => ['Lot 1', 'P1 & deck'],
            'map' => ['lat' => 34.7502355, 'lng' => -92.3202121],
            'google_business_profile_cid_query' => true,
            'google_business_profile_cid' => '1234567890',
        ],
    ]);
});

it('maps the identifiers and the schema rows when a term carries them', function (): void {
    $values = ParkingFacilityMapper::map(parkingMapperTerm([
        'parking_name' => 'Deck',
        'parking_globallocationnumber' => ['schema_globallocationnumber' => '0123456789012'],
        'parking_sameas' => ['schema_sameas' => [['schema_sameas_url' => 'https://example.test/deck']]],
        'parking_additionaltype' => ['schema_additionalType' => [['schema_additionalType_uri' => 'https://www.wikidata.org/wiki/Q13218805']]],
    ]))['values'];

    expect($values['globallocationnumber'])->toBe('0123456789012')
        ->and($values['same_as'])->toBe(['https://example.test/deck'])
        ->and($values['additional_type'])->toBe(['https://www.wikidata.org/wiki/Q13218805']);
});

it('leaves out every value WordPress leaves blank, so a curated one is kept', function (): void {
    $values = ParkingFacilityMapper::map(parkingMapperTerm([
        'parking_name' => 'Deck',
        'parking_city' => '',
        'parking_alternatename' => ['schema_alternatename' => false],
        'parking_sameas' => ['schema_sameas' => false],
        'parking_additionaltype' => ['schema_additionalType' => false],
        'parking_google_cid' => ['schema_google_cid' => ''],
        'parking_globallocationnumber' => ['schema_globallocationnumber' => ''],
        'parking_map' => ['lat' => '', 'lng' => -92.3],
    ]))['values'];

    expect($values)->toBe(['title' => 'Deck', 'name' => 'Deck']);
});

it('writes the CID switch off when WordPress has it off', function (mixed $stored): void {
    $values = ParkingFacilityMapper::map(parkingMapperTerm(['parking_name' => 'Deck', 'parking_google_cid_query' => $stored]))['values'];

    expect($values['google_business_profile_cid_query'])->toBeFalse();
})->with(['string zero' => '0', 'false' => false, 'integer zero' => 0]);

it('leaves out a CID switch the term never saved, so a curated one is kept', function (mixed $stored): void {
    $values = ParkingFacilityMapper::map(parkingMapperTerm(['parking_name' => 'Deck', 'parking_google_cid_query' => $stored]))['values'];

    expect($values)->not->toHaveKey('google_business_profile_cid_query');
})->with(['null' => null, 'empty' => '']);

it('rounds the coordinates a numeric string carries to the seven places the GPS field stores', function (): void {
    $values = ParkingFacilityMapper::map(parkingMapperTerm([
        'parking_name' => 'Deck',
        'parking_map' => ['lat' => ' 34.739914791404430 ', 'lng' => '-92.37642205294874'],
    ]))['values'];

    expect($values['map'])->toBe(['lat' => 34.7399148, 'lng' => -92.3764221]);
});

it('titles the entry with the term name, then the slug, when parking_name is blank', function (): void {
    expect(ParkingFacilityMapper::map(parkingMapperTerm([], ['name' => 'Kanis Medical Plaza Parking']))['title'])->toBe('Kanis Medical Plaza Parking')
        ->and(ParkingFacilityMapper::map(parkingMapperTerm([], ['name' => '', 'slug' => 'kanis-parking']))['title'])->toBe('kanis-parking');
});

it('reads the region from a one-item list as well as a bare id', function (): void {
    expect(ParkingFacilityMapper::map(parkingMapperTerm(['parking_region' => ['5628']]))['regionId'])->toBe(5628)
        ->and(ParkingFacilityMapper::map(parkingMapperTerm(['parking_region' => false]))['regionId'])->toBeNull();
});

it('flags a term carrying a photo', function (): void {
    expect(ParkingFacilityMapper::map(parkingMapperTerm(['parking_photo' => 812]))['photo'])->toBeTrue();
});

it('reads a term with no acf view as one carrying nothing but its name', function (): void {
    $facility = ParkingFacilityMapper::map(MigrationApiFixtures::record('terms/parking', ['acf' => [], 'name' => 'Deck']));

    expect($facility['values'])->toBe(['title' => 'Deck', 'name' => 'Deck'])
        ->and($facility['regionId'])->toBeNull();
});

it('knows the building-adjacent sentinel, and only it', function (): void {
    expect(ParkingFacilityMapper::isSentinel(['slug' => 'none-building-adjacent-parking']))->toBeTrue()
        ->and(ParkingFacilityMapper::isSentinel(['slug' => 'uams-medical-center-parking-1']))->toBeFalse()
        ->and(ParkingFacilityMapper::isSentinel([]))->toBeFalse();
});

it('reads numbers and padded strings as trimmed text', function (): void {
    $values = ParkingFacilityMapper::map(parkingMapperTerm([
        'parking_name' => 'Deck',
        'parking_city' => '  Little Rock ',
        'parking_zip' => 72205,
        'parking_streetaddress' => 4301.5,
    ]))['values'];

    expect($values['address'])->toBe(['preset' => 'american', 'street_address' => '4301.5', 'city' => 'Little Rock', 'postal_code' => '72205']);
});

it('reads only the rows that are rows and carry text', function (): void {
    $values = ParkingFacilityMapper::map(parkingMapperTerm([
        'parking_name' => 'Deck',
        'parking_alternatename' => ['schema_alternatename' => [
            'not a row',
            ['schema_alternatename_text' => ''],
            ['schema_alternatename_text' => 'Lot 1'],
        ]],
    ]))['values'];

    expect($values['alternate_name'])->toBe(['Lot 1']);
});

it('reads a switch or file value that is set as on, and a blank one as off', function (mixed $stored, bool $on): void {
    expect(ParkingFacilityMapper::map(parkingMapperTerm(['parking_photo' => $stored]))['photo'])->toBe($on);
})->with([
    'true' => [true, true],
    'a file id' => [812, true],
    'a file id as text' => ['812', true],
    'blank' => ['', false],
    'zero' => [0, false],
]);

it('reads a region id only when it is a positive whole number', function (mixed $stored, ?int $id): void {
    expect(ParkingFacilityMapper::map(parkingMapperTerm(['parking_region' => $stored]))['regionId'])->toBe($id);
})->with([
    'one' => [1, 1],
    'one as text' => ['1', 1],
    'zero' => [0, null],
    'digits then letters' => ['5628a', null],
    'letters' => ['abc', null],
]);

it('decodes every entity WordPress escapes a name with, quotes included', function (): void {
    expect(ParkingFacilityMapper::map(parkingMapperTerm(['parking_name' => 'St. Mary&#039;s &amp; &quot;Main&quot;']))['title'])
        ->toBe('St. Mary\'s & "Main"');
});
