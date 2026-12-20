<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationRegularHoursMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationSpecialHoursMapper;

/**
 * A special-hours mapper whose ids count up and whose import day is fixed.
 *
 * @param  string  $today  The import day
 * @return LocationSpecialHoursMapper The mapper
 */
function specialHoursMapper(string $today = '2026-12-09'): LocationSpecialHoursMapper
{
    $ids = 0;
    $rowId = static function () use (&$ids): string {
        return 'id'.++$ids;
    };

    return new LocationSpecialHoursMapper(new LocationRegularHoursMapper($rowId), $rowId, new DateTimeImmutable($today));
}

/**
 * Modified-hours meta for one range and one group of rows.
 *
 * @param  array<string, string>  $range  Overrides for the range keys, without the shared prefix
 * @param  list<array{0: string, 1: string, 2?: string, 3?: string}>  $rows  Day, closed, open and close per row
 * @param  array<string, string>  $group  Overrides for the group keys, after `_group_0_location_modified_hours`
 * @return array<string, string> The postmeta
 */
function modifiedHours(array $range = [], array $rows = [], array $group = []): array
{
    $prefix = 'location_hours_group_location_modified_hours';
    $meta = [
        $prefix => '1',
        "{$prefix}_start_date" => '20261224',
        "{$prefix}_end" => '1',
        "{$prefix}_end_date" => '20261226',
        "{$prefix}_reason" => '<p>Closed for the holiday.</p>',
        "{$prefix}_group" => '1',
    ];

    foreach ($range as $key => $value) {
        $meta[$prefix.$key] = $value;
    }

    $key = "{$prefix}_group_0_location_modified_hours";
    $meta["{$key}_title"] = 'Christmas Hours';
    $meta["{$key}_24_7"] = '0';
    $meta["{$key}_times"] = (string) count($rows);

    foreach ($rows as $i => $row) {
        $meta["{$key}_times_{$i}_location_modified_hours_day"] = $row[0];
        $meta["{$key}_times_{$i}_location_modified_hours_closed"] = $row[1];
        $meta["{$key}_times_{$i}_location_modified_hours_open"] = $row[2] ?? '';
        $meta["{$key}_times_{$i}_location_modified_hours_close"] = $row[3] ?? '';
    }

    foreach ($group as $suffix => $value) {
        $meta[$key.$suffix] = $value;
    }

    return $meta;
}

it('maps a current range to a temporary change with its rules and description', function (): void {
    $result = specialHoursMapper()->map(modifiedHours(rows: [
        ['Thursday', '1'],
        ['Friday', '0', '09:00:00', '12:00:00'],
    ]));

    expect($result['sets'])->toBe([[
        'id' => 'id4',
        'type' => 'temporary_change',
        'enabled' => true,
        'title' => 'Christmas Hours',
        'valid_from' => '2026-12-24',
        'valid_through' => '2026-12-26',
        'rules' => [
            ['id' => 'id1', 'type' => 'custom', 'enabled' => true, 'days' => ['thursday'], 'service_mode' => 'in_person', 'status' => 'closed'],
            [
                'id' => 'id2', 'type' => 'custom', 'enabled' => true, 'days' => ['friday'], 'service_mode' => 'in_person', 'status' => 'open',
                'time_span' => [['id' => 'id3', 'type' => 'new_set', 'enabled' => true, 'open' => '09:00', 'close' => '12:00']],
            ],
        ],
    ]])->and($result['descriptions'])->toBe([0 => '<p>Closed for the holiday.</p>'])
        ->and($result['unreadable'])->toBe([])
        ->and($result['notes'])->toBe([]);
});

it('leaves out and reports a range that ended before the import', function (): void {
    $result = specialHoursMapper()->map(modifiedHours(['_start_date' => '20201126', '_end_date' => '20201128'], [['Thursday', '1']]));

    expect($result['sets'])->toBe([])
        ->and($result['unreadable'])->toBe(['modified hours: the range 2020-11-26 to 2020-11-28 ended before the import'])
        ->and($result['notes'])->toBe([]);
});

it('keeps a range ending on the import day', function (): void {
    expect(specialHoursMapper('2026-12-26')->map(modifiedHours(rows: [['Friday', '1']]))['sets'])->toHaveCount(1);
});

it('imports a range far past its start as written, and notes it', function (): void {
    $result = specialHoursMapper()->map(modifiedHours(['_start_date' => '20230703', '_end_date' => '21230703'], [['Monday', '1']]));

    expect($result['sets'][0]['valid_through'] ?? null)->toBe('2123-07-03')
        ->and($result['notes'])->toBe(['modified hours: the range 2023-07-03 to 2123-07-03 ends more than ten years after it starts; imported as written, and the end year may be mistyped']);
});

