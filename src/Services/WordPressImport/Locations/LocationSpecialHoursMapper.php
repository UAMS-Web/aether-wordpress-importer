<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use Statamic\Support\Str;

/**
 * Maps a WordPress location's legacy modified hours onto `special_hours` sets (wordpress-importer#7).
 *
 * WordPress stores separate date ranges for in-person and telemedicine hours.
 * Each in-person group and the single telemedicine schedule become separate
 * `temporary_change` sets with the dates and service mode they apply to.
 *
 * Where the in-person hours vary, the in-person ranges are left unread, as
 * Find-a-Doc's location page shows only its note for them. That switch does not
 * reach the telemedicine schedule (wordpress-importer#952).
 *
 * A range that ended before the day of the import is not imported, and is reported
 * (decided on #7, 2026-12-09): on uamshealth.com 86 of 87 ranges had ended. A range
 * ending more than ten years after it starts is imported as written and reported,
 * because the one live case (`21230703`) reads as a mistyped year that nobody has
 * confirmed. Holiday hours are not read, because every live holiday row is blank.
 */
final class LocationSpecialHoursMapper
{
    /**
     * The switch that turns the modified hours on.
     */
    public const string SWITCH = 'location_hours_group_location_modified_hours';

    /**
     * The prefix every modified-hours key shares.
     */
    private const string PREFIX = 'location_hours_group_location_modified_hours';

    private const string TELEMEDICINE_PREFIX = 'location_hours_group_location_telemed_modified_hours';

    /**
     * The WordPress switch for the temporary telemedicine schedule.
     */
    public const string TELEMEDICINE_SWITCH = self::TELEMEDICINE_PREFIX.'_query';

    /**
     * The one WordPress telemedicine set in a location's special hours.
     *
     * Statamic generates an eight-character ID for a set an editor adds or duplicates.
     */
    public const string TELEMEDICINE_SET_ID = 'wordpress-telemedicine-hours';

    /**
     * Makes each set's id.
     */
    private readonly Closure $rowId;

    /**
     * The import day, as `Ymd`.
     */
    private readonly string $today;

    /**
     * Create the mapper.
     *
     * @param  LocationRegularHoursMapper  $hoursMapper  Groups each set's rows into rules
     * @param  ?Closure  $rowId  Makes each set's id; a random 8-character id when null
     * @param  ?DateTimeImmutable  $today  The import day; today when null
     */
    public function __construct(
        private readonly LocationRegularHoursMapper $hoursMapper = new LocationRegularHoursMapper,
        ?Closure $rowId = null,
        ?DateTimeImmutable $today = null
    ) {
        $this->rowId = $rowId ?? static fn (): string => Str::random(8);
        // Find-a-Doc dates are Arkansas calendar dates, even when the importer runs in UTC.
        $this->today = ($today ?? CarbonImmutable::today('America/Chicago'))->format('Ymd');
    }

    /**
     * Map a location's modified hours.
     *
     * @param  array<string, string>  $meta  The location's postmeta, one value per key
     * @return array{sets: list<array<string, mixed>>, descriptions: array<int, string>, unreadable: list<string>, notes: array<int, string>} The `special_hours` sets, the HTML description of each set by its index, a description of each value left out, and editor review notes keyed by the first set index for each range
     */
    public function map(
        array $meta
    ): array {
        $result = ['sets' => [], 'descriptions' => [], 'unreadable' => [], 'notes' => []];

        // A missing switch is off whatever stands in for it
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $inPerson = ($meta[self::SWITCH] ?? '') === '1';
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $offersTelemedicine = ($meta[LocationRegularHoursMapper::TELEMEDICINE_QUERY] ?? '') === '1';
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $telemedicine = ($meta[self::TELEMEDICINE_SWITCH] ?? '') === '1';
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $inPersonVaries = ($meta[LocationRegularHoursMapper::IN_PERSON_VARIABLE] ?? '') === '1';

        // Find-a-Doc shows no in-person modified hours where those hours vary, and still shows the telemedicine ones (#952)
        if ($inPerson && ! $inPersonVaries) {
            $this->appendRange($meta, self::PREFIX, 'in_person', $result);
        }

        if ($offersTelemedicine && $telemedicine) {
            $this->appendRange($meta, self::TELEMEDICINE_PREFIX, 'telemedicine', $result);
        }

        return $result;
    }

