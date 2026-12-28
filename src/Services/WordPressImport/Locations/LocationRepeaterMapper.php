<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations;

use Closure;
use Statamic\Support\Str;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\UsPhoneNumber;

/**
 * Maps a WordPress location's ACF repeaters onto `clinical_locations` replicators (wordpress-importer#7).
 *
 * Each repeater row becomes one `new_set` row:
 *
 * - `location_phone_numbers` to `phone_additional` (`text`, `phone`, `description`)
 * - `location_npi` to `npi` (`item`)
 * - `location_epic_dep_ids` to `epic_dep_ids` (`dep`), turning `epic_dep_ids_query` on
 * - `location_press_ganey_ids` to `press_ganey_id` (`item`), in their WordPress order
 * - `location_scheduling_options` to `mychart_scheduling_options`, whose `dep` is
 *   itself an `epic_dep_ids` replicator and whose `fallback` is rich text, returned
 *   by row for the creator to convert to Bard
 *
 * A row with nothing in it is skipped. An NPI that is not ten digits, or a DEP id
 * that is not digits, is left out and reported.
 */
final class LocationRepeaterMapper
{
    /**
     * Makes each row's id.
     */
    private readonly Closure $rowId;

    /**
     * Create the mapper.
     *
     * @param  ?Closure  $rowId  Makes each row's id; a random 8-character id when null
     */
    public function __construct(
        ?Closure $rowId = null
    ) {
        $this->rowId = $rowId ?? static fn (): string => Str::random(8);
    }

    /**
     * Every entry field `map()` can write (#1190).
     *
     * @var list<string>
     */
    // PCOV records no line for a constant's value, so the mutation plugin never runs these
    // items' mutants; LocationOwnedFieldsTest pins every item through ownedFields(), and
    // removing one by hand fails it
    // owner: @joshdaugherty, review: 2027-03-27
    // @pest-mutate-ignore: RemoveArrayItem
    public const array FIELDS = ['phone_additional', 'npi', 'epic_dep_ids_query', 'epic_dep_ids', 'press_ganey_id', 'mychart_scheduling_options'];