it('keeps a range with no end date open-ended', function (): void {
    $result = specialHoursMapper()->map(modifiedHours(['_end' => '0', '_end_date' => '20200101'], [['Monday', '1']]));

    expect($result['sets'][0])->toHaveKey('valid_from')->not->toHaveKey('valid_through');
});

it('prefers the group information over the range reason, and omits an empty title', function (): void {
    $result = specialHoursMapper()->map(modifiedHours(rows: [['Monday', '1']], group: ['_title' => ' ', '_information' => '<p>Group note.</p>']));

    expect($result['sets'][0])->not->toHaveKey('title')
        ->and($result['descriptions'])->toBe([0 => '<p>Group note.</p>']);
});

it('reads nothing when the switch is off', function (): void {
    expect(specialHoursMapper()->map(modifiedHours(['' => '0'], [['Monday', '1']])))
        ->toBe(['sets' => [], 'descriptions' => [], 'unreadable' => [], 'notes' => []]);
});

it('reports a range whose dates are not dates', function (string $key, string $value, string $detail): void {
    $result = specialHoursMapper()->map(modifiedHours([$key => $value], [['Monday', '1']]));

    expect($result['sets'])->toBe([])->and($result['unreadable'])->toBe([$detail]);
})->with([
    'start' => ['_start_date', 'soon', "modified hours: start date 'soon' is not a date"],
    'end' => ['_end_date', '20261340', "modified hours: end date '20261340' is not a date"],
]);

it('reports an unreadable row in a group', function (): void {
    expect(specialHoursMapper()->map(modifiedHours(rows: [['Mon - Fri', '1']]))['unreadable'])
        ->toBe(["modified hours group 0 row 0: day 'Mon - Fri' is not a weekday"]);
});

it('reports a current range that carries no groups of hours', function (): void {
    $result = specialHoursMapper()->map(modifiedHours(['_end' => '0', '_group' => '']));

    expect($result['sets'])->toBe([])
        ->and($result['unreadable'])->toBe(['modified hours: the range from 2026-12-24 carries no groups of hours']);
});

it('rejects a modified-hours range that ends before it starts', function (): void {
    $result = specialHoursMapper()->map(modifiedHours(
        ['_start_date' => '20261226', '_end_date' => '20261224'],
        [['Friday', '1']]
    ));

    expect($result['sets'])->toBe([])
        ->and($result['unreadable'])->toBe(['modified hours: the range ends on 2026-12-24 before it starts on 2026-12-26']);
});

it('leaves out a blank hours group and reports it without consuming a description position', function (): void {
    $prefix = 'location_hours_group_location_modified_hours';
    $result = specialHoursMapper()->map([
        ...modifiedHours(['_group' => '2', '_reason' => ''], group: ['_title' => ' ']),
        "{$prefix}_group_1_location_modified_hours_times" => '1',
        "{$prefix}_group_1_location_modified_hours_times_0_location_modified_hours_day" => 'Friday',
        "{$prefix}_group_1_location_modified_hours_times_0_location_modified_hours_closed" => '1',
        "{$prefix}_group_1_location_modified_hours_information" => '<p>Closed on Friday.</p>',
    ]);

    expect($result['sets'])->toHaveCount(1)
        ->and($result['sets'][0]['rules'])->not->toBeEmpty()
        ->and($result['descriptions'])->toBe([0 => '<p>Closed on Friday.</p>'])
        ->and($result['unreadable'])->toBe(['modified hours group 0: no hours or notice text']);
});

it('uses the Arkansas calendar day when UTC has already moved to tomorrow', function (): void {
    $meta = modifiedHours(['_start_date' => '20261209', '_end_date' => '20261209'], [['Wednesday', '1']]);

    CarbonImmutable::withTestNow(new DateTimeImmutable('2026-12-10 00:30:00 UTC'), static function () use ($meta): void {
        $result = (new LocationSpecialHoursMapper)->map($meta);
        expect($result['sets'])->toHaveCount(1)->and($result['unreadable'])->toBe([]);
    });

    CarbonImmutable::withTestNow(new DateTimeImmutable('2026-12-10 06:00:00 UTC'), static function () use ($meta): void {
        $result = (new LocationSpecialHoursMapper)->map($meta);
        expect($result['sets'])->toBe([])
            ->and($result['unreadable'])->toBe(['modified hours: the range 2026-12-09 to 2026-12-09 ended before the import']);
    });
});

