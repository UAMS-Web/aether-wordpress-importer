<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationRepeaterMapper;

/**
 * A repeater mapper whose row ids count up.
 *
 * @return LocationRepeaterMapper The mapper
 */
function repeaterMapper(): LocationRepeaterMapper
{
    $ids = 0;

    return new LocationRepeaterMapper(static function () use (&$ids): string {
        return 'id'.++$ids;
    });
}

it('maps each repeater row to a new_set row', function (): void {
    $result = repeaterMapper()->map([
        'location_phone_numbers' => '2',
        'location_phone_numbers_0_location_appointments_text' => 'Billing',
        'location_phone_numbers_0_location_appointments_phone' => '(501) 555-0102',
        'location_phone_numbers_0_location_appointments_additional_text' => 'Weekdays only',
        'location_phone_numbers_1_location_appointments_text' => 'Lab',
        'location_phone_numbers_1_location_appointments_phone' => '(501) 555-0103',
        'location_phone_numbers_1_location_appointments_additional_text' => '',
        'location_npi' => '1',
        'location_npi_0_location_npi_item' => '1234567890',
        'location_epic_dep_ids' => '1',
        'location_epic_dep_ids_0_location_epic_dep_id_item' => '101000123',
        'location_scheduling_options' => '1',
        'location_scheduling_options_0_location_scheduling_title' => 'Schedule online',
        'location_scheduling_options_0_location_scheduling_vt' => '2345',
        'location_scheduling_options_0_location_scheduling_dep' => '101000456',
        'location_scheduling_options_0_location_scheduling_fallback' => '<p>Call us.</p>',
    ]);

    expect($result['data'])->toBe([
        'phone_additional' => [
            ['id' => 'id1', 'type' => 'new_set', 'enabled' => true, 'text' => 'Billing', 'phone' => '+15015550102', 'description' => 'Weekdays only'],
            ['id' => 'id2', 'type' => 'new_set', 'enabled' => true, 'text' => 'Lab', 'phone' => '+15015550103'],
        ],
        'npi' => [['id' => 'id3', 'type' => 'new_set', 'enabled' => true, 'item' => '1234567890']],
        'epic_dep_ids_query' => true,
        'epic_dep_ids' => [['id' => 'id4', 'type' => 'new_set', 'enabled' => true, 'dep' => '101000123']],
        'mychart_scheduling_options' => [[
            'id' => 'id6', 'type' => 'new_set', 'enabled' => true, 'title' => 'Schedule online', 'vt' => '2345',
            'dep' => [['id' => 'id5', 'type' => 'new_set', 'enabled' => true, 'dep' => '101000456']],
        ]],
    ])->and($result['fallbacks'])->toBe([0 => '<p>Call us.</p>'])
        ->and($result['unreadable'])->toBe([]);
});

it('writes every DEP row in source order, as strings, leading zeros kept (#78)', function (): void {
    $map = static function (): array {
        $rows = repeaterMapper()->map([
            'location_epic_dep_ids' => '3',
            'location_epic_dep_ids_0_location_epic_dep_id_item' => '300',
            'location_epic_dep_ids_1_location_epic_dep_id_item' => '0101',
            'location_epic_dep_ids_2_location_epic_dep_id_item' => '200',
        ])['data']['epic_dep_ids'] ?? [];

        return \is_array($rows) ? $rows : [];
    };

    // Mapped again, as an overwriting re-import maps it, the rows are the same three
    expect(array_column($map(), 'dep'))->toBe(['300', '0101', '200'])
        ->and(array_column($map(), 'dep'))->toBe(['300', '0101', '200']);
});

it('skips empty rows and writes nothing for empty repeaters', function (): void {
    expect(repeaterMapper()->map([
        'location_phone_numbers' => '1',
        'location_phone_numbers_0_location_appointments_text' => ' ',
        'location_npi' => '1',
        'location_epic_dep_ids' => '0',
        'location_scheduling_options' => '1',
    ]))->toBe(['data' => [], 'fallbacks' => [], 'unreadable' => []]);
});

