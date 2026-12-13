<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationParentOverrides;

/**
 * Every value the override switches govern, as the mappers write them, with an unrelated one.
 *
 * @return array<string, mixed> Mapped values by Statamic handle
 */
function overrideMappedData(): array
{
    return [
        'phone' => '+15015550101',
        'parent_address_override_query' => true,
        'parent_address_override_street_query' => true,
        'parent_address_override_facility_query' => true,
        'parent_address_override_unit_query' => true,
        'parent_address_override_map_query' => true,
        'parent_parking_override_query' => true,
        'address' => ['street_address' => '4301 W. Markham St.', 'preset' => 'american'],
        'regions' => 'central-arkansas',
        'facility_query' => true,
        'facility' => 'education-building-ii',
        'facility_level' => '2',
        'suite' => 'Suite 300',
        'map' => ['lat' => 34.7468996, 'lng' => -92.3183232],
        'parking_instructions_inherit_query' => false,
        'directions_from_parking_inherit_query' => false,
    ];
}

/**
 * The rich text the parking parts govern, with an unrelated one.
 *
 * @return array<string, string> Rich text by Statamic handle
 */
function overrideRichText(): array
{
    return [
        'about' => '<p>About</p>',
        'parking_instructions' => '<p>Park in deck 2.</p>',
        'directions_from_parking' => '<p>Take elevator B.</p>',
    ];
}

/**
 * A child location's meta: its parent, then the given switches.
 *
 * @param  array<string, string>  $switches  The override switches
 * @return array<string, string> The postmeta
 */
function overrideChildMeta(array $switches = []): array
{
    return ['location_parent' => '1', 'location_parent_id' => '201', ...$switches];
}

it('turns every override off for a child whose masters are off, writing no stored address or parking value', function (array $switches): void {
    /** @var array<string, string> $switches */
    $result = new LocationParentOverrides()->apply(overrideChildMeta($switches), overrideMappedData(), overrideRichText());

    expect($result['data'])->toBe([
        'phone' => '+15015550101',
        'parent_address_override_query' => false,
        'parent_parking_override_query' => false,
    ])->and($result['richText'])->toBe(['about' => '<p>About</p>']);
})->with([
    'no switches stored' => [[]],
    'masters off, stale parts on' => [[
        'location_address_override_parent' => '0',
        'location_address_override_parent_street' => '1',
        'location_address_override_parent_facility' => '1',
        'location_address_override_parent_unit' => '1',
        'location_address_override_parent_map' => '1',
        'location_parking_override_parent' => '0',
        'location_parking_override_parent_parking' => '1',
        'location_parking_override_parent_directions' => '1',
    ]],
    'masters unreadable' => [['location_address_override_parent' => 'yes', 'location_parking_override_parent' => ' ']],
]);

it('writes all four address part switches under the master, and only the fields of the parts turned on', function (array $parts, array $kept): void {
    /** @var list<'street'|'facility'|'unit'|'map'> $parts */
    $switches = ['location_address_override_parent' => '1'];

    foreach ($parts as $part) {
        $switches[LocationParentOverrides::ADDRESS_PARTS[$part][0]] = '1';
    }

    $data = new LocationParentOverrides()->apply(overrideChildMeta($switches), overrideMappedData(), [])['data'];
    $address = array_intersect_key($data, array_flip(['address', 'regions', 'facility_query', 'facility', 'facility_level', 'suite', 'map']));

    expect($data['parent_address_override_query'])->toBeTrue()
        ->and($data['parent_address_override_street_query'])->toBe(in_array('street', $parts, true))
        ->and($data['parent_address_override_facility_query'])->toBe(in_array('facility', $parts, true))
        ->and($data['parent_address_override_unit_query'])->toBe(in_array('unit', $parts, true))
        ->and($data['parent_address_override_map_query'])->toBe(in_array('map', $parts, true))
        ->and(array_keys($address))->toBe($kept);
})->with([
    'unit only' => [['unit'], ['facility_level', 'suite']],
    'street only, with its region' => [['street'], ['address', 'regions']],
    'facility only' => [['facility'], ['facility_query', 'facility']],
    'map only' => [['map'], ['map']],
    'every part' => [['street', 'facility', 'unit', 'map'], ['address', 'regions', 'facility_query', 'facility', 'facility_level', 'suite', 'map']],
    'master on, no part' => [[], []],
]);