/** @return array<string, string> WordPress's flat telemedicine modified-hours fields. */
function modifiedTelemedicineHours(string $available = '1'): array
{
    $prefix = 'location_hours_group_location_telemed_modified_hours';

    return [
        LocationRegularHoursMapper::TELEMEDICINE_QUERY => $available,
        "{$prefix}_query" => '1',
        "{$prefix}_start_date" => '20261218',
        "{$prefix}_end" => '1',
        "{$prefix}_end_date" => '20261220',
        "{$prefix}_reason" => '<p>Telemedicine maintenance.</p>',
        "{$prefix}_times" => '1',
        "{$prefix}_times_0_location_telemed_modified_hours_day" => 'Friday',
        "{$prefix}_times_0_location_telemed_modified_hours_closed" => '1',
    ];
}

it('imports telemedicine-only modified hours using the WordPress fields and the remote service mode', function (): void {
    $result = specialHoursMapper()->map(modifiedTelemedicineHours());

    expect($result['sets'])->toBe([[
        'id' => LocationSpecialHoursMapper::TELEMEDICINE_SET_ID,
        'type' => 'temporary_change',
        'enabled' => true,
        'valid_from' => '2026-12-18',
        'valid_through' => '2026-12-20',
        'rules' => [['id' => 'id1', 'type' => 'custom', 'enabled' => true, 'days' => ['friday'], 'service_mode' => 'telemedicine', 'status' => 'closed']],
    ]])->and($result['descriptions'])->toBe([0 => '<p>Telemedicine maintenance.</p>'])
        ->and($result['unreadable'])->toBe([]);
});

it('keeps in-person and telemedicine changes in separate date windows', function (): void {
    $result = specialHoursMapper()->map([
        ...modifiedHours(['_reason' => ''], [['Thursday', '1']]),
        ...modifiedTelemedicineHours(),
    ]);

    expect(\array_column($result['sets'], 'valid_from'))->toBe(['2026-12-24', '2026-12-18'])
        ->and($result['descriptions'])->toBe([1 => '<p>Telemedicine maintenance.</p>']);
});

it('ignores stale modified telemedicine hours when the location no longer offers telemedicine', function (): void {
    expect(specialHoursMapper()->map(modifiedTelemedicineHours('0')))
        ->toBe(['sets' => [], 'descriptions' => [], 'unreadable' => [], 'notes' => []]);
});

it('imports a dated telemedicine notice without inferring any hours', function (): void {
    $prefix = 'location_hours_group_location_telemed_modified_hours';
    $result = specialHoursMapper()->map([
        ...modifiedTelemedicineHours(),
        "{$prefix}_times" => '0',
    ]);

    expect($result['sets'])->toBe([[
        'id' => LocationSpecialHoursMapper::TELEMEDICINE_SET_ID,
        'type' => 'temporary_change',
        'enabled' => true,
        'title' => 'Schedule update',
        'telemedicine_note_only' => true,
        'valid_from' => '2026-12-18',
        'valid_through' => '2026-12-20',
    ]])->and($result['descriptions'])->toBe([0 => '<p>Telemedicine maintenance.</p>'])
        ->and($result['unreadable'])->toBe([])
        ->and($result['notes'])->toBe([]);
});

it('does not import a telemedicine notice with empty hours and no visible text', function (string $reason): void {
    $prefix = 'location_hours_group_location_telemed_modified_hours';
    $result = specialHoursMapper()->map([
        ...modifiedTelemedicineHours(),
        "{$prefix}_times" => '0',
        "{$prefix}_reason" => $reason,
        "{$prefix}_end_date" => '21261220',
    ]);

    expect($result['sets'])->toBe([])
        ->and($result['descriptions'])->toBe([])
        ->and($result['unreadable'])->toBe(['telemedicine modified hours: no hours or notice text'])
        ->and($result['notes'])->toBe([]);
})->with(['', '<p>&nbsp;<br></p>']);

it('imports no in-person change where the in-person hours vary', function (): void {
    $result = specialHoursMapper()->map([
        ...modifiedHours(rows: [['Monday', '1']]),
        LocationRegularHoursMapper::IN_PERSON_VARIABLE => '1',
    ]);

    expect($result)->toBe(['sets' => [], 'descriptions' => [], 'unreadable' => [], 'notes' => []]);
});

it('imports the in-person change where the hours are marked as not varying', function (): void {
    $result = specialHoursMapper()->map([
        ...modifiedHours(rows: [['Monday', '1']]),
        LocationRegularHoursMapper::IN_PERSON_VARIABLE => '0',
    ]);

    expect(\array_column($result['sets'], 'valid_from'))->toBe(['2026-12-24']);
});

it('keeps the telemedicine change where the in-person hours vary', function (): void {
    $result = specialHoursMapper()->map([
        ...modifiedHours(rows: [['Thursday', '1']]),
        ...modifiedTelemedicineHours(),
        LocationRegularHoursMapper::IN_PERSON_VARIABLE => '1',
    ]);

    expect(\array_column($result['sets'], 'id'))->toBe([LocationSpecialHoursMapper::TELEMEDICINE_SET_ID]);
});

