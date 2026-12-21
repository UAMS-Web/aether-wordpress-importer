<?php

declare(strict_types=1);

/**
 * Tests that the location service-line matcher reads the host's service-line
 * organizations when it is given no lookup (#710).
 *
 * @command  php vendor/bin/pest tests/Integration/LocationServiceLineMatcherHostTest.php
 */

use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationServiceLineMatcher;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\PinnedOrganizations;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderTermMapper;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    config(['statamic.search.indexes' => []]);
    Site::setSites(['default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'], 'other' => ['name' => 'Other', 'locale' => 'en_US', 'url' => '/other/']]);
});

/**
 * Save an entry, and optionally a localized copy of it in the other site.
 *
 * @param  string  $collection  The collection handle, created when missing
 * @param  string  $id  The entry id
 * @param  string  $slug  The slug
 * @param  array<string, mixed>  $data  The entry's values
 * @param  bool  $copy  Whether to save a localized copy, with the same values as its own
 */
function serviceLineHostEntry(string $collection, string $id, string $slug, array $data, bool $copy = false): void
{
    if (CollectionFacade::find($collection) === null) {
        $made = CollectionFacade::make($collection);
        $made->sites(['default', 'other']);
        $made->save();
    }

    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $entry->collection($collection);
    $entry->locale('default');
    $entry->id($id);
    $entry->slug($slug);
    $entry->data($data);
    $entry->save();

    if ($copy) {
        $localized = $entry->makeLocalization('other');

        if (! $localized instanceof Entry) {
            throw new RuntimeException('Could not make a localized entry.');
        }

        $localized->id("{$id}-other");
        $localized->data($data);
        $localized->save();
    }
}

it('matches the origin service-line organizations, and nothing else', function (): void {
    serviceLineHostEntry('pages', 'a-page', 'pages-heart', ['title' => 'Page Heart', 'organization_role' => 'service_line']);
    serviceLineHostEntry('organizations', 'b-unit', 'unit-heart', ['title' => 'Unit Heart', 'organization_role' => 'academic_unit']);
    serviceLineHostEntry('organizations', 'c-copied', 'lung-sl', ['title' => 'Lung Service Line', 'organization_role' => 'service_line'], copy: true);
    serviceLineHostEntry('organizations', 'd-heart', 'heart-service-line', ['title' => 'Heart', 'organization_role' => 'service_line']);

    expect(new LocationServiceLineMatcher()->map(serialize(['1', '2', '3', '4']), [
        '1' => ['slug' => 'heart', 'name' => 'Heart'],
        '2' => ['slug' => 'lung', 'name' => 'Lung'],
        '3' => ['slug' => 'pages-heart', 'name' => 'Page Heart'],
        '4' => ['slug' => 'unit-heart', 'name' => 'Unit Heart'],
    ]))->toBe([
        'data' => ['service_line_query' => true, 'service_line' => ['d-heart', 'c-copied']],
        'unreadable' => [
            "service_line 'pages-heart' (Page Heart) has no service-line organization",
            "service_line 'unit-heart' (Unit Heart) has no service-line organization",
        ],
    ]);
});

it('matches nothing when the host has no organizations', function (): void {
    expect(new LocationServiceLineMatcher()->map('1', ['1' => ['slug' => 'heart', 'name' => 'Heart']])['unreadable'])
        ->toBe(["service_line 'heart' (Heart) has no service-line organization"]);
});

it('takes the entry chosen for a college, whatever its role (#1037)', function (): void {
    serviceLineHostEntry('organizations', 'f26c8fc0-1674-5eb9-ba0c-818c78c6297b', 'college-of-medicine', ['title' => 'College of Medicine', 'organization_role' => 'college']);

    expect(new LocationServiceLineMatcher()->map('1', ['1' => ['slug' => 'college-of-medicine', 'name' => 'College of Medicine']]))->toBe([
        'data' => ['service_line_query' => true, 'service_line' => ['f26c8fc0-1674-5eb9-ba0c-818c78c6297b']],
        'unreadable' => [],
    ]);
});

