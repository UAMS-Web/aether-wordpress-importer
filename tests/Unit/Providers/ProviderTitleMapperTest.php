<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationServiceLineMatcher;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderTitleMapper;

/**
 * The units a title mapper's fixed `organizations` entries hold: those whose role is one of
 * the given roles, as slug to id.
 *
 * @param  list<string>  $roles  The `organization_role` values to list
 * @return array<string, string> The entry ids, by slug
 */
function providerTitleUnits(array $roles): array
{
    $units = [
        'pediatrics' => ['o-peds', 'department_academic'],
        'pediatrics-neonatology' => ['o-neo', 'division_academic'],
        'college-of-medicine' => ['o-com', 'college'],
        'regional-campuses' => ['o-rc', 'campus'],
        'genetic-counseling' => ['o-gc', 'program_academic_degree'],
        'cardiology-fellowship' => ['o-fel', 'program_academic_fellowship'],
        'surgery-residency' => ['o-res', 'program_academic_residency'],
        'office-of-the-dean' => ['o-dean', 'department_institutional'],
    ];

    return array_map(static fn (array $unit): string => $unit[0], array_filter($units, static fn (array $unit): bool => \in_array($unit[1], $roles, true)));
}

/**
 * A title mapper over fixed academic units and service lines, whose row ids count up from `r1`.
 *
 * @return ProviderTitleMapper The mapper
 */
function providerTitleMapper(): ProviderTitleMapper
{
    $next = 0;

    return new ProviderTitleMapper(
        new LocationServiceLineMatcher(static fn (): array => [
            ['id' => 'o-wi', 'slug' => 'women-and-infants-service-line', 'title' => 'Women and Infants Service Line'],
        ]),
        providerTitleUnits(...),
        static function () use (&$next): string {
            $next++;

            return "r{$next}";
        },
    );
}

/**
 * The export's title, department and service-line terms, by term id.
 *
 * @return Closure(string): array<array-key, array{slug: string, name: string}> The lookup
 */
function providerTitleTerms(): Closure
{
    $terms = [
        'academic_title' => [
            '10' => ['slug' => 'assistant-professor', 'name' => 'Assistant Professor'],
            '11' => ['slug' => 'adjunct-instructor', 'name' => 'Adjunct Instructor'],
            '12' => ['slug' => 'endowed-chair', 'name' => 'Dr. &amp; Mrs. Leeman King Endowed Chair'],
        ],
        'academic_admin_title' => [
            '20' => ['slug' => 'vice-chair-education', 'name' => 'Department Vice Chair for Education'],
            '21' => ['slug' => 'clerkship-co-director', 'name' => 'Medical Student Clerkship Co-director'],
            '22' => ['slug' => 'distinguished-chair', 'name' => "Harry P. Ward Chancellor's Distinguished Chair of Medicine"],
        ],
        'clinical_admin_title' => [
            '30' => ['slug' => 'service-line-director', 'name' => 'Service Line Director'],
        ],
        'academic_department' => [
            '40' => ['slug' => 'pediatrics', 'name' => 'Department of Pediatrics'],
            '41' => ['slug' => 'pediatrics-neonatology', 'name' => 'Department of Pediatrics - Division of Neonatology'],
            '42' => ['slug' => 'college-of-medicine', 'name' => 'College of Medicine'],
            '46' => ['slug' => 'regional-campuses', 'name' => 'UAMS Regional Campuses'],
            '47' => ['slug' => 'genetic-counseling', 'name' => 'Genetic Counseling Program'],
            '48' => ['slug' => 'cardiology-fellowship', 'name' => 'Cardiology Fellowship'],
            '49' => ['slug' => 'surgery-residency', 'name' => 'Surgery Residency'],
            '44' => ['slug' => 'office-of-the-dean', 'name' => 'Office of the Dean'],
            '45' => ['slug' => 'surgeons-office', 'name' => 'Surgeons&#039; Office &amp; Clinic'],
        ],
        'service_line' => [
            '50' => ['slug' => 'women-and-infants', 'name' => 'Women and Infants'],
        ],
    ];

    return static fn (string $taxonomy): array => $terms[$taxonomy] ?? [];
}

/**
 * A structured `role_title` value, every part not given left unset.
 *
 * @param  string  $configuration  The configuration
 * @param  array<array-key, mixed>  $parts  The parts that are set
 * @param  array<array-key, mixed>  $options  The title options that are on
 * @param  string  $scope  The scope name
 * @param  string  $joiner  The scope joiner
 * @return array<string, mixed> The value
 */
function providerRoleTitle(string $configuration, array $parts, array $options = [], string $scope = '', string $joiner = 'for'): array
{
    return [
        'configuration' => $configuration,
        'mode' => 'structured',
        // Spelled out, so a mapped title pins the options rather than reading them back
        'title_options' => array_combine(['interim', 'co_prefix', 'regional', 'senior', 'executive', 'visiting', 'distinguished', 'adjunct', 'emeritus', 'emerita'], array_map(static fn (string $option): bool => in_array($option, $options, true), ['interim', 'co_prefix', 'regional', 'senior', 'executive', 'visiting', 'distinguished', 'adjunct', 'emeritus', 'emerita'])),
        'scope_qualifier' => $parts['scope_qualifier'] ?? null,
        'hierarchical_modifier' => $parts['hierarchical_modifier'] ?? null,
        'object' => $parts['object'] ?? null,
        'positional_qualifier' => $parts['positional_qualifier'] ?? null,
        'role' => $parts['role'],
        'scope' => ['scope_joiner' => $joiner, 'scope_article' => null, 'scope_name' => $scope],
    ];
}

