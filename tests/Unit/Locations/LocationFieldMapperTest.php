<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationFieldMapper;

it('maps switches, pairs, texts, choices, dates, the address and the link', function (): void {
    $result = new LocationFieldMapper()->map([
        'location_hidden' => '1',
        'location_prepend_the' => '0',
        'location_closing_length' => 'permanent',
        'location_reopen_known' => 'tbd',
        'location_phone' => ' 501-686-8000 ',
        'location_alert_color' => 'alert-warning',
        'location_hours_group_location_telemed_patients' => 'existing',
        'location_closing_date' => '20260123',
        'location_address_1' => '4301 W. Markham St.',
        'location_city' => 'Little Rock',
        'location_state' => 'AR',
        'location_zip' => '72205',
        'location_url' => serialize(['title' => '', 'url' => 'https://example.org/', 'target' => '_blank']),
        'location_about' => '<p>About</p>',
        'location_prescription' => '<p>Refills here.</p>',
    ]);

    expect($result['data'])->toBe([
        'prepend_the' => false,
        'hidden_query' => true,
        'closing_permanent_query' => true,
        'reopening_date_query' => false,
        'phone' => '+15016868000',
        'alert_color' => 'alert-warning',
        'telemed_patients' => 'existing',
        'closing_date' => '2026-01-23',
        'address' => [
            'street_address' => '4301 W. Markham St.',
            'city' => 'Little Rock',
            'state_province_region_american' => 'AR',
            'postal_code' => '72205',
            'preset' => 'american',
        ],
        'external_website_url' => 'https://example.org/',
    ])->and($result['richText'])->toBe(['prescription' => '<p>Refills here.</p>'])
        ->and($result['unreadable'])->toBe([]);
});

it('stores each phone number in E.164, and reports one it cannot convert', function (): void {
    $result = new LocationFieldMapper()->map([
        'location_phone' => '(501) 686-8000',
        'location_fax' => '1.501.686.8001',
        'location_new_appointments_phone' => '501-686-8002',
        'location_return_appointments_phone' => '501 686 8003',
        'location_ac_appointments_primary' => '5016868004',
        'location_ac_appointments_specialty' => 'call the front desk',
    ]);

    expect($result['data'])->toBe([
        'phone' => '+15016868000',
        'ac_appointments_primary' => '+15016868004',
        'phone_appointment_new' => '+15016868002',
        'phone_appointment_return' => '+15016868003',
        'fax' => '+15016868001',
    ])->and($result['unreadable'])->toBe([
        "location_ac_appointments_specialty: 'call the front desk' is not a U.S. phone number",
    ]);
});

it('maps the building floor to the facility level, a single-story building to its false option', function (string $floor, string $level): void {
    expect(new LocationFieldMapper()->map(['location_building_floor' => $floor])['data'])->toBe(['facility_level' => $level]);
})->with([
    'single story' => ['0', 'false'],
    'basement' => ['B', 'B'],
    'ground' => ['G', 'G'],
    'first' => ['1', '1'],
    'twentieth' => ['20', '20'],
]);

it('maps each Google Business Profile attribute to its radio option', function (string $value, string $option): void {
    $result = new LocationFieldMapper()->map(['has_restroom' => $value, 'location_gmb_wi_fi' => $value, 'location_gmb_offers_home_visits' => $value]);

    expect($result['data'])->toBe([
        'google_business_profile_has_restroom' => $option,
        'google_business_profile_wi_fi' => $option,
        'google_business_profile_offers_home_visits' => $option,
    ])->and($result['unreadable'])->toBe([]);
})->with([
    'not applicable' => ['notapplicable', 'notapplicable'],
    'no' => ['0', 'false'],
    'yes' => [' 1 ', 'true'],
]);

it('maps all twenty attributes, each to the handle with the google_business_profile_ prefix', function (): void {
    expect(LocationFieldMapper::GBP_ATTRIBUTES)->toHaveCount(20)
        ->and(new LocationFieldMapper()->map(array_fill_keys(array_keys(LocationFieldMapper::GBP_ATTRIBUTES), '1'))['data'])
        ->toBe(array_fill_keys(array_values(LocationFieldMapper::GBP_ATTRIBUTES), 'true'))
        ->and(LocationFieldMapper::GBP_ATTRIBUTES['requires_appointments'])->toBe('google_business_profile_requires_appointments')
        ->and(LocationFieldMapper::GBP_ATTRIBUTES['location_gmb_has_hearing_loop'])->toBe('google_business_profile_has_hearing_loop');
});

it('reports an attribute value that is not notapplicable, 0 or 1', function (): void {
    $result = new LocationFieldMapper()->map(['requires_appointments' => 'yes']);

    expect($result['data'])->toBe([])
        ->and($result['unreadable'])->toBe(["requires_appointments: 'yes' is not notapplicable, 0 or 1"]);
});

