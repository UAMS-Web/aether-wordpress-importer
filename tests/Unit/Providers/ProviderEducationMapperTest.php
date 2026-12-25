<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderDegreeDescriptionTable;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderEducationMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderFieldOfStudyTable;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\HostContent;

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
        },
        static fn (): array => []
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

it("routes a physician's rows to the medical sets, matching the school, degree and specialty", function (): void {
    expect(providerEducationMapper()->map(providerEducationMeta([
        ['1480', '20', 'Doctor of Medicine'],
        ['1475', '20', 'internal medicine'],
        ['7541', '21', 'Internal Medicine'],
        ['1476', '20', 'Cardiology'],
        ['1474', '20', 'Transitional Year'],
    ]), providerEducationTerms(), ['md']))->toBe([
        'data' => [
            'education' => [
                ['id' => 'r1', 'type' => 'post_secondary', 'enabled' => true, 'organization' => 'university-of-arkansas-for-medical-sciences', 'activity' => 'md'],
            ],
            'training' => [
                ['id' => 'r2', 'type' => 'medical_residency', 'enabled' => true, 'organization' => ['university-of-arkansas-for-medical-sciences'], 'specialty' => ['specialties_acgme::internal-medicine'], 'chief_query' => false],
                ['id' => 'r3', 'type' => 'medical_residency', 'enabled' => true, 'organization' => ['harding'], 'specialty' => ['specialties_acgme::internal-medicine'], 'chief_query' => true],
                ['id' => 'r4', 'type' => 'medical_fellowship', 'enabled' => true, 'organization' => ['university-of-arkansas-for-medical-sciences'], 'specialty' => ['specialties_aoa::cardiology']],
                ['id' => 'r5', 'type' => 'medical_internship', 'enabled' => true, 'organization' => ['university-of-arkansas-for-medical-sciences'], 'specialty_free_text' => 'Transitional Year'],
            ],
        ],
        'unreadable' => [],
        'notes' => ['physician_education: 1 training row imported without the specialty the set requires'],
    ]);
});

it("routes anyone else's rows by type alone, keeping only a dietetic internship non-medical", function (): void {
    $mapped = providerEducationMapper()->map(providerEducationMeta([
        ['1474', '20', 'Dietetic Internship'],
        ['1474', '20', 'Psychology Internship'],
        ['1476', '20', 'Nurse Practitioner Fellowship'],
        ['1475', '20', 'Psychology'],
        ['1494', '20', ''],
    ]), providerEducationTerms(), ['ph-d']);

    expect(array_column($mapped['data']['training'] ?? [], 'type'))->toBe(['internship', 'medical_internship', 'medical_fellowship', 'medical_residency'])
        ->and(array_column($mapped['data']['training'] ?? [], 'specialty_free_text'))->toBe(['Psychology Internship', 'Nurse Practitioner Fellowship', 'Psychology'])
        ->and(array_column($mapped['data']['training'] ?? [], 'notes'))->toBe(['Dietetic Internship'])
        ->and($mapped['notes'])->toBe([
            'physician_education: 1 education row imported without the degree the set requires',
            'physician_education: 3 training rows imported without the specialty the set requires',
        ]);
});

