<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationServiceLineMatcher;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderTitleMapper;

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
        static fn (): array => ['pediatrics' => 'o-peds', 'pediatrics-neonatology' => 'o-neo'],
        static function () use (&$next): string {
            $next++;

            return "r{$next}";
        }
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
            '22' => ['slug' => 'section-chief', 'name' => 'Section Chief'],
        ],
        'clinical_admin_title' => [
            '30' => ['slug' => 'service-line-director', 'name' => 'Service Line Director'],
        ],
        'academic_department' => [
            '40' => ['slug' => 'pediatrics', 'name' => 'Department of Pediatrics'],
            '41' => ['slug' => 'pediatrics-neonatology', 'name' => 'Department of Pediatrics - Division of Neonatology'],
            '42' => ['slug' => 'college-of-medicine', 'name' => 'College of Medicine'],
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
 * @param  array<string, mixed>  $parts  The parts that are set
 * @param  list<string>  $options  The title options that are on
 * @param  string  $scope  The scope name
 * @return array<string, mixed> The value
 */
function providerRoleTitle(string $configuration, array $parts, array $options = [], string $scope = ''): array
{
    return [
        'configuration' => $configuration,
        'mode' => 'structured',
        'title_options' => array_combine(ProviderTitleMapper::TITLE_OPTIONS, array_map(static fn (string $option): bool => in_array($option, $options, true), ProviderTitleMapper::TITLE_OPTIONS)),
        'scope_qualifier' => $parts['scope_qualifier'] ?? null,
        'hierarchical_modifier' => $parts['hierarchical_modifier'] ?? null,
        'object' => $parts['object'] ?? null,
        'positional_qualifier' => $parts['positional_qualifier'] ?? null,
        'role' => $parts['role'],
        'scope' => ['scope_joiner' => 'for', 'scope_article' => null, 'scope_name' => $scope],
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
            ['id' => 'r1', 'type' => 'faculty_role_title', 'enabled' => true, 'title' => providerRoleTitle('faculty', ['hierarchical_modifier' => 'assistant', 'role' => 'professor']), 'department' => ['o-neo']],
            ['id' => 'r2', 'type' => 'faculty_role_title', 'enabled' => true, 'title' => providerRoleTitle('faculty', ['role' => 'instructor'], ['adjunct']), 'department' => ['o-peds']],
            ['id' => 'r3', 'type' => 'academic_leadership_role', 'enabled' => true, 'title' => providerRoleTitle('academic_leadership', ['object' => 'department', 'positional_qualifier' => 'vice', 'role' => 'chair'], [], 'education'), 'department' => ['o-peds']],
            ['id' => 'r4', 'type' => 'academic_leadership_role', 'enabled' => true, 'title' => providerRoleTitle('academic_leadership', ['object' => 'medical_student_clerkship', 'role' => 'director'], ['co_prefix'])],
            ['id' => 'r5', 'type' => 'clinical_leadership_role', 'enabled' => true, 'title' => providerRoleTitle('clinical_leadership', ['object' => 'service_line', 'role' => 'director']), 'service_line' => ['o-wi']],
        ]],
        'unreadable' => [],
    ]);
});

it('reports a title with no structured equivalent and a department with no academic unit', function (): void {
    expect(providerTitleMapper()->map([
        'physician_academic_appointment' => '3',
        'physician_academic_appointment_0_academic_title_tax' => '12',
        'physician_academic_appointment_1_academic_title_tax' => '10',
        'physician_academic_appointment_1_department' => '42',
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
            "physician_academic_appointment: department 'college-of-medicine' (College of Medicine) has no academic-unit organizations entry",
            'physician_academic_appointment: row 2 has the title 99, which is not in the export',
            "physician_academic_admin_title: title 'Section Chief' has no structured academic_leadership title",
        ],
    ]);
});

it('writes nothing for no titles', function (): void {
    expect(providerTitleMapper()->map(['physician_academic_appointment' => '0', 'physician_academic_admin_title' => ''], providerTitleTerms()))
        ->toBe(['data' => [], 'unreadable' => []]);
});

it('maps every crosswalk title to an option its configuration offers', function (string $configuration, string $name): void {
    $parts = ProviderTitleMapper::TITLES[$configuration][$name];

    expect($parts['role'])->toBeIn(['faculty' => ['professor', 'instructor', 'lecturer'], 'academic_leadership' => ['chair', 'director'], 'clinical_leadership' => ['director', 'administrator']][$configuration])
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
