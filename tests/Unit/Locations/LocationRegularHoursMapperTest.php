<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationRegularHoursMapper;

/**
 * Build the postmeta of one weekly repeater.
 *
 * @param  string  $prefix  The repeater's meta key prefix
 * @param  list<array{0: string, 1?: string, 2?: string, 3?: string, 4?: string}>  $rows  Each row as day, open, close, closed, comment
 * @return array<string, string> The flat postmeta
 */
function weeklyRows(string $prefix, array $rows): array
{
    $meta = [$prefix => (string) count($rows)];

    foreach ($rows as $index => $row) {
        $meta["{$prefix}_{$index}_day"] = $row[0];
        $meta["{$prefix}_{$index}_open"] = $row[1] ?? '';
        $meta["{$prefix}_{$index}_close"] = $row[2] ?? '';
        $meta["{$prefix}_{$index}_closed"] = $row[3] ?? '0';
        $meta["{$prefix}_{$index}_comment"] = $row[4] ?? '';
    }

    return $meta;
}

/**
 * Make a mapper whose row ids count up from 1.
 *
 * @return LocationRegularHoursMapper The mapper
 */
function hoursMapper(): LocationRegularHoursMapper
{
    $next = 0;

    return new LocationRegularHoursMapper(static function () use (&$next): string {
        $next++;

        return "id{$next}";
    });
}

/**
 * Strip row ids so rules compare by content.
 *
 * @param  list<array<string, mixed>>  $rules  The mapped rules
 * @return list<array<string, mixed>> The rules without ids
 */
function withoutIds(array $rules): array
{
    return array_map(static function (array $rule): array {
        unset($rule['id']);

        if (isset($rule['time_span']) && is_array($rule['time_span'])) {
            $rule['time_span'] = array_map(static function (mixed $span): mixed {
                if (is_array($span)) {
                    unset($span['id']);
                }

                return $span;
            }, $rule['time_span']);
        }

        return $rule;
    }, $rules);
}

it('groups a standard week into weekday and weekend rules', function (): void {
    $meta = weeklyRows(LocationRegularHoursMapper::IN_PERSON_PREFIX, [
        ['Sunday', '', '', '1'],
        ['Monday', '08:00:00', '17:00:00'],
        ['Tuesday', '08:00:00', '17:00:00'],
        ['Wednesday', '08:00:00', '17:00:00'],
        ['Thursday', '08:00:00', '17:00:00'],
        ['Friday', '08:00:00', '17:00:00'],
        ['Saturday', '', '', '1'],
    ]);

    $result = hoursMapper()->map($meta);

    expect($result['unreadable'])->toBe([])
        ->and(withoutIds($result['rules']))->toBe([
            [
                'type' => 'weekday',
                'enabled' => true,
                'days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'],
                'service_mode' => 'in_person',
                'status' => 'open',
                'time_span' => [['type' => 'new_set', 'enabled' => true, 'open' => '08:00', 'close' => '17:00']],
            ],
            [
                'type' => 'weekend',
                'enabled' => true,
                'days' => ['saturday', 'sunday'],
                'service_mode' => 'in_person',
                'status' => 'closed',
            ],
        ]);
});

it('writes a custom rule for days that match no preset, and keeps comments and split shifts', function (): void {
    $meta = weeklyRows(LocationRegularHoursMapper::IN_PERSON_PREFIX, [
        ['Monday', '07:30:00', '12:00:00', '0', 'By Appointment Only'],
        ['Monday', '13:00:00', '17:00:00'],
        ['Wednesday', '07:30:00', '12:00:00', '0', 'By Appointment Only'],
        ['Wednesday', '13:00:00', '17:00:00'],
        ['Friday', '09:00', '15:00'],
    ]);

    $rules = withoutIds(hoursMapper()->map($meta)['rules']);

    expect($rules)->toBe([
        [
            'type' => 'custom',
            'enabled' => true,
            'days' => ['monday', 'wednesday'],
            'service_mode' => 'in_person',
            'status' => 'open',
            'time_span' => [
                ['type' => 'new_set', 'enabled' => true, 'open' => '07:30', 'close' => '12:00', 'comment' => 'By Appointment Only'],
                ['type' => 'new_set', 'enabled' => true, 'open' => '13:00', 'close' => '17:00'],
            ],
        ],
        [
            'type' => 'custom',
            'enabled' => true,
            'days' => ['friday'],
            'service_mode' => 'in_person',
            'status' => 'open',
            'time_span' => [['type' => 'new_set', 'enabled' => true, 'open' => '09:00', 'close' => '15:00']],
        ],
    ]);
});

