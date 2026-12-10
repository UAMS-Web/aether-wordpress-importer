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
        return AcfValues::string($term['slug'] ?? null) === self::SENTINEL_SLUG;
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
        $termName = AcfValues::decode(AcfValues::string($term['name'] ?? null));
        $slug = AcfValues::string($term['slug'] ?? null);
        $name = AcfValues::decode(AcfValues::string($names['parking_name'] ?? null));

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
            $value = AcfValues::string($names[$source] ?? null);

            if ($value !== '') {
                $values[$handle] = $value;
            }
        }

        $alternateNames = AcfValues::rows($names['parking_alternatename'] ?? null, 'schema_alternatename', 'schema_alternatename_text');

        if ($alternateNames !== []) {
            $values['alternate_name'] = $alternateNames;
        }

        $map = AcfValues::coordinates($names['parking_map'] ?? null);

        if ($map !== null) {
            $values['map'] = $map;
        }

        // The query is a true/false switch: a saved one is written either way, an unsaved one not
        $query = $names['parking_google_cid_query'] ?? null;

        if ($query !== null && $query !== '') {
            $values['google_business_profile_cid_query'] = AcfValues::truthy($query);
        }

        $cid = AcfValues::grouped($names['parking_google_cid'] ?? null, 'schema_google_cid');

        if ($cid !== '') {
            $values['google_business_profile_cid'] = $cid;
        }

        $gln = AcfValues::grouped($names['parking_globallocationnumber'] ?? null, 'schema_globallocationnumber');

        if ($gln !== '') {
            $values['globallocationnumber'] = $gln;
        }

        $sameAs = AcfValues::rows($names['parking_sameas'] ?? null, 'schema_sameas', 'schema_sameas_url');

        if ($sameAs !== []) {
            $values['same_as'] = $sameAs;
        }

        $additionalType = AcfValues::rows($names['parking_additionaltype'] ?? null, 'schema_additionalType', 'schema_additionalType_uri');

        if ($additionalType !== []) {
            $values['additional_type'] = $additionalType;
        }

        $region = $names['parking_region'] ?? null;

        return [
            'id' => AcfValues::integer($term['id'] ?? null),
            'slug' => $slug,
            'title' => $title,
            'termName' => $termName,
            'regionId' => AcfValues::integer(\is_array($region) ? ($region[0] ?? null) : $region),
            'instructions' => AcfValues::string($names['parking_instructions'] ?? null),
            'photo' => AcfValues::truthy($names['parking_photo'] ?? null),
            'values' => $values,
        ];
    }
}
