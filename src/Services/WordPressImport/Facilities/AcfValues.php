<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities;

/**
 * Reads the values in a Find-a-Doc term's `acf.names` view (#55, #56).
 *
 * Each reader answers an empty value, never an error, for input that is missing or not the
 * shape it expects, so a mapper can leave a blank WordPress value out rather than write it.
 */
final class AcfValues
{
    /**
     * Decimal places the GPS field stores for latitude and longitude.
     */
    private const int COORDINATE_PRECISION = 7;

    /**
     * The address parts, the end of each WordPress field name to the `address` subfield, in
     * the order they are stored.
     *
     * @var array<string, string>
     */
    private const array ADDRESS = [
        'streetaddress' => 'street_address',
        'city' => 'city',
        'state' => 'state_province_region',
        'zip' => 'postal_code',
    ];

    /**
     * Read a facility's address as the `address` field stores it (#1041).
     *
     * The shape is the one `UAMS-Web/aether-fieldtypes`' `Address` fieldtype saves from the
     * control panel: the preset beside the filled subfields, with the state under the name
     * every preset shares.
     *
     * @param  array<array-key, mixed>  $names  The term's `acf.names` view
     * @param  string  $prefix  What each WordPress field name starts with (`facility_` or `parking_`)
     * @return array<string, string> The address, or nothing when WordPress leaves every part blank
     */
    public static function address(array $names, string $prefix): array
    {
        $address = [];

        foreach (self::ADDRESS as $source => $subfield) {
            $value = self::string($names[$prefix.$source] ?? null);

            if ($value !== '') {
                $address[$subfield] = $value;
            }
        }

        return $address === [] ? [] : ['preset' => 'american', ...$address];
    }

    /**
     * Read an ACF Google Map as the GPS field stores it (#765).
     *
     * The shape is the one `UAMS-Web/aether-fieldtypes`' `Gps` fieldtype saves from the
     * control panel: the latitude and longitude as floats rounded to seven places, and
     * the zoom as an integer when the map carries one. The host's region backfill reads
     * only this shape, so a coordinate written as a `"lat, lng"` string gets no region.
     *
     * @param  mixed  $map  The map value, an array with `lat` and `lng`, and optionally `zoom`
     * @return array{lat: float, lng: float, zoom?: int}|null The coordinate, or null when either coordinate is missing
     */
    public static function coordinates(mixed $map): ?array
    {
        // Reading an offset through ?? answers null on a non-array too, so this only narrows the type
        // @pest-mutate-ignore: RemoveEarlyReturn
        if (! \is_array($map)) {
            return null;
        }

        $lat = $map['lat'] ?? null;
        $lng = $map['lng'] ?? null;

        if (! \is_numeric($lat) || ! \is_numeric($lng)) {
            return null;
        }

        $coordinate = [
            'lat' => \round((float) $lat, self::COORDINATE_PRECISION),
            'lng' => \round((float) $lng, self::COORDINATE_PRECISION),
        ];

        // The zoom the editor framed, kept only when it is a number
        $zoom = $map['zoom'] ?? null;

        if (\is_numeric($zoom)) {
            $coordinate['zoom'] = (int) $zoom;
        }

        return $coordinate;
    }

    /**
     * Read the text of each row of an ACF clone group's repeater.
     *
     * @param  mixed  $group  The group, keyed by the repeater's name
     * @param  string  $repeater  The repeater's name inside the group
     * @param  string  $column  The sub-field holding each row's text
     * @return list<string> The non-blank texts, in order
     */
    public static function rows(mixed $group, string $repeater, string $column): array
    {
        $rows = \is_array($group) ? ($group[$repeater] ?? null) : null;

        if (! \is_array($rows)) {
            return [];
        }

        $texts = [];

        foreach ($rows as $row) {
            $text = \is_array($row) ? self::decode(self::string($row[$column] ?? null)) : '';

            if ($text !== '') {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    /**
     * Read the one value of an ACF clone group that wraps a single field.
     *
     * @param  mixed  $group  The group
     * @param  string  $field  The wrapped field's name
     * @return string The value, or '' when there is none
     */
    public static function grouped(mixed $group, string $field): string
    {
        return \is_array($group) ? self::string($group[$field] ?? null) : '';
    }

    /**
     * Whether an ACF true/false or file value is set.
     *
     * @param  mixed  $value  The value
     */
    public static function truthy(mixed $value): bool
    {
        if (\is_bool($value)) {
            return $value;
        }

        // An integer reads as its digits, so 0 is "0"
        $string = self::string($value);

        return $string !== '' && $string !== '0';
    }

    /**
     * Read a scalar as a trimmed string.
     *
     * @param  mixed  $value  The value
     * @return string The string, or '' for anything that is not a string or a number
     */
    public static function string(mixed $value): string
    {
        if (\is_string($value)) {
            return \trim($value);
        }

        return \is_int($value) || \is_float($value) ? (string) $value : '';
    }

    /**
     * Read a positive whole number, from an integer or a numeric string.
     *
     * @param  mixed  $value  The value
     * @return int|null The number, or null when it is not a positive whole number
     */
    public static function integer(mixed $value): ?int
    {
        if (\is_string($value) && \ctype_digit($value)) {
            $value = (int) $value;
        }

        return \is_int($value) && $value > 0 ? $value : null;
    }

    /**
     * Decode the HTML entities WordPress escapes text with.
     *
     * @param  string  $value  The text
     * @return string The decoded text
     */
    public static function decode(string $value): string
    {
        return \html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