it('writes one daily open-24-hours rule when the location is open around the clock', function (): void {
    $meta = [
        LocationRegularHoursMapper::IN_PERSON_ALWAYS_OPEN => '1',
        ...weeklyRows(LocationRegularHoursMapper::IN_PERSON_PREFIX, [['Monday', '08:00:00', '17:00:00']]),
    ];

    expect(withoutIds(hoursMapper()->map($meta)['rules']))->toBe([[
        'type' => 'daily',
        'enabled' => true,
        'days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'],
        'service_mode' => 'in_person',
        'status' => 'open_24h',
    ]]);
});

it('reports and leaves out rows it cannot read, and keeps the rest', function (): void {
    $meta = weeklyRows(LocationRegularHoursMapper::IN_PERSON_PREFIX, [
        ['', '08:00:00', '17:00:00'],
        ['Mon - Fri', '08:00:00', '17:00:00'],
        ['Tuesday', '', '17:00:00'],
        ['Wednesday', '25:00:00', '17:00:00'],
        ['Friday', '08:00:00', '17:00:00'],
    ]);

    $result = hoursMapper()->map($meta);

    expect($result['unreadable'])->toBe([
        "in-person row 0: day '' is not a weekday",
        "in-person row 1: day 'Mon - Fri' is not a weekday",
        'in-person row 2: Tuesday is open without an opening and closing time',
        'in-person row 3: Wednesday is open without an opening and closing time',
    ])->and(array_column($result['rules'], 'days'))->toBe([['friday']]);
});

it('keeps the open hours of a day that also has a closed row, and reports the closed row', function (): void {
    $meta = weeklyRows(LocationRegularHoursMapper::IN_PERSON_PREFIX, [
        ['Thursday', '', '', '1', 'Closed 8:00 am-12:30 pm on the 1st Thursday of Every Month.'],
        ['Thursday', '08:00:00', '17:00:00'],
        ['Sunday', '', '', '1'],
        ['Sunday', '09:00:00', '12:00:00'],
    ]);

    $result = hoursMapper()->map($meta);

    expect(array_map(static fn (array $rule): array => [$rule['days'], $rule['status']], $result['rules']))->toBe([
        [['thursday'], 'open'],
        [['sunday'], 'open'],
    ])->and($result['unreadable'])->toBe([
        "in-person Thursday has open hours and a closed row; kept the open hours, not the closed row's note 'Closed 8:00 am-12:30 pm on the 1st Thursday of Every Month.'",
        'in-person Sunday has open hours and a closed row; kept the open hours',
    ]);
});

it('skips a blank row without reporting it, but reports a row marked closed with no day', function (): void {
    $meta = weeklyRows(LocationRegularHoursMapper::IN_PERSON_PREFIX, [
        [''],
        ['', '', '', '1'],
        ['', '', '', '0', 'note'],
    ]);

    expect(hoursMapper()->map($meta))->toBe(['rules' => [], 'unreadable' => [
        "in-person row 1: day '' is not a weekday",
        "in-person row 2: day '' is not a weekday",
    ]]);
});

it('keeps explicitly listed telemedicine days even when the hours match in person', function (): void {
    $week = [
        ['Monday', '08:00:00', '17:00:00'],
        ['Tuesday', '08:00:00', '17:00:00'],
        ['Saturday', '', '', '1'],
    ];
    $meta = [
        LocationRegularHoursMapper::TELEMEDICINE_QUERY => '1',
        ...weeklyRows(LocationRegularHoursMapper::IN_PERSON_PREFIX, $week),
        ...weeklyRows(LocationRegularHoursMapper::TELEMEDICINE_PREFIX, [
            ['Monday', '08:00:00', '17:00:00'],
            ['Tuesday', '09:00:00', '12:00:00'],
            ['Saturday', '', '', '1'],
            ['Sunday', '', '', '1'],
        ]),
    ];

    $rules = withoutIds(hoursMapper()->map($meta)['rules']);

    expect(array_map(static fn (array $rule): array => [$rule['service_mode'], $rule['days'], $rule['status']], $rules))->toBe([
        ['in_person', ['monday', 'tuesday'], 'open'],
        ['in_person', ['saturday'], 'closed'],
        ['telemedicine', ['monday'], 'open'],
        ['telemedicine', ['tuesday'], 'open'],
        ['telemedicine', ['saturday', 'sunday'], 'closed'],
    ]);
});

it('ignores telemedicine hours when telemedicine is switched off', function (): void {
    $meta = [
        LocationRegularHoursMapper::TELEMEDICINE_QUERY => '0',
        ...weeklyRows(LocationRegularHoursMapper::TELEMEDICINE_PREFIX, [['Monday', '08:00:00', '17:00:00']]),
        LocationRegularHoursMapper::TELEMEDICINE_ALWAYS_OPEN => '1',
    ];

    expect(hoursMapper()->map($meta))->toBe(['rules' => [], 'unreadable' => []]);
});

