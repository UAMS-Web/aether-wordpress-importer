<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderResidentMapper;

/**
 * A resident mapper over fixed place lists, residency years and academic units.
 *
 * @param  bool  $places  Whether the host's place lists can be read
 * @return ProviderResidentMapper The mapper
 */
function providerResidentMapper(bool $places = true): ProviderResidentMapper
{
    return new ProviderResidentMapper(
        static fn (string $list): array => $places ? [
            'states' => ['AL' => 'Alabama', 'AR' => 'Arkansas'],
            'provinces' => ['SK' => 'Saskatchewan', 'ON' => 'Ontario'],
            'countries' => ['US' => 'United States', 'JM' => 'Jamaica', 'IN' => 'India'],
        ][$list] : [],
        static fn (string $taxonomy): ?array => $taxonomy === 'residency_years' ? ['pgy-1' => 'PGY-1', 'pgy-2' => 'PGY-2'] : null,
        providerResidentUnits(...)
    );
}

/**
 * The units a resident mapper's fixed `organizations` entries hold: those whose role is
 * one of the given roles, as slug to id.
 *
 * @param  list<string>  $roles  The `organization_role` values to list
 * @return array<string, string> The entry ids, by slug
 */
function providerResidentUnits(array $roles): array
{
    $units = [
        'family-and-preventive-medicine' => ['org-fpm', 'department_academic'],
        'family-medicine-division' => ['org-div', 'division_academic'],
        'family-medicine-residency' => ['org-res', 'program_academic_residency'],
        'uams-north-central-regional-campus' => ['org-nc', 'campus'],
        'college-of-medicine' => ['org-com', 'college'],
        'cardiology-fellowship' => ['org-fel', 'program_academic_fellowship'],
    ];

    return array_map(static fn (array $unit): string => $unit[0], array_filter($units, static fn (array $unit): bool => \in_array($unit[1], $roles, true)));
}

/**
 * A resident's postmeta.
 *
 * @param  array<string, string>  $group  The group's values, by the key after the prefix
 * @param  string  $resident  The `physician_resident` value
 * @return array<string, string> The postmeta
 */
function providerResidentMeta(array $group, string $resident = '1'): array
{
    $meta = ['physician_resident' => $resident];

    foreach ($group as $key => $value) {
        $meta[ProviderResidentMapper::PREFIX.$key] = $value;
    }

    return $meta;
}

/**
 * The export's resident terms, by term id.
 *
 * @return Closure(string): array<array-key, array{slug: string, name: string}> The terms
 */
function providerResidentTerms(): Closure
{
    return static fn (string $taxonomy): array => [
        'academic_department' => [
            '10' => ['slug' => 'family-and-preventive-medicine', 'name' => 'Family and Preventive Medicine'],
            '11' => ['slug' => 'uams-north-central-regional-campus', 'name' => 'UAMS North Central'],
            '13' => ['slug' => 'college-of-medicine', 'name' => 'College of Medicine'],
            '14' => ['slug' => 'family-medicine-division', 'name' => 'Family Medicine Division'],
            '15' => ['slug' => 'family-medicine-residency', 'name' => 'Family Medicine Residency'],
            '16' => ['slug' => 'cardiology-fellowship', 'name' => 'Cardiology Fellowship'],
        ],
        'residency_year' => ['20' => ['slug' => 'pgy-2', 'name' => 'PGY-2'], '21' => ['slug' => 'year-two', 'name' => 'pgy-1'], '22' => ['slug' => 'pgy-9', 'name' => 'PGY-9']],
    ][$taxonomy] ?? [];
}

it("maps a resident's U.S. hometown, department, chief switch and year", function (): void {
    expect(providerResidentMapper()->map(providerResidentMeta([
        'hometown_international' => '0',
        'hometown_city' => 'Little Rock',
        'hometown_state' => 'Arkansas',
        'academic_department' => '10',
        'academic_chief' => '0',
        'academic_year' => '20',
    ]), providerResidentTerms()))->toBe([
        'data' => [
            'home_country_query' => 'us',
            'hometown_us' => ['preset' => 'american', 'city' => 'Little Rock', 'state_province_region_american' => 'AR'],
            'resident_academic_department' => 'org-fpm',
            'resident_chief_query' => false,
            'resident_academic_year' => 'pgy-2',
        ],
        'unreadable' => [],
    ]);
});

