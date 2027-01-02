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

    expect(new LocationFieldMapper()->map(['location_map' => $map])['data'])->toBe(['map' => ['lat' => 34.7468996, 'lng' => -92.3183232, 'zoom' => 16]]);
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

it('writes a partial address with its preset, and the default state where no state row is stored (#1398)', function (): void {
    expect(new LocationFieldMapper()->map(['location_city' => 'Conway'])['data'])
        ->toBe(['address' => ['city' => 'Conway', 'state_province_region_american' => 'AR', 'preset' => 'american']]);
});

it('keeps a stored state row as it is, a blank one included (#1398)', function (string $stored, array $state): void {
    expect(new LocationFieldMapper()->map(['location_city' => 'Conway', 'location_state' => $stored])['data'])
        ->toBe(['address' => ['city' => 'Conway', ...$state, 'preset' => 'american']]);
})->with([
    'another state' => ['TX', ['state_province_region_american' => 'TX']],
    'blank' => ['', []],
]);

it('writes no address when only the default state would be in it (#1398)', function (): void {
    expect(new LocationFieldMapper()->map(['location_address_1' => '', 'location_city' => ' '])['data'])->toBe([]);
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

// Each table row is pinned by name, so a row dropped or renamed fails here rather than leaving a field unmapped
it('maps every switch to its handle', function (): void {
    $result = new LocationFieldMapper()->map([
        'location_prepend_the' => '1',
        'location_hidden' => '1',
        'location_address_override_parent' => '1',
        'location_address_override_parent_street' => '1',
        'location_address_override_parent_facility' => '1',
        'location_address_override_parent_unit' => '1',
        'location_address_override_parent_map' => '1',
        'location_building_query' => '1',
        'location_parking_override_parent' => '1',
        'location_prescription_query' => '1',
        'location_appointments_query' => '1',
        'location_ac_appointments_query' => '1',
        'location_clinic_phone_query' => '1',
        'location_appointment_phone_query' => '1',
        'location_image_override_parent' => '1',
        'location_image_override_parent_featured' => '1',
        'location_image_override_parent_wayfinding' => '1',
        'location_image_override_parent_gallery' => '1',
        'location_hours_group_location_hours_variable' => '1',
        'location_hours_group_location_telemed_query' => '1',
        'location_scheduling_query' => '1',
        'location_closing' => '1',
        'location_closing_telemed' => '1',
        'location_schema_gmb_query' => '1',
        'location_gmb_exclude' => '1',
        'location_gmb_exclude_providers' => '1',
        'location_gmb_prefix' => '1',
        'location_npi_query' => '1',
    ]);

    expect($result['data'])->toBe([
        'prepend_the' => true,
        'hidden_query' => true,
        'parent_address_override_query' => true,
        'parent_address_override_street_query' => true,
        'parent_address_override_facility_query' => true,
        'parent_address_override_unit_query' => true,
        'parent_address_override_map_query' => true,
        'facility_query' => true,
        'parent_parking_override_query' => true,
        'prescription_query' => true,
        'appointments_schedule_query' => true,
        'ac_appointments_query' => true,
        'phone_appointment_query' => true,
        'phone_appointment_return_query' => true,
        'image_parent_override_query' => true,
        'featured_image_parent_override_query' => true,
        'wayfinding_image_parent_override_query' => true,
        'gallery_image_parent_override_query' => true,
        'hours_variable_query' => true,
        'telemed_query' => true,
        'mychart_scheduling_query' => true,
        'closing_query' => true,
        'closing_telemed_available_query' => true,
        'google_business_profile_query' => true,
        'google_business_profile_exclude_query' => true,
        'google_business_profile_exclude_providers_query' => true,
        'google_business_profile_prefix_query' => true,
        'npi_query' => true,
    ])->and($result['unreadable'])->toBe([]);
});

it('maps every text to its handle, trimmed', function (): void {
    $result = new LocationFieldMapper()->map([
        'location_suite' => ' location_suite ',
        'location_short_desc' => ' location_short_desc ',
        'location_youtube_link' => ' location_youtube_link ',
        'location_scheduling_title_general' => ' location_scheduling_title_general ',
        'location_scheduling_intro_general' => ' location_scheduling_intro_general ',
        'location_web_name' => ' location_web_name ',
        'location_alert_heading' => ' location_alert_heading ',
        'location_va_station_id' => ' location_va_station_id ',
        'location_hospital_aha_id' => ' location_hospital_aha_id ',
        'location_hospital_aha_name' => ' location_hospital_aha_name ',
        'location_hospital_ccn_id' => ' location_hospital_ccn_id ',
        'location_hospital_ccn_name' => ' location_hospital_ccn_name ',
    ]);

    expect($result['data'])->toBe([
        'suite' => 'location_suite',
        'short_desc' => 'location_short_desc',
        'video_url' => 'location_youtube_link',
        'mychart_scheduling_title_general' => 'location_scheduling_title_general',
        'mychart_scheduling_intro_general' => 'location_scheduling_intro_general',
        'external_website_label' => 'location_web_name',
        'alert_heading' => 'location_alert_heading',
        'va_substation_id' => 'location_va_station_id',
        'ahaid' => 'location_hospital_aha_id',
        'hospital_aha_name' => 'location_hospital_aha_name',
        'hospital_ccn_id' => 'location_hospital_ccn_id',
        'hospital_ccn_name' => 'location_hospital_ccn_name',
    ]);
});

it('returns every rich text value under its Bard handle, trimmed', function (): void {
    $result = new LocationFieldMapper()->map([
        'location_parking' => ' <p>location_parking</p> ',
        'location_direction' => ' <p>location_direction</p> ',
        'location_prescription' => ' <p>location_prescription</p> ',
        'location_appointment' => ' <p>location_appointment</p> ',
        'location_appointment_bring' => ' <p>location_appointment_bring</p> ',
        'location_appointment_expect' => ' <p>location_appointment_expect</p> ',
        'location_alert_body' => ' <p>location_alert_body</p> ',
        'location_closing_info' => ' <p>location_closing_info</p> ',
        'location_hours_group_location_hours_variable_info' => ' <p>location_hours_group_location_hours_variable_info</p> ',
        'location_hours_group_location_after_hours' => ' <p>location_hours_group_location_after_hours</p> ',
    ]);

    expect($result['richText'])->toBe([
        'parking_instructions' => '<p>location_parking</p>',
        'directions_from_parking' => '<p>location_direction</p>',
        'prescription' => '<p>location_prescription</p>',
        'setting_up_appointment_info' => '<p>location_appointment</p>',
        'bring_to_appointment_info' => '<p>location_appointment_bring</p>',
        'expect_at_appointment_info' => '<p>location_appointment_expect</p>',
        'alert_body' => '<p>location_alert_body</p>',
        'closing_info' => '<p>location_closing_info</p>',
        'variable_hours_description' => '<p>location_hours_group_location_hours_variable_info</p>',
        'after_hours_description' => '<p>location_hours_group_location_after_hours</p>',
    ])->and($result['data'])->toBe(['parking_instructions_inherit_query' => false, 'directions_from_parking_inherit_query' => false]);
});

it('maps every building floor the facility level offers, trimmed', function (string $floor, string $level): void {
    expect(new LocationFieldMapper()->map(['location_building_floor' => " {$floor} "])['data'])->toBe(['facility_level' => $level]);
})->with([
    'floor 0' => ['0', 'false'],
    'floor B' => ['B', 'B'],
    'floor G' => ['G', 'G'],
    'floor 1' => ['1', '1'],
    'floor 2' => ['2', '2'],
    'floor 3' => ['3', '3'],
    'floor 4' => ['4', '4'],
    'floor 5' => ['5', '5'],
    'floor 6' => ['6', '6'],
    'floor 7' => ['7', '7'],
    'floor 8' => ['8', '8'],
    'floor 9' => ['9', '9'],
    'floor 10' => ['10', '10'],
    'floor 11' => ['11', '11'],
    'floor 12' => ['12', '12'],
    'floor 13' => ['13', '13'],
    'floor 14' => ['14', '14'],
    'floor 15' => ['15', '15'],
    'floor 16' => ['16', '16'],
    'floor 17' => ['17', '17'],
    'floor 18' => ['18', '18'],
    'floor 19' => ['19', '19'],
    'floor 20' => ['20', '20'],
]);

it('accepts every option of each choice', function (string $key, string $handle, string $option): void {
    expect(new LocationFieldMapper()->map([$key => $option])['data'])->toBe([$handle => $option]);
})->with([
    'location_alert_modification nothing' => ['location_alert_modification', 'alert_modification', 'nothing'],
    'location_alert_modification suppress' => ['location_alert_modification', 'alert_modification', 'suppress'],
    'location_alert_modification override' => ['location_alert_modification', 'alert_modification', 'override'],
    'location_alert_modification prepend' => ['location_alert_modification', 'alert_modification', 'prepend'],
    'location_alert_modification append' => ['location_alert_modification', 'alert_modification', 'append'],
    'location_alert_color inherit' => ['location_alert_color', 'alert_color', 'inherit'],
    'location_alert_color alert-success' => ['location_alert_color', 'alert_color', 'alert-success'],
    'location_alert_color alert-danger' => ['location_alert_color', 'alert_color', 'alert-danger'],
    'location_alert_color alert-warning' => ['location_alert_color', 'alert_color', 'alert-warning'],
    'location_alert_color alert-info' => ['location_alert_color', 'alert_color', 'alert-info'],
    'location_prescription_type pharm' => ['location_prescription_type', 'prescription_type', 'pharm'],
    'location_prescription_type clinic' => ['location_prescription_type', 'prescription_type', 'clinic'],
    'location_prescription_type custom' => ['location_prescription_type', 'prescription_type', 'custom'],
    'location_hours_group_location_telemed_patients all' => ['location_hours_group_location_telemed_patients', 'telemed_patients', 'all'],
    'location_hours_group_location_telemed_patients existing' => ['location_hours_group_location_telemed_patients', 'telemed_patients', 'existing'],
    'location_hours_group_location_telemed_patients new' => ['location_hours_group_location_telemed_patients', 'telemed_patients', 'new'],
    'provider_qualification usual_rules' => ['provider_qualification', 'provider_qualification', 'usual_rules'],
    'provider_qualification every_provider' => ['provider_qualification', 'provider_qualification', 'every_provider'],
    'provider_qualification treatment_team' => ['provider_qualification', 'provider_qualification', 'treatment_team'],
]);

/**
 * A class whose unserializing is observable, to show a stored value never builds an object.
 */
final class LocationFieldMapperWakeupProbe
{
    /**
     * Whether any instance was unserialized.
     */
    public static bool $woke = false;

    /**
     * Record that PHP built an instance from a serialized string.
     */
    public function __wakeup(): void
    {
        self::$woke = true;
    }

    /**
     * Whether PHP has built an instance from a serialized string since the flag was cleared.
     *
     * @return bool True once an instance woke
     */
    public static function woke(): bool
    {
        return self::$woke;
    }
}

it('builds no object from a serialized map or link, even of a class that exists', function (string $key, string $value): void {
    LocationFieldMapperWakeupProbe::$woke = false;

    new LocationFieldMapper()->map([$key => $value]);

    expect(LocationFieldMapperWakeupProbe::woke())->toBeFalse();
})->with([
    'a map' => ['location_map', serialize(['lat' => new LocationFieldMapperWakeupProbe, 'lng' => '-92.3'])],
    'a link' => ['location_url', serialize(['title' => '', 'url' => new LocationFieldMapperWakeupProbe])],
]);

it('reads a serialized map with whitespace around it', function (): void {
    $map = ' '.serialize(['lat' => '34.7', 'lng' => '-92.3']).' ';

    expect(new LocationFieldMapper()->map(['location_map' => $map])['data'])->toBe(['map' => ['lat' => 34.7, 'lng' => -92.3]]);
});

it('trims the URL of a serialized link', function (): void {
    $link = serialize(['title' => '', 'url' => ' https://example.org/b ', 'target' => '']);

    expect(new LocationFieldMapper()->map(['location_url' => $link])['data'])->toBe(['external_website_url' => 'https://example.org/b']);
});

it('reports a phone number it cannot convert without the whitespace around it', function (): void {
    expect(new LocationFieldMapper()->map(['location_fax' => ' none '])['unreadable'])
        ->toBe(["location_fax: 'none' is not a U.S. phone number"]);
});

it('reads a parking override with whitespace around it', function (): void {
    expect(new LocationFieldMapper()->map(['location_parking_override_parent_parking' => ' 0 '])['data'])
        ->toBe(['parking_instructions_inherit_query' => true]);
});

it('checks a date against its own year, so a leap day stands only in a leap year', function (): void {
    $mapper = new LocationFieldMapper;

    expect($mapper->map(['location_closing_date' => '20240229'])['data'])->toBe(['closing_date' => '2024-02-29'])
        ->and($mapper->map(['location_closing_date' => '20250229'])['unreadable'])->toBe(["location_closing_date: '20250229' is not a date"]);
});

it('lists every field it writes for a location that fills them all, so the creator can write the empty ones (#1190)', function (): void {
    $meta = [
        ...array_fill_keys(array_keys(LocationFieldMapper::SWITCHES), '1'),
        ...array_fill_keys(array_keys(LocationFieldMapper::TEXTS), 'Text'),
        ...array_fill_keys(array_keys(LocationFieldMapper::PHONES), '501-555-0100'),
        ...array_fill_keys(array_keys(LocationFieldMapper::GBP_ATTRIBUTES), '1'),
        ...array_fill_keys(array_keys(LocationFieldMapper::DATES), '20260105'),
        ...array_fill_keys(array_keys(LocationFieldMapper::ADDRESS), 'Part'),
        ...array_fill_keys(array_keys(LocationFieldMapper::RICH_TEXT), '<p>Body</p>'),
        'location_building_floor' => '3',
        'location_map' => serialize(['lat' => '34.7', 'lng' => '-92.3']),
        'location_url' => serialize(['title' => 'Site', 'url' => 'https://example.test/']),
    ];

    foreach (LocationFieldMapper::PAIRS as $key => [, $yes]) {
        $meta[$key] = $yes;
    }

    foreach (LocationFieldMapper::CHOICES as $key => [, $options]) {
        $meta[$key] = $options[0];
    }

    foreach (LocationFieldMapper::PARKING_INHERIT as [$overrideKey]) {
        $meta[$overrideKey] = '1';
    }

    $mapped = new LocationFieldMapper()->map($meta);

    // Every data key and rich-text handle, and nothing else, is in the list
    $written = [...array_keys($mapped['data']), ...array_keys($mapped['richText'])];
    $fields = LocationFieldMapper::fields();

    sort($written);
    sort($fields);

    expect($written)->toBe($fields)
        ->and($mapped['unreadable'])->toBe([]);
});
