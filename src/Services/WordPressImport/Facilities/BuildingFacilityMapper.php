<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities;

/**
 * Reads one Find-a-Doc `building` term, as the migration API serves it, into the values a
 * Building or Building Complex entry carries (#55).
 *
 * The values come from the term's `acf.names` view, as for parking. A value the term leaves
 * blank is left out rather than mapped to an empty one, so a curated entry keeps whatever
 * WordPress does not supply, and a term that carries only a name maps to a bare entry.
 */
final class BuildingFacilityMapper
{
    /**
     * The slug of the "None" term, which locations name to say they are in no building. It is
     * a sentinel, not a building.
     */
    public const string SENTINEL_SLUG = '_none';

    /**
     * The `facility_place_subtype` value that makes a term a building complex.
     */
    public const string COMPLEX = 'complex';

    /**
     * Whether a term is the "None" sentinel rather than a building.
     *
     * @param  array<array-key, mixed>  $term  The term record
     */
    public static function isSentinel(array $term): bool
    {
        return AcfValues::string($term['slug'] ?? null) === self::SENTINEL_SLUG;
    }

    /**
     * Map a term record to the building it describes.
     *
     * @param  array<array-key, mixed>  $term  The term record, with its `acf` view
     * @return array{id: int|null, slug: string, title: string, termName: string, regionId: int|null, parentId: int|null, complex: bool, subtype: string, parkingId: int|null, photo: bool, brandOrganization: bool, values: array<string, mixed>} The mapped building
     */
    public static function map(array $term): array
    {
        $acf = $term['acf'] ?? null;
        $names = \is_array($acf) && \is_array($acf['names'] ?? null) ? $acf['names'] : [];

        // WordPress stores a term name HTML-escaped, so "&" arrives as "&amp;"
        $termName = AcfValues::decode(AcfValues::string($term['name'] ?? null));
        $slug = AcfValues::string($term['slug'] ?? null);
        $name = AcfValues::decode(AcfValues::string($names['facility_name'] ?? null));

        // An entry is never titled with nothing: the term name, then the slug, stand in
        $title = $name !== '' ? $name : ($termName !== '' ? $termName : $slug);

        $values = ['title' => $title, 'name' => $title];

        // Plain text fields, each written only when WordPress holds a value
        foreach ([
            'facility_streetaddress' => 'streetaddress',
            'facility_city' => 'city',
            'facility_state' => 'state',
            'facility_zip' => 'zip',
        ] as $source => $handle) {
            $value = AcfValues::string($names[$source] ?? null);

            if ($value !== '') {
                $values[$handle] = $value;
            }
        }

        $alternateNames = AcfValues::rows($names['facility_alternatename'] ?? null, 'schema_alternatename', 'schema_alternatename_text');

        if ($alternateNames !== []) {
            $values['alternate_name'] = $alternateNames;
        }

        $map = AcfValues::coordinates($names['facility_map'] ?? null);

        if ($map !== null) {
            $values['map'] = $map;
        }

        // The queries are true/false switches: a saved one is written either way, an unsaved one not
        $query = $names['facility_google_cid_query'] ?? null;

        if ($query !== null && $query !== '') {
            $values['google_business_profile_cid_query'] = AcfValues::truthy($query);
        }

        // The brand query sits in a clone group, like the identifiers
        $brandQuery = $names['facility_brandorg_query'] ?? null;
        $brandQuery = \is_array($brandQuery) ? ($brandQuery['schema_brandorg_query'] ?? null) : $brandQuery;

        if ($brandQuery !== null && $brandQuery !== '') {
            $values['brand_organization_query'] = AcfValues::truthy($brandQuery);
        }

        $cid = AcfValues::grouped($names['facility_google_cid'] ?? null, 'schema_google_cid');

        if ($cid !== '') {
            $values['google_business_profile_cid'] = $cid;
        }

        $gln = AcfValues::grouped($names['facility_globallocationnumber'] ?? null, 'schema_globallocationnumber');

        if ($gln !== '') {
            $values['globallocationnumber'] = $gln;
        }

        $sameAs = AcfValues::rows($names['facility_sameas'] ?? null, 'schema_sameas', 'schema_sameas_url');

        if ($sameAs !== []) {
            $values['same_as'] = $sameAs;
        }

        $additionalType = AcfValues::rows($names['facility_additionaltype'] ?? null, 'schema_additionalType', 'schema_additionalType_uri');

        if ($additionalType !== []) {
            $values['additional_type'] = $additionalType;
        }

        // The subtype is asked in two steps: building or complex, then the specific kind
        $complex = AcfValues::string($names['facility_place_subtype'] ?? null) === self::COMPLEX;
        $subtype = AcfValues::string($names[$complex ? 'facility_place_subtype_complex' : 'facility_place_subtype_building'] ?? null);

        $region = $names['facility_region'] ?? null;
        $parking = $names['facility_parking'] ?? null;
        $brand = $names['facility_brandorg'] ?? null;
        $brand = \is_array($brand) ? ($brand['schema_brandorg'] ?? null) : $brand;

        return [
            'id' => AcfValues::integer($term['id'] ?? null),
            'slug' => $slug,
            'title' => $title,
            'termName' => $termName,
            'regionId' => AcfValues::integer(\is_array($region) ? ($region[0] ?? null) : $region),
            'parentId' => AcfValues::integer($term['parent'] ?? null),
            'complex' => $complex,
            'subtype' => $subtype,
            'parkingId' => AcfValues::integer(\is_array($parking) ? ($parking[0] ?? null) : $parking),
            'photo' => AcfValues::truthy($names['facility_photo'] ?? null),
            'brandOrganization' => AcfValues::truthy($brand),
            'values' => $values,
        ];
    }
}
