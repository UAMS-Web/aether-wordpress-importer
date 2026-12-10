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
        static fn (): array => ['207R00000X' => 'cs-internal-medicine', '363LF0000X' => 'cs-family-np'],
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
            "physician_title: clinical title 'scholar' (Scholar) has no taxonomy code",
        ],
        'notes' => [],
    ])->and($unread['unreadable'])->toBe(["physician_title: clinical title 'internist' (Internist) has no taxonomy code"]);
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
