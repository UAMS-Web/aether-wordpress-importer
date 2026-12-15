<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationServiceLineMatcher;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationTermMatcher;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderTermMapper;

/**
 * A term mapper over fixed Statamic credentials, patient types and service-line organizations.
 *
 * @return ProviderTermMapper The mapper
 */
function providerTermMapper(): ProviderTermMapper
{
    return new ProviderTermMapper(
        new LocationTermMatcher(
            static fn (string $taxonomy): ?array => $taxonomy === 'credentials' ? ['md' => 'M.D.', 'do' => 'D.O.', 'cnp' => 'CNP', 'phd_clinical' => 'Ph.D. (Clinical)', 'phd_nonclinical' => 'Ph.D. (Non-Clinical)'] : null,
            ['degree' => ['field' => 'credentials', 'taxonomy' => 'credentials', 'single' => false]]
        ),
        new LocationServiceLineMatcher(static fn (): array => [
            ['id' => 'org-msk', 'slug' => 'musculoskeletal-service-line', 'title' => 'Musculoskeletal Service Line'],
        ]),
        static fn (): array => ['adults' => 'pt-adults', 'children-and-adolescents' => 'pt-children'],
        static fn (): array => providerSpecializationEntries(),
        new LocationTermMatcher(
            static fn (string $taxonomy): ?array => [
                'membership_organizations' => ['american-medical-association' => 'American Medical Association'],
                'affiliations_hospital' => ['uams' => 'UAMS Medical Center', 'ach' => "Arkansas Children's Hospital"],
                'google_business_profile_categories' => array_combine(array_map(static fn (int $i): string => "cat-{$i}", range(1, 12)), array_map(static fn (int $i): string => "Category {$i}", range(1, 12))),
            ][$taxonomy] ?? null,
            ProviderTermMapper::MATCHED_TARGETS
        )
    );
}

/**
 * The export's terms, by taxonomy and term id.
 *
 * @return Closure(string): array<array-key, array{slug: string, name: string}> The lookup
 */
function providerExportTerms(): Closure
{
    $terms = [
        'language' => ['491' => ['slug' => 'spanish', 'name' => 'Spanish'], '24' => ['slug' => 'american-sign-language', 'name' => 'American Sign Language'], '99' => ['slug' => 'lulamogi', 'name' => 'Lulamogi']],
        'degree' => ['1' => ['slug' => 'm-d', 'name' => 'M.D.'], '2' => ['slug' => 'ph-d', 'name' => 'Ph.D.'], '3' => ['slug' => 'cnp', 'name' => 'CNP'], '4' => ['slug' => 'mba', 'name' => 'MBA']],
        'patient_type' => ['10' => ['slug' => 'adults', 'name' => 'Adults'], '11' => ['slug' => 'children-and-adolescents', 'name' => 'Children and Adolescents'], '12' => ['slug' => 'seniors', 'name' => 'Seniors']],
        'service_line' => ['5286' => ['slug' => 'musculoskeletal', 'name' => 'Musculoskeletal'], '77' => ['slug' => 'college-of-medicine', 'name' => 'College of Medicine']],
        'association' => ['40' => ['slug' => 'american-medical-association', 'name' => 'American Medical Association'], '41' => ['slug' => 'asthma', 'name' => 'Asthma']],
        'affiliation' => ['50' => ['slug' => 'ach', 'name' => "Arkansas Children's Hospital"], '51' => ['slug' => 'uams', 'name' => 'UAMS Medical Center']],
        'gmb_cat_provider' => array_combine(array_map(static fn (int $i): string => (string) (600 + $i), range(1, 12)), array_map(static fn (int $i): array => ['slug' => "cat-{$i}", 'name' => "Category {$i}"], range(1, 12))),
        'clinical_title' => ['300' => ['slug' => 'internist', 'name' => 'Internist'], '301' => ['slug' => 'dietitian', 'name' => 'Dietitian'], '302' => ['slug' => 'scholar', 'name' => 'Scholar'], '303' => ['slug' => 'np', 'name' => 'Nurse Practitioner']],
    ];

    return static fn (string $taxonomy): array => $terms[$taxonomy] ?? [];
}