it('reports an NPI or DEP id it cannot use, keeping the rest of the row', function (): void {
    $result = repeaterMapper()->map([
        'location_npi' => '1',
        'location_npi_0_location_npi_item' => '12345',
        'location_epic_dep_ids' => '2',
        'location_epic_dep_ids_0_location_epic_dep_id_item' => '101-000',
        'location_epic_dep_ids_1_location_epic_dep_id_item' => '7',
        'location_scheduling_options' => '1',
        'location_scheduling_options_0_location_scheduling_title' => 'Online',
        'location_scheduling_options_0_location_scheduling_dep' => 'abc',
    ]);

    expect($result['data'])->toBe([
        'epic_dep_ids_query' => true,
        'epic_dep_ids' => [['id' => 'id1', 'type' => 'new_set', 'enabled' => true, 'dep' => '7']],
        'mychart_scheduling_options' => [['id' => 'id2', 'type' => 'new_set', 'enabled' => true, 'title' => 'Online']],
    ])->and($result['unreadable'])->toBe([
        "location_npi row 0: '12345' is not a ten-digit NPI",
        "location_epic_dep_ids row 0: DEP id '101-000' is not digits",
        "location_scheduling_options row 0: DEP id 'abc' is not digits",
    ]);
});

it('reports a phone number it cannot convert, keeping the rest of the row', function (): void {
    $result = repeaterMapper()->map([
        'location_phone_numbers' => '1',
        'location_phone_numbers_0_location_appointments_text' => 'Billing',
        'location_phone_numbers_0_location_appointments_phone' => '501-686-8000 ext 12',
    ]);

    expect($result['data'])->toBe([
        'phone_additional' => [['id' => 'id1', 'type' => 'new_set', 'enabled' => true, 'text' => 'Billing']],
    ])->and($result['unreadable'])->toBe([
        "location_phone_numbers row 0: '501-686-8000 ext 12' is not a U.S. phone number",
    ]);
});

it('keeps a scheduling row that carries only a fallback', function (): void {
    $result = repeaterMapper()->map([
        'location_scheduling_options' => '1',
        'location_scheduling_options_0_location_scheduling_fallback' => '<p>Call.</p>',
    ]);

    expect($result['data'])->toBe(['mychart_scheduling_options' => [['id' => 'id1', 'type' => 'new_set', 'enabled' => true]]])
        ->and($result['fallbacks'])->toBe([0 => '<p>Call.</p>']);
});

it('trims every value it reads, and reports a bad number without the whitespace around it', function (): void {
    $result = repeaterMapper()->map([
        'location_phone_numbers' => '1',
        'location_phone_numbers_0_location_appointments_text' => ' Billing ',
        'location_phone_numbers_0_location_appointments_phone' => ' none ',
        'location_phone_numbers_0_location_appointments_additional_text' => ' Weekdays ',
        'location_npi' => '1',
        'location_npi_0_location_npi_item' => ' 1234567890 ',
        'location_epic_dep_ids' => '1',
        'location_epic_dep_ids_0_location_epic_dep_id_item' => ' 101 ',
        'location_scheduling_options' => '1',
        'location_scheduling_options_0_location_scheduling_title' => ' Title ',
        'location_scheduling_options_0_location_scheduling_intro' => ' Intro ',
        'location_scheduling_options_0_location_scheduling_item_title_nested' => ' Item title ',
        'location_scheduling_options_0_location_scheduling_item_intro_nested' => ' Item intro ',
        'location_scheduling_options_0_location_scheduling_vt' => ' 2345 ',
        'location_scheduling_options_0_location_scheduling_ser' => ' 678 ',
        'location_scheduling_options_0_location_scheduling_dep' => ' 456 ',
        'location_scheduling_options_0_location_scheduling_fallback' => ' <p>Call.</p> ',
    ]);

    expect($result['data'])->toBe([
        'phone_additional' => [['id' => 'id1', 'type' => 'new_set', 'enabled' => true, 'text' => 'Billing', 'description' => 'Weekdays']],
        'npi' => [['id' => 'id2', 'type' => 'new_set', 'enabled' => true, 'item' => '1234567890']],
        'epic_dep_ids_query' => true,
        'epic_dep_ids' => [['id' => 'id3', 'type' => 'new_set', 'enabled' => true, 'dep' => '101']],
        'mychart_scheduling_options' => [[
            'id' => 'id5', 'type' => 'new_set', 'enabled' => true,
            'title' => 'Title', 'intro' => 'Intro', 'item_title_nested' => 'Item title', 'item_intro_nested' => 'Item intro',
            'vt' => '2345', 'ser' => '678',
            'dep' => [['id' => 'id4', 'type' => 'new_set', 'enabled' => true, 'dep' => '456']],
        ]],
    ])->and($result['fallbacks'])->toBe([0 => '<p>Call.</p>'])
        ->and($result['unreadable'])->toBe(["location_phone_numbers row 0: 'none' is not a U.S. phone number"]);
});