it('maps faculty, academic leadership and clinical leadership titles in that order', function (): void {
    expect(providerTitleMapper()->map([
        'physician_clinical_admin_title' => '1',
        'physician_clinical_admin_title_0_clinical_admin_title_tax' => '30',
        'physician_clinical_admin_title_0_physician_clinical_admin_area' => '50',
        'physician_academic_admin_title' => '2',
        'physician_academic_admin_title_0_academic_admin_title_tax' => '20',
        'physician_academic_admin_title_0_department' => '40',
        'physician_academic_admin_title_1_academic_admin_title_tax' => '21',
        'physician_academic_admin_title_1_department' => '',
        'physician_academic_appointment' => '2',
        'physician_academic_appointment_0_academic_title_tax' => '10',
        'physician_academic_appointment_0_department' => '41',
        'physician_academic_appointment_0_academic_title' => 'Assistant Professor of Pediatrics',
        'physician_academic_appointment_1_academic_title_tax' => '11',
        'physician_academic_appointment_1_department' => '40',
    ], providerTitleTerms()))->toBe([
        'data' => ['job_title' => [
            ['id' => 'r1', 'type' => 'faculty_role_title', 'enabled' => true, 'title' => providerRoleTitle('faculty', ['hierarchical_modifier' => 'assistant', 'role' => 'professor']), 'department' => 'o-neo'],
            ['id' => 'r2', 'type' => 'faculty_role_title', 'enabled' => true, 'title' => providerRoleTitle('faculty', ['role' => 'instructor'], ['adjunct']), 'department' => 'o-peds'],
            ['id' => 'r3', 'type' => 'academic_leadership_role', 'enabled' => true, 'title' => providerRoleTitle('academic_leadership', ['object' => 'department', 'positional_qualifier' => 'vice', 'role' => 'chair'], [], 'education'), 'department' => 'o-peds'],
            ['id' => 'r4', 'type' => 'academic_leadership_role', 'enabled' => true, 'title' => providerRoleTitle('academic_leadership', ['object' => 'medical_student_clerkship', 'role' => 'director'], ['co_prefix'])],
            ['id' => 'r5', 'type' => 'clinical_leadership_role', 'enabled' => true, 'title' => providerRoleTitle('clinical_leadership', ['object' => 'service_line', 'role' => 'director']), 'service_line' => 'o-wi'],
        ]],
        'unreadable' => [],
        'notes' => [],
        'chairs' => [],
    ]);
});

it('reports a title with no structured equivalent and a department with no academic unit', function (): void {
    expect(providerTitleMapper()->map([
        'physician_academic_appointment' => '3',
        'physician_academic_appointment_0_academic_title_tax' => '12',
        'physician_academic_appointment_1_academic_title_tax' => '10',
        'physician_academic_appointment_1_department' => '47',
        'physician_academic_appointment_2_academic_title_tax' => '99',
        'physician_academic_admin_title' => '1',
        'physician_academic_admin_title_0_academic_admin_title_tax' => '22',
        'physician_academic_admin_title_0_department' => '40',
    ], providerTitleTerms()))->toBe([
        'data' => ['job_title' => [
            ['id' => 'r1', 'type' => 'faculty_role_title', 'enabled' => true, 'title' => providerRoleTitle('faculty', ['hierarchical_modifier' => 'assistant', 'role' => 'professor'])],
        ]],
        'unreadable' => [
            "physician_academic_appointment: title 'Dr. & Mrs. Leeman King Endowed Chair' has no structured faculty title",
            "physician_academic_appointment: department 'genetic-counseling' (Genetic Counseling Program) has no academic-unit organizations entry",
            'physician_academic_appointment: row 2 has the title 99, which is not in the export',
        ],
        'notes' => [],
        'chairs' => ["Harry P. Ward Chancellor's Distinguished Chair of Medicine"],
    ]);
});

it('writes nothing for no titles', function (): void {
    expect(providerTitleMapper()->map(['physician_academic_appointment' => '0', 'physician_academic_admin_title' => ''], providerTitleTerms()))
        ->toBe(['data' => [], 'unreadable' => [], 'notes' => [], 'chairs' => []]);
});

it('maps every crosswalk title to an option its configuration offers', function (string $configuration, string $name): void {
    $parts = ProviderTitleMapper::TITLES[$configuration][$name];

    expect($parts['role'])->toBeIn(['faculty' => ['professor', 'instructor', 'lecturer'], 'academic_leadership' => ['chair', 'chief', 'director', 'dean'], 'clinical_leadership' => ['director', 'administrator']][$configuration])
        ->and($parts['object'] ?? null)->toBeIn(['faculty' => [null], 'academic_leadership' => [null, 'department', 'division', 'fellowship_program', 'medical_student_clerkship', 'residency_program', 'section', 'training'], 'clinical_leadership' => [null, 'service_line']][$configuration])
        ->and($parts['scope_qualifier'] ?? null)->toBeIn($configuration === 'faculty' ? [null, 'clinical', 'research'] : [null])
        ->and($parts['positional_qualifier'] ?? null)->toBeIn($configuration === 'academic_leadership' ? [null, 'vice', 'deputy'] : [null]);
})->with(function (): Generator {
    foreach (ProviderTitleMapper::TITLES as $configuration => $titles) {
        foreach (array_keys($titles) as $name) {
            yield "{$configuration}: {$name}" => [$configuration, $name];
        }
    }
});

