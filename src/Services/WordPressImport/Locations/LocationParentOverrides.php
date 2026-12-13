<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations;

/**
 * Applies a child location's parent-override switches to its mapped values
 * (wordpress-importer#84, following UAMS-Web/UAMSWP-Find-a-Doc#833).
 *
 * In Find-a-Doc a child location overrides its parent's address and parking one
 * component at a time. A field governed by a switch that is off is hidden from the
 * editor, so its stored value may be blank or stale, and the child inherits the
 * parent's. The `location` blueprint in `UAMS-Web/aether-clinical` shows each field
 * under the same switches, so a governed value is written only when its switch is on.
 * The switches and the fields each governs were read from the Find-a-Doc plugin's
 * `group_uamswp_locations` field group at v2.9.1:
 *
 * - The address master (`location_address_override_parent`) and its street,
 *   facility, unit and map parts. Street governs the address and the region, facility
 *   the facility switch and the facility, unit the floor and suite, and map the
 *   entrance pin. With the master on, all four Statamic part switches are written,
 *   each matching its Find-a-Doc part (decided on #84 2026-10-26), so no imported
 *   child holds the master on with no part stored.
 * - The parking master (`location_parking_override_parent`) and its parking and
 *   directions parts. Parking turns off both parking-facility and
 *   parking-instruction inheritance and brings the instructions; directions turns off
 *   directions inheritance and brings the directions. With the master off, none of the
 *   three inherit switches is written and neither body is.
 *
 * A child is a location whose parent switch is on with a parent post id, the same
 * test that places it under that parent in the structure tree. A top-level location
 * keeps every mapped value, and only the address and parking override switches are
 * dropped, since the blueprint shows them only under a parent. A switch holding a
 * value other than `0` or `1` is read as off; the field mapper reports it.
 */
final class LocationParentOverrides
{
    /**
     * The address master switch, as stored by WordPress.
     */
    public const string ADDRESS_MASTER = 'location_address_override_parent';

    /**
     * The parking master switch, as stored by WordPress.
     */
    public const string PARKING_MASTER = 'location_parking_override_parent';

    /**
     * Each address part: its WordPress switch, its Statamic switch, and the Statamic fields it governs.
     *
     * @var array<string, array{0: string, 1: string, 2: list<string>}>
     */
    public const array ADDRESS_PARTS = [
        'street' => ['location_address_override_parent_street', 'parent_address_override_street_query', ['address', 'regions']],
        'facility' => ['location_address_override_parent_facility', 'parent_address_override_facility_query', ['facility_query', 'facility']],
        'unit' => ['location_address_override_parent_unit', 'parent_address_override_unit_query', ['facility_level', 'suite']],
        'map' => ['location_address_override_parent_map', 'parent_address_override_map_query', ['map']],
    ];

    /**
     * Each parking part: its WordPress switch, the Statamic inherit switches it turns off, and the body it brings.
     *
     * @var array<string, array{0: string, 1: list<string>, 2: string}>
     */
    public const array PARKING_PARTS = [
        'parking' => ['location_parking_override_parent_parking', ['parking_facility_inherit_query', 'parking_instructions_inherit_query'], 'parking_instructions'],
        'directions' => ['location_parking_override_parent_directions', ['directions_from_parking_inherit_query'], 'directions_from_parking'],
    ];

    /**
     * The Statamic master switches, by the WordPress master each copies.
     *
     * @var array<string, string>
     */
    private const array MASTERS = [
        self::ADDRESS_MASTER => 'parent_address_override_query',
        self::PARKING_MASTER => 'parent_parking_override_query',
    ];

    /**
     * Whether a location is a child of another location.
     *
     * @param  array<string, string>  $meta  The location's postmeta, one value per key
     * @return bool True when its parent switch is on and it names a parent post id
     */
    public static function isChild(array $meta): bool
    {
        $parentId = $meta['location_parent_id'] ?? null;

        return ($meta['location_parent'] ?? null) === '1' && \is_string($parentId) && ctype_digit(trim($parentId));
    }

    /**
     * Keep only the address and parking values a location's override switches let through.
     *
     * @param  array<string, string>  $meta  The location's postmeta, one value per key
     * @param  array<string, mixed>  $data  The mapped values, by Statamic handle
     * @param  array<string, string>  $richText  The rich text still to convert, by Statamic handle
     * @return array{data: array<string, mixed>, richText: array<string, string>} The values to write, and the rich text to convert
     */
    public function apply(array $meta, array $data, array $richText): array
    {
        $partSwitches = array_column(self::ADDRESS_PARTS, 1);

        // A top-level location has no parent to override
        if (! self::isChild($meta)) {
            foreach ([...self::MASTERS, ...$partSwitches] as $handle) {
                unset($data[$handle]);
            }

            return ['data' => $data, 'richText' => $richText];
        }

        // The address: each part's switch, under the master, and the fields it lets through
        $addressOverridden = self::on($meta, self::ADDRESS_MASTER);
        $data[self::MASTERS[self::ADDRESS_MASTER]] = $addressOverridden;

        foreach (self::ADDRESS_PARTS as [$key, $handle, $fields]) {
            $overridden = $addressOverridden && self::on($meta, $key);

            if ($addressOverridden) {
                $data[$handle] = $overridden;
            } else {
                unset($data[$handle]);
            }

            if (! $overridden) {
                foreach ($fields as $field) {
                    unset($data[$field]);
                }
            }
        }

        // Parking: each part's inherit switches, under the master, and the body it lets through
        $parkingOverridden = self::on($meta, self::PARKING_MASTER);
        $data[self::MASTERS[self::PARKING_MASTER]] = $parkingOverridden;

        foreach (self::PARKING_PARTS as [$key, $inherits, $body]) {
            $overridden = $parkingOverridden && self::on($meta, $key);

            foreach ($inherits as $handle) {
                if ($parkingOverridden) {
                    $data[$handle] = ! $overridden;
                } else {
                    unset($data[$handle]);
                }
            }

            if (! $overridden) {
                unset($data[$body], $richText[$body]);
            }
        }

        return ['data' => $data, 'richText' => $richText];
    }

    /**
     * Whether a WordPress switch is on.
     *
     * @param  array<string, string>  $meta  The location's postmeta, one value per key
     * @param  string  $key  The switch's meta key
     * @return bool True only for a stored `1`
     */
    private static function on(array $meta, string $key): bool
    {
        $value = $meta[$key] ?? null;

        return \is_string($value) && trim($value) === '1';
    }
}