    /**
     * Map a location's repeaters.
     *
     * @param  array<string, string>  $meta  The location's postmeta, one value per key
     * @return array{data: array<string, mixed>, fallbacks: array<int, string>, unreadable: list<string>} The entry data, the `fallback` HTML of each scheduling row by its index, and a description of each value left out
     */
    public function map(
        array $meta
    ): array {
        $data = [];
        $unreadable = [];

        // Additional phone numbers
        $phones = [];

        foreach ($this->rows($meta, 'location_phone_numbers') as $index => $key) {
            // The number in E.164, as the host's `phone` fieldtype stores it
            $number = trim($meta["{$key}_location_appointments_phone"] ?? '');
            $phone = UsPhoneNumber::toE164($number);

            if ($phone === null && $number !== '') {
                $unreadable[] = "location_phone_numbers row {$index}: '{$number}' is not a U.S. phone number";
            }

            $row = array_filter([
                'text' => trim($meta["{$key}_location_appointments_text"] ?? ''),
                'phone' => $phone ?? '',
                'description' => trim($meta["{$key}_location_appointments_additional_text"] ?? ''),
            ], static fn (string $value): bool => $value !== '');

            if ($row !== []) {
                $phones[] = $this->set($row);
            }
        }

        if ($phones !== []) {
            $data['phone_additional'] = $phones;
        }

        // NPI numbers
        $npis = [];

        foreach ($this->rows($meta, 'location_npi') as $row => $key) {
            $npi = trim($meta["{$key}_location_npi_item"] ?? '');

            if (preg_match('/^\d{10}$/', $npi) === 1) {
                $npis[] = $this->set(['item' => $npi]);
            } elseif ($npi !== '') {
                $unreadable[] = "location_npi row {$row}: '{$npi}' is not a ten-digit NPI";
            }
        }

        if ($npis !== []) {
            $data['npi'] = $npis;
        }

        // Epic department ids
        $deps = [];

        foreach ($this->rows($meta, 'location_epic_dep_ids') as $row => $key) {
            $dep = $this->dep(trim($meta["{$key}_location_epic_dep_id_item"] ?? ''), "location_epic_dep_ids row {$row}", $unreadable);

            if ($dep !== null) {
                $deps[] = $dep;
            }
        }

        // The ids show only behind their switch, which is on when there is one
        if ($deps !== []) {
            $data['epic_dep_ids_query'] = true;
            $data['epic_dep_ids'] = $deps;
        }

        // Press Ganey location ids, kept as written: the field is plain text, and the id is
        // compared against Press Ganey's directory rather than checked here
        $pressGaneyIds = [];

        foreach ($this->rows($meta, 'location_press_ganey_ids') as $key) {
            $id = trim($meta["{$key}_location_press_ganey_id_item"] ?? '');

            if ($id !== '') {
                $pressGaneyIds[] = $this->set(['item' => $id]);
            }
        }

        if ($pressGaneyIds !== []) {
            $data['press_ganey_id'] = $pressGaneyIds;
        }

        // MyChart scheduling options
        $options = [];
        $fallbacks = [];

        foreach ($this->rows($meta, 'location_scheduling_options') as $row => $key) {
            $option = array_filter([
                'title' => trim($meta["{$key}_location_scheduling_title"] ?? ''),
                'intro' => trim($meta["{$key}_location_scheduling_intro"] ?? ''),
                'item_title_nested' => trim($meta["{$key}_location_scheduling_item_title_nested"] ?? ''),
                'item_intro_nested' => trim($meta["{$key}_location_scheduling_item_intro_nested"] ?? ''),
                'vt' => trim($meta["{$key}_location_scheduling_vt"] ?? ''),
                'ser' => trim($meta["{$key}_location_scheduling_ser"] ?? ''),
            ], static fn (string $value): bool => $value !== '');

            $dep = $this->dep(trim($meta["{$key}_location_scheduling_dep"] ?? ''), "location_scheduling_options row {$row}", $unreadable);

            if ($dep !== null) {
                $option['dep'] = [$dep];
            }

            $fallback = trim($meta["{$key}_location_scheduling_fallback"] ?? '');

            if ($option === [] && $fallback === '') {
                continue;
            }

            if ($fallback !== '') {
                $fallbacks[\count($options)] = $fallback;
            }

            $options[] = $this->set($option);
        }

        if ($options !== []) {
            $data['mychart_scheduling_options'] = $options;
        }

        return ['data' => $data, 'fallbacks' => $fallbacks, 'unreadable' => $unreadable];
    }

    /**
     * The meta key prefix of each row a repeater counts.
     *
     * @param  array<string, string>  $meta  The location's postmeta
     * @param  string  $repeater  The repeater's meta key
     * @return array<int, string> Each row's key prefix, by row index
     */
    private function rows(
        array $meta,
        string $repeater
    ): array {
        // ACF stores a row count as digits, which the range compares the same as the integer
        // @pest-mutate-ignore: RemoveIntegerCast
        $count = (int) ($meta[$repeater] ?? '0');
        $rows = [];

        // The rows by index, from 0; a hand-written loop bound could only be mutated into an endless loop
        $indexes = $count > 0 ? range(0, $count - 1) : [];

        foreach ($indexes as $row) {
            $rows[$row] = "{$repeater}_{$row}";
        }

        return $rows;
    }

    /**
     * Read one Epic department id into an `epic_dep_ids` row.
     *
     * @param  string  $value  The stored id
     * @param  string  $label  Where the id came from, for the description of an id left out
     * @param  list<string>  $unreadable  Collects a description of each id left out
     * @return ?array<string, mixed> The row, or null when there is no usable id
     */
    private function dep(
        string $value,
        string $label,
        array &$unreadable
    ): ?array {
        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d+$/', $value) !== 1) {
            $unreadable[] = "{$label}: DEP id '{$value}' is not digits";

            return null;
        }

        return $this->set(['dep' => $value]);
    }

    /**
     * Wrap a row's values as a replicator `new_set` row.
     *
     * @param  array<string, mixed>  $values  The row's values
     * @return array<string, mixed> The replicator row
     */
    private function set(
        array $values
    ): array {
        return ['id' => ($this->rowId)(), 'type' => 'new_set', 'enabled' => true, ...$values];
    }
}