it('imports no in-person hours from a hidden 24/7 value when the hours vary (#944)', function (): void {
    $meta = [
        LocationRegularHoursMapper::IN_PERSON_VARIABLE => '1',
        LocationRegularHoursMapper::IN_PERSON_ALWAYS_OPEN => '1',
    ];

    expect(hoursMapper()->map($meta))->toBe(['rules' => [], 'unreadable' => []]);
});

it('imports and reports none of the hidden weekly rows when the hours vary (#944)', function (): void {
    $meta = [
        LocationRegularHoursMapper::IN_PERSON_VARIABLE => '1',
        ...weeklyRows(LocationRegularHoursMapper::IN_PERSON_PREFIX, [['Monday', '08:00:00', '17:00:00'], ['Mon - Fri', '08:00:00', '17:00:00']]),
    ];

    expect(hoursMapper()->map($meta))->toBe(['rules' => [], 'unreadable' => []]);
});

it('keeps the telemedicine hours when the in-person hours vary (#944)', function (): void {
    $meta = [
        LocationRegularHoursMapper::IN_PERSON_VARIABLE => '1',
        LocationRegularHoursMapper::IN_PERSON_ALWAYS_OPEN => '1',
        LocationRegularHoursMapper::TELEMEDICINE_QUERY => '1',
        LocationRegularHoursMapper::TELEMEDICINE_ALWAYS_OPEN => '1',
    ];

    expect(array_map(static fn (array $rule): array => [$rule['type'], $rule['service_mode'], $rule['status']], hoursMapper()->map($meta)['rules']))
        ->toBe([['daily', 'telemedicine', 'open_24h']]);
});

it('still imports a 24/7 location whose hours do not vary as open around the clock (#944)', function (string $variable): void {
    $meta = [
        LocationRegularHoursMapper::IN_PERSON_VARIABLE => $variable,
        LocationRegularHoursMapper::IN_PERSON_ALWAYS_OPEN => '1',
    ];

    expect(array_map(static fn (array $rule): array => [$rule['type'], $rule['service_mode'], $rule['status']], hoursMapper()->map($meta)['rules']))
        ->toBe([['daily', 'in_person', 'open_24h']]);
})->with(['switched off' => '0', 'blank' => '', 'neither 0 nor 1' => 'yes']);

it('writes telemedicine around the clock as a daily rule', function (): void {
    $meta = [
        LocationRegularHoursMapper::TELEMEDICINE_QUERY => '1',
        LocationRegularHoursMapper::TELEMEDICINE_ALWAYS_OPEN => '1',
    ];

    expect(array_map(static fn (array $rule): array => [$rule['type'], $rule['service_mode'], $rule['status']], hoursMapper()->map($meta)['rules']))
        ->toBe([['daily', 'telemedicine', 'open_24h']]);
});

it('gives every rule and time span its own row id', function (): void {
    $meta = weeklyRows(LocationRegularHoursMapper::IN_PERSON_PREFIX, [
        ['Monday', '08:00:00', '12:00:00'],
        ['Monday', '13:00:00', '17:00:00'],
        ['Sunday', '', '', '1'],
    ]);

    $rules = hoursMapper()->map($meta)['rules'];
    $spans = $rules[0]['time_span'] ?? null;

    expect($spans)->toBeArray()
        ->and($rules[0]['id'])->toBe('id1')
        ->and(array_column(is_array($spans) ? $spans : [], 'id'))->toBe(['id2', 'id3'])
        ->and($rules[1]['id'])->toBe('id4');
});

it('reads nothing from a location with no hours', function (): void {
    expect(new LocationRegularHoursMapper()->map([]))->toBe(['rules' => [], 'unreadable' => []]);
});

it('reads no row for a count of zero, and only the counted rows for a count of one', function (string $count, array $days): void {
    $p = LocationRegularHoursMapper::IN_PERSON_PREFIX;
    $meta = [
        $p => $count,
        "{$p}_0_day" => 'Monday', "{$p}_0_open" => '08:00', "{$p}_0_close" => '17:00',
        "{$p}_1_day" => 'Tuesday', "{$p}_1_open" => '09:00', "{$p}_1_close" => '17:00',
        "{$p}_-1_day" => 'Sunday', "{$p}_-1_open" => '10:00', "{$p}_-1_close" => '12:00',
    ];

    expect(array_column(hoursMapper()->map($meta)['rules'], 'days'))->toBe($days);
})->with([
    'zero' => ['0', []],
    'one' => ['1', [['monday']]],
    'two' => ['2', [['monday'], ['tuesday']]],
]);

