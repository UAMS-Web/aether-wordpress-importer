<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderEducationMapper;

/**
 * An education mapper over fixed Statamic terms, whose row ids count up from `r1`.
 *
 * @return ProviderEducationMapper The mapper
 */
function providerEducationMapper(): ProviderEducationMapper
{
    $terms = [
        'education_organizations' => ['university-of-arkansas-for-medical-sciences' => 'University of Arkansas for Medical Sciences', 'harding' => 'Harding University'],
        'credentials' => ['md' => 'Doctor of Medicine', 'bs' => 'Bachelor of Science'],
        'specialties_acgme' => ['internal-medicine' => 'Internal Medicine'],
        'specialties_aoa' => ['cardiology' => 'Cardiology'],
        'specialties_non_accredited' => [],
    ];
    $next = 0;

    return new ProviderEducationMapper(
        static fn (string $taxonomy): ?array => $terms[$taxonomy] ?? null,
        static function () use (&$next): string {
            $next++;

            return "r{$next}";
        }
    );
}

/**
 * The export's `educationtype` and `school` terms, by term id.
 *
 * @return Closure(string): array<array-key, array{slug: string, name: string}> The lookup
 */
function providerEducationTerms(): Closure
{
    $terms = [
        'educationtype' => [
            '1475' => ['slug' => 'residency', 'name' => 'Residency'],
            '7541' => ['slug' => 'chief-residency', 'name' => 'Chief Residency'],
            '1476' => ['slug' => 'fellowship', 'name' => 'Fellowship'],
            '1474' => ['slug' => 'internship', 'name' => 'Internship'],
            '1480' => ['slug' => 'medical-school', 'name' => 'Medical School'],
            '1494' => ['slug' => 'diploma', 'name' => 'Diploma'],
            '9' => ['slug' => 'continuing-education', 'name' => 'Continuing Education'],
        ],
        'school' => [
            '20' => ['slug' => 'university-of-arkansas-for-medical-sciences', 'name' => 'UAMS'],
            '21' => ['slug' => 'harding-university', 'name' => 'Harding University'],
            '22' => ['slug' => 'elsewhere', 'name' => 'Elsewhere College'],
        ],
    ];

    return static fn (string $taxonomy): array => $terms[$taxonomy] ?? [];
}

/**
 * A provider's education rows as postmeta.
 *
 * @param  list<array{string, string, string}>  $rows  Each row's type id, school id and description
 * @return array<string, string> The postmeta
 */
function providerEducationMeta(array $rows): array
{
    $meta = ['physician_education' => (string) count($rows)];

    foreach ($rows as $index => [$type, $school, $description]) {
        $meta["physician_education_{$index}_education_type"] = $type;
        $meta["physician_education_{$index}_school"] = $school;
        $meta["physician_education_{$index}_description"] = $description;
    }

    return $meta;
}

it('routes a physician\'s rows to the medical sets, matching the school, degree and specialty', function (): void {
    expect(providerEducationMapper()->map(providerEducationMeta([
        ['1480', '20', 'Doctor of Medicine'],
        ['1475', '20', 'internal medicine'],
        ['7541', '21', 'Internal Medicine'],
        ['1476', '20', 'Cardiology'],
        ['1474', '20', 'Transitional Year'],
    ]), providerEducationTerms(), true))->toBe([
        'data' => [
            'education' => [
                ['id' => 'r1', 'type' => 'post_secondary', 'enabled' => true, 'organization' => 'university-of-arkansas-for-medical-sciences', 'activity' => 'md'],
            ],
            'training' => [
                ['id' => 'r2', 'type' => 'medical_residency', 'enabled' => true, 'organization' => ['university-of-arkansas-for-medical-sciences'], 'specialty' => ['specialties_acgme::internal-medicine'], 'chief_resident' => false],
                ['id' => 'r3', 'type' => 'medical_residency', 'enabled' => true, 'organization' => ['harding'], 'specialty' => ['specialties_acgme::internal-medicine'], 'chief_resident' => true],
                ['id' => 'r4', 'type' => 'medical_fellowship', 'enabled' => true, 'organization' => ['university-of-arkansas-for-medical-sciences'], 'specialty' => ['specialties_aoa::cardiology']],
                ['id' => 'r5', 'type' => 'medical_internship', 'enabled' => true, 'organization' => ['university-of-arkansas-for-medical-sciences'], 'notes' => 'Transitional Year'],
            ],
        ],
        'unreadable' => [],
        'notes' => ['physician_education: 1 training row imported without the specialty the set requires'],
    ]);
});