it('maps each WordPress title to its structured parts, whatever its case and spacing', function (string $configuration, string $name, array $parts, array $options, string $scope, string $joiner = 'for'): void {
    [$repeater, $titleKey, $taxonomy] = [
        'faculty' => ['physician_academic_appointment', 'academic_title_tax', 'academic_title'],
        'academic_leadership' => ['physician_academic_admin_title', 'academic_admin_title_tax', 'academic_admin_title'],
        'clinical_leadership' => ['physician_clinical_admin_title', 'clinical_admin_title_tax', 'clinical_admin_title'],
    ][$configuration];

    $mapped = providerTitleMapper()->map(
        [$repeater => '1', "{$repeater}_0_{$titleKey}" => '7'],
        static fn (string $requested): array => $requested === $taxonomy ? ['7' => ['slug' => 't', 'name' => ' '.mb_strtoupper($name).' ']] : []
    );

    expect($mapped['data']['job_title'][0]['title'] ?? null)->toBe(providerRoleTitle($configuration, $parts, $options, $scope, $joiner))
        ->and($mapped['unreadable'])->toBe([]);
})->with([
    ['faculty', 'professor', ['role' => 'professor'], [], ''],
    ['faculty', 'associate professor', ['hierarchical_modifier' => 'associate', 'role' => 'professor'], [], ''],
    ['faculty', 'assistant professor', ['hierarchical_modifier' => 'assistant', 'role' => 'professor'], [], ''],
    ['faculty', 'assistant clinical professor', ['hierarchical_modifier' => 'assistant', 'scope_qualifier' => 'clinical', 'role' => 'professor'], [], ''],
    ['faculty', 'assistant research professor', ['hierarchical_modifier' => 'assistant', 'scope_qualifier' => 'research', 'role' => 'professor'], [], ''],
    ['faculty', 'instructor', ['role' => 'instructor'], [], ''],
    ['faculty', 'clinical instructor', ['scope_qualifier' => 'clinical', 'role' => 'instructor'], [], ''],
    ['faculty', 'adjunct instructor', ['role' => 'instructor'], ['adjunct'], ''],
    ['academic_leadership', 'department chair', ['object' => 'department', 'role' => 'chair'], [], ''],
    ['academic_leadership', 'department vice chair', ['object' => 'department', 'positional_qualifier' => 'vice', 'role' => 'chair'], [], ''],
    ['academic_leadership', 'department vice chair for education', ['object' => 'department', 'positional_qualifier' => 'vice', 'role' => 'chair'], [], 'education'],
    ['academic_leadership', 'department vice chair for faculty development', ['object' => 'department', 'positional_qualifier' => 'vice', 'role' => 'chair'], [], 'faculty development'],
    ['academic_leadership', 'director', ['role' => 'director'], [], ''],
    ['academic_leadership', 'division director', ['object' => 'division', 'role' => 'director'], [], ''],
    ['academic_leadership', 'fellowship program director', ['object' => 'fellowship_program', 'role' => 'director'], [], ''],
    ['academic_leadership', 'residency program director', ['object' => 'residency_program', 'role' => 'director'], [], ''],
    ['academic_leadership', 'medical student clerkship director', ['object' => 'medical_student_clerkship', 'role' => 'director'], [], ''],
    ['academic_leadership', 'medical student clerkship co-director', ['object' => 'medical_student_clerkship', 'role' => 'director'], ['co_prefix'], ''],
    ['academic_leadership', 'associate training director', ['hierarchical_modifier' => 'associate', 'object' => 'training', 'role' => 'director'], [], ''],
    ['academic_leadership', 'section chief', ['object' => 'section', 'role' => 'chief'], [], ''],
    ['academic_leadership', 'division chief', ['object' => 'division', 'role' => 'chief'], [], ''],
    ['academic_leadership', 'department vice chair for residency affairs', ['object' => 'department', 'positional_qualifier' => 'vice', 'role' => 'chair'], [], 'residency affairs'],
    ['academic_leadership', 'department vice chair for professional development', ['object' => 'department', 'positional_qualifier' => 'vice', 'role' => 'chair'], [], 'professional development'],
    ['academic_leadership', 'fellowship program associate director', ['hierarchical_modifier' => 'associate', 'object' => 'fellowship_program', 'role' => 'director'], [], ''],
    ['academic_leadership', 'director of clinical education', ['role' => 'director'], [], 'clinical education', 'of'],
    ['academic_leadership', 'dean', ['role' => 'dean'], [], ''],
    ['academic_leadership', 'assistant dean', ['hierarchical_modifier' => 'assistant', 'role' => 'dean'], [], ''],
    ['academic_leadership', 'associate dean', ['hierarchical_modifier' => 'associate', 'role' => 'dean'], [], ''],
    ['academic_leadership', 'executive associate dean for clinical affairs', ['hierarchical_modifier' => 'associate', 'role' => 'dean'], ['executive'], 'clinical affairs'],
    ['academic_leadership', 'executive associate dean for research', ['hierarchical_modifier' => 'associate', 'role' => 'dean'], ['executive'], 'research'],
    ['clinical_leadership', 'service line director', ['object' => 'service_line', 'role' => 'director'], [], ''],
]);

it('stores the title options, and finds academic units, under their field values', function (): void {
    expect(ProviderTitleMapper::TITLE_OPTIONS)->toBe(['interim', 'co_prefix', 'regional', 'senior', 'executive', 'visiting', 'distinguished', 'adjunct', 'emeritus', 'emerita'])
        ->and(ProviderTitleMapper::ACADEMIC_UNIT_ROLES)->toBe(['department_academic', 'division_academic', 'program_academic', 'program_academic_degree', 'program_academic_fellowship', 'program_academic_residency'])
        ->and(ProviderTitleMapper::ACADEMIC_LEADERSHIP_UNIT_ROLES)->toBe(['college', 'department_academic', 'division_academic', 'program_academic', 'program_academic_degree', 'program_academic_fellowship', 'program_academic_residency', 'campus'])
        ->and(ProviderTitleMapper::FACULTY_UNIT_ROLES)->toBe(['college', 'department_academic', 'division_academic', 'campus']);
});

it('imports an academic admin title at a college, a campus or an academic unit as a Leadership Role row (#1102)', function (string $department, string $entry): void {
    expect(providerTitleMapper()->map([
        'physician_academic_admin_title' => '1',
        'physician_academic_admin_title_0_academic_admin_title_tax' => '20',
        'physician_academic_admin_title_0_department' => $department,
    ], providerTitleTerms()))->toBe([
        'data' => ['job_title' => [
            ['id' => 'r1', 'type' => 'academic_leadership_role', 'enabled' => true, 'title' => providerRoleTitle('academic_leadership', ['object' => 'department', 'positional_qualifier' => 'vice', 'role' => 'chair'], [], 'education'), 'department' => $entry],
        ]],
        'unreadable' => [],
        'notes' => [],
        'chairs' => [],
    ]);
})->with([
    'a college' => ['42', 'o-com'],
    'a campus' => ['46', 'o-rc'],
    'an academic department' => ['40', 'o-peds'],
    'a degree program' => ['47', 'o-gc'],
]);

it('imports a faculty title at a college, a campus, an academic department or an academic division as a Faculty Role row (#1103)', function (string $department, string $entry): void {
    expect(providerTitleMapper()->map([
        'physician_academic_appointment' => '1',
        'physician_academic_appointment_0_academic_title_tax' => '10',
        'physician_academic_appointment_0_department' => $department,
    ], providerTitleTerms()))->toBe([
        'data' => ['job_title' => [
            ['id' => 'r1', 'type' => 'faculty_role_title', 'enabled' => true, 'title' => providerRoleTitle('faculty', ['hierarchical_modifier' => 'assistant', 'role' => 'professor']), 'department' => $entry],
        ]],
        'unreadable' => [],
        'notes' => [],
        'chairs' => [],
    ]);
})->with([
    'a college' => ['42', 'o-com'],
    'a campus' => ['46', 'o-rc'],
    'an academic department' => ['40', 'o-peds'],
    'an academic division' => ['41', 'o-neo'],
]);