it('reads nothing for a provider who is not a resident', function (string $resident): void {
    expect(providerResidentMapper()->map(providerResidentMeta(['hometown_city' => 'Conway', 'academic_department' => '10'], $resident), providerResidentTerms()))
        ->toBe(['data' => [], 'unreadable' => []]);
})->with(['not a resident' => '0', 'unset' => '']);

it('reads the group for a resident recorded only by the trainee type radio, and not for one the radio says is not (#874)', function (): void {
    $group = providerResidentMeta(['hometown_city' => 'Conway', 'academic_department' => '10']);
    unset($group['physician_resident']);

    expect(providerResidentMapper()->map([...$group, 'physician_trainee_type' => 'resident'], providerResidentTerms())['data'])
        ->toBe(['home_country_query' => 'us', 'hometown_us' => ['preset' => 'american', 'city' => 'Conway'], 'resident_academic_department' => 'org-fpm'])
        ->and(providerResidentMapper()->map([...$group, 'physician_resident' => '1', 'physician_trainee_type' => 'fellow'], providerResidentTerms()))
        ->toBe(['data' => [], 'unreadable' => []]);
});

it("leaves out a state with no city, the select's default", function (): void {
    expect(providerResidentMapper()->map(providerResidentMeta(['hometown_international' => '0', 'hometown_state' => 'Alabama']), providerResidentTerms()))
        ->toBe(['data' => ['home_country_query' => 'us'], 'unreadable' => []]);
});

it('routes a hometown outside the U.S. by its country', function (array $group, array $expected, array $unreadable): void {
    /** @var array<string, string> $group */
    expect(providerResidentMapper()->map(providerResidentMeta(['hometown_international' => '1', ...$group]), providerResidentTerms()))
        ->toBe(['data' => $expected, 'unreadable' => $unreadable]);
})->with([
    'a Canadian province' => [['hometown_country' => 'Saskatchewan, Canada'], ['home_country_query' => 'canada', 'hometown_canada' => ['preset' => 'canadian', 'state_province_region_canadian' => 'SK']], []],
    'a province alone' => [['hometown_city' => 'Toronto', 'hometown_country' => 'Ontario'], ['home_country_query' => 'canada', 'hometown_canada' => ['preset' => 'canadian', 'city' => 'Toronto', 'state_province_region_canadian' => 'ON']], []],
    'Canada with no province' => [['hometown_country' => 'Canada'], ['home_country_query' => 'canada', 'hometown_canada' => ['preset' => 'canadian']], ["physician_resident_hometown_country: 'Canada' names no Canadian province or territory"]],
    'another country' => [['hometown_city' => 'Kingston', 'hometown_country' => 'Jamaica'], ['home_country_query' => 'other', 'hometown_international' => ['preset' => 'international', 'city' => 'Kingston', 'country' => 'JM']], []],
    'a region and a country' => [['hometown_country' => 'Kerala, India'], ['home_country_query' => 'other', 'hometown_international' => ['preset' => 'international', 'state_province_region_international' => 'Kerala', 'country' => 'IN']], []],
    'an unknown country with a city' => [['hometown_city' => 'Atlantis', 'hometown_country' => 'Atlantis'], ['home_country_query' => 'other', 'hometown_international' => ['preset' => 'international', 'city' => 'Atlantis']], ["physician_resident_hometown_country: 'Atlantis' is not a country"]],
    'an unknown country alone' => [['hometown_country' => 'Atlantis'], ['home_country_query' => 'other'], ["physician_resident_hometown_country: 'Atlantis' is not a country"]],
    'no country, with a city' => [['hometown_city' => 'Somewhere'], ['home_country_query' => 'other', 'hometown_international' => ['preset' => 'international', 'city' => 'Somewhere']], ['physician_resident_hometown_country: a hometown outside the U.S. with no country']],
    'neither country nor city' => [[], ['home_country_query' => 'other'], []],
]);

it('treats a country naming the U.S. as a U.S. hometown', function (string $country): void {
    expect(providerResidentMapper()->map(providerResidentMeta(['hometown_city' => 'Conway', 'hometown_state' => 'Arkansas', 'hometown_country' => $country]), providerResidentTerms())['data'])
        ->toBe(['home_country_query' => 'us', 'hometown_us' => ['preset' => 'american', 'city' => 'Conway', 'state_province_region_american' => 'AR']]);
})->with(['USA', 'U.S.', 'United States', 'united states of america']);