it('reports a building floor the facility level does not offer', function (): void {
    $result = new LocationFieldMapper()->map(['location_building_floor' => '21']);

    expect($result['data'])->toBe([])
        ->and($result['unreadable'])->toBe(["location_building_floor: '21' is not a floor the facility level offers"]);
});

it('writes the ACF map as the latitude and longitude the GPS field stores', function (): void {
    $map = serialize(['address' => '4301 W Markham St', 'lat' => '34.7468996', 'lng' => -92.3183232, 'zoom' => 16]);

    expect(new LocationFieldMapper()->map(['location_map' => $map])['data'])->toBe(['map' => '34.7468996, -92.3183232']);
});

it('reports a map with no latitude and longitude, and refuses to build an object from it', function (string $map): void {
    $result = new LocationFieldMapper()->map(['location_map' => $map]);

    expect($result['data'])->toBe([])
        ->and($result['unreadable'])->toBe(['location_map: the map holds no latitude and longitude']);
})->with([
    'no longitude' => serialize(['address' => 'Somewhere', 'lat' => '34.7']),
    'not serialized' => '34.7, -92.3',
    'an object' => 'O:8:"stdClass":2:{s:3:"lat";s:4:"34.7";s:3:"lng";s:5:"-92.3";}',
]);

it('writes nothing for empty values, so blueprint defaults apply', function (): void {
    $meta = array_fill_keys([
        ...array_keys(LocationFieldMapper::SWITCHES),
        ...array_keys(LocationFieldMapper::TEXTS),
        ...array_keys(LocationFieldMapper::CHOICES),
        ...array_keys(LocationFieldMapper::PAIRS),
        ...array_keys(LocationFieldMapper::DATES),
        ...array_keys(LocationFieldMapper::ADDRESS),
        ...array_keys(LocationFieldMapper::RICH_TEXT),
        'location_url',
    ], '  ');

    expect(new LocationFieldMapper()->map($meta))->toBe(['data' => [], 'richText' => [], 'unreadable' => []]);
});

it('reports values a field does not accept and leaves them out', function (): void {
    $result = new LocationFieldMapper()->map([
        'location_hidden' => 'yes',
        'location_closing_length' => 'forever',
        'location_alert_color' => 'purple',
        'location_closing_date' => '20260230',
        'location_reopen_date' => 'January 5, 2026',
        'location_url' => serialize(['title' => 'x', 'url' => '']),
    ]);

    expect($result['data'])->toBe([])
        ->and($result['unreadable'])->toBe([
            "location_hidden: 'yes' is not 0 or 1",
            "location_closing_length: 'forever' is not permanent or temporary",
            "location_alert_color: 'purple' is not one of inherit, alert-success, alert-danger, alert-warning, alert-info",
            "location_closing_date: '20260230' is not a date",
            "location_reopen_date: 'January 5, 2026' is not a date",
            'location_url: the stored link carries no URL',
        ]);
});

it('keeps a bare link URL and refuses to build objects from a serialized link', function (): void {
    $mapper = new LocationFieldMapper;

    expect($mapper->map(['location_url' => 'https://example.org/a'])['data'])->toBe(['external_website_url' => 'https://example.org/a'])
        ->and($mapper->map(['location_url' => 'a:1:{s:3:"url";O:8:"stdClass":0:{}}'])['unreadable'])->toBe(['location_url: the stored link carries no URL']);
});

it('writes a partial address with its preset', function (): void {
    expect(new LocationFieldMapper()->map(['location_city' => 'Conway'])['data'])
        ->toBe(['address' => ['city' => 'Conway', 'preset' => 'american']]);
});

it('reads each parking inherit switch from its override, then from whether the location has its own copy', function (): void {
    $mapper = new LocationFieldMapper;
    $inherit = static fn (array $data): array => array_intersect_key($data, LocationFieldMapper::PARKING_INHERIT);

    // The override decides where WordPress saved one, whatever the copy
    expect($inherit($mapper->map(['location_parking_override_parent_parking' => '1'])['data']))
        ->toBe(['parking_instructions_inherit_query' => false])
        ->and($inherit($mapper->map(['location_parking_override_parent_directions' => '0', 'location_direction' => '<p>Turn left.</p>'])['data']))
        ->toBe(['directions_from_parking_inherit_query' => true])
        // Without one, the location's own copy turns inheriting off
        ->and($inherit($mapper->map(['location_parking' => '<p>Garage B.</p>'])['data']))
        ->toBe(['parking_instructions_inherit_query' => false])
        // With neither, nothing is written and the default applies
        ->and($inherit($mapper->map(['location_parking' => ' '])['data']))
        ->toBe([]);
});

it('reports a parking override that is not 0 or 1', function (): void {
    expect(new LocationFieldMapper()->map(['location_parking_override_parent_parking' => 'yes'])['unreadable'])
        ->toBe(["location_parking_override_parent_parking: 'yes' is not 0 or 1"]);
});