it('reports the college when the chosen id is not an organization (#1037)', function (?string $collection): void {
    if ($collection !== null) {
        serviceLineHostEntry($collection, 'f26c8fc0-1674-5eb9-ba0c-818c78c6297b', 'college-of-medicine', ['title' => 'College of Medicine']);
    }

    expect(new LocationServiceLineMatcher()->map('1', ['1' => ['slug' => 'college-of-medicine', 'name' => 'College of Medicine']]))->toBe([
        'data' => [],
        'unreadable' => ["service_line 'college-of-medicine' (College of Medicine) has no service-line organization"],
    ]);
})->with([null, 'pages']);

/**
 * The pediatric section terms of #1057: id, slug and name as the export reads them, and the entry each names.
 *
 * @return array<string, array{string, string, string, string}> The term id, slug, name and entry id, by slug
 */
function pediatricSectionPins(): array
{
    $rows = [
        ['7970', 'section-of-adolescent-medicine', 'Division of Adolescent Medicine', '18ba59df-9a8d-52bb-a1f8-fa4fefe2b214'],
        ['7971', 'section-of-allergy-and-immunology', 'Division of Pediatric Allergy and Immunology', '295ba7a3-6458-5ef7-8f61-9258463af39a'],
        ['7972', 'section-of-children-at-risk', 'Division of Children at Risk', '1b9a5c25-aa86-5a87-bdff-b2b3e25f9ea5'],
        ['7973', 'section-of-clinical-informatics', 'Division of Clinical Informatics', '1ba18d5d-0e71-5f82-923d-c4398df6afe6'],
        ['7974', 'section-of-community-pediatrics', 'Division of Community Pediatrics', '25348fa0-60f0-525b-81e1-aec91ca818fb'],
        ['7976', 'section-of-developmental-pediatrics', 'Division of Developmental Pediatrics', '1215fde3-5952-530d-9f22-b29f6efe4726'],
        ['7977', 'section-of-general-pediatrics', 'Division of General Pediatrics', '12963494-d258-5334-94e9-0d9e8494ac9f'],
        ['7978', 'section-of-genetics-and-metabolism', 'Division of Genetics and Metabolism', 'd3127509-3c28-50b4-a804-1bba455b1509'],
        ['7979', 'section-of-neonatology', 'Division of Neonatology', 'dad71173-179d-546a-ba18-7a2b8cf147bf'],
        ['7980', 'section-of-pediatric-cardiology', 'Division of Pediatric Cardiology', '4c4d3696-c4d2-5b24-865b-cff46cef668d'],
        ['7981', 'section-of-pediatric-critical-care-medicine', 'Division of Pediatric Critical Care Medicine', 'ccf99117-80f4-5055-8ca7-f1a9b64be53e'],
        ['7982', 'section-of-pediatric-emergency-medicine-pharmacology-and-toxicology', 'Division of Pediatric Emergency Medicine, Pharmacology, and Toxicology', '675fe481-944c-5083-bbf2-1695922abc4e'],
        ['7983', 'section-of-pediatric-endocrinology', 'Division of Pediatric Endocrinology', 'd23ef007-6e3c-504a-81e4-58b4b368326e'],
        ['7984', 'section-of-pediatric-gastroenterology-hepatology-and-nutrition', 'Division of Pediatric Gastroenterology, Hepatology, and Nutrition', '96d7aede-b66d-569b-888b-7e8dcabf2951'],
        ['7985', 'section-of-pediatric-hematology-and-oncology', 'Division of Pediatric Hematology and Oncology', 'bffe841c-7da0-57df-888f-432abe0dfa26'],
        ['7986', 'section-of-pediatric-hospital-medicine', 'Division of Pediatric Hospital Medicine', 'c7736663-c9ee-5bf6-a81f-acbeba872f3c'],
        ['7987', 'section-of-pediatric-infectious-diseases', 'Division of Pediatric Infectious Diseases', '7b7f656e-5af6-5865-8079-0b467f383a2b'],
        ['7988', 'section-of-pediatric-nephrology', 'Division of Pediatric Nephrology', '3f86d81d-89ae-5481-8e5d-b4c733bdd63e'],
        ['7989', 'section-of-pediatric-neurology', 'Division of Pediatric Neurology', 'b2fcc3d3-ee50-5add-8586-01ab6d05c848'],
        ['7990', 'section-of-pediatric-physical-medicine-and-rehabilitation', 'Division of Pediatric Physical Medicine and Rehabilitation', 'c971dec3-221c-52a7-8995-6a4a6c0edcea'],
        ['7991', 'section-of-pediatric-psychology', 'Division of Pediatric Psychology', '39bc77c8-44ee-5aea-a458-879c4ed842cb'],
        ['7992', 'section-of-pediatric-pulmonology', 'Division of Pediatric Pulmonology', '07277b2b-1e7a-5eff-91bf-3e1654f21794'],
        ['7993', 'section-of-pediatric-rheumatology', 'Division of Pediatric Rheumatology', 'e8f4e1dc-a483-589a-84ec-0391fe482f4d'],
    ];

    return array_combine(array_column($rows, 1), $rows);
}