it('reports a faculty department holding a program role and imports the title alone, and keeps an institutional department out of a Leadership Role row (#1102, #1103)', function (): void {
    expect(providerTitleMapper()->map([
        'physician_academic_appointment' => '2',
        'physician_academic_appointment_0_academic_title_tax' => '10',
        'physician_academic_appointment_0_department' => '47',
        'physician_academic_appointment_1_department' => '47',
        'physician_academic_admin_title' => '1',
        'physician_academic_admin_title_0_academic_admin_title_tax' => '20',
        'physician_academic_admin_title_0_department' => '44',
    ], providerTitleTerms(), false))->toBe([
        'data' => ['job_title' => [
            ['id' => 'r1', 'type' => 'faculty_role_title', 'enabled' => true, 'title' => providerRoleTitle('faculty', ['hierarchical_modifier' => 'assistant', 'role' => 'professor'])],
            ['id' => 'r2', 'type' => 'academic_leadership_role', 'enabled' => true, 'title' => providerRoleTitle('academic_leadership', ['object' => 'department', 'positional_qualifier' => 'vice', 'role' => 'chair'], [], 'education')],
        ]],
        'unreadable' => [
            "physician_academic_appointment: department 'genetic-counseling' (Genetic Counseling Program) has no academic-unit organizations entry",
            "physician_academic_appointment: department 'genetic-counseling' (Genetic Counseling Program) has no academic-unit organizations entry",
            "physician_academic_admin_title: department 'office-of-the-dean' (Office of the Dean) has no academic-unit organizations entry",
        ],
        'notes' => [],
        'chairs' => [],
    ]);
});

it('reads each list of units once, however many rows need it (#1102)', function (): void {
    $reads = [];
    $mapper = new ProviderTitleMapper(
        new LocationServiceLineMatcher(static fn (): array => []),
        static function (array $roles) use (&$reads): array {
            $reads[] = $roles;

            return providerTitleUnits($roles);
        },
        static fn (): string => 'r'
    );
    $meta = [
        'physician_academic_appointment' => '2',
        'physician_academic_appointment_0_academic_title_tax' => '10',
        'physician_academic_appointment_0_department' => '40',
        'physician_academic_appointment_1_academic_title_tax' => '10',
        'physician_academic_appointment_1_department' => '41',
        'physician_academic_admin_title' => '2',
        'physician_academic_admin_title_0_academic_admin_title_tax' => '20',
        'physician_academic_admin_title_0_department' => '42',
        'physician_academic_admin_title_1_academic_admin_title_tax' => '20',
        'physician_academic_admin_title_1_department' => '46',
    ];

    $mapper->map($meta, providerTitleTerms());
    $mapper->map($meta, providerTitleTerms());

    expect($reads)->toBe([ProviderTitleMapper::FACULTY_UNIT_ROLES, ProviderTitleMapper::LEADERSHIP_FALLBACK_UNIT_ROLES]);
});

it('reads only the rows its count names, and reports each unreadable row without stopping', function (): void {
    $reads = [];
    $mapper = new ProviderTitleMapper(
        new LocationServiceLineMatcher(static fn (): array => []),
        static function (array $roles) use (&$reads): array {
            $reads[] = $roles;

            return ['pediatrics' => 'o-peds'];
        },
        static fn (): string => 'r'
    );

    $terms = providerTitleTerms();
    $withNames = static fn (string $taxonomy): array => match ($taxonomy) {
        'academic_title' => $terms($taxonomy) + ['13' => ['slug' => 'obrien', 'name' => 'Dr. O&#039;Brien Chair']],
        'academic_department' => $terms($taxonomy) + ['43' => ['slug' => 'obriens', 'name' => 'O&#039;Brien Department']],
        default => $terms($taxonomy),
    };

    expect($mapper->map([
        'physician_academic_appointment' => ' 4 ',
        'physician_academic_appointment_0_academic_title_tax' => '99',
        'physician_academic_appointment_1_academic_title_tax' => ' 10 ',
        'physician_academic_appointment_1_department' => ' 40 ',
        'physician_academic_appointment_2_academic_title_tax' => '13',
        'physician_academic_appointment_3_academic_title_tax' => '11',
        'physician_academic_appointment_3_department' => '98',
        'physician_academic_appointment_4_academic_title_tax' => '10',
        'physician_academic_admin_title' => '1',
        'physician_academic_admin_title_0_academic_admin_title_tax' => '20',
        'physician_academic_admin_title_0_department' => '43',
        'physician_academic_admin_title_1_academic_admin_title_tax' => '20',
        'physician_clinical_admin_title' => '1x',
        'physician_clinical_admin_title_0_clinical_admin_title_tax' => '30',
    ], $withNames))->toBe([
        'data' => ['job_title' => [
            ['id' => 'r', 'type' => 'faculty_role_title', 'enabled' => true, 'title' => providerRoleTitle('faculty', ['hierarchical_modifier' => 'assistant', 'role' => 'professor']), 'department' => 'o-peds'],
            ['id' => 'r', 'type' => 'faculty_role_title', 'enabled' => true, 'title' => providerRoleTitle('faculty', ['role' => 'instructor'], ['adjunct'])],
            ['id' => 'r', 'type' => 'academic_leadership_role', 'enabled' => true, 'title' => providerRoleTitle('academic_leadership', ['object' => 'department', 'positional_qualifier' => 'vice', 'role' => 'chair'], [], 'education')],
        ]],
        'unreadable' => [
            'physician_academic_appointment: row 0 has the title 99, which is not in the export',
            "physician_academic_appointment: title 'Dr. O'Brien Chair' has no structured faculty title",
            'physician_academic_appointment: department 98 is not in the export',
            "physician_academic_admin_title: department 'obriens' (O'Brien Department) has no academic-unit organizations entry",
            "physician_clinical_admin_title: row count '1x' is not digits",
        ],
        'notes' => [],
        'chairs' => [],
    ])->and($reads)->toBe([ProviderTitleMapper::FACULTY_UNIT_ROLES, ProviderTitleMapper::LEADERSHIP_FALLBACK_UNIT_ROLES, ProviderTitleMapper::ACADEMIC_LEADERSHIP_UNIT_ROLES]);
});