it('gives each set a random eight-character id by default', function (): void {
    $sets = new LocationSpecialHoursMapper(today: new DateTimeImmutable('2026-12-09'))->map(modifiedHours(rows: [['Monday', '1']]))['sets'];
    $ids = array_column($sets, 'id');

    expect($ids)->toHaveCount(1)
        ->each->toBeString()->toHaveLength(8);
});

it('judges an expired range by the import day it was given', function (): void {
    $range = ['_start_date' => '20981224', '_end_date' => '20981226'];

    expect(specialHoursMapper('2099-01-01')->map(modifiedHours($range, [['Monday', '1']]))['unreadable'])
        ->toBe(['modified hours: the range 2098-12-24 to 2098-12-26 ended before the import']);
});

it('reports a missing start or end date as empty, and a date without the whitespace around it', function (array $range, string $drop, string $detail): void {
    /** @var array<string, string> $range */
    $meta = modifiedHours($range, [['Monday', '1']]);
    unset($meta['location_hours_group_location_modified_hours'.$drop]);

    expect(specialHoursMapper()->map($meta)['unreadable'])->toBe([$detail]);
})->with([
    'no start' => [[], '_start_date', "modified hours: start date '' is not a date"],
    'no end' => [[], '_end_date', "modified hours: end date '' is not a date"],
    'padded start' => [['_start_date' => ' soon '], '_none', "modified hours: start date 'soon' is not a date"],
    'padded end' => [['_end_date' => ' later '], '_none', "modified hours: end date 'later' is not a date"],
]);

it('reads a date with whitespace around it', function (): void {
    $result = specialHoursMapper()->map(modifiedHours(['_start_date' => ' 20261224 ', '_end_date' => ' 20261226 '], [['Monday', '1']]));

    expect($result['sets'][0]['valid_from'] ?? null)->toBe('2026-12-24')
        ->and($result['sets'][0]['valid_through'] ?? null)->toBe('2026-12-26');
});

it('checks the day against its own month and year', function (string $start, ?string $from): void {
    $result = specialHoursMapper('2020-01-01')->map(modifiedHours(['_start_date' => $start, '_end' => '0'], [['Monday', '1']]));

    expect($result['sets'][0]['valid_from'] ?? null)->toBe($from);
})->with([
    'a leap day' => ['20240229', '2024-02-29'],
    'no leap day' => ['20250229', null],
    'a day past its month' => ['20250431', null],
]);

it('trims the range reason and the group information, and reads a missing reason as none', function (): void {
    $prefix = 'location_hours_group_location_modified_hours';
    $reason = specialHoursMapper()->map(modifiedHours(['_reason' => ' <p>Reason.</p> '], [['Monday', '1']]));
    $information = specialHoursMapper()->map(modifiedHours(rows: [['Monday', '1']], group: ['_information' => ' <p>Group.</p> ']));
    $none = modifiedHours(rows: [['Monday', '1']]);
    unset($none["{$prefix}_reason"]);

    expect($reason['descriptions'])->toBe([0 => '<p>Reason.</p>'])
        ->and($information['descriptions'])->toBe([0 => '<p>Group.</p>'])
        ->and(specialHoursMapper()->map($none)['descriptions'])->toBe([]);
});

it('imports an in-person group that carries only a title', function (): void {
    $result = specialHoursMapper()->map(modifiedHours(['_reason' => '']));

    expect($result['sets'])->toBe([[
        'id' => 'id1', 'type' => 'temporary_change', 'enabled' => true, 'title' => 'Christmas Hours',
        'valid_from' => '2026-12-24', 'valid_through' => '2026-12-26', 'rules' => [],
    ]])->and($result['unreadable'])->toBe([]);
});

it('notes a range more than ten years long, and only then', function (string $end, int $notes): void {
    $result = specialHoursMapper()->map(modifiedHours(['_start_date' => '20230703', '_end_date' => $end], [['Monday', '1']]));

    expect($result['notes'])->toHaveCount($notes);
})->with([
    'ten years' => ['20330703', 0],
    'eleven years' => ['20340703', 1],
]);

it('reads an HTML5 entity as the whitespace it stands for in a telemedicine notice', function (): void {
    $prefix = 'location_hours_group_location_telemed_modified_hours';
    $result = specialHoursMapper()->map([
        ...modifiedTelemedicineHours(),
        "{$prefix}_times" => '0',
        "{$prefix}_reason" => '<p>&NewLine;&Tab;</p>',
    ]);

    expect($result['sets'])->toBe([])
        ->and($result['unreadable'])->toBe(['telemedicine modified hours: no hours or notice text']);
});