it('writes a part switch the master leaves blank as off', function (): void {
    $data = new LocationParentOverrides()->apply(
        overrideChildMeta(['location_address_override_parent' => '1', 'location_address_override_parent_unit' => '']),
        [],
        []
    )['data'];

    expect($data)->toBe([
        'parent_address_override_query' => true,
        'parent_address_override_street_query' => false,
        'parent_address_override_facility_query' => false,
        'parent_address_override_unit_query' => false,
        'parent_address_override_map_query' => false,
        'parent_parking_override_query' => false,
    ]);
});

it('imports exactly the parking part a child overrides and inherits the rest', function (array $switches, array $inherit, array $bodies): void {
    /** @var array<string, string> $switches */
    $result = new LocationParentOverrides()->apply(
        overrideChildMeta(['location_parking_override_parent' => '1', ...$switches]),
        overrideMappedData(),
        overrideRichText()
    );

    expect($result['data']['parent_parking_override_query'])->toBeTrue()
        ->and(array_intersect_key($result['data'], array_flip(['parking_facility_inherit_query', 'parking_instructions_inherit_query', 'directions_from_parking_inherit_query'])))->toBe($inherit)
        ->and(array_keys($result['richText']))->toBe(['about', ...$bodies]);
})->with([
    'parking only' => [
        ['location_parking_override_parent_parking' => '1', 'location_parking_override_parent_directions' => '0'],
        ['parking_instructions_inherit_query' => false, 'directions_from_parking_inherit_query' => true, 'parking_facility_inherit_query' => false],
        ['parking_instructions'],
    ],
    'directions only' => [
        ['location_parking_override_parent_directions' => '1'],
        ['parking_instructions_inherit_query' => true, 'directions_from_parking_inherit_query' => false, 'parking_facility_inherit_query' => true],
        ['directions_from_parking'],
    ],
    'both' => [
        ['location_parking_override_parent_parking' => '1', 'location_parking_override_parent_directions' => '1'],
        ['parking_instructions_inherit_query' => false, 'directions_from_parking_inherit_query' => false, 'parking_facility_inherit_query' => false],
        ['parking_instructions', 'directions_from_parking'],
    ],
    'master on, no part' => [
        [],
        ['parking_instructions_inherit_query' => true, 'directions_from_parking_inherit_query' => true, 'parking_facility_inherit_query' => true],
        [],
    ],
]);

it('keeps a top-level location\'s address and parking as mapped and writes no override switch', function (array $meta): void {
    /** @var array<string, string> $meta */
    $result = new LocationParentOverrides()->apply($meta, overrideMappedData(), overrideRichText());
    $expected = overrideMappedData();

    foreach (['parent_address_override_query', 'parent_address_override_street_query', 'parent_address_override_facility_query', 'parent_address_override_unit_query', 'parent_address_override_map_query', 'parent_parking_override_query'] as $handle) {
        unset($expected[$handle]);
    }

    expect($result['data'])->toBe($expected)
        ->and($result['richText'])->toBe(overrideRichText());
})->with([
    'no parent switch' => [[]],
    'parent switch off with a stale parent id' => [['location_parent' => '0', 'location_parent_id' => '201']],
    'parent switch on with no parent id' => [['location_parent' => '1', 'location_parent_id' => ' ']],
    'parent switch on with a parent id that is not a post id' => [['location_parent' => '1', 'location_parent_id' => 'main-clinic']],
]);

it('reads a child from a parent switch with a post id', function (array $meta, bool $child): void {
    /** @var array<string, string> $meta */
    expect(LocationParentOverrides::isChild($meta))->toBe($child);
})->with([
    'child' => [['location_parent' => '1', 'location_parent_id' => '201'], true],
    'child, padded id' => [['location_parent' => '1', 'location_parent_id' => ' 201 '], true],
    'switch off' => [['location_parent' => '0', 'location_parent_id' => '201'], false],
    'switch padded' => [['location_parent' => ' 1', 'location_parent_id' => '201'], false],
    'no id' => [['location_parent' => '1'], false],
]);

it('reads a switch padded with whitespace by its value', function (): void {
    $data = new LocationParentOverrides()->apply(
        overrideChildMeta(['location_address_override_parent' => ' 1 ', 'location_address_override_parent_unit' => "1\n", 'location_parking_override_parent' => ' 0']),
        [],
        []
    )['data'];

    expect($data['parent_address_override_query'])->toBeTrue()
        ->and($data['parent_address_override_unit_query'])->toBeTrue()
        ->and($data['parent_address_override_street_query'])->toBeFalse()
        ->and($data['parent_parking_override_query'])->toBeFalse();
});