    /**
     * @param  array<string, string>  $meta  The location's postmeta
     * @param  'in_person'|'telemedicine'  $mode  Which service this range applies to
     * @param  array{sets: list<array<string, mixed>>, descriptions: array<int, string>, unreadable: list<string>, notes: array<int, string>}  $result  The location's accumulated changes, keyed by set position
     */
    private function appendRange(
        array $meta,
        string $prefix,
        string $mode,
        array &$result
    ): void {
        $isTelemedicine = $mode === 'telemedicine';
        $label = $isTelemedicine ? 'telemedicine modified hours' : 'modified hours';
        $startValue = $meta[$prefix.'_start_date'] ?? '';
        $start = $this->date($startValue);

        if ($start === null) {
            $result['unreadable'][] = "{$label}: start date '".trim($startValue)."' is not a date";

            return;
        }

        // An end date applies only when the range is marked as ending
        $end = null;

        // A missing end switch is off whatever stands in for it
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $ends = ($meta[$prefix.'_end'] ?? '') === '1';

        if ($ends) {
            $endValue = $meta[$prefix.'_end_date'] ?? '';
            $end = $this->date($endValue);

            if ($end === null) {
                $result['unreadable'][] = "{$label}: end date '".trim($endValue)."' is not a date";

                return;
            }

            if ($end < $start) {
                $result['unreadable'][] = "{$label}: the range ends on ".$this->format($end).' before it starts on '.$this->format($start);

                return;
            }

            // An expired range is not imported
            if ($end < $this->today) {
                $result['unreadable'][] = "{$label}: the range ".$this->format($start).' to '.$this->format($end).' ended before the import';

                return;
            }
        }

        // WordPress uses one flat schedule for telemedicine and a repeater of groups for in-person hours.
        $reason = trim($meta[$prefix.'_reason'] ?? '');
        // ACF stores a group count as digits, which the comparison and range read the same as the integer
        // @pest-mutate-ignore: RemoveIntegerCast
        $groups = $isTelemedicine ? 1 : (int) ($meta[$prefix.'_group'] ?? '0');

        // A range with no groups of hours says nothing that can be imported
        if ($groups < 1) {
            $result['unreadable'][] = "{$label}: the range from ".$this->format($start).' carries no groups of hours';

            return;
        }

        $firstSet = \count($result['sets']);

        // The groups by index, from 0; a hand-written loop bound could only be mutated into an endless loop
        foreach (range(0, $groups - 1) as $group) {
            $key = $isTelemedicine ? $prefix : $prefix."_group_{$group}_location_modified_hours";
            $groupLabel = $isTelemedicine ? $label : "{$label} group {$group}";
            $week = $this->hoursMapper->mapWeek(
                $meta,
                "{$key}_times",
                "{$key}_24_7",
                $isTelemedicine ? 'location_telemed_modified_hours' : 'location_modified_hours',
                $groupLabel,
                $mode
            );
            $result['unreadable'] = [...$result['unreadable'], ...$week['unreadable']];

            $title = trim($meta["{$key}_title"] ?? '');
            $information = trim($meta["{$key}_information"] ?? '');
            $description = $information !== '' ? $information : $reason;

            $noteOnly = $isTelemedicine && $week['rules'] === [];
            if ($noteOnly && Str::trim(html_entity_decode(strip_tags($description), ENT_QUOTES | ENT_HTML5, 'UTF-8')) === '') {
                $result['unreadable'][] = "{$groupLabel}: no hours or notice text";

                // Telemedicine carries one group, so stopping the loop here is the same as going on
                // @pest-mutate-ignore: ContinueToBreak
                continue;
            }

            if ($week['rules'] === [] && $title === '' && $description === '') {
                $result['unreadable'][] = "{$groupLabel}: no hours or notice text";

                continue;
            }

            $set = [
                'id' => $isTelemedicine ? self::TELEMEDICINE_SET_ID : ($this->rowId)(),
                'type' => 'temporary_change',
                'enabled' => true,
            ];
            if ($noteOnly) {
                $set['title'] = $title !== '' ? $title : 'Schedule update';
                $set['telemedicine_note_only'] = true;
            } elseif ($title !== '') {
                $set['title'] = $title;
            }

            $set['valid_from'] = $this->format($start);

            if ($end !== null) {
                $set['valid_through'] = $this->format($end);
            }

            if (! $noteOnly) {
                $set['rules'] = $week['rules'];
            }

            if ($description !== '') {
                $result['descriptions'][\count($result['sets'])] = $description;
            }

            $result['sets'][] = $set;
        }

        // An imported range far past its start is kept as written for an editor to check.
        if (\count($result['sets']) > $firstSet && $end !== null && $this->year($end) - $this->year($start) > 10) {
            $result['notes'][$firstSet] = "{$label}: the range ".$this->format($start).' to '.$this->format($end).' ends more than ten years after it starts; imported as written, and the end year may be mistyped';
        }
    }

    /**
     * Read an ACF `Ymd` date.
     *
     * @param  string  $value  The stored value
     * @return ?string The date as `Ymd`, or null when it is not one
     */
    private function date(
        string $value
    ): ?string {
        $value = trim($value);

        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $value, $parts) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return $value;
    }

    /**
     * The year of a `Ymd` date.
     *
     * @param  string  $date  The `Ymd` date
     * @return int The year
     */
    private function year(
        string $date
    ): int {
        return (int) substr($date, 0, 4);
    }

    /**
     * Format a `Ymd` date as `Y-m-d`.
     *
     * @param  string  $date  The `Ymd` date
     * @return string The `Y-m-d` date
     */
    private function format(
        string $date
    ): string {
        return substr($date, 0, 4).'-'.substr($date, 4, 2).'-'.substr($date, 6);
    }
}