it('maps each term field in its stored order, matching existing terms and entries', function (): void {
    expect(providerTermMapper()->map([
        'physician_languages' => serialize(['491', '24', '491']),
        'physician_degree' => serialize(['1', '3']),
        'physician_patient_types' => serialize(['11', '10']),
        'physician_service_line' => '5286',
    ], providerExportTerms()))->toBe([
        'data' => [
            'language' => ['es', 'ase'],
            'credentials' => ['md', 'cnp'],
            'patient_types' => ['pt-children', 'pt-adults'],
            'service_line' => 'org-msk',
        ],
        'unreadable' => [],
        'notes' => [],
    ]);
});

it('makes a Ph.D. beside another doctorate non-clinical and a lone one clinical, noting both', function (): void {
    $beside = providerTermMapper()->map(['physician_degree' => serialize(['2', '1'])], providerExportTerms());
    $alone = providerTermMapper()->map(['physician_degree' => serialize(['2'])], providerExportTerms());

    expect($beside['data'])->toBe(['credentials' => ['phd_nonclinical', 'md']])
        ->and($beside['notes'])->toBe(['physician_degree: Ph.D. imported as phd_nonclinical, beside another doctorate'])
        ->and($alone['data'])->toBe(['credentials' => ['phd_clinical']])
        ->and($alone['notes'])->toBe(['physician_degree: Ph.D. imported as phd_clinical, the only doctorate']);
});

it('reports each term it cannot place, and keeps the rest', function (): void {
    $mapped = providerTermMapper()->map([
        'physician_languages' => serialize(['99', '491']),
        'physician_degree' => serialize(['4', '1', '404']),
        'physician_patient_types' => serialize(['12', 'x']),
        'physician_service_line' => '77',
    ], providerExportTerms());

    expect($mapped['data'])->toBe(['language' => ['es'], 'credentials' => ['md']])
        ->and($mapped['unreadable'])->toBe([
            "physician_languages: language 'lulamogi' (Lulamogi) has no BCP 47 code",
            'physician_degree: term 404 is not in the export',
            "degree 'mba' (MBA) has no matching term in credentials",
            "physician_patient_types: 'x' is not a term id",
            "physician_patient_types: patient type 'seniors' (Seniors) has no patient_types entry",
            "service_line 'college-of-medicine' (College of Medicine) has no service-line organization",
        ]);
});

it('reports a value that is not a list of ids, and writes nothing for an empty one', function (): void {
    expect(providerTermMapper()->map(['physician_degree' => 'M.D.', 'physician_languages' => ''], providerExportTerms()))->toBe([
        'data' => [],
        'unreadable' => ["physician_degree: 'M.D.' is not a list of term ids"],
        'notes' => [],
    ]);
});

/**
 * The export's `clinical_specialization_code` term meta.
 *
 * @return Closure(string, string): array<array-key, string> The lookup
 */
function providerExportTermMeta(): Closure
{
    return static fn (string $taxonomy, string $key): array => $taxonomy === 'clinical_title' && $key === 'clinical_specialization_code'
        ? ['300' => '207R00000X', '301' => '133V00000X', '302' => ' ', '303' => ' 363LF0000X ']
        : [];
}

it('maps the clinical title to the clinical specialization carrying its taxonomy code', function (): void {
    expect(providerTermMapper()->map(['physician_title' => '300'], providerExportTerms(), providerExportTermMeta()))->toBe([
        'data' => ['clinical_specializations' => ['cs-internal-medicine']],
        'unreadable' => [],
        'notes' => [],
    ])->and(providerTermMapper()->map(['physician_title' => serialize(['303', '300', '303'])], providerExportTerms(), providerExportTermMeta())['data'])
        ->toBe(['clinical_specializations' => ['cs-family-np', 'cs-internal-medicine']]);
});