it('reads nothing for a zero count, and reports nothing for a row with no values', function (): void {
    expect(providerTitleMapper()->map([
        'physician_academic_appointment' => '0',
        'physician_academic_appointment_0_academic_title_tax' => '10',
        'physician_academic_admin_title' => '1',
        'physician_academic_admin_title_0_academic_admin_title_tax' => '20',
        'physician_clinical_admin_title' => '2',
        'physician_clinical_admin_title_1_clinical_admin_title_tax' => '30',
    ], providerTitleTerms()))->toBe([
        'data' => ['job_title' => [
            ['id' => 'r1', 'type' => 'academic_leadership_role', 'enabled' => true, 'title' => providerRoleTitle('academic_leadership', ['object' => 'department', 'positional_qualifier' => 'vice', 'role' => 'chair'], [], 'education')],
            ['id' => 'r2', 'type' => 'clinical_leadership_role', 'enabled' => true, 'title' => providerRoleTitle('clinical_leadership', ['object' => 'service_line', 'role' => 'director'])],
        ]],
        'unreadable' => [],
        'notes' => [],
        'chairs' => [],
    ]);
});

it('keeps the part a faculty row has when the other is missing, and only for faculty rows (#868)', function (): void {
    expect(providerTitleMapper()->map([
        'physician_academic_appointment' => '5',
        'physician_academic_appointment_0_academic_title_tax' => '10',
        'physician_academic_appointment_0_department' => '40',
        'physician_academic_appointment_1_academic_title_tax' => '10',
        'physician_academic_appointment_1_department' => '',
        'physician_academic_appointment_2_academic_title_tax' => ' ',
        'physician_academic_appointment_2_department' => '41',
        'physician_academic_appointment_3_academic_title_tax' => '',
        'physician_academic_appointment_3_department' => '47',
        'physician_academic_appointment_4_academic_title_tax' => '',
        'physician_academic_appointment_4_department' => '',
        'physician_academic_admin_title' => '1',
        'physician_academic_admin_title_0_academic_admin_title_tax' => '',
        'physician_academic_admin_title_0_department' => '40',
    ], providerTitleTerms()))->toBe([
        'data' => ['job_title' => [
            ['id' => 'r1', 'type' => 'faculty_role_title', 'enabled' => true, 'title' => providerRoleTitle('faculty', ['hierarchical_modifier' => 'assistant', 'role' => 'professor']), 'department' => 'o-peds'],
            ['id' => 'r2', 'type' => 'faculty_role_title', 'enabled' => true, 'title' => providerRoleTitle('faculty', ['hierarchical_modifier' => 'assistant', 'role' => 'professor'])],
            ['id' => 'r3', 'type' => 'faculty_role_title', 'enabled' => true, 'department' => 'o-neo'],
        ]],
        'unreadable' => [
            "physician_academic_appointment: department 'genetic-counseling' (Genetic Counseling Program) has no academic-unit organizations entry",
        ],
        'notes' => ['physician_academic_appointment: row 2 has a department and no title'],
        'chairs' => [],
    ]);
});

it('writes and reports nothing for a faculty row the export gives neither field (#868)', function (): void {
    expect(providerTitleMapper()->map(['physician_academic_appointment' => '1'], providerTitleTerms()))
        ->toBe(['data' => [], 'unreadable' => [], 'notes' => [], 'chairs' => []]);
});

it('gives each row a random eight-character id by default', function (): void {
    $mapped = new ProviderTitleMapper(new LocationServiceLineMatcher(static fn (): array => []), static fn (): array => [])
        ->map(['physician_academic_appointment' => '1', 'physician_academic_appointment_0_academic_title_tax' => '10'], providerTitleTerms());

    expect($mapped['data']['job_title'][0]['id'] ?? null)->toMatch('/^[A-Za-z0-9]{8}$/');
});

it('reports a clinical leadership unit that is not in the export', function (): void {
    expect(providerTitleMapper()->map([
        'physician_clinical_admin_title' => '1',
        'physician_clinical_admin_title_0_clinical_admin_title_tax' => '30',
        'physician_clinical_admin_title_0_physician_clinical_admin_area' => '59',
    ], providerTitleTerms())['unreadable'])->toBe(['physician_clinical_admin_title_0_physician_clinical_admin_area: term 59 is not in the export']);
});

it('keeps the reasons found before a clinical leadership unit that is not in the export', function (): void {
    expect(providerTitleMapper()->map([
        'physician_academic_appointment' => '1',
        'physician_academic_appointment_0_academic_title_tax' => '12',
        'physician_clinical_admin_title' => '1',
        'physician_clinical_admin_title_0_clinical_admin_title_tax' => '30',
        'physician_clinical_admin_title_0_physician_clinical_admin_area' => '59',
    ], providerTitleTerms())['unreadable'])->toBe([
        "physician_academic_appointment: title 'Dr. & Mrs. Leeman King Endowed Chair' has no structured faculty title",
        'physician_clinical_admin_title_0_physician_clinical_admin_area: term 59 is not in the export',
    ]);
});

it('reads rows from the first, and none for a count that is not a number, which it reports (#780)', function (): void {
    expect(providerTitleMapper()->map([
        'physician_clinical_admin_title' => '0',
        'physician_clinical_admin_title_-1_clinical_admin_title_tax' => '30',
        'physician_academic_admin_title' => 'two',
        'physician_academic_admin_title_0_academic_admin_title_tax' => '22',
    ], providerTitleTerms()))->toBe(['data' => [], 'unreadable' => ["physician_academic_admin_title: row count 'two' is not digits"], 'notes' => [], 'chairs' => []]);
});

