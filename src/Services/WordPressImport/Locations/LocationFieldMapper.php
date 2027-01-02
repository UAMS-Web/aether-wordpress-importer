<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations;

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\AcfValues;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\UsPhoneNumber;

/**
 * Maps a WordPress location's plain ACF values onto `clinical_locations` fields
 * (wordpress-importer#7).
 *
 * The tables below are the rows of the #7 field mapping whose disposition is a
 * one-to-one copy: a `0`/`1` switch to a `true_false`, a text or phone to a text, a
 * choice whose WordPress values equal the Statamic option keys, and a date. The
 * building floor becomes `facility_level`, where WordPress `0` (a single-story
 * building) is the option `false`, and the ACF map becomes the `map` GPS field's
 * `lat`, `lng` and `zoom` array. Each Google Business Profile attribute radio takes
 * WordPress `notapplicable`, `0` or `1`
 * as the option `notapplicable`, `false` or `true`. Each
 * Statamic handle was checked against the `location` blueprint in
 * `UAMS-Web/aether-clinical` (reconciled on #7 2026-12-09). Rich text is returned
 * separately, keyed by its Statamic handle, for the creator to convert to Bard.
 *
 * Four mapping rows name a WordPress switch that neither the Find-a-Doc plugin's
 * location field group nor any location on uamshealth.com carries
 * (`location_parking_query`, `location_interpreter_query`,
 * `location_accepting_new_patients_query`, `location_appointments_required_query`,
 * read 2026-12-09), so their Statamic switches are left at the blueprint default.
 *
 * A value WordPress left empty is not written, so the blueprint's default applies,
 * except `provider_qualification`, whose default the creator writes (#867).
 * A switch or choice holding a value the field does not accept is not written
 * either, and is reported.
 */
final class LocationFieldMapper
{
    /**
     * `0`/`1` switches, WordPress meta key to Statamic handle.
     *
     * @var array<string, string>
     */
    public const array SWITCHES = [
        'location_prepend_the' => 'prepend_the',
        'location_hidden' => 'hidden_query',
        'location_address_override_parent' => 'parent_address_override_query',
        'location_address_override_parent_street' => 'parent_address_override_street_query',
        'location_address_override_parent_facility' => 'parent_address_override_facility_query',
        'location_address_override_parent_unit' => 'parent_address_override_unit_query',
        'location_address_override_parent_map' => 'parent_address_override_map_query',
        'location_building_query' => 'facility_query',
        'location_parking_override_parent' => 'parent_parking_override_query',
        'location_prescription_query' => 'prescription_query',
        'location_appointments_query' => 'appointments_schedule_query',
        'location_ac_appointments_query' => 'ac_appointments_query',
        'location_clinic_phone_query' => 'phone_appointment_query',
        'location_appointment_phone_query' => 'phone_appointment_return_query',
        'location_image_override_parent' => 'image_parent_override_query',
        'location_image_override_parent_featured' => 'featured_image_parent_override_query',
        'location_image_override_parent_wayfinding' => 'wayfinding_image_parent_override_query',
        'location_image_override_parent_gallery' => 'gallery_image_parent_override_query',
        'location_hours_group_location_hours_variable' => 'hours_variable_query',
        'location_hours_group_location_telemed_query' => 'telemed_query',
        'location_scheduling_query' => 'mychart_scheduling_query',
        'location_closing' => 'closing_query',
        'location_closing_telemed' => 'closing_telemed_available_query',
        'location_schema_gmb_query' => 'google_business_profile_query',
        'location_gmb_exclude' => 'google_business_profile_exclude_query',
        'location_gmb_exclude_providers' => 'google_business_profile_exclude_providers_query',
        'location_gmb_prefix' => 'google_business_profile_prefix_query',
        'location_npi_query' => 'npi_query',
    ];

    /**
     * The phone numbers, by WordPress meta key: each is stored in E.164, as the host's
     * `phone` fieldtype stores it.
     *
     * @var array<string, string>
     */
    public const array PHONES = [
        'location_phone' => 'phone',
        'location_ac_appointments_primary' => 'ac_appointments_primary',
        'location_ac_appointments_specialty' => 'ac_appointments_specialty',
        'location_new_appointments_phone' => 'phone_appointment_new',
        'location_return_appointments_phone' => 'phone_appointment_return',
        'location_fax' => 'fax',
    ];

