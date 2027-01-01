<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

use Illuminate\Support\Str;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People\WorkdayIds;

/**
 * Maps a Find-a-Doc provider's plain values onto the `people` collection's `person`
 * blueprint (wordpress-importer#8).
 *
 * Covers the name parts, gender, the clinical-role switches, the NPI and Epic SER
 * identifiers, the Workday ids, the podcast guest name, the featured video, the short
 * academic bio, the research interests and the TRI research profile link. Rich text
 * (the clinical, academic and research bios and the clinical focus) is returned for
 * the creator to convert. Each switch the blueprint gates behind
 * another is set along with the switch that gates it: an appointment-taking provider
 * is in a clinical role giving direct patient care, a treatment team member is too, with
 * patients appointed to the team (the creator says the same of every published provider), a resident is a UAMS worker, and a provider with
 * Workday ids is a UAMS worker.
 *
 * WordPress stores `0` in place of an absent NPI or Epic SER id; that reads as absent.
 * The four Workday ids are read by `WorkdayIds`, as strings and verbatim.
 * A value the target field would refuse is reported rather than written.
 */
class ProviderFieldMapper
{
    /**
     * The generational suffixes the `person_name` fieldtype offers.
     *
     * @var list<string>
     */
    public const array GENERATIONAL_SUFFIXES = ['Jr.', 'Sr.', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'X'];

    /**
     * A name part that holds only initials, in the letters the host's `name` rule accepts.
     */
    private const string INITIALS_PATTERN = '/^[a-zA-Z\x{00C0}-\x{017F}](?:[.\s]+[a-zA-Z\x{00C0}-\x{017F}])*\.?$/uD';

    /**
     * The `gender` options, by WordPress value.
     *
     * @var array<string, string>
     */
    public const array GENDERS = ['female' => 'Female', 'male' => 'Male', 'other' => 'Other'];

    /**
     * Yes/no switches written as booleans, by WordPress key.
     *
     * @var array<string, string>
     */
    public const array SWITCHES = [
        'physician_primary_care' => 'primary_care_query',
        'physician_accepting_patients' => 'accepting_patients_query',
        'physician_referral_required' => 'referral_required',
        'physician_second_opinion' => 'second_opinions_query',
        'physician_hidden' => 'hidden_from_provider_list_query',
    ];

    /**
     * Plain text values copied as written, by WordPress key.
     *
     * @var array<string, string>
     */
    public const array TEXT = [
        'physician_podcast_name' => 'podcast_guest_name_uams_health_talk',
        'physician_short_clinical_bio' => 'bio_clinical_short',
        'physician_academic_short_bio' => 'bio_academic_short',
        // A staging field an editor rewrites as structured research interests
        'physician_research_interests' => 'research_interests_free_text',
    ];

    /**
     * Rich-text values the creator converts to Bard, by WordPress key.
     *
     * @var array<string, string>
     */
    public const array RICH_TEXT = [
        'physician_clinical_bio' => 'bio_clinical',
        'physician_clinical_focus' => 'clinical_focus',
        'physician_academic_bio' => 'bio_academic',
        'physician_research_bio' => 'bio_research',
    ];

    /**
     * The host's `tri_profile_url` rule, past its URL and UAMS-domain checks.
     */
    public const string TRI_PROFILE_PATTERN = '~^https://uams-triprofiles\.uams\.edu/profiles/display/\d+$~D';

    /**
     * The longest clinical focus the blueprint accepts, in characters of text.
     */
    public const int CLINICAL_FOCUS_LIMIT = 344;

