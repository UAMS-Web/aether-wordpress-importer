<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations;

use Closure;
use Statamic\Support\Str;

/**
 * Turns a WordPress location's weekly hours into the `regular_hours` rules a
 * `clinical_locations` entry stores (wordpress-importer#7).
 *
 * WordPress keeps the hours as the v1 repeaters `location_hours` (in person) and
 * `location_telemed_hours` (telemedicine) inside `location_hours_group`: one row per
 * day with `day`, `open`, `close`, `closed` and `comment`, and a day repeats when it
 * has more than one shift. Every published location on uamshealth.com uses that
 * shape (152 of 170 carry it; none carries the v2 per-day groups the field mapping
 * first named), so the mapping's decision 24 reads it, as decided on #7 2026-12-09.
 *
 * Statamic keeps a list of rules instead: a status (`open`, `open_24h` or `closed`)
 * for a set of days and a service mode, with time spans when open. Days that share
 * a status and identical time spans become one rule, written as the `weekday`,
 * `weekend` or `daily` preset when the days are exactly that set and as `custom`
 * otherwise. The public location page shows the two service schedules separately,
 * so every explicitly listed telemedicine day is carried over.
 *
 * A row the mapper cannot read (no day, a day it does not recognize such as
 * `Mon - Fri`, or an open row missing a time) is left out and reported; nothing is
 * guessed. A blank row (no day, no times, no note) carries nothing and is skipped.
 * A day with both open rows and a closed row keeps its open hours, and the closed
 * row is reported with its note: on uamshealth.com that pairing is how three
 * locations record a part-day closure on one Thursday a month, beside the hours
 * that hold every other week.
 */
final class LocationRegularHoursMapper
{
    /**
     * The meta key prefix of the in-person weekly repeater.
     */
    public const string IN_PERSON_PREFIX = 'location_hours_group_location_hours';

    /**
     * The meta key prefix of the telemedicine weekly repeater.
     */
    public const string TELEMEDICINE_PREFIX = 'location_hours_group_location_telemed_hours';

    /**
     * The meta key that marks a location open around the clock.
     */
    public const string IN_PERSON_ALWAYS_OPEN = 'location_hours_group_location_24_7';

    /**
     * The meta key that marks telemedicine available around the clock.
     */
    public const string TELEMEDICINE_ALWAYS_OPEN = 'location_hours_group_location_telemed_24_7';

    /**
     * The meta key that switches telemedicine on.
     */
    public const string TELEMEDICINE_QUERY = 'location_hours_group_location_telemed_query';

    /**
     * WordPress day names, keyed to the Statamic `days` option keys, in week order.
     *
     * @var array<string, string>
     */
    private const array DAYS = [
        'Monday' => 'monday',
        'Tuesday' => 'tuesday',
        'Wednesday' => 'wednesday',
        'Thursday' => 'thursday',
        'Friday' => 'friday',
        'Saturday' => 'saturday',
        'Sunday' => 'sunday',
    ];

    /**
     * The rule presets, by the days each one covers exactly.
     *
     * @var array<string, list<string>>
     */
    private const array PRESETS = [
        'weekday' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'],
        'weekend' => ['saturday', 'sunday'],
        'daily' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'],
    ];

    /**
     * A day open around the clock, which carries no spans.
     *
     * @var array{status: string, spans: list<array{open: string, close: string, comment: string}>}
     */
    // PCOV records no line for a class constant, so the mutation plugin never runs a mutant of
    // its items; removing either by hand fails LocationRegularHoursMapperTest
    // @pest-mutate-ignore: RemoveArrayItem
    private const array OPEN_AROUND_THE_CLOCK = ['status' => 'open_24h', 'spans' => []];

    /**
     * A closed day, which carries no spans.
     *
     * @var array{status: string, spans: list<array{open: string, close: string, comment: string}>}
     */
    // PCOV records no line for a class constant, so the mutation plugin never runs a mutant of
    // its items; removing either by hand fails LocationRegularHoursMapperTest
    // @pest-mutate-ignore: RemoveArrayItem
    private const array CLOSED_DAY = ['status' => 'closed', 'spans' => []];

    /**
     * Makes the id of each replicator row.
     *
     * @var Closure(): string
     */
    private readonly Closure $rowId;

    /**
     * Create the mapper.
     *
     * @param  ?Closure(): string  $rowId  Makes a replicator row id; eight random characters, as Statamic's `RowId` makes, when null
     */
    public function __construct(
        ?Closure $rowId = null
    ) {
        $this->rowId = $rowId ?? static fn (): string => Str::random(8);
    }