it('gives a folded department the entry it was folded into, in an appointment and an admin title (#1070)', function (): void {
    $mapper = new ProviderTitleMapper(
        new LocationServiceLineMatcher(static fn (): array => []),
        static fn (): array => ['orthopaedic-surgery-and-rehabilitation' => 'o-ortho'],
        static fn (): string => 'r'
    );
    $terms = static fn (string $taxonomy): array => [
        'academic_title' => ['10' => ['slug' => 'assistant-professor', 'name' => 'Assistant Professor']],
        'academic_admin_title' => ['20' => ['slug' => 'vice-chair-education', 'name' => 'Department Vice Chair for Education']],
        'academic_department' => [
            '43' => ['slug' => 'orthopaedic-surgery', 'name' => 'Department of Orthopaedic Surgery and Rehabilitation'],
            '44' => ['slug' => 'physical-medicine-and-rehabilitation', 'name' => 'Department of Physical Medicine and Rehabilitation'],
        ],
    ][$taxonomy] ?? [];

    $result = $mapper->map([
        'physician_academic_appointment' => '1',
        'physician_academic_appointment_0_academic_title_tax' => '10',
        'physician_academic_appointment_0_department' => '43',
        'physician_academic_admin_title' => '1',
        'physician_academic_admin_title_0_academic_admin_title_tax' => '20',
        'physician_academic_admin_title_0_department' => '44',
    ], $terms);

    expect(array_column($result['data']['job_title'] ?? [], 'department'))->toBe(['o-ortho', 'o-ortho'])
        ->and($result['unreadable'])->toBe([]);
});

it('matches a department by its own entry first, then the entry it was folded into, and reports one with neither', function (array $units, string $slug, ?string $id): void {
    /** @var array<string, string> $units */
    expect(ProviderTitleMapper::academicUnitId($units, $slug))->toBe($id);
})->with([
    'its own entry' => [['orthopaedic-surgery' => 'o-own', 'orthopaedic-surgery-and-rehabilitation' => 'o-ortho'], 'orthopaedic-surgery', 'o-own'],
    'the folded entry' => [['orthopaedic-surgery-and-rehabilitation' => 'o-ortho'], 'physical-medicine-and-rehabilitation', 'o-ortho'],
    'a folded department whose entry is missing too' => [['pediatrics' => 'o-peds'], 'orthopaedic-surgery', null],
    'a department with no entry and no mapping' => [['orthopaedic-surgery-and-rehabilitation' => 'o-ortho'], 'college-of-medicine', null],
]);

it('keeps the department of a row with one of the added titles (#1075)', function (): void {
    expect(providerTitleMapper()->map([
        'physician_academic_admin_title' => '1',
        'physician_academic_admin_title_0_academic_admin_title_tax' => '7',
        'physician_academic_admin_title_0_department' => '41',
    ], static fn (string $taxonomy): array => $taxonomy === 'academic_admin_title'
        ? ['7' => ['slug' => 'section-chief', 'name' => 'Section Chief']]
        : providerTitleTerms()($taxonomy)))->toBe([
            'data' => ['job_title' => [[
                'id' => 'r1',
                'type' => 'academic_leadership_role',
                'enabled' => true,
                'title' => providerRoleTitle('academic_leadership', ['object' => 'section', 'role' => 'chief']),
                'department' => 'o-neo',
            ]]],
            'unreadable' => [],
            'notes' => [],
            'chairs' => [],
        ]);
});

it('imports each deanship as a Leadership Role row with its college or campus (#1106)', function (string $name, array $parts, array $options, string $scope, string $department, string $entry): void {
    expect(providerTitleMapper()->map([
        'physician_academic_admin_title' => '1',
        'physician_academic_admin_title_0_academic_admin_title_tax' => '7',
        'physician_academic_admin_title_0_department' => $department,
    ], static fn (string $taxonomy): array => $taxonomy === 'academic_admin_title'
        ? ['7' => ['slug' => 't', 'name' => $name]]
        : providerTitleTerms()($taxonomy)))->toBe([
            'data' => ['job_title' => [[
                'id' => 'r1',
                'type' => 'academic_leadership_role',
                'enabled' => true,
                'title' => providerRoleTitle('academic_leadership', $parts, $options, $scope),
                'department' => $entry,
            ]]],
            'unreadable' => [],
            'notes' => [],
            'chairs' => [],
        ]);
})->with([
    'Dean' => ['Dean', ['role' => 'dean'], [], ''],
    'Associate Dean' => ['Associate Dean', ['hierarchical_modifier' => 'associate', 'role' => 'dean'], [], ''],
    'Assistant Dean' => ['Assistant Dean', ['hierarchical_modifier' => 'assistant', 'role' => 'dean'], [], ''],
    'Executive Associate Dean for Clinical Affairs' => ['Executive Associate Dean for Clinical Affairs', ['hierarchical_modifier' => 'associate', 'role' => 'dean'], ['executive'], 'clinical affairs'],
    'Executive Associate Dean for Research' => ['Executive Associate Dean for Research', ['hierarchical_modifier' => 'associate', 'role' => 'dean'], ['executive'], 'research'],
])->with([
    'at a college' => ['42', 'o-com'],
    'at a campus' => ['46', 'o-rc'],
]);

it('imports a deanship whose department has no Leadership Role unit without it, and reports the department (#1106)', function (?string $departmentId, array $unreadable): void {
    expect(providerTitleMapper()->map([
        'physician_academic_admin_title' => '1',
        'physician_academic_admin_title_0_academic_admin_title_tax' => '7',
        ...($departmentId === null ? [] : ['physician_academic_admin_title_0_department' => $departmentId]),
    ], static fn (string $taxonomy): array => $taxonomy === 'academic_admin_title'
        ? ['7' => ['slug' => 'dean', 'name' => 'Dean']]
        : providerTitleTerms()($taxonomy)))->toBe([
            'data' => ['job_title' => [[
                'id' => 'r1',
                'type' => 'academic_leadership_role',
                'enabled' => true,
                'title' => providerRoleTitle('academic_leadership', ['role' => 'dean']),
            ]]],
            'unreadable' => $unreadable,
            'notes' => [],
            'chairs' => [],
        ]);
})->with([
    'an institutional department' => ['44', ["physician_academic_admin_title: department 'office-of-the-dean' (Office of the Dean) has no academic-unit organizations entry"]],
    'a department whose name carries an entity' => ['45', ["physician_academic_admin_title: department 'surgeons-office' (Surgeons' Office & Clinic) has no academic-unit organizations entry"]],
    'a department not in the export' => ['99', ['physician_academic_admin_title: department 99 is not in the export']],
    'a blank department' => [' ', []],
    'no department field' => [null, []],
]);