it('pins exactly the 23 pediatric sections, each to its own entry (#1057)', function (): void {
    $pins = array_map(static fn (array $row): string => $row[3], pediatricSectionPins());

    expect($pins)->toHaveCount(23)
        ->and(array_unique($pins))->toHaveCount(23)
        ->and(array_intersect_key(PinnedOrganizations::SERVICE_LINES, $pins))->toBe($pins)
        ->and(array_keys(array_diff_key(PinnedOrganizations::SERVICE_LINES, $pins, departmentProgramPins(), ['family-treatment-program' => true, 'dietitians' => true])))->toBe(['college-of-medicine']);
});

it('takes the section entry a pediatric term is pinned to, whatever its role (#1057)', function (string $termId, string $slug, string $name, string $id): void {
    serviceLineHostEntry('organizations', $id, 'pediatrics-section', ['title' => 'Section', 'organization_role' => 'division_academic']);

    expect(new LocationServiceLineMatcher()->map($termId, [$termId => ['slug' => $slug, 'name' => $name]]))->toBe([
        'data' => ['service_line_query' => true, 'service_line' => [$id]],
        'unreadable' => [],
    ]);
})->with(pediatricSectionPins());

it('reports a pediatric term whose section entry the site does not hold (#1057)', function (): void {
    serviceLineHostEntry('organizations', 'some-other-entry', 'pediatrics-neonatology', ['title' => 'Section of Neonatology', 'organization_role' => 'division_academic']);

    expect(new LocationServiceLineMatcher()->map('7979', ['7979' => ['slug' => 'section-of-neonatology', 'name' => 'Division of Neonatology']]))->toBe([
        'data' => [],
        'unreadable' => ["service_line 'section-of-neonatology' (Division of Neonatology) has no service-line organization"],
    ]);
});

it('imports a provider with a pediatric term with its section as the service line (#1057)', function (): void {
    serviceLineHostEntry('organizations', 'dad71173-179d-546a-ba18-7a2b8cf147bf', 'pediatrics-neonatology', ['title' => 'Section of Neonatology', 'organization_role' => 'division_academic']);
    $terms = ['service_line' => ['7979' => ['slug' => 'section-of-neonatology', 'name' => 'Division of Neonatology']]];

    $mapped = new ProviderTermMapper(serviceLines: new LocationServiceLineMatcher)->map(
        ['physician_service_line' => '7979'],
        static fn (string $taxonomy): array => $terms[$taxonomy] ?? []
    );

    expect($mapped['data'])->toBe(['service_line' => 'dad71173-179d-546a-ba18-7a2b8cf147bf'])
        ->and($mapped['unreadable'])->toBe([]);
});

/**
 * The department and program terms of #1059: id, slug and name as the export reads them, the entry each names, and that entry's role.
 *
 * @return array<string, array{string, string, string, string, string}> The term id, slug, name, entry id and role, by slug
 */