    /**
     * Map a provider's postmeta.
     *
     * @param  array<string, string>  $meta  The provider's postmeta, one value per key
     * @return array{data: array<string, mixed>, richText: array<string, string>, unreadable: list<string>, notes: list<string>} The entry data, the rich text by handle, each value left out, and each value to check
     */
    public function map(array $meta): array
    {
        $data = [];
        $richText = [];
        $unreadable = [];
        $notes = [];
        $value = static fn (string $key): string => trim($meta[$key] ?? '');

        // The name parts
        $name = $this->personName($value('physician_first_name'), $value('physician_middle_name'), $value('physician_last_name'), $value('physician_pedigree'), $unreadable);

        if ($name !== null) {
            $data['person_name'] = $name;
        }

        // Gender, in the blueprint's casing
        $gender = $value('physician_gender');

        if ($gender !== '') {
            if (isset(self::GENDERS[strtolower($gender)])) {
                $data['gender'] = self::GENDERS[strtolower($gender)];
            } else {
                $unreadable[] = "physician_gender: '{$gender}' is not female, male or other";
            }
        }

        // Appointments, and the switches that gate them
        $appointments = $this->flag($value('physician_eligible_appointments'), 'physician_eligible_appointments', $unreadable);

        if ($appointments !== null) {
            $data['appointments_query'] = $appointments;
        }

        if ($appointments === true) {
            $data['clinical_role_query'] = true;
            $data['direct_patient_care_query'] = true;
            $data['appointments_individual_query'] = true;
        }

        // The other yes/no switches
        foreach (self::SWITCHES as $key => $handle) {
            $flag = $this->flag($value($key), $key, $unreadable);

            if ($flag !== null) {
                $data[$handle] = $flag;
            }
        }

        // A request not to have a clinical profile. A post never saved with the field holds none, so
        // it reads as off (#866)
        $disabled = $value('physician_profile_disable') === ''
            ? false
            : $this->flag($value('physician_profile_disable'), 'physician_profile_disable', $unreadable);

        if ($disabled !== null) {
            $data['clinical_profile_disable_query'] = $disabled;
        }

        // A resident is a UAMS worker. The stored trainee type radio decides when it holds a
        // key, and the old toggle only without it (#874)
        $resident = ProviderTraineeTypeMapper::storedResident($meta) ?? $this->flag($value('physician_resident'), 'physician_resident', $unreadable);

        if ($resident !== null) {
            $data['resident_query'] = $resident;
        }

        if ($resident === true) {
            $data['uams_worker_query'] = true;
        }

        // A treatment team member is seen as part of a team, so patients are appointed to the
        // team rather than to the provider. WordPress shows the switch only to a provider who is
        // not a resident and takes no individual appointments, and a hidden switch keeps its
        // stored value, so both are checked again here. A team member needs the same clinical
        // switches as a provider who takes appointments, less the individual one (#872)
        $treatmentTeam = $this->treatmentTeam(
            $this->flag($value('physician_treatment_team'), 'physician_treatment_team', $unreadable),
            $value('physician_treatment_team') === '',
            $appointments,
            $value('physician_eligible_appointments') === '',
            $resident,
            ($value(ProviderTraineeTypeMapper::META_KEY) !== '' && ProviderTraineeTypeMapper::storedResident($meta) === null) || ($resident === null && $value('physician_resident') !== ''),
        );

        if ($treatmentTeam !== null) {
            $data['treatment_team_query'] = $treatmentTeam;
        }

        if ($treatmentTeam === true) {
            $data['clinical_role_query'] = true;
            $data['direct_patient_care_query'] = true;
            $data['appointments_query'] = true;
            $data['appointments_individual_query'] = false;
        }

        // The identifiers, each with the switch that shows it
        foreach ([['physician_npi', 'npi', '/^\d{10}$/D', 'a 10-digit NPI'], ['physician_pid', 'epic_ser_id', '/^\d+$/D', 'an Epic SER id of digits']] as [$key, $handle, $pattern, $description]) {
            $id = $value($key);

            if ($id === '' || $id === '0') {
                $data["{$handle}_query"] = false;

                continue;
            }

            if (preg_match($pattern, $id) !== 1) {
                $unreadable[] = "{$key}: '{$id}' is not {$description}";

                continue;
            }

            $data["{$handle}_query"] = true;
            $data[$handle] = $id;
        }

        // The Workday ids, written verbatim (#78)
        $data = [...$data, ...WorkdayIds::fields(WorkdayIds::read(static fn (string $kind): string => $value("physician_workday_{$kind}_id")))];

        // Plain text, and the featured video
        foreach (self::TEXT as $key => $handle) {
            if ($value($key) !== '') {
                $data[$handle] = $value($key);
            }
        }

        $video = $value('physician_youtube_link');

        if ($video !== '') {
            if (filter_var($video, FILTER_VALIDATE_URL) !== false) {
                $data['clinical_video_url'] = $video;
            } else {
                $unreadable[] = "physician_youtube_link: '{$video}' is not a URL";
            }
        }

        // The TRI research profile, when the host's rule accepts it
        $profile = $value('physician_research_profiles_link');

        if ($profile !== '') {
            if (preg_match(self::TRI_PROFILE_PATTERN, $profile) === 1) {
                $data['research_profile_url'] = $profile;
            } else {
                $unreadable[] = "physician_research_profiles_link: '{$profile}' is not a TRI research profile URL";
            }
        }

        // Rich text, for the creator to convert
        foreach (self::RICH_TEXT as $key => $handle) {
            if ($value($key) !== '') {
                $richText[$handle] = $value($key);
            }
        }

        $focus = html_entity_decode(strip_tags($value('physician_clinical_focus')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $length = mb_strlen(trim((string) preg_replace('/\s+/u', ' ', $focus)));

        if ($length > self::CLINICAL_FOCUS_LIMIT) {
            $notes[] = "clinical focus is {$length} characters, over the ".self::CLINICAL_FOCUS_LIMIT.'-character limit';
        }

        return ['data' => $data, 'richText' => $richText, 'unreadable' => $unreadable, 'notes' => $notes];
    }

    /**
     * Build the `person_name` value.
     *
     * @param  string  $first  The first name
     * @param  string  $middle  The middle name
     * @param  string  $last  The last name
     * @param  string  $suffix  The generational suffix
     * @param  list<string>  $unreadable  Each value left out, added to
     * @return ?array<string, mixed> The value, or null when the provider has no name parts
     */
    private function personName(string $first, string $middle, string $last, string $suffix, array &$unreadable): ?array
    {
        if ($first === '' && $middle === '' && $last === '' && $suffix === '') {
            return null;
        }

        // A suffix the fieldtype does not offer is left out. No suffix is numeric, so a loose
        // comparison finds the same ones
        // @pest-mutate-ignore: TrueToFalse
        if ($suffix !== '' && ! \in_array($suffix, self::GENERATIONAL_SUFFIXES, true)) {
            $unreadable[] = "physician_pedigree: '{$suffix}' is not a generational suffix the name field offers";
            $suffix = '';
        }

        return [
            'first_name' => ['text' => self::initialsWithoutPeriods($first), 'phonetic_text' => ''],
            'no_middle_name' => $middle === '',
            'middle_name' => ['text' => self::initialsWithoutPeriods($middle), 'phonetic_text' => ''],
            'no_nickname' => true,
            'nickname' => ['text' => '', 'phonetic_text' => ''],
            'last_name' => ['text' => self::initialsWithoutPeriods($last), 'phonetic_text' => ''],
            'no_generational_suffix' => $suffix === '',
            'generational_suffix' => $suffix === '' ? null : $suffix,
        ];
    }

    /**
     * Write a name part that holds only initials without its periods, one space between them.
     *
     * The host's `name` rule refuses an initial with a period and no name after it, and the
     * display adds the period. A part that only opens with initials is left as it is.
     *
     * @param  string  $part  The name part
     * @return string The part to store
     */
    private static function initialsWithoutPeriods(string $part): string
    {
        if (\preg_match(self::INITIALS_PATTERN, $part) !== 1) {
            return $part;
        }

        return Str::squish(\str_replace('.', ' ', $part));
    }

    /**
     * Decide whether a provider is a treatment team member.
     *
     * An unset switch reads as not a team member, and one that could not be read leaves the
     * answer open. When the switch is on, an appointments value, a trainee type or a
     * resident toggle that could not be read leaves it open too, since any of them could
     * rule the provider out; each is already reported.
     *
     * @param  ?bool  $switch  The treatment team switch, or null when unset or unreadable
     * @param  bool  $switchUnset  Whether the switch is unset rather than unreadable
     * @param  ?bool  $appointments  Whether patients are appointed to the provider, or null when unset or unreadable
     * @param  bool  $appointmentsUnset  Whether the appointments value is unset rather than unreadable
     * @param  ?bool  $resident  Whether the provider is a resident, or null when unset or unreadable
     * @param  bool  $residentUnread  Whether a stored trainee type, or a resident toggle that decides, could not be read
     * @return ?bool Whether the provider is a team member, or null when that cannot be decided
     */
    private function treatmentTeam(?bool $switch, bool $switchUnset, ?bool $appointments, bool $appointmentsUnset, ?bool $resident, bool $residentUnread): ?bool
    {
        if ($switch === null) {
            return $switchUnset ? false : null;
        }

        if ($switch === false || $appointments === true || $resident === true) {
            return false;
        }

        if (($appointments === null && ! $appointmentsUnset) || $residentUnread) {
            return null;
        }

        return true;
    }

    /**
     * Read a `0`/`1` switch.
     *
     * @param  string  $value  The stored value
     * @param  string  $key  The meta key, for the report
     * @param  list<string>  $unreadable  Each value left out, added to
     * @return ?bool The switch, or null when it is unset or unreadable
     */
    private function flag(string $value, string $key, array &$unreadable): ?bool
    {
        if ($value === '') {
            return null;
        }

        if ($value === '0' || $value === '1') {
            return $value === '1';
        }

        $unreadable[] = "{$key}: '{$value}' is not 0 or 1";

        return null;
    }
}