it('reports a school with no term, and a row whose type is unknown or missing', function (): void {
    $mapped = providerEducationMapper()->map(providerEducationMeta([
        ['1480', '22', 'M.D.'],
        ['1480', '404', ''],
        ['9', '20', 'Course'],
        ['77', '20', ''],
        ['', '', ''],
    ]), providerEducationTerms(), ['md']);

    expect($mapped['data'])->toBe(['education' => [
        ['id' => 'r1', 'type' => 'post_secondary', 'enabled' => true, 'degree_free_text' => 'M.D.'],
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
    expect(providerEducationMapper()->map(['physician_education' => $count], providerEducationTerms(), ['md']))
        ->toBe(['data' => [], 'unreadable' => [], 'notes' => []]);
})->with(['zero' => '0', 'empty' => '', 'only spaces' => ' ']);

it('reads no rows for a count that is not digits, and reports it (#780)', function (): void {
    expect(providerEducationMapper()->map(['physician_education' => 'x', 'physician_education_0_education_type' => '77'], providerEducationTerms(), ['md']))
        ->toBe(['data' => [], 'unreadable' => ["physician_education: row count 'x' is not digits"], 'notes' => []]);
});

it("adds a resident's medical school, with an M.D. or a D.O.", function (array $credentials, array $activity, array $notes): void {
    /** @var list<string> $credentials */
    $meta = ['physician_resident' => '1', 'physician_resident_profile_group_physician_resident_school' => '21'];

    expect(providerEducationMapper()->map($meta, providerEducationTerms(), $credentials))->toBe([
        'data' => ['education' => [['id' => 'r1', 'type' => 'post_secondary', 'enabled' => true, 'organization' => 'harding', ...$activity]]],
        'unreadable' => [],
        'notes' => $notes,
    ]);
})->with([
    'an M.D.' => [['md'], ['activity' => 'md'], []],
    'no physician degree' => [[], ['activity' => 'md'], []],
    'a D.O., with no D.O. term' => [['do'], [], ['physician_education: 1 education row imported without the degree the set requires']],
]);

it('adds the medical school of a resident recorded only by the trainee type radio, and not one the radio says is not (#874)', function (): void {
    $school = ['physician_resident_profile_group_physician_resident_school' => '21'];

    expect(array_column(providerEducationMapper()->map([...$school, 'physician_trainee_type' => 'resident'], providerEducationTerms(), ['md'])['data']['education'] ?? [], 'organization'))
        ->toBe(['harding'])
        ->and(providerEducationMapper()->map([...$school, 'physician_resident' => '1', 'physician_trainee_type' => 'student'], providerEducationTerms(), ['md']))
        ->toBe(['data' => [], 'unreadable' => [], 'notes' => []]);
});

it('adds no resident school row for a school already listed, one with no term, or a non-resident', function (): void {
    $listed = [...providerEducationMeta([['1480', '20', 'Doctor of Medicine']]), 'physician_resident' => '1', 'physician_resident_profile_group_physician_resident_school' => '20'];

    expect(array_column(providerEducationMapper()->map($listed, providerEducationTerms(), ['md'])['data']['education'], 'organization'))
        ->toBe(['university-of-arkansas-for-medical-sciences'])
        ->and(providerEducationMapper()->map(['physician_resident' => '1', 'physician_resident_profile_group_physician_resident_school' => '22'], providerEducationTerms(), ['md']))
        ->toBe(['data' => [], 'unreadable' => ["physician_resident_school: school 'elsewhere' (Elsewhere College) has no education_organizations term"], 'notes' => []])
        ->and(providerEducationMapper()->map(['physician_resident' => '1', 'physician_resident_profile_group_physician_resident_school' => '99'], providerEducationTerms(), ['md'])['unreadable'])
        ->toBe(['physician_resident_school: school 99 is not in the export'])
        ->and(providerEducationMapper()->map(['physician_resident' => '0', 'physician_resident_profile_group_physician_resident_school' => '21'], providerEducationTerms(), ['md']))
        ->toBe(['data' => [], 'unreadable' => [], 'notes' => []]);
});

/**
 * An education mapper over the Statamic terms given, whose row ids count up from `r1`.
 *
 * @param  array<string, array<array-key, string>>  $terms  Each taxonomy's terms, slug to title
 * @param  ?array<array-key, string>  $credentialNames  The `credentials` terms' spelled-out names, slug to `full_name`; none read when null
 * @return ProviderEducationMapper The mapper
 */
function providerEducationMapperOver(array $terms, ?array $credentialNames = []): ProviderEducationMapper
{
    $next = 0;

    return new ProviderEducationMapper(
        static fn (string $taxonomy): ?array => $terms[$taxonomy] ?? null,
        static function () use (&$next): string {
            $next++;

            return "r{$next}";
        },
        static fn (): ?array => $credentialNames
    );
}

/**
 * The export's terms with one `educationtype` term per slug, each its own id.
 *
 * @return Closure(string): array<array-key, array{slug: string, name: string}> The lookup
 */
function providerEducationTypes(): Closure
{
    $slugs = ['undergraduate', 'graduate-school', 'medical-school', 'diploma', 'residency', 'chief-residency', 'fellowship', 'postdoctoral-fellowship', 'internship', 'externship'];
    $types = array_combine($slugs, array_map(static fn (string $slug): array => ['slug' => $slug, 'name' => ucfirst($slug)], $slugs));
    $schools = providerEducationTerms()('school');

    return static fn (string $taxonomy): array => match ($taxonomy) {
        'educationtype' => $types,
        'school' => $schools,
        default => [],
    };
}

it('places each education type in its replicator and set, whatever the degree', function (string $type, string $field, string $set, array $credentials): void {
    /** @var list<string> $credentials */
    $mapped = providerEducationMapper()->map(providerEducationMeta([[$type, '', '']]), providerEducationTypes(), $credentials);

    expect(array_keys($mapped['data']))->toBe([$field])
        ->and($mapped['data'][$field][0]['type'] ?? null)->toBe($set)
        ->and(array_values(array_filter($mapped['notes'], static fn (string $note): bool => str_contains($note, 'imported as'))))->toBe([]);
})->with([
    ['undergraduate', 'education', 'post_secondary'],
    ['graduate-school', 'education', 'post_secondary'],
    ['medical-school', 'education', 'post_secondary'],
    ['diploma', 'education', 'secondary'],
    ['residency', 'training', 'medical_residency'],
    ['chief-residency', 'training', 'medical_residency'],
    ['fellowship', 'training', 'medical_fellowship'],
    ['postdoctoral-fellowship', 'training', 'medical_postdoctoral_fellowship'],
    ['internship', 'training', 'medical_internship'],
    ['externship', 'training', 'medical_externship'],
])->with([
    'an M.D.' => [['md']],
    'a D.O.' => [['do']],
    'a Ph.D.' => [['ph-d']],
    'no degree' => [[]],
]);

it('makes an internship non-medical only without an M.D. or D.O., and with an LD, an LCSW or a dietetic description', function (array $credentials, string $description, string $set): void {
    /** @var list<string> $credentials */
    $mapped = providerEducationMapper()->map(providerEducationMeta([['internship', '', $description]]), providerEducationTypes(), $credentials);

    expect($mapped['data']['training'][0]['type'] ?? null)->toBe($set);
})->with([
    'an LD' => [['ld'], '', 'internship'],
    'an LCSW' => [['lcsw'], 'Psychiatry', 'internship'],
    'an LCSW and a Ph.D.' => [['ph-d', 'lcsw'], '', 'internship'],
    'a dietetic internship' => [[], 'Dietetic Internship', 'internship'],
    'the published misspelling' => [['ms'], 'Dietetic Intership', 'internship'],
    'a dietetic internship, in lower case among other words' => [['rd'], 'UAMS dietetic internship program', 'internship'],
    'an M.D. with an LD' => [['md', 'ld'], '', 'medical_internship'],
    'a D.O. with a dietetic internship' => [['do'], 'Dietetic Internship', 'medical_internship'],
    'no credential and another description' => [['ph-d'], 'Psychology Internship', 'medical_internship'],
    'dietetics without an internship' => [[], 'Dietetics', 'medical_internship'],
    'no credential and no description' => [[], '', 'medical_internship'],
]);

it("searches each training set's specialty taxonomies, in order", function (string $type, string $taxonomy): void {
    $all = ['specialties_acgme', 'specialties_aoa', 'specialties_non_accredited', 'research_specialties_acgme', 'research_specialties_non_accredited'];
    $terms = array_fill_keys($all, []);
    $terms[$taxonomy] = ['found' => 'Found'];

    $mapped = providerEducationMapperOver($terms)->map(providerEducationMeta([[$type, '', 'Found']]), providerEducationTypes(), ['md']);

    expect($mapped['data']['training'][0]['specialty'] ?? null)->toBe(["{$taxonomy}::found"]);
})->with([
    ['fellowship', 'specialties_acgme'],
    ['fellowship', 'specialties_aoa'],
    ['fellowship', 'specialties_non_accredited'],
    ['residency', 'specialties_acgme'],
    ['residency', 'specialties_aoa'],
    ['residency', 'specialties_non_accredited'],
    ['internship', 'specialties_acgme'],
    ['internship', 'specialties_aoa'],
    ['internship', 'specialties_non_accredited'],
    ['externship', 'specialties_non_accredited'],
    ['postdoctoral-fellowship', 'research_specialties_acgme'],
    ['postdoctoral-fellowship', 'research_specialties_non_accredited'],
]);

it('takes a specialty from the first taxonomy that has it', function (): void {
    $mapper = providerEducationMapperOver(['specialties_acgme' => ['acgme-cardiology' => 'Cardiology'], 'specialties_aoa' => ['aoa-cardiology' => 'Cardiology']]);

    expect($mapper->map(providerEducationMeta([['residency', '', 'Cardiology']]), providerEducationTypes(), ['md'])['data']['training'][0]['specialty'] ?? null)
        ->toBe(['specialties_acgme::acgme-cardiology']);
});

it('reads only the counted rows, from the first', function (string $count, array $types): void {
    $meta = ['physician_education' => $count];

    foreach ([-1, 0, 1, 2] as $index) {
        $meta["physician_education_{$index}_education_type"] = $index === 0 ? 'undergraduate' : 'diploma';
    }

    $mapped = providerEducationMapper()->map($meta, providerEducationTypes(), ['md']);

    expect(array_column($mapped['data']['education'] ?? [], 'type'))->toBe($types);
})->with([
    'none' => ['0', []],
    'not a count' => ['', []],
    'one' => ['1', ['post_secondary']],
    'two, padded' => [' 2 ', ['post_secondary', 'secondary']],
]);

it('reads padded ids, and a row with no school or description, past a row it cannot place', function (): void {
    $mapped = providerEducationMapper()->map([
        'physician_education' => '3',
        'physician_education_0_school' => '20',
        'physician_education_1_education_type' => ' 1480 ',
        'physician_education_1_school' => ' 21 ',
        'physician_education_1_description' => ' Bachelor of Science ',
        'physician_education_2_education_type' => '1494',
    ], providerEducationTerms(), ['md']);

    expect($mapped['data'])->toBe(['education' => [
        ['id' => 'r1', 'type' => 'post_secondary', 'enabled' => true, 'organization' => 'harding', 'activity' => 'bs'],
        ['id' => 'r2', 'type' => 'secondary', 'enabled' => true],
    ]])
        ->and($mapped['unreadable'])->toBe(["physician_education: row 0 has the type '', which is not in the export"]);
});

it('reports a row with only a type id or only a description', function (): void {
    expect(providerEducationMapper()->map([
        'physician_education' => '2',
        'physician_education_0_description' => 'Something',
        'physician_education_1_education_type' => '404',
    ], providerEducationTerms(), ['md'])['unreadable'])->toBe([
        "physician_education: row 0 has the type '', which is not in the export",
        "physician_education: row 1 has the type '404', which is not in the export",
    ]);
});

it('matches no term by an empty description, even a term with a blank title', function (string $type, string $set): void {
    $mapper = providerEducationMapperOver(['credentials' => ['blank' => ' '], 'specialties_acgme' => ['blank' => ''], 'specialties_aoa' => [], 'specialties_non_accredited' => []]);
    $mapped = $mapper->map(providerEducationMeta([[$type, '', '']]), providerEducationTypes(), ['md']);

    expect($mapped['data'])->toBe([$set === 'post_secondary' ? 'education' : 'training' => [['id' => 'r1', 'type' => $set, 'enabled' => true, ...($set === 'medical_residency' ? ['chief_query' => false] : [])]]]);
})->with([
    ['medical-school', 'post_secondary'],
    ['residency', 'medical_residency'],
]);

it('matches a term by its trimmed title, the first of two sharing it, and a numeric slug', function (): void {
    $mapper = providerEducationMapperOver([
        'credentials' => ['bs' => ' Bachelor of Science ', 'bs-again' => 'bachelor of science'],
        'education_organizations' => [2024 => 'Class of 2024'],
    ]);
    $terms = static fn (string $taxonomy): array => match ($taxonomy) {
        'educationtype' => ['1' => ['slug' => 'undergraduate', 'name' => 'Undergraduate']],
        'school' => ['5' => ['slug' => '2024', 'name' => 'Other Name'], '6' => ['slug' => 'other', 'name' => 'Class of 2024']],
        default => [],
    };

    expect($mapper->map(providerEducationMeta([['1', '5', 'Bachelor of Science'], ['1', '6', '']]), $terms, ['md'])['data']['education'])->toBe([
        ['id' => 'r1', 'type' => 'post_secondary', 'enabled' => true, 'organization' => '2024', 'activity' => 'bs'],
        ['id' => 'r2', 'type' => 'post_secondary', 'enabled' => true, 'organization' => '2024'],
    ]);
});

it('reads a padded resident flag and school, and adds nothing for a resident with no school', function (): void {
    expect(providerEducationMapper()->map(['physician_resident' => ' 1 ', 'physician_resident_profile_group_physician_resident_school' => ' 21 '], providerEducationTerms(), ['md'])['data'])
        ->toBe(['education' => [['id' => 'r1', 'type' => 'post_secondary', 'enabled' => true, 'organization' => 'harding', 'activity' => 'md']]])
        ->and(providerEducationMapper()->map(['physician_resident' => '1'], providerEducationTerms(), ['md']))
        ->toBe(['data' => [], 'unreadable' => [], 'notes' => []])
        ->and(providerEducationMapper()->map(['physician_resident' => '1', 'physician_resident_profile_group_physician_resident_school' => ''], providerEducationTerms(), ['md']))
        ->toBe(['data' => [], 'unreadable' => [], 'notes' => []]);
});

it('makes an 8-character row id by default', function (): void {
    $mapped = new ProviderEducationMapper(static fn (): array => [])->map(providerEducationMeta([['1480', '', '']]), providerEducationTerms(), ['md']);

    expect($mapped['data']['education'][0]['id'] ?? null)->toBeString()->toHaveLength(8);
});

it("takes a degree by its credential's spelled-out name when no title matches, ignoring case (#1077)", function (?array $names, array $activities, array $freeText): void {
    /** @var ?array<array-key, string> $names */
    $mapper = providerEducationMapperOver(['credentials' => ['mph' => 'M.P.H.', 'ms-ph' => 'Master of Public Health', 'md' => 'M.D.', 'bs' => 'B.S.']], $names);
    $mapped = $mapper->map(providerEducationMeta([
        ['graduate-school', '', 'master of public health'],
        ['medical-school', '', 'DOCTOR OF MEDICINE'],
        ['undergraduate', '', 'Bachelor of Science'],
        ['undergraduate', '', 'Master of Science'],
    ]), providerEducationTypes(), ['md']);

    expect(array_map(static fn (array $row): ?string => is_string($row['activity'] ?? null) ? $row['activity'] : null, $mapped['data']['education'] ?? []))->toBe($activities)
        ->and(array_column($mapped['data']['education'] ?? [], 'degree_free_text'))->toBe($freeText)
        ->and(array_column($mapped['data']['education'] ?? [], 'notes'))->toBe([]);
})->with([
    'the full names' => [
        ['mph' => 'Master of Public Health', 'md' => ' Doctor of Medicine ', 'bs' => 'Bachelor of Science', 'bs-again' => 'bachelor of science'],
        // A title match wins over a full-name match, and a full name two terms share matches neither (#1143)
        ['ms-ph', 'md', null, null],
        ['Bachelor of Science', 'Master of Science'],
    ],
    'a numeric slug' => [[2024 => 'Doctor of Medicine'], ['ms-ph', '2024', null, null], ['Bachelor of Science', 'Master of Science']],
    'no taxonomy' => [null, ['ms-ph', null, null, null], ['DOCTOR OF MEDICINE', 'Bachelor of Science', 'Master of Science']],
]);

it('takes a specialty whose title the description names up to case, punctuation and a program word (#1077)', function (): void {
    $mapper = providerEducationMapperOver([
        'specialties_acgme' => ['im-peds' => 'Internal Medicine-Pediatrics', 'dbp' => 'Developmental-Behavioral Pediatrics', 'program' => 'Fellowship'],
        'specialties_aoa' => [],
        'specialties_non_accredited' => ['crs' => "Children's Residency Studies"],
    ]);
    $mapped = $mapper->map(providerEducationMeta([
        ['residency', '', 'Internal Medicine/Pediatrics Residency'],
        ['fellowship', '', 'developmental behavioral pediatrics fellowship'],
        ['internship', '', 'Childrens Residency Studies'],
        ['fellowship', '', 'Fellowship Program'],
        ['residency', '', 'Internship'],
        ['residency', '', 'Pediatric Surgery'],
    ]), providerEducationTypes(), ['md']);

    expect(array_map(static fn (array $row): mixed => $row['specialty'] ?? $row['specialty_free_text'] ?? null, $mapped['data']['training'] ?? []))->toBe([
        ['specialties_acgme::im-peds'],
        ['specialties_acgme::dbp'],
        'Childrens Residency Studies',
        'Fellowship Program',
        'Internship',
        'Pediatric Surgery',
    ])
        ->and($mapped['notes'])->toBe(['physician_education: 4 training rows imported without the specialty the set requires']);
});

it("prefers an exact title in any of the set's taxonomies, and searches only the set's taxonomies (#1077)", function (string $type, array $terms, mixed $expected): void {
    /** @var array<string, array<array-key, string>> $terms */
    $mapped = providerEducationMapperOver($terms)->map(providerEducationMeta([[$type, '', 'Sleep Medicine']]), providerEducationTypes(), ['md']);

    expect($mapped['data']['training'][0]['specialty'] ?? $mapped['data']['training'][0]['specialty_free_text'] ?? null)->toBe($expected);
})->with([
    'an exact title in a later taxonomy' => ['fellowship', ['specialties_acgme' => ['acgme-sleep' => 'Sleep-Medicine'], 'specialties_aoa' => ['aoa-sleep' => 'Sleep Medicine']], ['specialties_aoa::aoa-sleep']],
    'a close title in an earlier taxonomy' => ['fellowship', ['specialties_acgme' => ['acgme-sleep' => 'Sleep-Medicine'], 'specialties_aoa' => ['aoa-other' => 'Other']], ['specialties_acgme::acgme-sleep']],
    'a close title in two taxonomies' => ['fellowship', ['specialties_acgme' => ['acgme-sleep' => 'Sleep-Medicine'], 'specialties_aoa' => ['aoa-sleep' => 'Sleep/Medicine']], ['specialties_acgme::acgme-sleep']],
    'two close titles in one taxonomy' => ['fellowship', ['specialties_acgme' => ['first' => 'Sleep-Medicine', 'second' => 'Sleep/Medicine']], ['specialties_acgme::first']],
    'a close title with a numeric slug' => ['fellowship', ['specialties_acgme' => [2024 => 'Sleep-Medicine']], ['specialties_acgme::2024']],
    'a close title outside the set' => ['externship', ['specialties_acgme' => ['acgme-sleep' => 'Sleep-Medicine'], 'specialties_non_accredited' => []], 'Sleep Medicine'],
]);

it('keeps an unmatched training description as specialty free text, and any other as a note (#1092)', function (): void {
    $base = providerEducationTerms();
    $terms = static fn (string $taxonomy): array => $taxonomy === 'educationtype'
        ? $base($taxonomy) + [
            '1481' => ['slug' => 'postdoctoral-fellowship', 'name' => 'Postdoctoral Fellowship'],
            '1482' => ['slug' => 'externship', 'name' => 'Externship'],
        ]
        : $base($taxonomy);

    $mapped = providerEducationMapper()->map(providerEducationMeta([
        ['1475', '20', 'Made Up Residency Track'],
        ['1476', '20', 'Made Up Fellowship Track'],
        ['1474', '20', 'Made Up Internship Track'],
        ['1481', '20', 'Made Up Research Track'],
        ['1482', '20', 'Made Up Externship Track'],
        ['1475', '20', 'Internal Medicine'],
        ['1475', '20', ''],
        ['1480', '20', 'Made Up Degree'],
    ]), $terms, ['md']);

    $training = $mapped['data']['training'] ?? [];

    expect(array_column($training, 'specialty_free_text'))->toBe([
        0 => 'Made Up Residency Track',
        1 => 'Made Up Fellowship Track',
        2 => 'Made Up Internship Track',
        3 => 'Made Up Research Track',
        4 => 'Made Up Externship Track',
    ])
        ->and(array_column($training, 'notes'))->toBe([])
        ->and($training[5])->toHaveKey('specialty')->not->toHaveKey('specialty_free_text')->not->toHaveKey('notes')
        ->and($training[6])->not->toHaveKey('specialty_free_text')->not->toHaveKey('notes')
        ->and(array_column($mapped['data']['education'] ?? [], 'degree_free_text'))->toBe(['Made Up Degree'])
        ->and(array_column($mapped['data']['education'] ?? [], 'specialty_free_text'))->toBe([])
        ->and($mapped['notes'])->toContain('physician_education: 6 training rows imported without the specialty the set requires');
});

it('keeps an unmatched post-secondary description as degree free text, and a diploma\'s as a note (#1098)', function (): void {
    $mapped = providerEducationMapper()->map(providerEducationMeta([
        ['1480', '20', 'Made Up Degree'],
        ['1480', '20', 'Doctor of Medicine'],
        ['1480', '20', 'Bachelor of Science'],
        ['1480', '20', ''],
        ['1494', '20', 'High School Diploma'],
    ]), providerEducationTerms(), ['md']);

    $education = $mapped['data']['education'] ?? [];

    expect(array_column($education, 'degree_free_text'))->toBe(['Made Up Degree'])
        ->and(array_column($education, 'notes'))->toBe(['High School Diploma'])
        ->and($education[0])->not->toHaveKey('activity')
        ->and($education[1])->toHaveKey('activity')->not->toHaveKey('degree_free_text')->not->toHaveKey('notes')
        ->and($education[2])->toHaveKey('activity')->not->toHaveKey('degree_free_text')->not->toHaveKey('notes')
        ->and($education[3])->not->toHaveKey('activity')->not->toHaveKey('degree_free_text')->not->toHaveKey('notes')
        ->and($education[4])->not->toHaveKey('degree_free_text')
        ->and($mapped['notes'])->toBe(['physician_education: 3 education rows imported without the degree the set requires']);
});

/**
 * The `specialties_acgme` terms the specialty strings decided on uams-operations#272 name.
 *
 * @return array<string, array<array-key, string>> Each specialty taxonomy's terms, slug to title
 */
function providerEducationDecidedSpecialties(): array
{
    return [
        'specialties_acgme' => [
            'adult-cardiothoracic-anesthesiology' => 'Adult Cardiothoracic Anesthesiology',
            'thoracic-surgery-independent' => 'Thoracic Surgery (Independent)',
            'thoracic-surgery-integrated' => 'Thoracic Surgery (Integrated)',
            'interventional-radiology-independent' => 'Interventional Radiology (Independent)',
            'interventional-radiology-integrated' => 'Interventional Radiology (Integrated)',
            'pediatric-hematology-oncology' => 'Pediatric Hematology-Oncology',
            'diagnostic-radiology' => 'Diagnostic Radiology',
            'general-surgery' => 'General Surgery',
            'public-health-and-general-preventive-medicine' => 'Public Health and General Preventive Medicine',
            'pediatrics' => 'Pediatrics',
        ],
        'specialties_aoa' => [],
        'specialties_non_accredited' => [],
    ];
}

it('maps each specialty string decided on uams-operations#272 to its term (#1108)', function (string $type, string $description, string $specialty): void {
    $row = providerEducationMapperOver(providerEducationDecidedSpecialties())->map(providerEducationMeta([[$type, '', $description]]), providerEducationTypes(), ['md'])['data']['training'][0];

    expect($row['specialty'] ?? null)->toBe([$specialty])
        ->and($row)->not->toHaveKey('specialty_free_text');
})->with([
    'an exact title' => ['residency', 'Pediatrics', 'specialties_acgme::pediatrics'],
    'Interventional Radiology - Independent' => ['fellowship', 'Interventional Radiology – Independent', 'specialties_acgme::interventional-radiology-independent'],
    'Interventional Radiology - Integrated' => ['residency', 'Interventional Radiology – Integrated', 'specialties_acgme::interventional-radiology-integrated'],
    'Pediatric Hematology Oncology' => ['fellowship', 'Pediatric Hematology Oncology', 'specialties_acgme::pediatric-hematology-oncology'],
    'Adult Cardiothoracic, a fellowship' => ['fellowship', 'Adult Cardiothoracic', 'specialties_acgme::adult-cardiothoracic-anesthesiology'],
    'Adult Cardiothoracic, a residency' => ['residency', 'Adult Cardiothoracic', 'specialties_acgme::adult-cardiothoracic-anesthesiology'],
    'Adult Cardiothoracic, an internship' => ['internship', 'Adult Cardiothoracic', 'specialties_acgme::adult-cardiothoracic-anesthesiology'],
    'Adult Cardiothoracic, in another case' => ['fellowship', 'adult cardiothoracic', 'specialties_acgme::adult-cardiothoracic-anesthesiology'],
    'Thoracic Surgery, a fellowship' => ['fellowship', 'Thoracic Surgery', 'specialties_acgme::thoracic-surgery-independent'],
    'Thoracic Surgery, a residency' => ['residency', 'Thoracic Surgery', 'specialties_acgme::thoracic-surgery-integrated'],
    'Thoracic Surgery, a chief residency' => ['chief-residency', 'Thoracic Surgery', 'specialties_acgme::thoracic-surgery-integrated'],
]);

it('keeps a decided string as free text in a set it was not decided for, and the dropped strings unmapped (#1108)', function (string $type, string $description): void {
    $row = providerEducationMapperOver(providerEducationDecidedSpecialties())->map(providerEducationMeta([[$type, '', $description]]), providerEducationTypes(), ['md'])['data']['training'][0];

    expect($row)->not->toHaveKey('specialty')
        ->and($row['specialty_free_text'] ?? null)->toBe($description);
})->with([
    'Thoracic Surgery, an internship' => ['internship', 'Thoracic Surgery'],
    'Preventive Medicine' => ['residency', 'Preventive Medicine'],
    'Radiology' => ['residency', 'Radiology'],
    'Surgery' => ['residency', 'Surgery'],
]);

/**
 * One post-secondary row of the given type, with its legacy `specialty` subfield, mapped
 * over a `fields_of_study` term and a `credentials` term.
 *
 * @param  string  $type  The `educationtype` slug
 * @param  string  $fieldOfStudy  The row's `specialty` subfield
 * @param  string  $description  The row's description
 * @return array<string, mixed> The mapped row
 */
function providerEducationFieldOfStudyRow(string $type, string $fieldOfStudy, string $description = ''): array
{
    $meta = providerEducationMeta([[$type, '', $description]]);
    $meta['physician_education_0_specialty'] = $fieldOfStudy;
    $mapper = providerEducationMapperOver(['fields_of_study' => ['astrophysics' => 'Astrophysics', 'nursing' => 'Nursing'], 'credentials' => ['bs' => 'Bachelor of Science']]);

    return $mapper->map($meta, providerEducationTypes(), [])['data']['education'][0];
}

it('writes a field of study that equals a term title, ignoring case, as the term only (#1109)', function (string $type, string $fieldOfStudy): void {
    expect(providerEducationFieldOfStudyRow($type, $fieldOfStudy))
        ->toMatchArray(['specialty' => ['astrophysics']])
        ->not->toHaveKey('field_of_study_free_text');
})->with([
    'an undergraduate row' => ['undergraduate', 'Astrophysics'],
    'a postgraduate row' => ['graduate-school', 'Astrophysics'],
    'in another case, padded' => ['undergraduate', '  astrophysics '],
]);

it('writes a field of study that matches no term as free text only, unchanged (#1109)', function (string $type, string $fieldOfStudy): void {
    expect(providerEducationFieldOfStudyRow($type, $fieldOfStudy))
        ->toMatchArray(['field_of_study_free_text' => $fieldOfStudy])
        ->not->toHaveKey('specialty');
})->with([
    'an undergraduate row' => ['undergraduate', 'Underwater Acoustics'],
    'a postgraduate row' => ['graduate-school', 'Underwater Acoustics'],
    'a near match, not widened' => ['graduate-school', 'Astrophysics, Minor in Chemistry'],
]);

it('writes no field of study for an empty value, and keeps the degree from the description (#1109)', function (string $type): void {
    $row = providerEducationFieldOfStudyRow($type, ' ', 'Bachelor of Science');

    expect($row)->not->toHaveKey('specialty')
        ->not->toHaveKey('field_of_study_free_text')
        ->and($row['activity'] ?? null)->toBe('bs');
})->with(['undergraduate', 'graduate-school']);

it("reads a field of study only on a post-secondary row; a training row's is its specialty (#1109, #1115)", function (): void {
    $meta = providerEducationMeta([['residency', '', 'Internal Medicine'], ['diploma', '', '']]);
    $meta['physician_education_0_specialty'] = 'Biology';
    $meta['physician_education_1_specialty'] = 'Biology';
    $data = providerEducationMapperOver(['fields_of_study' => ['biology' => 'Biology'], 'specialties_acgme' => ['internal-medicine' => 'Internal Medicine']])
        ->map($meta, providerEducationTypes(), ['md'])['data'];

    expect($data['training'][0])->not->toHaveKey('specialty')->not->toHaveKey('field_of_study_free_text')
        ->and($data['training'][0]['specialty_free_text'] ?? null)->toBe('Biology')
        ->and($data['training'][0]['notes'] ?? null)->toBe('Internal Medicine')
        ->and($data['education'][0])->not->toHaveKey('specialty')->not->toHaveKey('field_of_study_free_text');
});

/**
 * One post-secondary row's field of study mapped over the given `fields_of_study` terms.
 *
 * @param  string  $fieldOfStudy  The row's `specialty` subfield
 * @param  array<array-key, string>  $terms  The `fields_of_study` terms, slug to title
 * @return array{row: array<string, mixed>, unreadable: list<string>} The mapped row and each value left out
 */
function providerEducationTableRow(string $fieldOfStudy, array $terms): array
{
    $meta = providerEducationMeta([['graduate-school', '', '']]);
    $meta['physician_education_0_specialty'] = $fieldOfStudy;
    $mapped = providerEducationMapperOver(['fields_of_study' => $terms])->map($meta, providerEducationTypes(), []);

    return ['row' => $mapped['data']['education'][0], 'unreadable' => $mapped['unreadable']];
}

/**
 * The table's slugs that name no term among the given slugs.
 *
 * @param  list<string>  $slugs  The `fields_of_study` term slugs that exist
 * @return list<string> Each missing slug, once
 */
function providerFieldOfStudyMissingSlugs(array $slugs): array
{
    $named = array_unique(array_merge(...array_values(ProviderFieldOfStudyTable::terms())));

    return array_values(array_diff($named, $slugs));
}

it('holds all 101 values of the supplied table, keyed by trimmed lowercased text, each with terms (#1111)', function (): void {
    $keys = array_keys(ProviderFieldOfStudyTable::terms());

    expect(ProviderFieldOfStudyTable::terms())->toHaveCount(101)
        ->and(array_filter($keys, static fn (string $key): bool => $key !== mb_strtolower(trim($key))))->toBe([])
        ->and(array_sum(array_map(count(...), ProviderFieldOfStudyTable::terms())))->toBe(137)
        ->and(array_unique(array_merge(...array_values(ProviderFieldOfStudyTable::terms()))))->not->toContain('spanish')
        ->and(ProviderFieldOfStudyTable::terms()['spanish'])->toBe(['spanish-language']);
});

it("sets a table entry's term ahead of any title match, ignoring case and padding (#1111)", function (string $fieldOfStudy, array $terms): void {
    $mapped = providerEducationTableRow($fieldOfStudy, ['spanish-language' => 'Spanish language', 'spanish' => 'Spanish']);

    expect($mapped['row']['specialty'] ?? null)->toBe($terms)
        ->and($mapped['row'])->not->toHaveKey('field_of_study_free_text')
        ->and($mapped['unreadable'])->toBe([]);
})->with([
    'as written' => ['Spanish', ['spanish-language']],
    'in another case, padded' => ['  SPANISH ', ['spanish-language']],
]);

it('sets every term of a multi-term table entry, a new term among them (#1111)', function (): void {
    $mapped = providerEducationTableRow('Dietetics/Nutrition; Honors Interdisciplinary Studies', ['dietetics' => 'dietetics', 'nutrition' => 'nutrition', 'interdisciplinary-studies' => 'interdisciplinary studies']);

    expect($mapped['row']['specialty'] ?? null)->toBe(['dietetics', 'nutrition', 'interdisciplinary-studies'])
        ->and($mapped['row'])->not->toHaveKey('field_of_study_free_text');
});

it('still sets the term a value is the title of when the table has no entry for it (#1111)', function (): void {
    expect(ProviderFieldOfStudyTable::terms())->not->toHaveKey('astrophysics')
        ->and(providerEducationTableRow('Astrophysics', ['astrophysics' => 'Astrophysics'])['row']['specialty'] ?? null)->toBe(['astrophysics']);
});

it('keeps a value in neither the table nor a title as free text, unchanged, and an empty one as nothing (#1111)', function (): void {
    $unmatched = providerEducationTableRow('Underwater Acoustics', ['astrophysics' => 'Astrophysics'])['row'];
    $empty = providerEducationTableRow('', ['astrophysics' => 'Astrophysics'])['row'];

    expect(ProviderFieldOfStudyTable::terms())->not->toHaveKey('underwater acoustics')
        ->and($unmatched)->not->toHaveKey('specialty')
        ->and($unmatched['field_of_study_free_text'] ?? null)->toBe('Underwater Acoustics')
        ->and($empty)->not->toHaveKey('specialty')->not->toHaveKey('field_of_study_free_text');
});

it('reports a table slug with no term, keeps the others, and keeps a value with none as free text (#1111)', function (): void {
    $partial = providerEducationTableRow('Dietetics/Nutrition; Honors Interdisciplinary Studies', ['dietetics' => 'dietetics', 'interdisciplinary-studies' => 'interdisciplinary studies']);
    $none = providerEducationTableRow('Spanish', []);

    expect($partial['row']['specialty'] ?? null)->toBe(['dietetics', 'interdisciplinary-studies'])
        ->and($partial['row'])->not->toHaveKey('field_of_study_free_text')
        ->and($partial['unreadable'])->toBe(["physician_education: field of study 'Dietetics/Nutrition; Honors Interdisciplinary Studies' maps to the fields_of_study term 'nutrition', which does not exist"])
        ->and($none['row'])->not->toHaveKey('specialty')
        ->and($none['row']['field_of_study_free_text'] ?? null)->toBe('Spanish')
        ->and($none['unreadable'])->toBe(["physician_education: field of study 'Spanish' maps to the fields_of_study term 'spanish-language', which does not exist"]);
});

it('finds a table slug that names no term, so a typo in the table fails the content check (#1111)', function (): void {
    $named = array_values(array_unique(array_merge(...array_values(ProviderFieldOfStudyTable::terms()))));

    expect(providerFieldOfStudyMissingSlugs($named))->toBe([])
        ->and(providerFieldOfStudyMissingSlugs(array_values(array_diff($named, ['spanish-language']))))->toBe(['spanish-language']);
});

it("names only slugs that are terms in the host content's fields_of_study taxonomy (#1111)", function (): void {
    $root = HostContent::path('taxonomies/fields_of_study');

    if ($root === null) {
        Assert::markTestSkipped(HostContent::SKIP_MESSAGE);
    }

    $paths = glob($root.'/*.yaml');
    $slugs = array_map(static fn (string $path): string => basename($path, '.yaml'), $paths === false ? [] : $paths);

    expect($slugs)->not->toBe([])
        ->and(providerFieldOfStudyMissingSlugs($slugs))->toBe([]);
});

/**
 * One post-secondary row with a legacy `degree` subfield, mapped over a `Bachelor of Science` term.
 *
 * @param  string  $degree  The row's legacy `degree` subfield
 * @param  string  $description  The row's description
 * @return array<string, mixed> The mapped row
 */
function providerEducationLegacyDegreeRow(string $degree, string $description): array
{
    $meta = providerEducationMeta([['undergraduate', '', $description]]);
    $meta['physician_education_0_degree'] = $degree;
    $mapper = providerEducationMapperOver(
        ['credentials' => ['bs' => 'Bachelor of Science', 'ma' => 'Master of Arts', 'bsn' => 'BSN', 'phd_clinical' => 'Ph.D. (Clinical)', 'phd_nonclinical' => 'Ph.D. (Non-Clinical)']],
        ['bsn' => 'Bachelor of Nursing Science Degree', 'phd_clinical' => 'Doctor of Philosophy', 'phd_nonclinical' => 'Doctor of Philosophy'],
    );

    return $mapper->map($meta, providerEducationTypes(), [])['data']['education'][0];
}

it('takes a degree from the legacy degree subfield when the description is empty (#1116)', function (string $degree, array $expected): void {
    $row = providerEducationLegacyDegreeRow($degree, '');

    expect(array_intersect_key($row, ['activity' => 1, 'degree_free_text' => 1, 'notes' => 1]))->toBe($expected);
})->with([
    'a term title' => ['Bachelor of Science', ['activity' => 'bs']],
    'in another case, padded' => ['  bachelor of science ', ['activity' => 'bs']],
    "a term's spelled-out name" => ['Bachelor of Nursing Science Degree', ['activity' => 'bsn']],
    'a spelled-out name two terms share (#1143)' => ['Doctor of Philosophy', ['degree_free_text' => 'Doctor of Philosophy']],
    'no term' => ['Bachelor of Underwater Acoustics', ['degree_free_text' => 'Bachelor of Underwater Acoustics']],
]);

it('keeps the description as a note when the degree comes from the legacy degree subfield (#1116)', function (string $degree, array $expected): void {
    $row = providerEducationLegacyDegreeRow($degree, 'Summa Cum Laude');

    expect(array_intersect_key($row, ['activity' => 1, 'degree_free_text' => 1, 'notes' => 1]))->toBe($expected);
})->with([
    'a term title' => ['Bachelor of Science', ['activity' => 'bs', 'notes' => 'Summa Cum Laude']],
    'no term' => ['Bachelor of Underwater Acoustics', ['degree_free_text' => 'Bachelor of Underwater Acoustics', 'notes' => 'Summa Cum Laude']],
]);

it('leaves a row whose description names the degree as it was, whatever the legacy degree subfield holds (#1116)', function (string $degree, string $description, array $expected): void {
    $row = providerEducationLegacyDegreeRow($degree, $description);

    expect(array_intersect_key($row, ['activity' => 1, 'degree_free_text' => 1, 'notes' => 1]))->toBe($expected);
})->with([
    'the same degree' => ['Bachelor of Science', 'Bachelor of Science', ['activity' => 'bs']],
    'another degree' => ['Master of Arts', 'Bachelor of Science', ['activity' => 'bs']],
    'no legacy degree, unmatched description' => ['', 'Summa Cum Laude', ['degree_free_text' => 'Summa Cum Laude']],
]);

/**
 * One post-secondary row's description mapped over the given terms.
 *
 * @param  string  $description  The row's description
 * @param  array<string, array<array-key, string>>  $terms  Each taxonomy's terms, slug to title
 * @param  string  $fieldOfStudy  The row's legacy `specialty` subfield
 * @return array{row: array<string, mixed>, unreadable: list<string>} The mapped row and each value left out
 */
function providerDegreeTableRow(string $description, array $terms, string $fieldOfStudy = ''): array
{
    $meta = providerEducationMeta([['undergraduate', '', $description]]);
    $meta['physician_education_0_specialty'] = $fieldOfStudy;
    $mapped = providerEducationMapperOver($terms)->map($meta, providerEducationTypes(), []);

    return ['row' => $mapped['data']['education'][0], 'unreadable' => $mapped['unreadable']];
}

/**
 * The fields a degree description can write on a post-secondary row.
 *
 * @param  array<string, mixed>  $row  The mapped row
 * @return array<string, mixed> The row's degree, field of study, free-text and note fields, sorted by key
 */
function providerDegreeFields(array $row): array
{
    $fields = array_intersect_key($row, array_flip(['activity', 'specialty', 'degree_free_text', 'field_of_study_free_text', 'notes']));
    ksort($fields);

    return $fields;
}

/**
 * The degree and field-of-study slugs the table names that are not among the given terms.
 *
 * @param  list<string>  $credentials  The `credentials` term slugs that exist
 * @param  list<string>  $fields  The `fields_of_study` term slugs that exist
 * @return list<string> Each missing slug, once, as `taxonomy::slug`
 */
function providerDegreeTableMissingSlugs(array $credentials, array $fields): array
{
    $missing = [];

    foreach (ProviderDegreeDescriptionTable::entries() as $entry) {
        if ($entry['degree'] !== null && ! in_array($entry['degree'], $credentials, true)) {
            $missing[] = "credentials::{$entry['degree']}";
        }

        foreach (array_diff($entry['fields'], $fields) as $field) {
            $missing[] = "fields_of_study::{$field}";
        }
    }

    $missing = array_values(array_unique($missing));
    sort($missing);

    return $missing;
}

it('holds the accepted table unchanged: 342 descriptions keyed by trimmed lowercased text (#1120)', function (): void {
    $entries = ProviderDegreeDescriptionTable::entries();
    $keys = array_keys($entries);

    expect($entries)->toHaveCount(342)
        ->and(array_filter($keys, static fn (string $key): bool => $key !== mb_strtolower(trim($key))))->toBe([])
        ->and(count(array_filter($entries, static fn (array $entry): bool => $entry['degree'] !== null)))->toBe(281)
        ->and(array_sum(array_map(static fn (array $entry): int => count($entry['fields']), $entries)))->toBe(354)
        ->and(count(array_filter($entries, static fn (array $entry): bool => isset($entry['free']))))->toBe(35)
        ->and(hash('sha256', (string) json_encode($entries)))->toBe('bd40231de184b72da538894847df7ca70a6522e075f646fe7bbbaaca05738fa4');
});

it('maps a description in the table as the table says, ahead of a title match (#1120)', function (string $description, array $expected): void {
    $mapped = providerDegreeTableRow($description, [
        'credentials' => ['b-s' => 'B.S.', 'md' => 'M.D.', 'medical-degree' => 'Medical Degree', 'phd_nonclinical' => 'Ph.D. (Non-Clinical)'],
        'fields_of_study' => ['nursing' => 'nursing', 'biology' => 'biology', 'nutrition' => 'nutrition', 'dietetics' => 'dietetics'],
    ]);

    ksort($expected);

    expect(providerDegreeFields($mapped['row']))->toBe($expected)
        ->and($mapped['unreadable'])->toBe([]);
})->with([
    'a degree and a field' => ['Bachelor of Science in Nursing', ['activity' => 'b-s', 'specialty' => ['nursing']]],
    'in another case, padded' => ['  BACHELOR OF SCIENCE IN NURSING ', ['activity' => 'b-s', 'specialty' => ['nursing']]],
    'a degree and two fields' => ['Bachelor of Science in Nutrition and Dietetics', ['activity' => 'b-s', 'specialty' => ['nutrition', 'dietetics']]],
    'the table ahead of a term titled the same' => ['Medical Degree', ['activity' => 'md']],
    'a field only' => ['Biology', ['specialty' => ['biology']]],
    'a decided free-text field' => ['Doctorate in Surgery', ['activity' => 'phd_nonclinical', 'field_of_study_free_text' => 'Surgery']],
    'a decided note' => ['Bachelor of Human Health Biology', ['specialty' => ['biology'], 'notes' => 'Human Health Biology Focus Area']],
]);

it('maps a description not in the table as before: by a term title, else as free text (#1120)', function (string $description, array $expected): void {
    $mapped = providerDegreeTableRow($description, ['credentials' => ['b-s' => 'B.S.', 'doctorate' => 'Doctorate']]);

    expect(ProviderDegreeDescriptionTable::entries())->not->toHaveKey(mb_strtolower($description))
        ->and(providerDegreeFields($mapped['row']))->toBe($expected);
})->with([
    'a term title' => ['B.S.', ['activity' => 'b-s']],
    'left free text by the table' => ['Doctorate', ['activity' => 'doctorate']],
    'no term' => ['Underwater Acoustics', ['degree_free_text' => 'Underwater Acoustics']],
]);

it("reports a new degree term the host lacks and keeps the description as free text with the table's other values (#1120)", function (string $description, string $slug, array $expected): void {
    $mapped = providerDegreeTableRow($description, ['credentials' => ['b-s' => 'B.S.']]);

    ksort($expected);

    expect(ProviderDegreeDescriptionTable::entries()[mb_strtolower($description)]['degree'] ?? null)->toBe($slug)
        ->and(providerDegreeFields($mapped['row']))->toBe($expected)
        ->and($mapped['unreadable'])->toBe(["physician_education: degree '{$description}' maps to the credentials term '{$slug}', which does not exist"]);
})->with([
    'MSW, with a decided free-text field' => ['Master of Social Work - Clinical Social Work', 'msw', ['degree_free_text' => 'Master of Social Work - Clinical Social Work', 'field_of_study_free_text' => 'Clinical Social Work']],
    'BSW' => ['Bachelor of Social Work', 'bsw', ['degree_free_text' => 'Bachelor of Social Work']],
    'M.A.T.' => ['Master of Arts in Teaching', 'm-a-t', ['degree_free_text' => 'Master of Arts in Teaching']],
    'BSN' => ['BNS', 'bsn', ['degree_free_text' => 'BNS']],
]);

it('sets a new degree term once the host has it (#1120)', function (): void {
    expect(providerDegreeFields(providerDegreeTableRow('Master of Arts in Teaching', ['credentials' => ['m-a-t' => 'M.A.T.']])['row']))->toBe(['activity' => 'm-a-t']);
});

it('reports a field of study the host lacks, keeps the others, and keeps a description with none as free text (#1120)', function (): void {
    $partial = providerDegreeTableRow('Bachelor of Science in Nutrition and Dietetics', ['credentials' => ['b-s' => 'B.S.'], 'fields_of_study' => ['dietetics' => 'dietetics']]);
    $none = providerDegreeTableRow('Biology', []);

    expect(providerDegreeFields($partial['row']))->toBe(['activity' => 'b-s', 'specialty' => ['dietetics']])
        ->and($partial['unreadable'])->toBe(["physician_education: degree 'Bachelor of Science in Nutrition and Dietetics' maps to the fields_of_study term 'nutrition', which does not exist"])
        ->and(providerDegreeFields($none['row']))->toBe(['degree_free_text' => 'Biology'])
        ->and($none['unreadable'])->toBe(["physician_education: degree 'Biology' maps to the fields_of_study term 'biology', which does not exist"]);
});

it("adds the legacy field of study's terms and text to the description's (#1120)", function (string $fieldOfStudy, array $expected): void {
    $mapped = providerDegreeTableRow('Doctorate in Surgery', ['credentials' => ['phd_nonclinical' => 'Ph.D. (Non-Clinical)'], 'fields_of_study' => ['biology' => 'biology', 'astrophysics' => 'Astrophysics']], $fieldOfStudy);
    ksort($expected);

    expect(providerDegreeFields($mapped['row']))->toBe($expected);
})->with([
    'a term' => ['Astrophysics', ['activity' => 'phd_nonclinical', 'field_of_study_free_text' => 'Surgery', 'specialty' => ['astrophysics']]],
    'no term' => ['Underwater Acoustics', ['activity' => 'phd_nonclinical', 'field_of_study_free_text' => 'Surgery; Underwater Acoustics']],
]);

it('reads Human Health Biology in the legacy field of study as a focus area of biology (#1120)', function (string $fieldOfStudy): void {
    $mapped = providerDegreeTableRow('', ['fields_of_study' => ['biology' => 'biology']], $fieldOfStudy);

    expect(providerDegreeFields($mapped['row']))->toBe(['notes' => 'Human Health Biology Focus Area', 'specialty' => ['biology']])
        ->and($mapped['unreadable'])->toBe([]);
})->with([
    'as stored' => ['Human Health Biology'],
    'in another case' => ['human health BIOLOGY'],
]);

it('finds a table slug that names no term, so a typo in the table fails the content check (#1120)', function (): void {
    $entries = ProviderDegreeDescriptionTable::entries();
    $credentials = array_values(array_unique(array_filter(array_column($entries, 'degree'), is_string(...))));
    $fields = array_values(array_unique(array_merge(...array_column($entries, 'fields'))));

    expect(providerDegreeTableMissingSlugs($credentials, $fields))->toBe([])
        ->and(providerDegreeTableMissingSlugs(array_values(array_diff($credentials, ['msw'])), array_values(array_diff($fields, ['nursing']))))->toBe(['credentials::msw', 'fields_of_study::nursing']);
});

it("names only terms in the host content's credentials and fields_of_study taxonomies (#1120)", function (): void {
    $credentials = HostContent::path('taxonomies/credentials');
    $fields = HostContent::path('taxonomies/fields_of_study');

    if ($credentials === null || $fields === null) {
        Assert::markTestSkipped(HostContent::SKIP_MESSAGE);
    }

    $slugs = static function (string $root): array {
        $paths = glob($root.'/*.yaml');

        return array_map(static fn (string $path): string => basename($path, '.yaml'), $paths === false ? [] : $paths);
    };

    expect($slugs($credentials))->not->toBe([])
        ->and(providerDegreeTableMissingSlugs($slugs($credentials), $slugs($fields)))->toBe([]);
});

it("lists the description's fields of study ahead of the legacy field of study's, each once (#1120)", function (string $fieldOfStudy, array $specialties): void {
    $mapped = providerDegreeTableRow('Bachelor of Science in Nursing', ['credentials' => ['b-s' => 'B.S.'], 'fields_of_study' => ['nursing' => 'nursing', 'astrophysics' => 'Astrophysics']], $fieldOfStudy);

    expect($mapped['row']['specialty'] ?? null)->toBe($specialties);
})->with([
    'another term' => ['Astrophysics', ['nursing', 'astrophysics']],
    'the same term' => ['Nursing', ['nursing']],
]);

it("lists the merged fields of study as a list when the legacy field of study repeats the description's first (#1120)", function (): void {
    $mapped = providerDegreeTableRow('Biology', ['fields_of_study' => ['biology' => 'biology', 'finance' => 'finance']], 'Biology; Finance');

    expect($mapped['row']['specialty'] ?? null)->toBe(['biology', 'finance']);
});

/**
 * Map one undergraduate row with the given legacy subfields over the given terms (#1120).
 *
 * @param  array<string, array<string, string>>  $terms  The host's terms, by taxonomy
 * @param  string  $degree  The legacy `degree` subfield
 * @param  string  $fieldOfStudy  The legacy `specialty` subfield
 * @param  string  $description  The description
 * @return array{row: array<string, mixed>, unreadable: list<string>} The row's degree-table fields and the values left out
 */
function providerDegreeTableLegacyRow(array $terms, string $degree, string $fieldOfStudy, string $description = ''): array
{
    $meta = providerEducationMeta([['undergraduate', '', $description]]);
    $meta['physician_education_0_degree'] = $degree;
    $meta['physician_education_0_specialty'] = $fieldOfStudy;
    $mapped = providerEducationMapperOver($terms, ['bsn' => 'Bachelor of Science in Nursing'])->map($meta, providerEducationTypes(), []);

    return ['row' => providerDegreeFields($mapped['data']['education'][0]), 'unreadable' => $mapped['unreadable']];
}

it('writes a subject with no term to the free-text field of study (#1120)', function (string $description, array $expected): void {
    $mapped = providerDegreeTableRow($description, ['credentials' => ['b-a' => 'B.A.'], 'fields_of_study' => ['psychology' => 'Psychology', 'biomedical-science' => 'Biomedical Science']]);

    ksort($expected);

    expect(providerDegreeFields($mapped['row']))->toBe($expected)
        ->and($mapped['unreadable'])->toBe([]);
})->with([
    'beside a degree and a field' => ['Bachelor of Arts in Psychology and English', ['activity' => 'b-a', 'specialty' => ['psychology'], 'field_of_study_free_text' => 'English']],
    'beside a degree only' => ['Bachelor of Arts - Family and Child Studies', ['activity' => 'b-a', 'field_of_study_free_text' => 'Family and Child Studies']],
    'the only thing named' => ["Master's degree is anesthesia and critical care", ['field_of_study_free_text' => 'Anesthesiology and critical care']],
    'found only inside a longer word, so not written' => ['Biomedical Sciences', ['specialty' => ['biomedical-science']]],
]);

it('maps the legacy degree subfield through the table, ahead of a term title or name (#1120)', function (string $degree, array $expected, array $unreadable): void {
    $mapped = providerDegreeTableLegacyRow(['credentials' => ['b-s' => 'B.S.', 'bsn' => 'BSN'], 'fields_of_study' => ['nursing' => 'Nursing', 'biology' => 'Biology']], $degree, '', 'Summa Cum Laude');

    ksort($expected);

    expect($mapped['row'])->toBe($expected)
        ->and($mapped['unreadable'])->toBe($unreadable);
})->with([
    'a degree and a field, ahead of the name it shares' => ['Bachelor of Science in Nursing', ['activity' => 'b-s', 'specialty' => ['nursing'], 'notes' => 'Summa Cum Laude'], []],
    'a field only' => ['Biology', ['specialty' => ['biology'], 'notes' => 'Summa Cum Laude'], []],
    'a degree the host lacks' => ['Master of Social Work', ['degree_free_text' => 'Master of Social Work', 'notes' => 'Summa Cum Laude'], ["physician_education: degree 'Master of Social Work' maps to the credentials term 'msw', which does not exist"]],
    'not in the table, by name as before' => ['Bachelor of Nursing', ['degree_free_text' => 'Bachelor of Nursing', 'notes' => 'Summa Cum Laude'], []],
]);

it('maps the legacy field of study through the degree table, ahead of the field-of-study table (#1120)', function (string $fieldOfStudy, string $description, array $expected, array $unreadable): void {
    $mapped = providerDegreeTableLegacyRow(['credentials' => ['b-s' => 'B.S.', 'b-a' => 'B.A.'], 'fields_of_study' => ['nursing' => 'Nursing', 'biology' => 'Biology', 'psychology' => 'Psychology']], '', $fieldOfStudy, $description);

    ksort($expected);

    expect($mapped['row'])->toBe($expected)
        ->and($mapped['unreadable'])->toBe($unreadable);
})->with([
    'its degree fills a row with none' => ['Bachelor of Science in Nursing', '', ['activity' => 'b-s', 'specialty' => ['nursing']], []],
    'the row keeps the same degree' => ['Bachelor of Science in Nursing', 'B.S.', ['activity' => 'b-s', 'specialty' => ['nursing']], []],
    'the row keeps its own degree, and the other is reported' => ['Bachelor of Science in Nursing', 'B.A.', ['activity' => 'b-a', 'specialty' => ['nursing']], ["physician_education: field of study 'Bachelor of Science in Nursing' names the credentials term 'b-s', and the row's degree is 'b-a'"]],
    'a subject with no term as text' => ['Bachelor of Arts in Psychology and English', '', ['activity' => 'b-a', 'specialty' => ['psychology'], 'field_of_study_free_text' => 'English'], []],
    'a degree and a subject with no term, without the raw text' => ['Bachelor of Arts - Family and Child Studies', '', ['activity' => 'b-a', 'field_of_study_free_text' => 'Family and Child Studies'], []],
    'a key both tables hold, the same either way' => ['Biology', '', ['specialty' => ['biology']], []],
    'a degree the host lacks keeps the text' => ['Master of Social Work', '', ['field_of_study_free_text' => 'Master of Social Work'], ["physician_education: field of study 'Master of Social Work' maps to the credentials term 'msw', which does not exist"]],
]);

it("keeps the description's fields of study beside the legacy degree subfield's (#1120)", function (): void {
    $mapped = providerDegreeTableLegacyRow(['credentials' => ['b-s' => 'B.S.'], 'fields_of_study' => ['nursing' => 'Nursing', 'biology' => 'Biology']], 'Bachelor of Science in Nursing', '', 'Biology');

    expect($mapped['row'])->toBe(['activity' => 'b-s', 'specialty' => ['biology', 'nursing']])
        ->and($mapped['unreadable'])->toBe([]);
});

/**
 * Map one training row with the given description and legacy `specialty` subfield (#1115).
 *
 * @param  string  $type  The education type's slug
 * @param  string  $description  The description
 * @param  string  $specialty  The legacy `specialty` subfield
 * @return array<string, mixed> The row's specialty, free-text specialty and note, sorted by key
 */
function providerTrainingLegacySpecialtyRow(string $type, string $description, string $specialty): array
{
    $meta = providerEducationMeta([[$type, '', $description]]);
    $meta['physician_education_0_specialty'] = $specialty;
    $row = providerEducationMapper()->map($meta, providerEducationTypes(), ['md'])['data']['training'][0];
    $fields = array_intersect_key($row, array_flip(['specialty', 'specialty_free_text', 'notes']));
    ksort($fields);

    return $fields;
}

it('takes a training specialty from the legacy specialty subfield when the description is empty (#1115)', function (string $type, string $specialty, array $expected): void {
    expect(providerTrainingLegacySpecialtyRow($type, '', $specialty))->toBe($expected);
})->with([
    'a term title' => ['residency', 'Internal Medicine', ['specialty' => ['specialties_acgme::internal-medicine']]],
    'a term up to case and a program word' => ['fellowship', 'cardiology fellowship', ['specialty' => ['specialties_aoa::cardiology']]],
    'no term, as free text' => ['fellowship', 'Bone Marrow Transplantation', ['specialty_free_text' => 'Bone Marrow Transplantation']],
    'padded' => ['internship', '  Internal Medicine ', ['specialty' => ['specialties_acgme::internal-medicine']]],
    'padded free text' => ['fellowship', ' Bone Marrow Transplantation  ', ['specialty_free_text' => 'Bone Marrow Transplantation']],
]);

it('leaves a training row whose description names the specialty as it was (#1115)', function (string $description, string $specialty, array $expected): void {
    expect(providerTrainingLegacySpecialtyRow('residency', $description, $specialty))->toBe($expected);
})->with([
    'no legacy specialty' => ['Internal Medicine', '', ['specialty' => ['specialties_acgme::internal-medicine']]],
    'a blank legacy specialty' => ['Internal Medicine', '   ', ['specialty' => ['specialties_acgme::internal-medicine']]],
    'no legacy specialty, free text' => ['Underwater Medicine', '', ['specialty_free_text' => 'Underwater Medicine']],
    'the same, in another case' => ['internal medicine', 'Internal Medicine', ['specialty' => ['specialties_acgme::internal-medicine']]],
]);

it('takes the legacy specialty subfield over a different description, keeping the description as a note (#1115)', function (string $description, string $specialty, array $expected): void {
    expect(providerTrainingLegacySpecialtyRow('fellowship', $description, $specialty))->toBe($expected);
})->with([
    'a term' => ['Urology', 'Cardiology', ['notes' => 'Urology', 'specialty' => ['specialties_aoa::cardiology']]],
    'no term' => ['Urology', 'Urogynecology and Reconstructive Pelvic Surgery', ['notes' => 'Urology', 'specialty_free_text' => 'Urogynecology and Reconstructive Pelvic Surgery']],
]);
