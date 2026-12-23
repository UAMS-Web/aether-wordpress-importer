<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

use Closure;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationTermMatcher;

/**
 * Maps a Find-a-Doc resident's `physician_resident_profile_group` onto the `person`
 * blueprint (wordpress-importer#8). WordPress shows the group only to a resident, so it
 * is read only for one, as `ProviderTraineeTypeMapper::isResident()` decides (#874); on
 * anyone else its values are left over from an earlier edit and are not imported. The medical school in the group is mapped by
 * `ProviderEducationMapper`.
 *
 * - The hometown sets `home_country_query` (`us` unless the hometown is outside the U.S.,
 *   then `canada` or `other` by its country) and, when there is a city, the matching
 *   `hometown_*` address. A state without a city is not read: the WordPress select
 *   defaults to its first choice, Alabama, so it says nothing on its own. A state,
 *   province or country is stored as the code the `address` fieldtype keys it by, read
 *   from the host's place lists; one with no code is reported.
 * - The academic department becomes `resident_academic_department`, the `organizations`
 *   entry with the same slug that holds one of `RESIDENT_UNIT_ROLES` (#1104); none is
 *   created.
 * - The chief-resident switch becomes `resident_chief_query`, and the residency year
 *   `resident_academic_year`, the existing `residency_years` term with the year's slug or
 *   title, set only for a resident who is not chief, as the host shows it.
 */
final class ProviderResidentMapper
{
    /**
     * The group's postmeta key prefix.
     */
    public const string PREFIX = 'physician_resident_profile_group_physician_resident_';

    /**
     * The `organization_role` values `resident_academic_department` may hold, in the order
     * the people package lists them (aether-people#417, #1104).
     *
     * @var list<string>
     */
    public const array RESIDENT_UNIT_ROLES = ['department_academic', 'division_academic', 'program_academic_residency', 'campus'];

    /**
     * The host enum each place list is read from, with the methods giving its code and name.
     *
     * @var array<string, array{string, string, string}>
     */
    public const array PLACES = [
        'states' => ['UAMSWeb\Aether\Enums\State', 'postal', 'fullName'],
        'provinces' => ['UAMSWeb\Aether\Enums\CanadianProvince', 'postal', 'fullName'],
        'countries' => ['UAMSWeb\Aether\Enums\Country', 'alpha2', 'country_name'],
    ];

    /**
     * Reads a place list as code to name.
     *
     * @var Closure(string): array<string, string>
     */
    private readonly Closure $places;

    /**
     * Reads a taxonomy's terms as slug to title.
     *
     * @var Closure(string): ?array<array-key, string>
     */
    private readonly Closure $termsFor;

    /**
     * Lists the `organizations` entries holding one of the given roles as slug to id.
     *
     * @var Closure(list<string>): array<string, string>
     */
    private readonly Closure $academicUnits;

    /**
     * The entries `resident_academic_department` may hold, once read.
     *
     * @var ?array<string, string>
     */
    private ?array $academicUnitIds = null;

    /**
     * Create the mapper.
     *
     * @param  (Closure(string): array<string, string>)|null  $places  Reads a `PLACES` list as code to name; reads the host's enums when null
     * @param  (Closure(string): ?array<array-key, string>)|null  $termsFor  Reads a taxonomy's terms as slug to title; reads Statamic when null
     * @param  (Closure(list<string>): array<string, string>)|null  $academicUnits  Lists the `organizations` entries holding one of the given roles as slug to id; reads Statamic when null
     */
    public function __construct(
        ?Closure $places = null,
        ?Closure $termsFor = null,
        ?Closure $academicUnits = null
    ) {
        $this->places = $places ?? self::hostPlaces(...);
        $this->termsFor = $termsFor ?? LocationTermMatcher::hostTerms(...);
        $this->academicUnits = $academicUnits ?? ProviderTitleMapper::academicUnitIds(...);
    }

