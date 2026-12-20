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
        'missing' => [],
        'pending' => [],
    ]);
});

it('returns posts no entry carries, and reports an ambiguous post, once, and a value that is not a list', function (): void {
    expect(clinicalRelationshipMapper()->map([
        'treatment_procedure_locations' => serialize(['10', '98', '99']),
        'treatment_procedure_expertise' => serialize(['97']),
        'treatment_conditions' => serialize(['31', 'x']),
        'treatment_procedure_schema_subtest_schema_medicaltest' => 'forty',
    ], 'default'))->toBe([
        'data' => ['clinical_locations' => ['loc-10']],
        'unreadable' => [
            "treatment_conditions: post 31 is carried by more than one clinical_conditions entry ('con-31a', 'con-31b')",
            "treatment_conditions: 'x' is not a post id",
            "treatment_procedure_schema_subtest_schema_medicaltest: 'forty' is not a list of post ids",
        ],
        'missing' => [
            ['key' => 'treatment_procedure_locations', 'collection' => 'clinical_locations', 'posts' => ['98', '99'], 'field' => 'clinical_locations', 'slots' => [['entry' => 'loc-10'], ['post' => '98'], ['post' => '99']]],
            ['key' => 'treatment_procedure_expertise', 'collection' => 'clinical_expertise', 'posts' => ['97'], 'field' => 'clinical_expertise', 'slots' => [['post' => '97']]],
        ],
        'pending' => [],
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
        'missing' => [],
        'pending' => [],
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
        'missing' => [],
        'pending' => [],
    ]);
});

it('reads nothing for a link the post does not carry', function (): void {
    expect((new ClinicalRelationshipMapper([]))->map(['treatment_procedure_expertise' => '20'], 'default'))
        ->toBe(['data' => [], 'unreadable' => [], 'missing' => [], 'pending' => []]);
});

/**
 * A mapper that leaves a post no entry carries yet pending.
 *
 * @param  ArrayObject<string, list<string>>  $entries  The posts' entries, by collection, site and post id, read at each lookup
 * @return ClinicalRelationshipMapper The mapper
 */
function clinicalDeferringMapper(ArrayObject $entries): ClinicalRelationshipMapper
{
    return new ClinicalRelationshipMapper(CLINICAL_TREATMENT_LINKS, static function (string $collection, string $site, string $postId) use ($entries): array {
        $found = $entries["{$collection}::{$site}::{$postId}"] ?? [];

        return array_values(array_filter($found, is_string(...)));
    }, deferMissing: true);
}

it('leaves a post no entry carries yet pending, in WordPress order beside the entries it resolved, and reports an ambiguous one at once (#795)', function (): void {
    $entries = new ArrayObject(['clinical_locations::default::10' => ['loc-10'], 'clinical_conditions::default::31' => ['con-31a', 'con-31b'], 'clinical_conditions::default::32' => ['con-32']]);

    expect(clinicalDeferringMapper($entries)->map([
        'treatment_procedure_locations' => serialize(['98', '10', '99', '10']),
        'treatment_conditions' => serialize(['31', '32']),
        'treatment_procedure_expertise' => serialize(['97']),
    ], 'default'))->toBe([
        'data' => ['clinical_locations' => ['loc-10'], 'clinical_conditions' => ['con-32']],
        'unreadable' => ["treatment_conditions: post 31 is carried by more than one clinical_conditions entry ('con-31a', 'con-31b')"],
        'missing' => [],
        'pending' => [
            'treatment_procedure_locations' => ['field' => 'clinical_locations', 'collection' => 'clinical_locations', 'slots' => [['post' => '98'], ['entry' => 'loc-10'], ['post' => '99']]],
            'treatment_procedure_expertise' => ['field' => 'clinical_expertise', 'collection' => 'clinical_expertise', 'slots' => [['post' => '97']]],
        ],
    ]);
});

it('finishes a pending field in WordPress order, once each, and returns a post still without an entry (#795)', function (): void {
    $entries = new ArrayObject(['clinical_locations::default::10' => ['loc-10']]);
    $mapper = clinicalDeferringMapper($entries);
    $pending = $mapper->map([
        'treatment_procedure_locations' => serialize(['97', '98', '10', '99']),
        'treatment_procedure_expertise' => serialize(['96']),
        'treatment_conditions' => serialize(['95']),
    ], 'default')['pending'];

    // Post 98 is imported later as loc-10's entry too, 99 as its own; 97 and 96 never are
    $entries['clinical_locations::default::98'] = ['loc-10'];
    $entries['clinical_locations::default::99'] = ['loc-99'];
    $entries['clinical_conditions::default::95'] = ['con-95a', 'con-95b'];

    expect($mapper->complete($pending, 'default'))->toBe([
        'data' => ['clinical_locations' => ['loc-10', 'loc-99']],
        'unreadable' => [
            "treatment_conditions: post 95 is carried by more than one clinical_conditions entry ('con-95a', 'con-95b')",
        ],
        'missing' => [
            ['key' => 'treatment_procedure_locations', 'collection' => 'clinical_locations', 'posts' => ['97'], 'field' => 'clinical_locations', 'slots' => [['post' => '97'], ['entry' => 'loc-10'], ['entry' => 'loc-99']]],
            ['key' => 'treatment_procedure_expertise', 'collection' => 'clinical_expertise', 'posts' => ['96'], 'field' => 'clinical_expertise', 'slots' => [['post' => '96']]],
        ],
    ]);
});

it('keeps two entry ids PHP would call equal as two links when finishing a field (#795)', function (): void {
    $entries = new ArrayObject;
    $mapper = clinicalDeferringMapper($entries);
    $pending = ['treatment_procedure_locations' => ['field' => 'clinical_locations', 'collection' => 'clinical_locations', 'slots' => [['entry' => '10'], ['post' => '98']]]];

    // A loose comparison takes '1e1' for '10'
    $entries['clinical_locations::default::98'] = ['1e1'];

    expect($mapper->complete($pending, 'default'))->toBe(['data' => ['clinical_locations' => ['10', '1e1']], 'unreadable' => [], 'missing' => []]);
});