it('maps a deanship only from the academic admin titles, and still reports one in the faculty or clinical titles (#1076, #1106)', function (): void {
    $mapped = providerTitleMapper()->map([
        'physician_academic_appointment' => '1',
        'physician_academic_appointment_0_academic_title_tax' => '8',
        'physician_clinical_admin_title' => '1',
        'physician_clinical_admin_title_0_clinical_admin_title_tax' => '9',
        'physician_academic_admin_title' => '2',
        'physician_academic_admin_title_0_academic_admin_title_tax' => '22',
        'physician_academic_admin_title_1_academic_admin_title_tax' => '20',
        'physician_academic_admin_title_1_department' => '40',
    ], static fn (string $taxonomy): array => match ($taxonomy) {
        'academic_title' => ['8' => ['slug' => 'dean', 'name' => 'Dean']],
        'clinical_admin_title' => ['9' => ['slug' => 'dean', 'name' => 'Dean']],
        default => providerTitleTerms()($taxonomy),
    });

    expect($mapped)->toBe([
        'data' => ['job_title' => [[
            'id' => 'r1',
            'type' => 'academic_leadership_role',
            'enabled' => true,
            'title' => providerRoleTitle('academic_leadership', ['object' => 'department', 'positional_qualifier' => 'vice', 'role' => 'chair'], [], 'education'),
            'department' => 'o-peds',
        ]]],
        'unreadable' => [
            "physician_academic_appointment: title 'Dean' has no structured faculty title",
            "physician_clinical_admin_title: title 'Dean' has no structured clinical_leadership title",
        ],
        'notes' => [],
        'chairs' => ["Harry P. Ward Chancellor's Distinguished Chair of Medicine"],
    ]);
});

/**
 * Map one title in a repeater, with the export holding only that title.
 *
 * @param  string  $repeater  The repeater
 * @param  string  $taxonomy  The repeater's title taxonomy
 * @param  string  $titleKey  The row's title field
 * @param  string  $name  The title's term name
 * @return array{data: array<string, list<array<string, mixed>>>, unreadable: list<string>, notes: list<string>, chairs: list<string>} The result
 */
function providerSingleTitle(string $repeater, string $taxonomy, string $titleKey, string $name): array
{
    return providerTitleMapper()->map(
        [$repeater => '1', "{$repeater}_0_{$titleKey}" => '7'],
        static fn (string $requested): array => $requested === $taxonomy ? ['7' => ['slug' => 'title', 'name' => $name]] : []
    );
}

it('returns an endowed or named chair in the academic admin titles as a chair, not a title or a report (#1088)', function (string $name, string $chair): void {
    expect(providerSingleTitle('physician_academic_admin_title', 'academic_admin_title', 'academic_admin_title_tax', $name))->toBe([
        'data' => [],
        'unreadable' => [],
        'notes' => [],
        'chairs' => [$chair],
    ]);
})->with([
    'a distinguished chair' => ['Harry P. Ward Chancellor&#039;s Distinguished Chair of Medicine', "Harry P. Ward Chancellor's Distinguished Chair of Medicine"],
    'an endowed chair, padded' => ['  Jane Doe Endowed Chair in Surgery ', 'Jane Doe Endowed Chair in Surgery'],
    'a named chair in lower case' => ['named chair in pediatrics', 'named chair in pediatrics'],
]);

it('keeps a leadership chair a leadership title, and still reports a chair title the pattern does not name (#1088)', function (string $name, array $unreadable, int $rows): void {
    $mapped = providerSingleTitle('physician_academic_admin_title', 'academic_admin_title', 'academic_admin_title_tax', $name);

    expect($mapped['chairs'])->toBe([])
        ->and($mapped['unreadable'])->toBe($unreadable)
        ->and(\count($mapped['data']['job_title'] ?? []))->toBe($rows);
})->with([
    'Department Chair' => ['Department Chair', [], 1],
    'Department Vice Chair' => ['Department Vice Chair', [], 1],
    'a plain Chair' => ['Chair', ["physician_academic_admin_title: title 'Chair' has no structured academic_leadership title"], 0],
    'an endowed fund chairman' => ['Chairman, Endowed Fund', ["physician_academic_admin_title: title 'Chairman, Endowed Fund' has no structured academic_leadership title"], 0],
]);

it('reports an endowed chair in the faculty or clinical titles rather than returning it as a chair (#1088)', function (string $repeater, string $taxonomy, string $titleKey, string $configuration): void {
    expect(providerSingleTitle($repeater, $taxonomy, $titleKey, 'Jane Doe Endowed Chair'))->toBe([
        'data' => [],
        'unreadable' => ["{$repeater}: title 'Jane Doe Endowed Chair' has no structured {$configuration} title"],
        'notes' => [],
        'chairs' => [],
    ]);
})->with([
    'faculty' => ['physician_academic_appointment', 'academic_title', 'academic_title_tax', 'faculty'],
    'clinical leadership' => ['physician_clinical_admin_title', 'clinical_admin_title', 'clinical_admin_title_tax', 'clinical_leadership'],
]);

it('keeps an unpublished provider\'s faculty row with a department and no title, without noting it (#1089)', function (): void {
    $meta = ['physician_academic_appointment' => '1', 'physician_academic_appointment_0_department' => '40'];

    expect(providerTitleMapper()->map($meta, providerTitleTerms(), false))->toBe([
        'data' => ['job_title' => [['id' => 'r1', 'type' => 'faculty_role_title', 'enabled' => true, 'department' => 'o-peds']]],
        'unreadable' => [],
        'notes' => [],
        'chairs' => [],
    ])
        ->and(providerTitleMapper()->map($meta, providerTitleTerms(), true)['notes'])->toBe(['physician_academic_appointment: row 0 has a department and no title']);
});