    /**
     * Map a location's weekly hours to `regular_hours` rules.
     *
     * @param  array<string, string>  $meta  The location's postmeta, one value per key
     * @return array{rules: list<array<string, mixed>>, unreadable: list<string>} The rules, and a description of each row left out
     */
    public function map(
        array $meta
    ): array {
        // Read the in-person week
        $unreadable = [];
        $inPerson = $this->readWeek(
            $meta,
            self::IN_PERSON_PREFIX,
            self::IN_PERSON_ALWAYS_OPEN,
            'in-person',
            $unreadable
        );

        // Group the in-person days into rules
        $rules = $this->rules($inPerson, 'in_person');

        // Telemedicine applies only when the location offers it; a missing switch is off whatever stands in for it
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        if (($meta[self::TELEMEDICINE_QUERY] ?? '') === '1') {
            $telemedicine = $this->readWeek(
                $meta,
                self::TELEMEDICINE_PREFIX,
                self::TELEMEDICINE_ALWAYS_OPEN,
                'telemedicine',
                $unreadable
            );

            // The location page lists each service separately, so keep every explicitly listed day.
            $rules = [...$rules, ...$this->rules($telemedicine, 'telemedicine')];
        }

        return ['rules' => $rules, 'unreadable' => $unreadable];
    }

    /**
     * Map one weekly repeater to rules, for a repeater other than the regular hours.
     *
     * The legacy modified hours carry the same rows under their own keys, with each
     * subfield name prefixed (`..._times_0_location_modified_hours_day`).
     *
     * @param  array<string, string>  $meta  The location's postmeta
     * @param  string  $prefix  The repeater's meta key prefix
     * @param  string  $alwaysOpenKey  The meta key of the around-the-clock switch
     * @param  string  $subfieldPrefix  The prefix before each row's subfield names
     * @param  string  $label  What the rows are, for the description of a row left out
     * @param  'in_person'|'telemedicine'  $mode  Which service the hours describe
     * @return array{rules: list<array<string, mixed>>, unreadable: list<string>} The replicator rows, and a description of each row left out
     */
    public function mapWeek(
        array $meta,
        string $prefix,
        string $alwaysOpenKey,
        string $subfieldPrefix,
        string $label,
        string $mode = 'in_person'
    ): array {
        $unreadable = [];
        $week = $this->readWeek($meta, $prefix, $alwaysOpenKey, $label, $unreadable, $subfieldPrefix);

        return ['rules' => $this->rules($week, $mode), 'unreadable' => $unreadable];
    }

    /**
     * Read one weekly repeater into a status and time spans per day.
     *
     * @param  array<string, string>  $meta  The location's postmeta
     * @param  string  $prefix  The repeater's meta key prefix
     * @param  string  $alwaysOpenKey  The meta key of the around-the-clock switch
     * @param  string  $label  The service mode, for the description of a row left out
     * @param  list<string>  $unreadable  Collects a description of each row left out
     * @param  string  $subfieldPrefix  The prefix ACF puts before each row's subfield names, when the repeater has one
     * @return array<string, array{status: string, spans: list<array{open: string, close: string, comment: string}>}> Each read day, keyed by its Statamic option key
     */
    private function readWeek(
        array $meta,
        string $prefix,
        string $alwaysOpenKey,
        string $label,
        array &$unreadable,
        string $subfieldPrefix = ''
    ): array {
        // Around the clock every day overrides the rows; a missing switch is off whatever stands in for it
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        if (($meta[$alwaysOpenKey] ?? '') === '1') {
            return array_fill_keys(self::PRESETS['daily'], self::OPEN_AROUND_THE_CLOCK);
        }

        // ACF stores a row count as digits, which the range compares the same as the integer
        // @pest-mutate-ignore: RemoveIntegerCast
        $rows = (int) ($meta[$prefix] ?? '0');
        $week = [];
        $closedRows = [];

        // The rows by index, from 0; a hand-written loop bound could only be mutated into an endless loop
        $indexes = $rows > 0 ? range(0, $rows - 1) : [];

        foreach ($indexes as $row) {
            $key = $subfieldPrefix === '' ? "{$prefix}_{$row}" : "{$prefix}_{$row}_{$subfieldPrefix}";
            $dayName = trim($meta["{$key}_day"] ?? '');
            $day = self::DAYS[$dayName] ?? null;

            // A blank row carries nothing
            if ($this->isBlank($meta, $key)) {
                continue;
            }

            // A row with no day, or a day that is not one weekday, cannot be placed
            if ($day === null) {
                $unreadable[] = "{$label} row {$row}: day '{$dayName}' is not a weekday";

                continue;
            }

            // A closed row closes the day, unless the day also has open rows; a missing switch is not closed
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            $closed = ($meta["{$key}_closed"] ?? '') === '1';

            if ($closed) {
                $closedRows[$day][] = trim($meta["{$key}_comment"] ?? '');

                continue;
            }

            // An open row needs both times; a missing time reads as no time whatever stands in for it
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            $open = $this->time($meta["{$key}_open"] ?? '');
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            $close = $this->time($meta["{$key}_close"] ?? '');

            if ($open === null || $close === null) {
                $unreadable[] = "{$label} row {$row}: {$dayName} is open without an opening and closing time";

                continue;
            }

            $week[$day]['status'] = 'open';
            $week[$day]['spans'][] = [
                'open' => $open,
                'close' => $close,
                'comment' => trim($meta["{$key}_comment"] ?? ''),
            ];
        }

        // A closed day closes; beside open rows, the closed row is reported instead
        foreach ($closedRows as $day => $notes) {
            if (! isset($week[$day])) {
                $week[$day] = self::CLOSED_DAY;

                continue;
            }

            foreach ($notes as $note) {
                $unreadable[] = "{$label} ".ucfirst($day).' has open hours and a closed row; kept the open hours'
                    .($note === '' ? '' : ", not the closed row's note '{$note}'");
            }
        }

        return $week;
    }