it('trims the day, the times and the notes it reads', function (): void {
    $meta = weeklyRows(LocationRegularHoursMapper::IN_PERSON_PREFIX, [
        [' Monday ', ' 08:00 ', ' 17:00 ', '0', ' Walk-ins welcome '],
        [' Tuesday ', '', '', '1', ' Staff training '],
        [' Tuesday ', '09:00', '12:00'],
    ]);

    $result = hoursMapper()->map($meta);

    expect(withoutIds($result['rules']))->toBe([
        ['type' => 'custom', 'enabled' => true, 'days' => ['monday'], 'service_mode' => 'in_person', 'status' => 'open', 'time_span' => [
            ['type' => 'new_set', 'enabled' => true, 'open' => '08:00', 'close' => '17:00', 'comment' => 'Walk-ins welcome'],
        ]],
        ['type' => 'custom', 'enabled' => true, 'days' => ['tuesday'], 'service_mode' => 'in_person', 'status' => 'open', 'time_span' => [
            ['type' => 'new_set', 'enabled' => true, 'open' => '09:00', 'close' => '12:00'],
        ]],
    ])->and($result['unreadable'])->toBe([
        "in-person Tuesday has open hours and a closed row; kept the open hours, not the closed row's note 'Staff training'",
    ]);
});

it('reads a row that leaves out keys as carrying nothing for them', function (): void {
    $p = LocationRegularHoursMapper::IN_PERSON_PREFIX;
    $result = hoursMapper()->map([
        $p => '4',
        "{$p}_0_open" => '08:00',
        "{$p}_1_day" => 'Friday', "{$p}_1_closed" => '1',
        "{$p}_2_day" => 'Friday', "{$p}_2_open" => '08:00', "{$p}_2_close" => '12:00',
    ]);

    expect($result['unreadable'])->toBe([
        "in-person row 0: day '' is not a weekday",
        'in-person Friday has open hours and a closed row; kept the open hours',
    ])->and(withoutIds($result['rules']))->toBe([
        ['type' => 'custom', 'enabled' => true, 'days' => ['friday'], 'service_mode' => 'in_person', 'status' => 'open', 'time_span' => [
            ['type' => 'new_set', 'enabled' => true, 'open' => '08:00', 'close' => '12:00'],
        ]],
    ]);
});

it('maps another weekly repeater, reading the subfields under their prefix', function (): void {
    $p = 'location_hours_group_location_modified_hours_group_0_location_modified_hours_times';
    $result = hoursMapper()->mapWeek(
        [
            $p => '2',
            "{$p}_0_location_modified_hours_day" => 'Monday',
            "{$p}_0_location_modified_hours_open" => '09:00:00',
            "{$p}_0_location_modified_hours_close" => '13:00:00',
            "{$p}_1_location_modified_hours_day" => 'Someday',
        ],
        $p,
        'location_hours_group_location_modified_hours_group_0_location_modified_hours_24_7',
        'location_modified_hours',
        'modified hours group 0',
        'telemedicine'
    );

    expect($result)->toBe([
        'rules' => [[
            'id' => 'id1', 'type' => 'custom', 'enabled' => true, 'days' => ['monday'], 'service_mode' => 'telemedicine', 'status' => 'open',
            'time_span' => [['id' => 'id2', 'type' => 'new_set', 'enabled' => true, 'open' => '09:00', 'close' => '13:00']],
        ]],
        'unreadable' => ["modified hours group 0 row 1: day 'Someday' is not a weekday"],
    ]);
});

it('treats a row carrying only one field as a row, and a row of whitespace as blank', function (string $field): void {
    $p = LocationRegularHoursMapper::IN_PERSON_PREFIX;
    $one = hoursMapper()->map([$p => '1', "{$p}_0_{$field}" => '08:00']);
    $blank = hoursMapper()->map([$p => '1', "{$p}_0_{$field}" => ' ']);

    expect($one['unreadable'])->toHaveCount(1)
        ->and($blank)->toBe(['rules' => [], 'unreadable' => []]);
})->with(['day', 'open', 'close', 'comment']);

it('gives each rule a random eight-character id by default', function (): void {
    $rules = new LocationRegularHoursMapper()->map(weeklyRows(LocationRegularHoursMapper::IN_PERSON_PREFIX, [
        ['Monday', '', '', '1'],
        ['Saturday', '', '', '1'],
    ]))['rules'];

    expect($rules)->toHaveCount(1)
        ->and($rules[0]['id'])->toBeString()->toHaveLength(8);
});