function departmentProgramPins(): array
{
    $rows = [
        ['8144', 'kids-first', 'Kids First', 'f652037f-9b6b-52ea-839f-4a02b23a83c4', 'program'],
        ['7969', 'department-of-pediatrics', 'Department of Pediatrics', '3a91dd78-ec80-514c-b921-7eacded0d6ce', 'department_academic'],
        ['8147', 'department-of-anesthesiology', 'Department of Anesthesiology', 'd222ee46-c16b-5930-b655-cf1fb8a5e483', 'department_academic'],
        ['8165', 'department-of-surgery', 'Department of Surgery', 'eef54bfb-8768-52cb-bf85-87992d76986c', 'department_academic'],
        ['8158', 'department-of-orthopaedic-surgery-and-rehabilitation', 'Department of Orthopaedic Surgery and Rehabilitation', 'f2ebc6cf-5c4e-5ebf-9157-de8de474f2c2', 'department_academic'],
        ['8159', 'department-of-otolaryngology', 'Department of Otolaryngology', '3828d64c-298e-59c1-83ec-4152cb157b98', 'department_academic'],
    ];

    return array_combine(array_column($rows, 1), $rows);
}

it('pins exactly the six departments and program, each to its own entry (#1059)', function (): void {
    $pins = array_map(static fn (array $row): string => $row[3], departmentProgramPins());

    expect($pins)->toHaveCount(6)
        ->and(array_unique($pins))->toHaveCount(6)
        ->and(array_intersect_key(PinnedOrganizations::SERVICE_LINES, $pins))->toBe($pins);
});

it('takes the entry a department or program term is pinned to, whatever its role (#1059)', function (string $termId, string $slug, string $name, string $id, string $role): void {
    serviceLineHostEntry('organizations', $id, 'pinned-unit', ['title' => $name, 'organization_role' => $role]);

    expect(new LocationServiceLineMatcher()->map($termId, [$termId => ['slug' => $slug, 'name' => $name]]))->toBe([
        'data' => ['service_line_query' => true, 'service_line' => [$id]],
        'unreadable' => [],
    ]);
})->with(departmentProgramPins());

it('reports a department term whose entry the site does not hold (#1059)', function (): void {
    serviceLineHostEntry('organizations', 'some-other-entry', 'surgery', ['title' => 'Department of Surgery', 'organization_role' => 'department_academic']);

    expect(new LocationServiceLineMatcher()->map('8165', ['8165' => ['slug' => 'department-of-surgery', 'name' => 'Department of Surgery']]))->toBe([
        'data' => [],
        'unreadable' => ["service_line 'department-of-surgery' (Department of Surgery) has no service-line organization"],
    ]);
});

it('imports a provider with a department term with that department as the service line (#1059)', function (): void {
    serviceLineHostEntry('organizations', '3828d64c-298e-59c1-83ec-4152cb157b98', 'otolaryngology-head-and-neck-surgery', ['title' => 'Department of Otolaryngology, Head and Neck Surgery', 'organization_role' => 'department_academic']);
    $terms = ['service_line' => ['8159' => ['slug' => 'department-of-otolaryngology', 'name' => 'Department of Otolaryngology']]];

    $mapped = new ProviderTermMapper(serviceLines: new LocationServiceLineMatcher)->map(
        ['physician_service_line' => '8159'],
        static fn (string $taxonomy): array => $terms[$taxonomy] ?? []
    );

    expect($mapped['data'])->toBe(['service_line' => '3828d64c-298e-59c1-83ec-4152cb157b98'])
        ->and($mapped['unreadable'])->toBe([]);
});

it('takes the Family Treatment Program entry for its term (#1058)', function (): void {
    expect(PinnedOrganizations::SERVICE_LINES)->toHaveKey('family-treatment-program', '17b913bb-8873-4a9c-b6f4-a0d50ad3ddab');

    serviceLineHostEntry('organizations', '17b913bb-8873-4a9c-b6f4-a0d50ad3ddab', 'pediatrics-children-at-risk-family-treatment-program', ['title' => 'Family Treatment Program', 'organization_role' => 'program']);

    expect(new LocationServiceLineMatcher()->map('8142', ['8142' => ['slug' => 'family-treatment-program', 'name' => 'Family Treatment Program']]))->toBe([
        'data' => ['service_line_query' => true, 'service_line' => ['17b913bb-8873-4a9c-b6f4-a0d50ad3ddab']],
        'unreadable' => [],
    ]);
});