it("reports a state with no code, and says when the host's list could not be read", function (bool $places, string $message): void {
    expect(providerResidentMapper($places)->map(providerResidentMeta(['hometown_city' => 'Conway', 'hometown_state' => 'Narnia']), providerResidentTerms()))
        ->toBe(['data' => ['home_country_query' => 'us', 'hometown_us' => ['preset' => 'american', 'city' => 'Conway']], 'unreadable' => [$message]]);
})->with([
    'the list was read' => [true, "physician_resident_hometown_state: 'Narnia' is not a U.S. state or territory"],
    'no list' => [false, "physician_resident_hometown_state: 'Narnia' left out, as the host's list of states could not be read"],
]);

it('reports a department, chief switch and year it cannot map', function (): void {
    expect(providerResidentMapper()->map(providerResidentMeta(['academic_department' => '13', 'academic_chief' => 'yes', 'academic_year' => '22']), providerResidentTerms()))
        ->toBe(['data' => ['home_country_query' => 'us'], 'unreadable' => [
            "physician_resident_academic_department: 'college-of-medicine' (College of Medicine) has no academic-unit organizations entry",
            "physician_resident_academic_chief: 'yes' is not 0 or 1",
            "physician_resident_academic_year: 'pgy-9' (PGY-9) has no residency_years term",
        ]])
        ->and(providerResidentMapper()->map(providerResidentMeta(['academic_department' => '99', 'academic_year' => '98']), providerResidentTerms())['unreadable'])
        ->toBe(['physician_resident_academic_department: 99 is not in the export', 'physician_resident_academic_year: 98 is not in the export']);
});

it('matches a year by title, and leaves it out for a chief resident', function (): void {
    expect(providerResidentMapper()->map(providerResidentMeta(['academic_year' => '21']), providerResidentTerms())['data'])
        ->toBe(['home_country_query' => 'us', 'resident_academic_year' => 'pgy-1'])
        ->and(providerResidentMapper()->map(providerResidentMeta(['academic_chief' => '1', 'academic_year' => '20']), providerResidentTerms()))
        ->toBe(['data' => ['home_country_query' => 'us', 'resident_chief_query' => true], 'unreadable' => ["physician_resident_academic_year: 'PGY-2' left out, as a chief resident has no residency year"]]);
});

it('reads the host enums only when the host provides them', function (): void {
    expect(ProviderResidentMapper::hostPlaces('states'))->toBe([])
        ->and(ProviderResidentMapper::hostPlaces('unknown'))->toBe([]);
});

/**
 * A place list the host would provide, for reading through `hostPlaces()`.
 */
enum ProviderResidentTestPlace: string
{
    case Arkansas = 'AR';
    case Oklahoma = 'OK';

    /**
     * The postal code.
     */
    public function postal(): string
    {
        return $this->value;
    }

    /**
     * The full name.
     */
    public function fullName(): string
    {
        return $this->name;
    }

    /**
     * A value that is not a name.
     */
    public function rank(): int
    {
        return 1;
    }
}

it('keeps the host enum each place list is read from', function (): void {
    expect(ProviderResidentMapper::PLACES)->toBe([
        'states' => ['UAMSWeb\Aether\Enums\State', 'postal', 'fullName'],
        'provinces' => ['UAMSWeb\Aether\Enums\CanadianProvince', 'postal', 'fullName'],
        'countries' => ['UAMSWeb\Aether\Enums\Country', 'alpha2', 'country_name'],
    ])
        // Reading a list runs the class, so a mutation run counts this test as covering it
        ->and(ProviderResidentMapper::hostPlaces('unknown'))->toBe([]);
});

it('reads a place list from its enum, by code, skipping a value that is not a string', function (): void {
    $lists = [
        'states' => [ProviderResidentTestPlace::class, 'postal', 'fullName'],
        'ranked' => [ProviderResidentTestPlace::class, 'postal', 'rank'],
        'missing' => [ProviderResidentTestPlace::class, 'postal', 'nope'],
        'plain' => [stdClass::class, 'postal', 'fullName'],
    ];

    expect(ProviderResidentMapper::hostPlaces('states', $lists))->toBe(['AR' => 'Arkansas', 'OK' => 'Oklahoma'])
        ->and(ProviderResidentMapper::hostPlaces('ranked', $lists))->toBe([])
        ->and(ProviderResidentMapper::hostPlaces('missing', $lists))->toBe([])
        ->and(ProviderResidentMapper::hostPlaces('plain', $lists))->toBe([])
        ->and(ProviderResidentMapper::hostPlaces('unknown', $lists))->toBe([]);
});