it('reports a clinical title whose code no entry carries, or that has none', function (): void {
    $mapped = providerTermMapper()->map(['physician_title' => serialize(['301', '302'])], providerExportTerms(), providerExportTermMeta());
    $unread = providerTermMapper()->map(['physician_title' => '300'], providerExportTerms());

    expect($mapped)->toBe([
        'data' => [],
        'unreadable' => [
            "physician_title: clinical title 'dietitian' (Dietitian) has the taxonomy code 133V00000X, which no clinical_specializations entry carries",
            "physician_title: clinical title 'scholar' (Scholar) has no taxonomy code, and no clinical_specializations entry has its slug or title",
        ],
        'notes' => [],
    ])->and($unread['unreadable'])->toBe(["physician_title: clinical title 'internist' (Internist) has no taxonomy code, and no clinical_specializations entry has its slug or title"]);
});

/**
 * The `clinical_specializations` entries the fixture mapper matches against: two coded
 * ones titled unlike the WordPress terms, and one UAMS grouping with no code.
 *
 * @return list<array{id: string, code: string, slug: string, title: string}> The entries
 */
function providerSpecializationEntries(): array
{
    return [
        ['id' => 'cs-internal-medicine', 'code' => '207R00000X', 'slug' => '207r00000x', 'title' => 'Internal Medicine'],
        ['id' => 'cs-family-np', 'code' => '363LF0000X', 'slug' => '363lf0000x', 'title' => 'Family Nurse Practitioner'],
        ['id' => 'cs-nursing-staff', 'code' => '', 'slug' => 'nursing-staff', 'title' => 'Nursing Staff'],
    ];
}

/**
 * Map one `physician_title` over the given entries and term codes.
 *
 * @param  list<array{id: string, code: string, slug: string, title: string}>  $entries  The `clinical_specializations` entries
 * @param  array<array-key, array{slug: string, name: string}>  $titles  The export's `clinical_title` terms, by id
 * @param  array<array-key, string>  $codes  Each term's NUCC code, by id
 * @return array{data: array<string, mixed>, unreadable: list<string>} What the mapper wrote and reported
 */
function providerSpecializationMap(array $entries, array $titles, array $codes): array
{
    $mapper = new ProviderTermMapper(
        new LocationTermMatcher(static fn (): array => [], ['degree' => ['field' => 'credentials', 'taxonomy' => 'credentials', 'single' => false]]),
        new LocationServiceLineMatcher(static fn (): array => []),
        static fn (): array => [],
        static fn (): array => $entries,
        new LocationTermMatcher(static fn (): array => [], ProviderTermMapper::MATCHED_TARGETS)
    );
    $mapped = $mapper->map(
        ['physician_title' => serialize(array_map(strval(...), array_keys($titles)))],
        static fn (string $taxonomy): array => $taxonomy === 'clinical_title' ? $titles : [],
        static fn (string $taxonomy, string $key): array => $taxonomy === 'clinical_title' && $key === 'clinical_specialization_code' ? $codes : []
    );

    return ['data' => $mapped['data'], 'unreadable' => $mapped['unreadable']];
}

it('matches a coded clinical title by its code even when the titles differ, and never by title (#92)', function (): void {
    // "Physician Assistant" is the entry for 363A00000X; WordPress names the same code for the occupation
    $entries = [
        ['id' => 'cs-pa', 'code' => '363A00000X', 'slug' => '363a00000x', 'title' => 'Physician Assistant'],
        ['id' => 'cs-titled-alike', 'code' => '', 'slug' => 'pa-c', 'title' => 'PA-C'],
    ];

    expect(providerSpecializationMap($entries, ['1' => ['slug' => 'pa-c', 'name' => 'PA-C']], ['1' => '363A00000X']))
        ->toBe(['data' => ['clinical_specializations' => ['cs-pa']], 'unreadable' => []])
        ->and(providerSpecializationMap($entries, ['2' => ['slug' => 'pa-c', 'name' => 'PA-C']], ['2' => '363AM0700X']))
        ->toBe(['data' => [], 'unreadable' => ["physician_title: clinical title 'pa-c' (PA-C) has the taxonomy code 363AM0700X, which no clinical_specializations entry carries"]]);
});

