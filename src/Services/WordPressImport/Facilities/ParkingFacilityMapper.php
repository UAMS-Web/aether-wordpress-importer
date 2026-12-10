<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities;

/**
 * Reads one Find-a-Doc `parking` term, as the migration API serves it, into the values a
 * Parking Facility entry carries (#56).
 *
 * The values come from the term's `acf.names` view, not from `meta`: the view carries the
 * map as latitude and longitude and the alternate names as rows, where `meta` holds them
 * only as serialized strings. A value the term leaves blank is left out rather than mapped
 * to an empty one, so a curated entry keeps whatever WordPress does not supply.
 */
final class ParkingFacilityMapper
{
    /**
     * The slug of the "None / Building-Adjacent Parking" term, which buildings name to say
     * their parking is next to the building. It is a sentinel, not a parking facility.
     */
    public const string SENTINEL_SLUG = 'none-building-adjacent-parking';

    /**
     * Whether a term is the building-adjacent sentinel rather than a parking facility.
     *
     * @param  array<array-key, mixed>  $term  The term record
     */
    public static function isSentinel(array $term): bool
    {
        return self::string($term['slug'] ?? null) === self::SENTINEL_SLUG;
    }

    /**
     * Map a term record to the facility it describes.
     *
     * @param  array<array-key, mixed>  $term  The term record, with its `acf` view
     * @return array{id: int|null, slug: string, title: string, termName: string, regionId: int|null, instructions: string, photo: bool, values: array<string, mixed>} The mapped facility
     */
    public static function map(array $term): array
    {
        $acf = $term['acf'] ?? null;
        $names = \is_array($acf) && \is_array($acf['names'] ?? null) ? $acf['names'] : [];

        // WordPress stores a term name HTML-escaped, so "&" arrives as "&amp;"
        $termName = self::decode(self::string($term['name'] ?? null));
        $slug = self::string($term['slug'] ?? null);
        $name = self::decode(self::string($names['parking_name'] ?? null));

        // An entry is never titled with nothing: the term name, then the slug, stand in
        $title = $name !== '' ? $name : ($termName !== '' ? $termName : $slug);

        $values = ['title' => $title, 'name' => $title];

        // Plain text fields, each written only when WordPress holds a value
        foreach ([
            'parking_place_subtype' => 'subtype',
            'parking_streetaddress' => 'streetaddress',
            'parking_city' => 'city',
            'parking_state' => 'state',
            'parking_zip' => 'zip',
        ] as $source => $handle) {
            $value = self::string($names[$source] ?? null);

            if ($value !== '') {
                $values[$handle] = $value;
            }
        }

        $alternateNames = self::rows($names['parking_alternatename'] ?? null, 'schema_alternatename', 'schema_alternatename_text');

        if ($alternateNames !== []) {
            $values['alternate_name'] = $alternateNames;
        }

        $map = self::coordinates($names['parking_map'] ?? null);

        if ($map !== null) {
            $values['map'] = $map;
        }

        // The query is a true/false switch: a saved one is written either way, an unsaved one not
        $query = $names['parking_google_cid_query'] ?? null;

        if ($query !== null && $query !== '') {
            $values['google_business_profile_cid_query'] = self::truthy($query);
        }

        $cid = self::grouped($names['parking_google_cid'] ?? null, 'schema_google_cid');

        if ($cid !== '') {
            $values['google_business_profile_cid'] = $cid;
        }

        $gln = self::grouped($names['parking_globallocationnumber'] ?? null, 'schema_globallocationnumber');

        if ($gln !== '') {
            $values['globallocationnumber'] = $gln;
        }

        $sameAs = self::rows($names['parking_sameas'] ?? null, 'schema_sameas', 'schema_sameas_url');

        if ($sameAs !== []) {
            $values['same_as'] = $sameAs;
        }

        $additionalType = self::rows($names['parking_additionaltype'] ?? null, 'schema_additionalType', 'schema_additionalType_uri');

        if ($additionalType !== []) {
            $values['additional_type'] = $additionalType;
        }

        $region = $names['parking_region'] ?? null;

        return [
            'id' => self::integer($term['id'] ?? null),
            'slug' => $slug,
            'title' => $title,
            'termName' => $termName,
            'regionId' => self::integer(\is_array($region) ? ($region[0] ?? null) : $region),
            'instructions' => self::string($names['parking_instructions'] ?? null),
            'photo' => self::truthy($names['parking_photo'] ?? null),
            'values' => $values,
        ];
    }

    /**
     * Read the latitude and longitude of an ACF Google Map as the GPS field stores them.
     *
     * @param  mixed  $map  The map value, an array with `lat` and `lng`
     * @return string|null `"lat, lng"`, or null when either coordinate is missing
     */
    private static function coordinates(mixed $map): ?string
    {
        // Reading an offset through ?? answers null on a non-array too, so this only narrows the type
        // @pest-mutate-ignore: RemoveEarlyReturn
        if (! \is_array($map)) {
            return null;
        }

        $lat = self::number($map['lat'] ?? null);
        $lng = self::number($map['lng'] ?? null);

        return $lat === null || $lng === null ? null : "{$lat}, {$lng}";
    }

    /**
     * Render a coordinate without losing precision, from a number or a numeric string.
     *
     * @param  mixed  $value  The coordinate
     * @return string|null The coordinate, or null when it is not a number
     */
    private static function number(mixed $value): ?string
    {
        if (\is_string($value) && \is_numeric($value)) {
            return \trim($value);
        }

        // `json_encode()` follows `serialize_precision`, so a float keeps every digit
        if (\is_int($value) || \is_float($value)) {
            $encoded = \json_encode($value);

            return \is_string($encoded) ? $encoded : null;
        }

        return null;
    }

    /**
     * Read the text of each row of an ACF clone group's repeater.
     *
     * @param  mixed  $group  The group, keyed by the repeater's name
     * @param  string  $repeater  The repeater's name inside the group
     * @param  string  $column  The sub-field holding each row's text
     * @return list<string> The non-blank texts, in order
     */
    private static function rows(mixed $group, string $repeater, string $column): array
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
    private static function grouped(mixed $group, string $field): string
    {
        return \is_array($group) ? self::string($group[$field] ?? null) : '';
    }

    /**
     * Whether an ACF true/false or file value is set.
     *
     * @param  mixed  $value  The value
     */
    private static function truthy(mixed $value): bool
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
    private static function string(mixed $value): string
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
    private static function integer(mixed $value): ?int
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
    private static function decode(string $value): string
    {
        return \html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