    /**
     * Text and phone values, WordPress meta key to Statamic handle.
     *
     * @var array<string, string>
     */
    public const array TEXTS = [
        'location_suite' => 'suite',
        'location_short_desc' => 'short_desc',
        'location_youtube_link' => 'video_url',
        'location_scheduling_title_general' => 'mychart_scheduling_title_general',
        'location_scheduling_intro_general' => 'mychart_scheduling_intro_general',
        'location_web_name' => 'external_website_label',
        'location_alert_heading' => 'alert_heading',
        'location_va_station_id' => 'va_substation_id',
        'location_hospital_aha_id' => 'ahaid',
        'location_hospital_aha_name' => 'hospital_aha_name',
        'location_hospital_ccn_id' => 'hospital_ccn_id',
        'location_hospital_ccn_name' => 'hospital_ccn_name',
    ];

    /**
     * The Google Business Profile attribute radios (decision 28 of the #7 field mapping),
     * WordPress meta key to the Statamic handle. Some WordPress keys carry no
     * `location_gmb_` prefix; every Statamic handle carries `google_business_profile_`.
     *
     * @var array<string, string>
     */
    public const array GBP_ATTRIBUTES = [
        'location_gmb_has_hearing_loop' => 'google_business_profile_has_hearing_loop',
        'location_gmb_has_auracast_broadcast_audio' => 'google_business_profile_has_auracast_broadcast_audio',
        'has_wheelchair_accessible_entrance' => 'google_business_profile_has_wheelchair_accessible_entrance',
        'location_gmb_has_wheelchair_accessible_parking' => 'google_business_profile_has_wheelchair_accessible_parking',
        'has_wheelchair_accessible_restroom' => 'google_business_profile_has_wheelchair_accessible_restroom',
        'location_gmb_has_wheelchair_accessible_seating' => 'google_business_profile_has_wheelchair_accessible_seating',
        'location_gmb_has_restroom_unisex' => 'google_business_profile_has_restroom_unisex',
        'has_restroom' => 'google_business_profile_has_restroom',
        'location_gmb_wi_fi' => 'google_business_profile_wi_fi',
        'location_gmb_has_lactation_space' => 'google_business_profile_has_lactation_space',
        'location_gmb_welcomes_lgbtq' => 'google_business_profile_welcomes_lgbtq',
        'location_gmb_is_transgender_safespace' => 'google_business_profile_is_transgender_safespace',
        'location_gmb_allows_dogs_inside' => 'google_business_profile_allows_dogs_inside',
        'location_gmb_allows_dogs_offleash' => 'google_business_profile_allows_dogs_offleash',
        'location_gmb_allows_dogs_outside' => 'google_business_profile_allows_dogs_outside',
        'requires_appointments' => 'google_business_profile_requires_appointments',
        'location_gmb_offers_online_classes' => 'google_business_profile_offers_online_classes',
        'location_gmb_has_onsite_services' => 'google_business_profile_has_onsite_services',
        'location_gmb_has_outdoor_services' => 'google_business_profile_has_outdoor_services',
        'location_gmb_offers_home_visits' => 'google_business_profile_offers_home_visits',
    ];

    /**
     * The attribute radio option for each WordPress value; PHP stores `0` and `1` as
     * integer keys, which an isset() on the string value still finds.
     *
     * @var array<int|string, string>
     */
    public const array GBP_OPTIONS = ['notapplicable' => 'notapplicable', '0' => 'false', '1' => 'true'];

    /**
     * The `facility_level` option for each `location_building_floor` value. PHP stores the
     * numeric floors as integer keys, which an isset() on the string value still finds.
     *
     * @var array<int|string, string>
     */
    public const array FACILITY_LEVELS = ['0' => 'false', 'B' => 'B', 'G' => 'G', '1' => '1', '2' => '2', '3' => '3', '4' => '4', '5' => '5', '6' => '6', '7' => '7', '8' => '8', '9' => '9', '10' => '10', '11' => '11', '12' => '12', '13' => '13', '14' => '14', '15' => '15', '16' => '16', '17' => '17', '18' => '18', '19' => '19', '20' => '20'];

    /**
     * Choices whose WordPress values equal the Statamic option keys, by WordPress key:
     * the Statamic handle and the accepted values.
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    public const array CHOICES = [
        'location_alert_modification' => ['alert_modification', ['nothing', 'suppress', 'override', 'prepend', 'append']],
        'location_alert_color' => ['alert_color', ['inherit', 'alert-success', 'alert-danger', 'alert-warning', 'alert-info']],
        'location_prescription_type' => ['prescription_type', ['pharm', 'clinic', 'custom']],
        'location_hours_group_location_telemed_patients' => ['telemed_patients', ['all', 'existing', 'new']],
        'provider_qualification' => ['provider_qualification', [self::DEFAULT_PROVIDER_QUALIFICATION, 'every_provider', 'treatment_team']],
    ];

    /**
     * How providers qualify at a location whose post stores no choice the field offers.
     *
     * The creator writes it, so every imported location states its rule (#867).
     */
    public const string DEFAULT_PROVIDER_QUALIFICATION = 'usual_rules';