it('reports the Family Treatment Program term when the site does not hold its entry (#1058)', function (): void {
    serviceLineHostEntry('organizations', 'some-other-entry', 'family-treatment-program', ['title' => 'Family Treatment Program', 'organization_role' => 'program']);

    expect(new LocationServiceLineMatcher()->map('8142', ['8142' => ['slug' => 'family-treatment-program', 'name' => 'Family Treatment Program']]))->toBe([
        'data' => [],
        'unreadable' => ["service_line 'family-treatment-program' (Family Treatment Program) has no service-line organization"],
    ]);
});

it('imports a provider with the Family Treatment Program term with that program as the service line (#1058)', function (): void {
    serviceLineHostEntry('organizations', '17b913bb-8873-4a9c-b6f4-a0d50ad3ddab', 'pediatrics-children-at-risk-family-treatment-program', ['title' => 'Family Treatment Program', 'organization_role' => 'program']);
    $terms = ['service_line' => ['8142' => ['slug' => 'family-treatment-program', 'name' => 'Family Treatment Program']]];

    $mapped = new ProviderTermMapper(serviceLines: new LocationServiceLineMatcher)->map(
        ['physician_service_line' => '8142'],
        static fn (string $taxonomy): array => $terms[$taxonomy] ?? []
    );

    expect($mapped['data'])->toBe(['service_line' => '17b913bb-8873-4a9c-b6f4-a0d50ad3ddab'])
        ->and($mapped['unreadable'])->toBe([]);
});

it('takes the Nutrition Services entry for the Dietitians term (#1061)', function (): void {
    expect(PinnedOrganizations::SERVICE_LINES)->toHaveKey('dietitians', 'd0204b98-059c-42f4-8e24-2d2bcc02dbfe');

    serviceLineHostEntry('organizations', 'd0204b98-059c-42f4-8e24-2d2bcc02dbfe', 'campus-operations-nutrition-services', ['title' => 'Nutrition Services', 'organization_role' => 'department_institutional']);

    expect(new LocationServiceLineMatcher()->map('8145', ['8145' => ['slug' => 'dietitians', 'name' => 'Dietitians']]))->toBe([
        'data' => ['service_line_query' => true, 'service_line' => ['d0204b98-059c-42f4-8e24-2d2bcc02dbfe']],
        'unreadable' => [],
    ]);
});

it('reports the Dietitians term when the site does not hold its entry (#1061)', function (): void {
    serviceLineHostEntry('organizations', 'some-other-entry', 'dietitians', ['title' => 'Dietitians', 'organization_role' => 'department_institutional']);

    expect(new LocationServiceLineMatcher()->map('8145', ['8145' => ['slug' => 'dietitians', 'name' => 'Dietitians']]))->toBe([
        'data' => [],
        'unreadable' => ["service_line 'dietitians' (Dietitians) has no service-line organization"],
    ]);
});

it('imports a provider with the Dietitians term with Nutrition Services as the service line (#1061)', function (): void {
    serviceLineHostEntry('organizations', 'd0204b98-059c-42f4-8e24-2d2bcc02dbfe', 'campus-operations-nutrition-services', ['title' => 'Nutrition Services', 'organization_role' => 'department_institutional']);
    $terms = ['service_line' => ['8145' => ['slug' => 'dietitians', 'name' => 'Dietitians']]];

    $mapped = new ProviderTermMapper(serviceLines: new LocationServiceLineMatcher)->map(
        ['physician_service_line' => '8145'],
        static fn (string $taxonomy): array => $terms[$taxonomy] ?? []
    );

    expect($mapped['data'])->toBe(['service_line' => 'd0204b98-059c-42f4-8e24-2d2bcc02dbfe'])
        ->and($mapped['unreadable'])->toBe([]);
});