it('matches a clinical title with no code by slug, then by title (#92)', function (string $slug, string $name, string $code): void {
    expect(providerSpecializationMap(providerSpecializationEntries(), ['1' => ['slug' => $slug, 'name' => $name]], ['1' => $code]))
        ->toBe(['data' => ['clinical_specializations' => ['cs-nursing-staff']], 'unreadable' => []]);
})->with([
    'by slug' => ['nursing-staff', 'Nurses', ''],
    'by title, case and spacing aside' => ['nurses', ' nursing  STAFF ', ''],
    'a blank code is no code' => ['nursing-staff', 'Nursing Staff', '  '],
]);

it('reports a clinical title more than one entry could be, linking none (#92)', function (): void {
    $entries = [
        ['id' => 'cs-a', 'code' => '207R00000X', 'slug' => 'internal-medicine', 'title' => 'Internal Medicine'],
        ['id' => 'cs-b', 'code' => '207R00000X', 'slug' => 'general-internal-medicine', 'title' => 'Internal Medicine'],
    ];

    expect(providerSpecializationMap($entries, ['1' => ['slug' => 'internist', 'name' => 'Internist']], ['1' => '207R00000X']))
        ->toBe(['data' => [], 'unreadable' => ["physician_title: clinical title 'internist' (Internist) has the taxonomy code 207R00000X, which 2 clinical_specializations entries carry (cs-a, cs-b); none is linked"]])
        ->and(providerSpecializationMap($entries, ['2' => ['slug' => 'im', 'name' => 'Internal Medicine']], []))
        ->toBe(['data' => [], 'unreadable' => ["physician_title: clinical title 'im' (Internal Medicine) has no taxonomy code, and 2 clinical_specializations entries have its slug or title (cs-a, cs-b); none is linked"]]);
});

it('never matches a blank slug or title', function (): void {
    $entries = [['id' => 'cs-blank', 'code' => '', 'slug' => '', 'title' => '']];

    expect(providerSpecializationMap($entries, ['1' => ['slug' => '', 'name' => '']], []))
        ->toBe(['data' => [], 'unreadable' => ["physician_title: clinical title '' () has no taxonomy code, and no clinical_specializations entry has its slug or title"]]);
});

it('matches memberships, hospital affiliations and categories to existing terms, in order', function (): void {
    expect(providerTermMapper()->map([
        'physician_associations' => serialize(['41', '40']),
        'physician_affiliation' => serialize(['50', '51']),
        'physician_gmb_cat' => serialize(['602', '601']),
    ], providerExportTerms()))->toBe([
        'data' => [
            'member_of' => ['american-medical-association'],
            'clinical_hospital_affiliation' => ['ach', 'uams'],
            'google_business_profile_clinical_category' => ['cat-2', 'cat-1'],
        ],
        'unreadable' => ["association 'asthma' (Asthma) has no matching term in membership_organizations"],
        'notes' => [],
    ]);
});

it('keeps the first ten categories and reports the rest', function (): void {
    $mapped = providerTermMapper()->map(['physician_gmb_cat' => serialize(array_map(static fn (int $i): string => (string) (600 + $i), range(1, 12)))], providerExportTerms());

    expect($mapped['data'])->toBe(['google_business_profile_clinical_category' => array_map(static fn (int $i): string => "cat-{$i}", range(1, 10))])
        ->and($mapped['unreadable'])->toBe(["physician_gmb_cat: kept the first 10 categories, and left out 'cat-11', 'cat-12'"]);
});