it('adds no value a row does not carry', function (): void {
    $result = repeaterMapper()->map([
        'location_phone_numbers' => '1',
        'location_phone_numbers_0_location_appointments_phone' => '501-555-0102',
        'location_epic_dep_ids' => '1',
        'location_scheduling_options' => '1',
        'location_scheduling_options_0_location_scheduling_title' => 'Online',
    ]);

    expect($result)->toBe([
        'data' => [
            'phone_additional' => [['id' => 'id1', 'type' => 'new_set', 'enabled' => true, 'phone' => '+15015550102']],
            'mychart_scheduling_options' => [['id' => 'id2', 'type' => 'new_set', 'enabled' => true, 'title' => 'Online']],
        ],
        'fallbacks' => [],
        'unreadable' => [],
    ]);
});

it('goes on to the next scheduling row after an empty one, keying each fallback by its written row', function (): void {
    $result = repeaterMapper()->map([
        'location_scheduling_options' => '3',
        'location_scheduling_options_1_location_scheduling_title' => 'Second',
        'location_scheduling_options_2_location_scheduling_fallback' => '<p>Third.</p>',
    ]);

    expect($result['data'])->toBe(['mychart_scheduling_options' => [
        ['id' => 'id1', 'type' => 'new_set', 'enabled' => true, 'title' => 'Second'],
        ['id' => 'id2', 'type' => 'new_set', 'enabled' => true],
    ]])->and($result['fallbacks'])->toBe([1 => '<p>Third.</p>']);
});

it('gives each row a random eight-character id by default', function (): void {
    $rows = new LocationRepeaterMapper()->map(['location_npi' => '2', 'location_npi_0_location_npi_item' => '1234567890', 'location_npi_1_location_npi_item' => '1234567891'])['data']['npi'];

    $ids = array_column(is_array($rows) ? $rows : [], 'id');

    expect($ids)->toHaveCount(2)
        ->each->toBeString()->toHaveLength(8)
        ->and($ids[0] ?? null)->not->toBe($ids[1] ?? null);
});

it('reads no row for a count of zero, and only the counted rows otherwise', function (string $count, array $items): void {
    $result = repeaterMapper()->map([
        'location_npi' => $count,
        'location_npi_-1_location_npi_item' => '1000000009',
        'location_npi_0_location_npi_item' => '1000000000',
        'location_npi_1_location_npi_item' => '1000000001',
        'location_npi_2_location_npi_item' => '1000000002',
    ]);

    $rows = $result['data']['npi'] ?? [];

    expect(array_column(is_array($rows) ? $rows : [], 'item'))->toBe($items);
})->with([
    'zero' => ['0', []],
    'one' => ['1', ['1000000000']],
    'two' => ['2', ['1000000000', '1000000001']],
]);

it('maps the Press Ganey ids to press_ganey_id rows in their WordPress order, trimmed', function (): void {
    $result = repeaterMapper()->map([
        'location_press_ganey_ids' => '3',
        'location_press_ganey_ids_0_location_press_ganey_id_item' => ' 7730702 ',
        'location_press_ganey_ids_1_location_press_ganey_id_item' => '',
        'location_press_ganey_ids_2_location_press_ganey_id_item' => '1150044',
    ]);

    expect($result)->toBe(['data' => ['press_ganey_id' => [
        ['id' => 'id1', 'type' => 'new_set', 'enabled' => true, 'item' => '7730702'],
        ['id' => 'id2', 'type' => 'new_set', 'enabled' => true, 'item' => '1150044'],
    ]], 'fallbacks' => [], 'unreadable' => []]);
});

it('writes no press_ganey_id when the location holds no Press Ganey id', function (array $meta): void {
    /** @var array<string, string> $meta */
    expect(repeaterMapper()->map($meta))->toBe(['data' => [], 'fallbacks' => [], 'unreadable' => []]);
})->with([
    'no repeater' => [[]],
    'zero rows' => [['location_press_ganey_ids' => '0', 'location_press_ganey_ids_0_location_press_ganey_id_item' => '7730702']],
    'blank row' => [['location_press_ganey_ids' => '1', 'location_press_ganey_ids_0_location_press_ganey_id_item' => '  ']],
    'counted row with no value' => [['location_press_ganey_ids' => '1']],
]);