    /**
     * Whether a repeater row holds nothing at all.
     *
     * @param  array<string, string>  $meta  The location's postmeta
     * @param  string  $key  The row's meta key prefix
     * @return bool True when the day, times and note are empty and the row is not marked closed
     */
    private function isBlank(
        array $meta,
        string $key
    ): bool {
        foreach (['day', 'open', 'close', 'comment'] as $field) {
            if (trim($meta["{$key}_{$field}"] ?? '') !== '') {
                return false;
            }
        }

        // A missing closed switch is not closed whatever stands in for it
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        return ($meta["{$key}_closed"] ?? '') !== '1';
    }

    /**
     * Group days that share a status and time spans into rules, in week order.
     *
     * @param  array<string, array{status: string, spans: list<array{open: string, close: string, comment: string}>}>  $week  Each day's status and spans
     * @param  string  $serviceMode  `in_person` or `telemedicine`
     * @return list<array<string, mixed>> The replicator rows
     */
    private function rules(
        array $week,
        string $serviceMode
    ): array {
        // Collect the days of each distinct slot, in week order
        $groups = [];

        foreach (self::PRESETS['daily'] as $day) {
            if (! isset($week[$day])) {
                continue;
            }

            $signature = serialize($week[$day]);
            $groups[$signature]['slot'] = $week[$day];
            $groups[$signature]['days'][] = $day;
        }

        // Write one rule per group
        $rules = [];

        foreach ($groups as $group) {
            $rule = [
                'id' => ($this->rowId)(),
                'type' => $this->preset($group['days']),
                'enabled' => true,
                'days' => $group['days'],
                'service_mode' => $serviceMode,
                'status' => $group['slot']['status'],
            ];

            if ($group['slot']['status'] === 'open') {
                $rule['time_span'] = array_map(
                    fn (array $span): array => [
                        'id' => ($this->rowId)(),
                        'type' => 'new_set',
                        'enabled' => true,
                        ...array_filter($span, static fn (string $value): bool => $value !== ''),
                    ],
                    $group['slot']['spans']
                );
            }

            $rules[] = $rule;
        }

        return $rules;
    }

    /**
     * Name the preset that covers exactly these days.
     *
     * @param  list<string>  $days  The days, in week order
     * @return string `weekday`, `weekend`, `daily` or `custom`
     */
    private function preset(
        array $days
    ): string {
        $preset = array_search($days, self::PRESETS, true);

        return \is_string($preset) ? $preset : 'custom';
    }

    /**
     * Read a WordPress time as the `HH:MM` a Statamic time field stores.
     *
     * @param  string  $value  The stored time, `HH:MM:SS` or `HH:MM`
     * @return ?string The time, or null when the value is not one
     */
    private function time(
        string $value
    ): ?string {
        return preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', trim($value), $matches) === 1
            ? "{$matches[1]}:{$matches[2]}"
            : null;
    }
}