it('makes a Ph.D. beside each doctorate non-clinical', function (string $doctorate): void {
    $terms = ['degree' => ['1' => ['slug' => 'ph-d', 'name' => 'Ph.D.'], '2' => ['slug' => $doctorate, 'name' => $doctorate]]];
    $mapped = providerTermMapper()->map(['physician_degree' => serialize(['1', '2'])], static fn (string $taxonomy): array => $terms[$taxonomy] ?? []);

    expect($mapped['notes'])->toBe(['physician_degree: Ph.D. imported as phd_nonclinical, beside another doctorate']);
})->with(['m-d', 'd-o', 'pharm-d', 'psy-d', 'au-d', 'o-d', 'd-d-s', 'dpm', 'dpt', 'dc']);

it('reads the patient types and clinical specializations once per mapper', function (): void {
    $reads = ['patient' => 0, 'specialization' => 0];
    $mapper = new ProviderTermMapper(
        new LocationTermMatcher(static fn (): array => [], ['degree' => ['field' => 'credentials', 'taxonomy' => 'credentials', 'single' => false]]),
        new LocationServiceLineMatcher(static fn (): array => []),
        static function () use (&$reads): array {
            $reads['patient']++;

            return ['adults' => 'pt-adults'];
        },
        static function () use (&$reads): array {
            $reads['specialization']++;

            return [['id' => 'cs-internal-medicine', 'code' => '207R00000X', 'slug' => '207r00000x', 'title' => 'Internal Medicine']];
        },
        new LocationTermMatcher(static fn (): array => [], ProviderTermMapper::MATCHED_TARGETS)
    );
    $meta = ['physician_patient_types' => '10', 'physician_title' => '300'];

    expect($mapper->map($meta, providerExportTerms(), providerExportTermMeta())['data'])->toBe(['patient_types' => ['pt-adults'], 'clinical_specializations' => ['cs-internal-medicine']])
        ->and($mapper->map($meta, providerExportTerms(), providerExportTermMeta())['data'])->toBe(['patient_types' => ['pt-adults'], 'clinical_specializations' => ['cs-internal-medicine']])
        ->and($reads)->toBe(['patient' => 1, 'specialization' => 1]);
});

it('keeps the first of several service lines and reports the others', function (int $count, array $unreadable): void {
    $mapper = new ProviderTermMapper(
        serviceLines: new LocationServiceLineMatcher(static fn (): array => [
            ['id' => 'org-a', 'slug' => 'heart-service-line', 'title' => 'Heart Service Line'],
            ['id' => 'org-b', 'slug' => 'lung-service-line', 'title' => 'Lung Service Line'],
            ['id' => 'org-c', 'slug' => 'skin-service-line', 'title' => 'Skin Service Line'],
        ]),
        patientTypes: static fn (): array => [],
        specializations: static fn (): array => [],
        matched: new LocationTermMatcher(static fn (): array => [], ProviderTermMapper::MATCHED_TARGETS)
    );
    $terms = ['service_line' => ['1' => ['slug' => 'heart', 'name' => 'Heart'], '2' => ['slug' => 'lung', 'name' => 'Lung'], '3' => ['slug' => 'skin', 'name' => 'Skin']]];

    $mapped = $mapper->map(['physician_service_line' => serialize(array_map(strval(...), range(1, $count)))], static fn (string $taxonomy): array => $terms[$taxonomy] ?? []);

    expect($mapped['data'])->toBe(['service_line' => 'org-a'])
        ->and($mapped['unreadable'])->toBe($unreadable);
})->with([
    'one' => [1, []],
    'two' => [2, ["physician_service_line: kept 'org-a', and left out 'org-b', because service_line holds one organization"]],
    'three' => [3, ["physician_service_line: kept 'org-a', and left out 'org-b', 'org-c', because service_line holds one organization"]],
]);