it('limits a leadership unit by the title object as the people package does (#1107)', function (?string $object, array $roles): void {
    expect(ProviderTitleMapper::leadershipUnitRoles($object))->toBe($roles);
})->with([
    'no object' => [null, ['department_academic', 'college', 'campus', 'program_academic', 'program_academic_degree']],
    'department' => ['department', ['department_academic', 'college', 'campus', 'program_academic', 'program_academic_degree']],
    'medical student clerkship' => ['medical_student_clerkship', ['department_academic', 'college', 'campus', 'program_academic', 'program_academic_degree']],
    'training' => ['training', ['department_academic', 'college', 'campus', 'program_academic', 'program_academic_degree']],
    'division' => ['division', ['division_academic']],
    'section' => ['section', ['division_academic']],
    'fellowship program' => ['fellowship_program', ['program_academic_fellowship']],
    'residency program' => ['residency_program', ['program_academic_residency']],
]);

it('keeps a leadership unit whose role the title object takes (#1107)', function (string $name, array $parts, string $department, string $entry): void {
    $mapped = providerSingleAdminTitle($name, $department);

    expect($mapped)->toBe([
        'data' => ['job_title' => [[
            'id' => 'r1',
            'type' => 'academic_leadership_role',
            'enabled' => true,
            'title' => providerRoleTitle('academic_leadership', $parts),
            'department' => $entry,
        ]]],
        'unreadable' => [],
        'notes' => [],
        'chairs' => [],
    ]);
})->with([
    'a division director at a division' => ['Division Director', ['object' => 'division', 'role' => 'director'], '41', 'o-neo'],
    'a division chief at a division' => ['Division Chief', ['object' => 'division', 'role' => 'chief'], '41', 'o-neo'],
    'a section chief at a division' => ['Section Chief', ['object' => 'section', 'role' => 'chief'], '41', 'o-neo'],
    'a fellowship program director at a fellowship' => ['Fellowship Program Director', ['object' => 'fellowship_program', 'role' => 'director'], '48', 'o-fel'],
    'a residency program director at a residency' => ['Residency Program Director', ['object' => 'residency_program', 'role' => 'director'], '49', 'o-res'],
    'a department chair at a campus' => ['Department Chair', ['object' => 'department', 'role' => 'chair'], '46', 'o-rc'],
    'a clerkship director at a college' => ['Medical Student Clerkship Director', ['object' => 'medical_student_clerkship', 'role' => 'director'], '42', 'o-com'],
    'a training director at a degree program' => ['Associate Training Director', ['hierarchical_modifier' => 'associate', 'object' => 'training', 'role' => 'director'], '47', 'o-gc'],
    'a director at a department' => ['Director', ['role' => 'director'], '40', 'o-peds'],
]);

it('reports a leadership unit whose role the title object refuses, and imports the title alone (#1107)', function (string $name, array $parts, string $department, string $unreadable): void {
    expect(providerSingleAdminTitle($name, $department))->toBe([
        'data' => ['job_title' => [[
            'id' => 'r1',
            'type' => 'academic_leadership_role',
            'enabled' => true,
            'title' => providerRoleTitle('academic_leadership', $parts),
        ]]],
        'unreadable' => ["physician_academic_admin_title: {$unreadable}"],
        'notes' => [],
        'chairs' => [],
    ]);
})->with([
    'a division director at a college' => ['Division Director', ['object' => 'division', 'role' => 'director'], '42', "department 'college-of-medicine' (College of Medicine) is not a unit the title 'Division Director' takes, which is one of: division_academic"],
    'a division chief at a campus' => ['Division Chief', ['object' => 'division', 'role' => 'chief'], '46', "department 'regional-campuses' (UAMS Regional Campuses) is not a unit the title 'Division Chief' takes, which is one of: division_academic"],
    'a section chief at a department' => ['Section Chief', ['object' => 'section', 'role' => 'chief'], '40', "department 'pediatrics' (Department of Pediatrics) is not a unit the title 'Section Chief' takes, which is one of: division_academic"],
    'a fellowship program director at a residency' => ['Fellowship Program Director', ['object' => 'fellowship_program', 'role' => 'director'], '49', "department 'surgery-residency' (Surgery Residency) is not a unit the title 'Fellowship Program Director' takes, which is one of: program_academic_fellowship"],
    'a residency program director at a fellowship' => ['Residency Program Director', ['object' => 'residency_program', 'role' => 'director'], '48', "department 'cardiology-fellowship' (Cardiology Fellowship) is not a unit the title 'Residency Program Director' takes, which is one of: program_academic_residency"],
    'a department chair at a division' => ['Department Chair', ['object' => 'department', 'role' => 'chair'], '41', "department 'pediatrics-neonatology' (Department of Pediatrics - Division of Neonatology) is not a unit the title 'Department Chair' takes, which is one of: department_academic, college, campus, program_academic, program_academic_degree"],
    'a dean at a fellowship' => ['Dean', ['role' => 'dean'], '48', "department 'cardiology-fellowship' (Cardiology Fellowship) is not a unit the title 'Dean' takes, which is one of: department_academic, college, campus, program_academic, program_academic_degree"],
]);

it('reports a faculty department with no faculty unit as having no entry, not as refused by a title (#1107)', function (): void {
    expect(providerTitleMapper()->map([
        'physician_academic_appointment' => '1',
        'physician_academic_appointment_0_academic_title_tax' => '10',
        'physician_academic_appointment_0_department' => '48',
    ], providerTitleTerms())['unreadable'])->toBe(["physician_academic_appointment: department 'cardiology-fellowship' (Cardiology Fellowship) has no academic-unit organizations entry"]);
});

/**
 * Map one academic admin title held in one department, over the fixed units and terms.
 *
 * @param  string  $name  The title's term name
 * @param  string  $department  The department's term id
 * @return array{data: array<string, list<array<string, mixed>>>, unreadable: list<string>, notes: list<string>, chairs: list<string>} The result
 */
function providerSingleAdminTitle(string $name, string $department): array
{
    return providerTitleMapper()->map([
        'physician_academic_admin_title' => '1',
        'physician_academic_admin_title_0_academic_admin_title_tax' => '7',
        'physician_academic_admin_title_0_department' => $department,
    ], static fn (string $taxonomy): array => $taxonomy === 'academic_admin_title'
        ? ['7' => ['slug' => 't', 'name' => $name]]
        : providerTitleTerms()($taxonomy));
}