it('routes anyone else to the non-medical sets, noting each guessed placement', function (): void {
    $mapped = providerEducationMapper()->map(providerEducationMeta([
        ['1474', '20', 'Dietetic Internship'],
        ['1476', '20', 'Nurse Practitioner Fellowship'],
        ['1475', '20', 'Psychology'],
        ['1494', '20', ''],
    ]), providerEducationTerms(), false);

    expect(array_column($mapped['data']['training'] ?? [], 'type'))->toBe(['internship', 'postdoctoral_fellowship', 'medical_residency'])
        ->and(array_column($mapped['data']['education'] ?? [], 'type'))->toBe(['secondary'])
        ->and(array_column($mapped['data']['training'] ?? [], 'notes'))->toBe(['Dietetic Internship', 'Nurse Practitioner Fellowship', 'Psychology'])
        ->and($mapped['notes'])->toBe([
            'physician_education: row 1 (Fellowship) imported as postdoctoral_fellowship',
            'physician_education: row 2 (Residency) imported as medical_residency',
            'physician_education: row 3 (Diploma) imported as secondary',
            'physician_education: 1 education row imported without the degree the set requires',
            'physician_education: 1 training row imported without the specialty the set requires',
        ]);
});

it('reports a school with no term, and a row whose type is unknown or missing', function (): void {
    $mapped = providerEducationMapper()->map(providerEducationMeta([
        ['1480', '22', 'M.D.'],
        ['1480', '404', ''],
        ['9', '20', 'Course'],
        ['77', '20', ''],
        ['', '', ''],
    ]), providerEducationTerms(), true);

    expect($mapped['data'])->toBe(['education' => [
        ['id' => 'r1', 'type' => 'post_secondary', 'enabled' => true, 'notes' => 'M.D.'],
        ['id' => 'r2', 'type' => 'post_secondary', 'enabled' => true],
    ]])
        ->and($mapped['unreadable'])->toBe([
            "physician_education: school 'elsewhere' (Elsewhere College) has no education_organizations term",
            'physician_education: school 404 is not in the export',
            "physician_education: row 2 has the type 'continuing-education' (Continuing Education), which has no education or training set",
            "physician_education: row 3 has the type '77', which is not in the export",
        ])
        ->and($mapped['notes'])->toBe(['physician_education: 2 education rows imported without the degree the set requires']);
});

it('writes nothing for no rows', function (string $count): void {
    expect(providerEducationMapper()->map(['physician_education' => $count], providerEducationTerms(), true))
        ->toBe(['data' => [], 'unreadable' => [], 'notes' => []]);
})->with(['zero' => '0', 'empty' => '', 'not a count' => 'x']);

it('adds a resident\'s medical school, with an M.D. or a D.O.', function (bool $osteopathic, array $activity, array $notes): void {
    $meta = ['physician_resident' => '1', 'physician_resident_profile_group_physician_resident_school' => '21'];

    expect(providerEducationMapper()->map($meta, providerEducationTerms(), true, $osteopathic))->toBe([
        'data' => ['education' => [['id' => 'r1', 'type' => 'post_secondary', 'enabled' => true, 'organization' => 'harding', ...$activity]]],
        'unreadable' => [],
        'notes' => $notes,
    ]);
})->with([
    'an M.D.' => [false, ['activity' => 'md'], []],
    'a D.O., with no D.O. term' => [true, [], ['physician_education: 1 education row imported without the degree the set requires']],
]);

it('adds no resident school row for a school already listed, one with no term, or a non-resident', function (): void {
    $listed = [...providerEducationMeta([['1480', '20', 'Doctor of Medicine']]), 'physician_resident' => '1', 'physician_resident_profile_group_physician_resident_school' => '20'];

    expect(array_column(providerEducationMapper()->map($listed, providerEducationTerms(), true)['data']['education'], 'organization'))
        ->toBe(['university-of-arkansas-for-medical-sciences'])
        ->and(providerEducationMapper()->map(['physician_resident' => '1', 'physician_resident_profile_group_physician_resident_school' => '22'], providerEducationTerms(), true))
        ->toBe(['data' => [], 'unreadable' => ["physician_resident_school: school 'elsewhere' (Elsewhere College) has no education_organizations term"], 'notes' => []])
        ->and(providerEducationMapper()->map(['physician_resident' => '1', 'physician_resident_profile_group_physician_resident_school' => '99'], providerEducationTerms(), true)['unreadable'])
        ->toBe(['physician_resident_school: school 99 is not in the export'])
        ->and(providerEducationMapper()->map(['physician_resident' => '0', 'physician_resident_profile_group_physician_resident_school' => '21'], providerEducationTerms(), true))
        ->toBe(['data' => [], 'unreadable' => [], 'notes' => []]);
});