it('names the provider collection when a category has no seeded term, and keeps exactly ten without a report', function (): void {
    $terms = providerExportTerms();
    $withMissing = static fn (string $taxonomy): array => $taxonomy === 'gmb_cat_provider' ? $terms($taxonomy) + ['699' => ['slug' => 'unseeded', 'name' => 'Unseeded']] : $terms($taxonomy);

    expect(providerTermMapper()->map(['physician_gmb_cat' => '699'], $withMissing, null, 'providers')['unreadable'])
        ->toBe(["gmb_cat_provider 'unseeded' (Unseeded) has no matching term in google_business_profile_categories; seed it with providers in its collections"])
        ->and(providerTermMapper()->map(['physician_gmb_cat' => '699'], $withMissing)['unreadable'])
        ->toBe(["gmb_cat_provider 'unseeded' (Unseeded) has no matching term in google_business_profile_categories; seed it with people in its collections"])
        ->and(providerTermMapper()->map(['physician_gmb_cat' => serialize(array_map(static fn (int $i): string => (string) (600 + $i), range(1, 10)))], providerExportTerms()))
        ->toBe(['data' => ['google_business_profile_clinical_category' => array_map(static fn (int $i): string => "cat-{$i}", range(1, 10))], 'unreadable' => [], 'notes' => []]);
});

it('resolves stored ids in order, as strings, past each one it cannot read', function (): void {
    $unreadable = [];
    $terms = ['5' => ['slug' => 'five', 'name' => 'Five'], '6' => ['slug' => 'six', 'name' => 'Six']];

    expect(ProviderTermMapper::resolve(['k' => serialize([5, 'x', 9, '6', new stdClass])], 'k', $terms, $unreadable))
        ->toBe([['id' => '5', 'slug' => 'five', 'name' => 'Five'], ['id' => '6', 'slug' => 'six', 'name' => 'Six']])
        ->and($unreadable)->toBe([
            "k: 'x' is not a term id",
            'k: term 9 is not in the export',
            'k: '.var_export(unserialize(serialize(new stdClass), ['allowed_classes' => false]), true).' is not a term id',
        ])
        ->and(ProviderTermMapper::resolve(['k' => ' 6 '], 'k', $terms, $unreadable))
        ->toBe([['id' => '6', 'slug' => 'six', 'name' => 'Six']]);
});

it('keeps the first of each repeated language, patient type and specialization, as a list', function (): void {
    expect(providerTermMapper()->map([
        'physician_languages' => serialize(['491', '491', '24']),
        'physician_patient_types' => serialize(['10', '10', '11']),
        'physician_title' => serialize(['300', '300', '303']),
    ], providerExportTerms(), providerExportTermMeta())['data'])->toBe([
        'language' => ['es', 'ase'],
        'patient_types' => ['pt-adults', 'pt-children'],
        'clinical_specializations' => ['cs-internal-medicine', 'cs-family-np'],
    ]);
});

it('reads no clinical specializations for a post with no clinical title', function (): void {
    $reads = 0;
    $mapper = new ProviderTermMapper(
        new LocationTermMatcher(static fn (): array => [], ['degree' => ['field' => 'credentials', 'taxonomy' => 'credentials', 'single' => false]]),
        new LocationServiceLineMatcher(static fn (): array => []),
        static fn (): array => [],
        static function () use (&$reads): array {
            $reads++;

            return [['id' => 'cs-internal-medicine', 'code' => '207R00000X', 'slug' => '207r00000x', 'title' => 'Internal Medicine']];
        },
        new LocationTermMatcher(static fn (): array => [], ProviderTermMapper::MATCHED_TARGETS)
    );
    $unreadable = [];

    expect($mapper->specializations([], 'physician_title', providerExportTerms(), providerExportTermMeta(), $unreadable))->toBe([])
        ->and($unreadable)->toBe([])
        ->and($reads)->toBe(0);
});