    /**
     * Two-way button groups stored as a `true_false`, with the value that means true and the one that means false.
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    public const array PAIRS = [
        'location_closing_length' => ['closing_permanent_query', 'permanent', 'temporary'],
        'location_reopen_known' => ['reopening_date_query', 'date', 'tbd'],
    ];

    /**
     * ACF date pickers, stored as `Ymd`, WordPress meta key to Statamic handle.
     *
     * @var array<string, string>
     */
    public const array DATES = [
        'location_closing_date' => 'closing_date',
        'location_reopen_date' => 'reopening_date',
    ];

    /**
     * Rich text, WordPress meta key to the Statamic Bard handle.
     *
     * @var array<string, string>
     */
    public const array RICH_TEXT = [
        'location_parking' => 'parking_instructions',
        'location_direction' => 'directions_from_parking',
        'location_prescription' => 'prescription',
        'location_appointment' => 'setting_up_appointment_info',
        'location_appointment_bring' => 'bring_to_appointment_info',
        'location_appointment_expect' => 'expect_at_appointment_info',
        'location_alert_body' => 'alert_body',
        'location_closing_info' => 'closing_info',
        'location_hours_group_location_hours_variable_info' => 'variable_hours_description',
        'location_hours_group_location_after_hours' => 'after_hours_description',
    ];

    /**
     * The parking inherit switches, with the WordPress override switch each inverts and the copy each falls back to.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const array PARKING_INHERIT = [
        'parking_instructions_inherit_query' => ['location_parking_override_parent_parking', 'location_parking'],
        'directions_from_parking_inherit_query' => ['location_parking_override_parent_directions', 'location_direction'],
    ];

    /**
     * The address parts, WordPress meta key to the `address` subfield.
     *
     * @var array<string, string>
     */
    public const array ADDRESS = [
        'location_address_1' => 'street_address',
        'location_city' => 'city',
        'location_state' => 'state_province_region_american',
        'location_zip' => 'postal_code',
    ];

    /**
     * The state of an address whose export has no `location_state` row: the field's default, which WordPress prints (#1398).
     */
    public const string DEFAULT_STATE = 'AR';

    /**
     * Every entry field `map()` can write, its rich-text handles included (#1190).
     *
     * An overwriting import keeps every stored field it does not write (#1176), so the
     * creator writes each of these on every import, `null` where there is no value.
     *
     * @return list<string> The fields, in a fixed order
     */
    public static function fields(): array
    {
        return [
            ...array_values(self::SWITCHES),
            ...array_column(self::PAIRS, 0),
            ...array_values(self::TEXTS),
            ...array_values(self::PHONES),
            ...array_values(self::GBP_ATTRIBUTES),
            'facility_level',
            'map',
            ...array_column(self::CHOICES, 0),
            ...array_values(self::DATES),
            'address',
            ...array_keys(self::PARKING_INHERIT),
            'external_website_url',
            ...array_values(self::RICH_TEXT),
        ];
    }