it('reads padded and escaped values, a padded flag, and a state by its code', function (): void {
    expect(providerResidentMapper()->map([...providerResidentMeta(['hometown_city' => ' O&#039;Fallon ', 'hometown_state' => 'ar']), 'physician_resident' => ' 1 '], providerResidentTerms())['data'])
        ->toBe(['home_country_query' => 'us', 'hometown_us' => ['preset' => 'american', 'city' => "O'Fallon", 'state_province_region_american' => 'AR']]);
});

it('reports nothing for a U.S. hometown with a city and no state', function (): void {
    expect(providerResidentMapper()->map(providerResidentMeta(['hometown_city' => 'Conway']), providerResidentTerms()))
        ->toBe(['data' => ['home_country_query' => 'us', 'hometown_us' => ['preset' => 'american', 'city' => 'Conway']], 'unreadable' => []]);
});

it('imports a resident department that is a campus, a residency program, a department or a division (#1104)', function (string $department, string $entry): void {
    expect(providerResidentMapper()->map(providerResidentMeta(['academic_department' => $department]), providerResidentTerms()))
        ->toBe(['data' => ['home_country_query' => 'us', 'resident_academic_department' => $entry], 'unreadable' => []]);
})->with([
    'a campus' => ['11', 'org-nc'],
    'a residency program' => ['15', 'org-res'],
    'an academic department' => ['10', 'org-fpm'],
    'an academic division' => ['14', 'org-div'],
]);

it('reports a resident department that is a college or another program, and leaves it out (#1104)', function (string $department, string $message): void {
    expect(providerResidentMapper()->map(providerResidentMeta(['academic_department' => $department]), providerResidentTerms()))
        ->toBe(['data' => ['home_country_query' => 'us'], 'unreadable' => [$message]]);
})->with([
    'a college' => ['13', "physician_resident_academic_department: 'college-of-medicine' (College of Medicine) has no academic-unit organizations entry"],
    'a fellowship program' => ['16', "physician_resident_academic_department: 'cardiology-fellowship' (Cardiology Fellowship) has no academic-unit organizations entry"],
]);

it('reads the academic units once per mapper', function (): void {
    $reads = [];
    $mapper = new ProviderResidentMapper(
        static fn (): array => [],
        static fn (): ?array => null,
        static function (array $roles) use (&$reads): array {
            $reads[] = $roles;

            return ['family-and-preventive-medicine' => 'org-fpm'];
        }
    );

    $mapper->map(providerResidentMeta(['academic_department' => '10']), providerResidentTerms());

    $mapped = $mapper->map(providerResidentMeta(['academic_department' => '10']), providerResidentTerms());

    expect($mapped['data']['resident_academic_department'] ?? null)->toBe('org-fpm')
        ->and($reads)->toBe([ProviderResidentMapper::RESIDENT_UNIT_ROLES]);
});

it('matches a year by slug whatever its title, by a padded title, and by a numeric slug', function (string $yearId, array $years, string $slug): void {
    /** @var array<array-key, string> $years */
    $mapper = new ProviderResidentMapper(static fn (): array => [], static fn (string $taxonomy): ?array => $taxonomy === 'residency_years' ? $years : null, static fn (): array => []);
    $terms = static fn (string $taxonomy): array => $taxonomy === 'residency_year' ? ['1' => ['slug' => 'pgy-1', 'name' => 'First Year'], '2' => ['slug' => 'other', 'name' => '2024']] : [];

    expect($mapper->map(providerResidentMeta(['academic_year' => $yearId]), $terms)['data']['resident_academic_year'] ?? null)->toBe($slug);
})->with([
    'by slug' => ['1', ['pgy-1' => 'Something Else'], 'pgy-1'],
    'by padded title' => ['1', ['year-one' => ' first year '], 'year-one'],
    'by a numeric slug' => ['2', [2024 => '2024'], '2024'],
]);

it('gives a resident in a folded department the entry it was folded into (#1070)', function (): void {
    $mapper = new ProviderResidentMapper(
        static fn (string $list): array => [],
        static fn (string $taxonomy): ?array => null,
        static fn (): array => ['orthopaedic-surgery-and-rehabilitation' => 'org-ortho']
    );
    $terms = static fn (string $taxonomy): array => $taxonomy === 'academic_department'
        ? ['12' => ['slug' => 'orthopaedic-surgery', 'name' => 'Department of Orthopaedic Surgery and Rehabilitation']]
        : [];

    expect($mapper->map(providerResidentMeta(['academic_department' => '12']), $terms))
        ->toBe(['data' => ['home_country_query' => 'us', 'resident_academic_department' => 'org-ortho'], 'unreadable' => []]);
});
