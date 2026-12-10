<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations;

use Closure;
use DateTimeImmutable;
use Statamic\Support\Str;

/**
 * Maps a WordPress location's legacy modified hours onto `special_hours` sets (wordpress-importer#7).
 *
 * WordPress stores one date range per location (`..._modified_hours_start_date`,
 * an optional end date behind `..._modified_hours_end`) and one or more groups of
 * weekly rows within it. Each group becomes one `temporary_change` set valid for the
 * range, its rows grouped into rules as the regular hours are.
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
        $this->today = ($today ?? new DateTimeImmutable('today'))->format('Ymd');
    }

    /**
     * Map a location's modified hours.
     *
     * @param  array<string, string>  $meta  The location's postmeta, one value per key
     * @return array{sets: list<array<string, mixed>>, descriptions: array<int, string>, unreadable: list<string>, notes: list<string>} The `special_hours` sets, the HTML description of each set by its index, a description of each value left out, and a description of each value imported that an editor should check
     */
    public function map(
        array $meta
    ): array {
        $empty = ['sets' => [], 'descriptions' => [], 'unreadable' => [], 'notes' => []];

        // Only a range the editor switched on applies
        if (($meta[self::SWITCH] ?? '') !== '1') {
            return $empty;
        }

        // The range needs a start date
        $start = $this->date($meta[self::PREFIX.'_start_date'] ?? '');

        if ($start === null) {
            return [...$empty, 'unreadable' => ["modified hours: start date '".trim($meta[self::PREFIX.'_start_date'] ?? '')."' is not a date"]];
        }

        // An end date applies only when the range is marked as ending
        $end = null;

        if (($meta[self::PREFIX.'_end'] ?? '') === '1') {
            $end = $this->date($meta[self::PREFIX.'_end_date'] ?? '');

            if ($end === null) {
                return [...$empty, 'unreadable' => ["modified hours: end date '".trim($meta[self::PREFIX.'_end_date'] ?? '')."' is not a date"]];
            }

            // An expired range is not imported
            if ($end < $this->today) {
                return [...$empty, 'unreadable' => ['modified hours: the range '.$this->format($start).' to '.$this->format($end).' ended before the import']];
            }
        }

        // An end date far past the start is kept as written, for an editor to check
        $notes = [];

        if ($end !== null && (int) substr($end, 0, 4) - (int) substr($start, 0, 4) > 10) {
            $notes[] = 'modified hours: the range '.$this->format($start).' to '.$this->format($end).' ends more than ten years after it starts; imported as written, and the end year may be mistyped';
        }

        // One set per group, each valid for the whole range
        $reason = trim($meta[self::PREFIX.'_reason'] ?? '');
        $groups = (int) ($meta[self::PREFIX.'_group'] ?? '0');
        $sets = [];
        $descriptions = [];
        $unreadable = [];

        // A range with no groups of hours says nothing that can be imported
        if ($groups < 1) {
            return [...$empty, 'unreadable' => ['modified hours: the range from '.$this->format($start).' carries no groups of hours']];
        }

        for ($group = 0; $group < $groups; $group++) {
            $key = self::PREFIX."_group_{$group}_location_modified_hours";
            $week = $this->hoursMapper->mapWeek(
                $meta,
                "{$key}_times",
                "{$key}_24_7",
                'location_modified_hours',
                "modified hours group {$group}"
            );
            $unreadable = [...$unreadable, ...$week['unreadable']];

            $set = [
                'id' => ($this->rowId)(),
                'type' => 'temporary_change',
                'enabled' => true,
            ];
            $title = trim($meta["{$key}_title"] ?? '');

            if ($title !== '') {
                $set['title'] = $title;
            }

            $set['valid_from'] = $this->format($start);

            if ($end !== null) {
                $set['valid_through'] = $this->format($end);
            }

            $set['rules'] = $week['rules'];

            // The group's own information, or the range's reason
            $information = trim($meta["{$key}_information"] ?? '');
            $description = $information !== '' ? $information : $reason;

            if ($description !== '') {
                $descriptions[\count($sets)] = $description;
            }

            $sets[] = $set;
        }

        return ['sets' => $sets, 'descriptions' => $descriptions, 'unreadable' => $unreadable, 'notes' => $notes];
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
     * Format a `Ymd` date as `Y-m-d`.
     *
     * @param  string  $date  The `Ymd` date
     * @return string The `Y-m-d` date
     */
    private function format(
        string $date
    ): string {
        return substr($date, 0, 4).'-'.substr($date, 4, 2).'-'.substr($date, 6, 2);
    }
}