    /**
     * Map a location's plain values.
     *
     * @param  array<string, string>  $meta  The location's postmeta, one value per key
     * @return array{data: array<string, mixed>, richText: array<string, string>, unreadable: list<string>} The entry data, the HTML for each Bard handle, and a description of each value left out
     */
    public function map(
        array $meta
    ): array {
        $data = [];
        $unreadable = [];

        // Switches
        foreach (self::SWITCHES as $key => $handle) {
            $value = trim($meta[$key] ?? '');

            if ($value === '1' || $value === '0') {
                $data[$handle] = $value === '1';
            } elseif ($value !== '') {
                $unreadable[] = "{$key}: '{$value}' is not 0 or 1";
            }
        }

        // Two-way button groups
        foreach (self::PAIRS as $key => [$handle, $yes, $no]) {
            $value = trim($meta[$key] ?? '');

            if ($value === $yes || $value === $no) {
                $data[$handle] = $value === $yes;
            } elseif ($value !== '') {
                $unreadable[] = "{$key}: '{$value}' is not {$yes} or {$no}";
            }
        }

        // Texts
        foreach (self::TEXTS as $key => $handle) {
            $value = trim($meta[$key] ?? '');

            if ($value !== '') {
                $data[$handle] = $value;
            }
        }

        // Phone numbers, in E.164
        foreach (self::PHONES as $key => $handle) {
            $value = trim($meta[$key] ?? '');
            $phone = UsPhoneNumber::toE164($value);

            if ($phone !== null) {
                $data[$handle] = $phone;
            } elseif ($value !== '') {
                $unreadable[] = "{$key}: '{$value}' is not a U.S. phone number";
            }
        }

        // The Google Business Profile attributes, each a not applicable, no or yes radio
        foreach (self::GBP_ATTRIBUTES as $key => $handle) {
            $value = trim($meta[$key] ?? '');

            if (isset(self::GBP_OPTIONS[$value])) {
                $data[$handle] = self::GBP_OPTIONS[$value];
            } elseif ($value !== '') {
                $unreadable[] = "{$key}: '{$value}' is not notapplicable, 0 or 1";
            }
        }

        // The building floor, and the GPS location of the entrance
        $floor = trim($meta['location_building_floor'] ?? '');

        if (isset(self::FACILITY_LEVELS[$floor])) {
            $data['facility_level'] = self::FACILITY_LEVELS[$floor];
        } elseif ($floor !== '') {
            $unreadable[] = "location_building_floor: '{$floor}' is not a floor the facility level offers";
        }

        $map = trim($meta['location_map'] ?? '');

        if ($map !== '') {
            // A serialized ACF map; objects are refused so nothing is instantiated
            $coordinates = str_starts_with($map, 'a:') ? AcfValues::coordinates(@unserialize($map, ['allowed_classes' => false])) : null;

            if ($coordinates !== null) {
                $data['map'] = $coordinates;
            } else {
                $unreadable[] = 'location_map: the map holds no latitude and longitude';
            }
        }

        // Choices
        foreach (self::CHOICES as $key => [$handle, $options]) {
            $value = trim($meta[$key] ?? '');

            // Every option is a non-numeric string, which a loose comparison matches only by equality too
            // @pest-mutate-ignore: TrueToFalse
            if (\in_array($value, $options, true)) {
                $data[$handle] = $value;
            } elseif ($value !== '') {
                $unreadable[] = "{$key}: '{$value}' is not one of ".implode(', ', $options);
            }
        }

        // Dates
        foreach (self::DATES as $key => $handle) {
            $value = trim($meta[$key] ?? '');

            if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $value, $parts) === 1 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                $data[$handle] = "{$parts[1]}-{$parts[2]}-{$parts[3]}";
            } elseif ($value !== '') {
                $unreadable[] = "{$key}: '{$value}' is not a date";
            }
        }

        // The address, written only when some part of it is filled
        $address = [];

        foreach (self::ADDRESS as $key => $subfield) {
            $value = trim($meta[$key] ?? '');

            if ($value !== '') {
                $address[$subfield] = $value;
            }
        }

        if ($address !== []) {
            // WordPress answers the field's default only when no row is stored: a blank row stays blank
            if (! \array_key_exists('location_state', $meta)) {
                $address[self::ADDRESS['location_state']] = self::DEFAULT_STATE;
            }

            $data['address'] = [...$address, 'preset' => 'american'];
        }

        // ---
        // The parking inherit switches: the inverse of the location's override switch
        // where WordPress saved one, otherwise off when the location carries its own
        // copy, as the #7 reconciliation decided. With neither, the default applies.
        // ---
        foreach (self::PARKING_INHERIT as $handle => [$overrideKey, $copyKey]) {
            $override = trim($meta[$overrideKey] ?? '');

            if ($override === '1' || $override === '0') {
                $data[$handle] = $override === '0';
            } elseif ($override !== '') {
                $unreadable[] = "{$overrideKey}: '{$override}' is not 0 or 1";
            } elseif (trim($meta[$copyKey] ?? '') !== '') {
                $data[$handle] = false;
            }
        }

        // The external website keeps only its URL
        $url = $this->linkUrl($meta['location_url'] ?? '');

        if ($url !== null) {
            $data['external_website_url'] = $url;
        } elseif (trim($meta['location_url'] ?? '') !== '') {
            $unreadable[] = 'location_url: the stored link carries no URL';
        }

        // Rich text, for the creator to convert
        $richText = [];

        foreach (self::RICH_TEXT as $key => $handle) {
            $value = trim($meta[$key] ?? '');

            if ($value !== '') {
                $richText[$handle] = $value;
            }
        }

        return ['data' => $data, 'richText' => $richText, 'unreadable' => $unreadable];
    }

    /**
     * Read the URL out of an ACF link value.
     *
     * ACF stores a link as a serialized array of `title`, `url` and `target`, or as the
     * bare URL when the field returns one.
     *
     * @param  string  $value  The stored value
     * @return ?string The URL, or null when there is none
     */
    private function linkUrl(
        string $value
    ): ?string {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        // A serialized link; objects are refused so nothing is instantiated
        if (str_starts_with($value, 'a:')) {
            $link = @unserialize($value, ['allowed_classes' => false]);
            $url = \is_array($link) && \is_string($link['url'] ?? null) ? trim($link['url']) : '';

            return $url !== '' ? $url : null;
        }

        return $value;
    }
}
