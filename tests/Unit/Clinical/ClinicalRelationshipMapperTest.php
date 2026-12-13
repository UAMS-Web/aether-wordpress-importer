<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\ClinicalRelationshipMapper;

/**
 * Tests that a Find-a-Doc post's links resolve to the entries carrying their posts
 * (wordpress-importer#3, wordpress-importer#4), over the treatment links.
 *
 * @command  php vendor/bin/pest tests/Unit/Clinical/ClinicalRelationshipMapperTest.php
 */
const CLINICAL_TREATMENT_LINKS = [
    'treatment_procedure_locations' => ['field' => 'clinical_locations', 'collection' => 'clinical_locations'],
    'treatment_procedure_expertise' => ['field' => 'clinical_expertise', 'collection' => 'clinical_expertise'],
    'treatment_conditions' => ['field' => 'clinical_conditions', 'collection' => 'clinical_conditions'],
    'treatment_procedure_schema_subtest_schema_medicaltest' => ['field' => 'schema_subtest', 'collection' => 'clinical_services'],
    'treatment_procedure_clinical_resources' => ['field' => 'clinical_resources', 'collection' => 'clinical_resources'],
];

/**
 * A mapper over a few imported posts, recording each lookup.
 *
 * @param  list<string>  $lookups  Each lookup made, added to
 * @return ClinicalRelationshipMapper The mapper
 */
function clinicalRelationshipMapper(array &$lookups = []): ClinicalRelationshipMapper
{
    $entries = [
        'clinical_locations::default::10' => ['loc-10'],
        'clinical_locations::default::11' => ['loc-11'],
        'clinical_expertise::default::20' => ['exp-20'],
        'clinical_conditions::default::30' => ['con-30'],
        'clinical_services::default::40' => ['svc-40'],
        'clinical_resources::default::50' => ['res-50'],
        'clinical_conditions::default::31' => ['con-31a', 'con-31b'],
    ];

    return new ClinicalRelationshipMapper(CLINICAL_TREATMENT_LINKS, static function (string $collection, string $site, string $postId) use ($entries, &$lookups): array {
        $lookups[] = "{$collection}::{$site}::{$postId}";

        return $entries["{$collection}::{$site}::{$postId}"] ?? [];
    });
}

it('resolves each link to the entry carrying its post, in WordPress order', function (): void {
    expect(clinicalRelationshipMapper()->map([
        'treatment_procedure_locations' => serialize(['11', '10', '11']),
        'treatment_procedure_expertise' => '20',
        'treatment_conditions' => serialize([30]),
        'treatment_procedure_schema_subtest_schema_medicaltest' => serialize(['40']),
        'treatment_procedure_clinical_resources' => serialize(['50']),
    ], 'default'))->toBe([
        'data' => [
            'clinical_locations' => ['loc-11', 'loc-10'],
            'clinical_expertise' => ['exp-20'],
            'clinical_conditions' => ['con-30'],
            'schema_subtest' => ['svc-40'],
            'clinical_resources' => ['res-50'],
        ],
        'unreadable' => [],
    ]);
});

it('reports posts no entry carries, an ambiguous post and a value that is not a list', function (): void {
    expect(clinicalRelationshipMapper()->map([
        'treatment_procedure_locations' => serialize(['10', '98', '99']),
        'treatment_procedure_expertise' => serialize(['97']),
        'treatment_conditions' => serialize(['31', 'x']),
        'treatment_procedure_schema_subtest_schema_medicaltest' => 'forty',
    ], 'default'))->toBe([
        'data' => ['clinical_locations' => ['loc-10']],
        'unreadable' => [
            'treatment_procedure_locations: posts 98, 99 have no clinical_locations entry',
            'treatment_procedure_expertise: post 97 has no clinical_expertise entry',
            "treatment_conditions: post 31 is carried by more than one clinical_conditions entry ('con-31a', 'con-31b')",
            "treatment_conditions: 'x' is not a post id",
            'treatment_conditions: post 31 has no clinical_conditions entry',
            "treatment_procedure_schema_subtest_schema_medicaltest: 'forty' is not a list of post ids",
        ],
    ]);
});

it('looks a resolved post up once, and a missing one again, as it can be imported later', function (): void {
    $lookups = [];
    $mapper = clinicalRelationshipMapper($lookups);
    $mapper->map(['treatment_procedure_locations' => serialize(['10', '99'])], 'default');
    $mapper->map(['treatment_procedure_locations' => serialize(['10', '99'])], 'default');

    expect($lookups)->toBe([
        'clinical_locations::default::10',
        'clinical_locations::default::99',
        'clinical_locations::default::99',
    ]);
});

it('keeps reading links after a blank or unreadable one, and reads a padded id', function (string $locations): void {
    expect(clinicalRelationshipMapper()->map([
        'treatment_procedure_locations' => $locations,
        'treatment_procedure_expertise' => ' 20 ',
    ], 'default')['data'])->toBe(['clinical_expertise' => ['exp-20']]);
})->with(['blank' => [''], 'unreadable' => ['not a list']]);

it('keeps reading a list after a value that is not a post id', function (): void {
    expect(clinicalRelationshipMapper()->map(['treatment_procedure_expertise' => serialize(['x', '20'])], 'default'))->toBe([
        'data' => ['clinical_expertise' => ['exp-20']],
        'unreadable' => ["treatment_procedure_expertise: 'x' is not a post id"],
    ]);
});

it('does not rebuild an object in a serialized list', function (): void {
    $unreadable = clinicalRelationshipMapper()->map(['treatment_procedure_expertise' => serialize([new ArrayObject([1])])], 'default')['unreadable'];

    expect($unreadable)->toHaveCount(1)
        ->and($unreadable[0])->toContain('__PHP_Incomplete_Class');
});

it('keeps two entries whose ids compare equal only loosely', function (): void {
    $mapper = new ClinicalRelationshipMapper(CLINICAL_TREATMENT_LINKS, static fn (string $collection, string $site, string $postId): array => [$postId === '20' ? '7' : '07']);

    expect($mapper->map(['treatment_procedure_expertise' => serialize(['20', '21'])], 'default')['data'])->toBe(['clinical_expertise' => ['7', '07']]);
});

it('reports a damaged serialized list without raising a warning, and keeps reading', function (): void {
    expect(clinicalRelationshipMapper()->map([
        'treatment_procedure_locations' => 'a:1:{broken}',
        'treatment_procedure_expertise' => '20',
    ], 'default'))->toBe([
        'data' => ['clinical_expertise' => ['exp-20']],
        'unreadable' => ["treatment_procedure_locations: 'a:1:{broken}' is not a list of post ids"],
    ]);
});

it('reads nothing for a link the post does not carry', function (): void {
    expect((new ClinicalRelationshipMapper([]))->map(['treatment_procedure_expertise' => '20'], 'default'))
        ->toBe(['data' => [], 'unreadable' => []]);
});