    /**
     * Map a resident's profile group.
     *
     * @param  array<string, string>  $meta  The provider's postmeta, one value per key
     * @param  Closure(string): array<array-key, array{slug: string, name: string}>  $terms  The export's terms in one taxonomy, by term id
     * @return array{data: array<string, mixed>, unreadable: list<string>} The fields, and each value left out
     */
    public function map(array $meta, Closure $terms): array
    {
        $data = [];
        $unreadable = [];

        // Only a resident's group is read
        if (! ProviderTraineeTypeMapper::isResident($meta)) {
            return ['data' => $data, 'unreadable' => $unreadable];
        }

        $value = static fn (string $key): string => trim(html_entity_decode($meta[self::PREFIX.$key] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        // The hometown
        $this->hometown($value('hometown_international'), $value('hometown_city'), $value('hometown_state'), $value('hometown_country'), $data, $unreadable);

        // The academic department, an organization holding one of the resident roles
        $departmentId = $value('academic_department');

        if ($departmentId !== '') {
            $department = $terms('academic_department')[$departmentId] ?? null;
            $this->academicUnitIds ??= ($this->academicUnits)(self::RESIDENT_UNIT_ROLES);
            $id = $department === null ? null : ProviderTitleMapper::academicUnitId($this->academicUnitIds, $department['slug']);

            if ($id !== null) {
                $data['resident_academic_department'] = $id;
            } elseif ($department !== null) {
                $unreadable[] = "physician_resident_academic_department: '{$department['slug']}' ({$department['name']}) has no academic-unit organizations entry";
            } else {
                $unreadable[] = "physician_resident_academic_department: {$departmentId} is not in the export";
            }
        }

        // Chief resident, and otherwise the residency year
        $chief = $value('academic_chief');
        $isChief = $chief === '1';

        if ($chief === '1' || $chief === '0') {
            $data['resident_chief_query'] = $isChief;
        } elseif ($chief !== '') {
            $unreadable[] = "physician_resident_academic_chief: '{$chief}' is not 0 or 1";
        }

        $yearId = $value('academic_year');
        $year = $terms('residency_year')[$yearId] ?? null;

        if ($yearId !== '' && $year === null) {
            $unreadable[] = "physician_resident_academic_year: {$yearId} is not in the export";
        } elseif ($year !== null && $isChief) {
            $unreadable[] = "physician_resident_academic_year: '{$year['name']}' left out, as a chief resident has no residency year";
        } elseif ($year !== null) {
            $slug = $this->term('residency_years', $year['slug'], $year['name']);

            if ($slug !== null) {
                $data['resident_academic_year'] = $slug;
            } else {
                $unreadable[] = "physician_resident_academic_year: '{$year['slug']}' ({$year['name']}) has no residency_years term";
            }
        }

        return ['data' => $data, 'unreadable' => $unreadable];
    }

    /**
     * Map the hometown onto `home_country_query` and its address.
     *
     * @param  string  $international  The "outside the U.S." switch
     * @param  string  $city  The city
     * @param  string  $state  The U.S. state, by name
     * @param  string  $country  The country, as written
     * @param  array<string, mixed>  $data  The fields, added to
     * @param  list<string>  $unreadable  Each value left out, added to
     */
    private function hometown(string $international, string $city, string $state, string $country, array &$data, array &$unreadable): void
    {
        $abroad = $international === '1' || ($country !== '' && preg_match('/^(u\.?s\.?a?\.?|united states( of america)?)$/iD', $country) !== 1);
        $parts = array_map(trim(...), explode(',', $country));
        $place = $parts[0];
        $countryName = $parts[array_key_last($parts)];
        $canada = $abroad && (strcasecmp($countryName, 'canada') === 0 || $this->code('provinces', $place) !== null);
        $query = ! $abroad ? 'us' : ($canada ? 'canada' : 'other');
        $data['home_country_query'] = $query;

        if ($city === '' && ! $abroad) {
            return;
        }

        $address = $city === '' ? [] : ['city' => $city];

        if ($query === 'us') {
            $code = $this->code('states', $state);
            $data['hometown_us'] = ['preset' => 'american', ...$address, ...($code === null ? [] : ['state_province_region_american' => $code])];

            if ($state !== '' && $code === null) {
                $unreadable[] = $this->unknown('states', 'physician_resident_hometown_state', $state, 'is not a U.S. state or territory');
            }

            return;
        }

        if ($query === 'canada') {
            $code = $this->code('provinces', $place);
            $data['hometown_canada'] = ['preset' => 'canadian', ...$address, ...($code === null ? [] : ['state_province_region_canadian' => $code])];

            // A Canadian hometown always names Canada or a province, so its country is never blank
            if ($code === null) {
                $unreadable[] = $this->unknown('provinces', 'physician_resident_hometown_country', $country, 'names no Canadian province or territory');
            }

            return;
        }

        $code = $this->code('countries', $countryName);
        $region = \count($parts) > 1 ? ['state_province_region_international' => $place] : [];

        if ($address === [] && $code === null && $region === []) {
            if ($country !== '') {
                $unreadable[] = $this->unknown('countries', 'physician_resident_hometown_country', $country, 'is not a country');
            }

            return;
        }

        $data['hometown_international'] = ['preset' => 'international', ...$address, ...$region, ...($code === null ? [] : ['country' => $code])];

        if ($code === null) {
            $unreadable[] = $country === ''
                ? 'physician_resident_hometown_country: a hometown outside the U.S. with no country'
                : $this->unknown('countries', 'physician_resident_hometown_country', $country, 'is not a country');
        }
    }

    /**
     * A place's code, by its name, ignoring case.
     *
     * @param  string  $list  The `PLACES` list
     * @param  string  $name  The name
     * @return ?string The code, or null when none matches
     */
    private function code(string $list, string $name): ?string
    {
        foreach (($this->places)($list) as $code => $placeName) {
            if (strcasecmp($placeName, $name) === 0 || strcasecmp($code, $name) === 0) {
                return $code;
            }
        }

        return null;
    }

    /**
     * Describe a place with no code: the place is not one, or the host's list of places
     * could not be read.
     *
     * @param  string  $list  The `PLACES` list
     * @param  string  $key  The WordPress meta key
     * @param  string  $value  The value as written
     * @param  string  $reason  Why the value has no code, when the list was read
     * @return string The description
     */
    private function unknown(string $list, string $key, string $value, string $reason): string
    {
        return ($this->places)($list) === []
            ? "{$key}: '{$value}' left out, as the host's list of {$list} could not be read"
            : "{$key}: '{$value}' {$reason}";
    }

    /**
     * An existing term's slug, by slug or by title, ignoring case.
     *
     * @param  string  $taxonomy  The Statamic taxonomy
     * @param  string  $slug  The slug to try first
     * @param  string  $title  The title to try
     * @return ?string The slug, or null when none matches
     */
    private function term(string $taxonomy, string $slug, string $title): ?string
    {
        $terms = ($this->termsFor)($taxonomy) ?? [];

        if (isset($terms[$slug])) {
            return $slug;
        }

        foreach ($terms as $termSlug => $termTitle) {
            if (strcasecmp(trim($termTitle), $title) === 0) {
                return (string) $termSlug;
            }
        }

        return null;
    }

    /**
     * A `PLACES` list read from the host's enum, as code to name; empty when the host
     * does not provide the enum.
     *
     * @param  string  $list  The `PLACES` list
     * @param  array<string, array{string, string, string}>  $lists  The lists to read from; `PLACES` unless a test gives others
     * @return array<string, string> The names, by code
     */
    public static function hostPlaces(string $list, array $lists = self::PLACES): array
    {
        $places = [];

        if (! isset($lists[$list])) {
            return $places;
        }

        [$class, $codeMethod, $nameMethod] = $lists[$list];

        if (! enum_exists($class)) {
            return $places;
        }

        foreach ($class::cases() as $case) {
            $code = \is_callable([$case, $codeMethod]) ? \call_user_func([$case, $codeMethod]) : null;
            $name = \is_callable([$case, $nameMethod]) ? \call_user_func([$case, $nameMethod]) : null;

            if (\is_string($code) && \is_string($name)) {
                $places[$code] = $name;
            }
        }

        return $places;
    }
}
