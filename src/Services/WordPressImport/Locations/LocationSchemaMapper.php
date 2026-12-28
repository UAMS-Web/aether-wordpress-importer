<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations;

use Closure;
use Illuminate\Support\Str;

/**
 * Maps a WordPress location's schema fields (wordpress-importer#7).
 *
 * The location field group clones its schema fields from `group_uamswp_schema.json` with
 * `prefix_name` off, so WordPress stores them under the schema group's own keys
 * (`schema_*`), not the `location_schema_*` names the editor shows. Per the #7 field mapping:
 *
 * - `schema_brandorg_query` `0` or `1` becomes `brand_organization_query` false or true.
 *   The third-party brand it names (`schema_brandorg`) is linked by `LocationBrandMatcher`.
 * - `schema_google_cid` becomes `google_business_profile_cid` when it is digits.
 * - `schema_localbusiness_single` becomes `schema_medicalorganization_subtype` when it is one
 *   of the field's starting types. WordPress stores `0` for "none", which clears a saved
 *   subtype on a rerun.
 * - `schema_medicalspecialty_multiple`, a serialized list of schema.org `MedicalSpecialty`
 *   members, becomes `schema_medicalspecialty`. WordPress stores `0` for "none", which
 *   clears a saved specialty on a rerun.
 * - The `schema_additionalType`, `schema_alternatename` and `schema_sameas` repeaters become
 *   `new_set` rows in `schema_additional_type` (`uri`), `alternate_name` (`text`) and
 *   `same_as` (`url`).
 *
 * A value the field does not accept is left out and reported. An empty value or row is
 * not written.
 */
final class LocationSchemaMapper
{
    /**
     * The types `schema_medicalorganization_subtype` offers.
     *
     * @var list<string>
     */
    public const array SUBTYPES = ['Hospital', 'MedicalClinic', 'Pharmacy', 'Dentist', 'DiagnosticLab'];

    /**
     * Each schema repeater: its WordPress row field, the Statamic field and the row's handle.
     *
     * @var array<string, array{string, string, string}>
     */
    private const array REPEATERS = [
        'schema_additionalType' => ['schema_additionalType_uri', 'schema_additional_type', 'uri'],
        'schema_alternatename' => ['schema_alternatename_text', 'alternate_name', 'text'],
        'schema_sameas' => ['schema_sameas_url', 'same_as', 'url'],
    ];

    /**
     * Makes each row's id.
     */
    private readonly Closure $rowId;

    /**
     * Every entry field `map()` can write (#1190).
     *
     * @return list<string> The fields, in a fixed order
     */
    public static function fields(): array
    {
        return [
            'brand_organization_query',
            'google_business_profile_cid',
            'schema_medicalorganization_subtype',
            'schema_medicalspecialty',
            ...array_column(self::REPEATERS, 1),
        ];
    }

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
     * Map a location's schema fields.
     *
     * @param  array<string, string>  $meta  The location's postmeta, one value per key
     * @return array{data: array<string, mixed>, unreadable: list<string>} The entry data, and a description of each value left out
     */
    public function map(
        array $meta
    ): array {
        $data = [];
        $unreadable = [];

        // The brand switch: WordPress keeps 0 for the UAMS brand and 1 for a third party
        $brand = trim($meta['schema_brandorg_query'] ?? '');

        if ($brand === '0' || $brand === '1') {
            $data['brand_organization_query'] = $brand === '1';
        } elseif ($brand !== '') {
            $unreadable[] = "schema_brandorg_query: '{$brand}' is not 0 or 1";
        }

        // The Google Business Profile CID is a number
        $cid = trim($meta['schema_google_cid'] ?? '');

        if (ctype_digit($cid)) {
            $data['google_business_profile_cid'] = $cid;
        } elseif ($cid !== '') {
            $unreadable[] = "schema_google_cid: '{$cid}' is not digits";
        }

        // The MedicalOrganization subtype, one of the field's starting types
        $subtype = trim($meta['schema_localbusiness_single'] ?? '');

        // The subtypes are letters only, so a loose comparison finds the same ones
        // @pest-mutate-ignore: TrueToFalse
        if (\in_array($subtype, self::SUBTYPES, true)) {
            $data['schema_medicalorganization_subtype'] = $subtype;
        } elseif ($subtype === '0') {
            // The field's "none" choice clears a saved subtype on a rerun
            $data['schema_medicalorganization_subtype'] = null;
        } elseif ($subtype !== '') {
            $unreadable[] = "schema_localbusiness_single: '{$subtype}' is not one of ".implode(', ', self::SUBTYPES);
        }

        $specialties = $this->specialties($meta['schema_medicalspecialty_multiple'] ?? '', $unreadable);

        if ($specialties !== []) {
            $data['schema_medicalspecialty'] = $specialties;
        }

        // The three text repeaters, one row per non-empty value
        foreach (self::REPEATERS as $repeater => [$field, $handle, $key]) {
            $rows = [];
            $count = $meta[$repeater] ?? '0';

            // A blank count reads no rows; any other count that is not digits is reported, as its rows go unread
            if (! ctype_digit($count)) {
                if ($count !== '') {
                    $unreadable[] = "{$repeater}: row count '{$count}' is not digits";
                }

                continue;
            }

            // A string of digits compares as the number it holds
            // @pest-mutate-ignore: RemoveIntegerCast
            $total = (int) $count;

            // The rows by index, from 0; a hand-written loop bound could only be mutated into an endless loop
            $indexes = $total > 0 ? range(0, $total - 1) : [];

            foreach ($indexes as $row) {
                $value = trim($meta["{$repeater}_{$row}_{$field}"] ?? '');

                if ($value !== '') {
                    $rows[] = ['id' => ($this->rowId)(), 'type' => 'new_set', 'enabled' => true, $key => $value];
                }
            }

            if ($rows !== []) {
                $data[$handle] = $rows;
            }
        }

        return ['data' => $data, 'unreadable' => $unreadable];
    }

    /**
     * Read the medical specialties.
     *
     * @param  string  $value  The stored `schema_medicalspecialty_multiple` value
     * @param  list<string>  $unreadable  Collects a description of each value left out
     * @return list<string>|null The schema.org `MedicalSpecialty` member names, or null for an explicit "None"
     */
    private function specialties(
        string $value,
        array &$unreadable
    ): ?array {
        if (trim($value) === '') {
            return [];
        }

        $list = @unserialize($value, ['allowed_classes' => false]);

        if (! \is_array($list)) {
            $unreadable[] = "schema_medicalspecialty_multiple: '{$value}' is not a list";

            return [];
        }

        if (\count($list) === 1 && \in_array(reset($list), ['0', 0], true)) {
            return null;
        }

        $specialties = [];

        foreach ($list as $member) {
            // WordPress keeps 0 for "none"
            if (in_array($member, ['0', 0, ''], true)) {
                continue;
            }

            if (! \is_string($member) || preg_match('/^[A-Z][A-Za-z]+$/', $member) !== 1) {
                $unreadable[] = 'schema_medicalspecialty_multiple: '.var_export($member, true).' is not a schema.org member name';

                continue;
            }

            // A member name is letters only, so a loose comparison finds the same ones
            // @pest-mutate-ignore: TrueToFalse
            if (! \in_array($member, $specialties, true)) {
                $specialties[] = $member;
            }
        }

        return $specialties;
    }
}
