<?php

declare(strict_types=1);

/**
 * Tests the edges of how the location schema mapper reads padded values, the
 * repeater rows and the specialty list (#710).
 *
 * @command  php vendor/bin/pest tests/Unit/Locations/LocationSchemaMapperEdgesTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationSchemaMapper;

/**
 * A schema mapper whose row ids are all `row`.
 *
 * @return LocationSchemaMapper The mapper
 */
function edgeSchemaMapper(): LocationSchemaMapper
{
    return new LocationSchemaMapper(static fn (): string => 'row');
}

it('reads padded brand, CID and subtype values', function (): void {
    expect(edgeSchemaMapper()->map(['schema_brandorg_query' => ' 1 ', 'schema_google_cid' => ' 123 ', 'schema_localbusiness_single' => ' Hospital ']))->toBe([
        'data' => ['brand_organization_query' => true, 'google_business_profile_cid' => '123', 'schema_medicalorganization_subtype' => 'Hospital'],
        'unreadable' => [],
    ]);
});

it('gives a row an 8-character id by default', function (): void {
    $mapped = new LocationSchemaMapper()->map(['schema_sameas' => '1', 'schema_sameas_0_schema_sameas_url' => 'https://example.test/']);
    /** @var list<array<string, mixed>> $rows */
    $rows = $mapped['data']['same_as'] ?? [];

    expect($rows[0]['id'] ?? null)->toBeString()->toHaveLength(8);
});

it('reads only the rows the count covers, and skips a missing one', function (): void {
    expect(edgeSchemaMapper()->map([
        'schema_sameas' => '3',
        'schema_sameas_-1_schema_sameas_url' => 'https://before.test/',
        'schema_sameas_0_schema_sameas_url' => 'https://zero.test/',
        'schema_sameas_2_schema_sameas_url' => 'https://two.test/',
        'schema_sameas_3_schema_sameas_url' => 'https://past.test/',
    ])['data'])->toBe(['same_as' => [
        ['id' => 'row', 'type' => 'new_set', 'enabled' => true, 'url' => 'https://zero.test/'],
        ['id' => 'row', 'type' => 'new_set', 'enabled' => true, 'url' => 'https://two.test/'],
    ]]);
});

it('reads no rows for a count that is not digits, and reports it', function (string $count): void {
    expect(edgeSchemaMapper()->map(['schema_sameas' => $count, 'schema_sameas_0_schema_sameas_url' => 'https://zero.test/']))
        ->toBe(['data' => [], 'unreadable' => ["schema_sameas: row count '{$count}' is not digits"]]);
})->with(['letters' => ['x'], 'digits then letters' => ['2x']]);

it('reads a blank count as no rows without a report', function (): void {
    expect(edgeSchemaMapper()->map(['schema_sameas' => '', 'schema_sameas_0_schema_sameas_url' => 'https://zero.test/']))
        ->toBe(['data' => [], 'unreadable' => []]);
});

it('reads the next repeater after one whose count is not digits, reporting the one it skipped', function (): void {
    expect(edgeSchemaMapper()->map([
        'schema_additionalType' => 'x',
        'schema_additionalType_0_schema_additionalType_uri' => 'https://type.test/',
        'schema_sameas' => '1',
        'schema_sameas_0_schema_sameas_url' => 'https://zero.test/',
    ]))->toBe([
        'data' => ['same_as' => [['id' => 'row', 'type' => 'new_set', 'enabled' => true, 'url' => 'https://zero.test/']]],
        'unreadable' => ["schema_additionalType: row count 'x' is not digits"],
    ]);
});

it('reads a blank specialty value as no value', function (): void {
    expect(edgeSchemaMapper()->map(['schema_medicalspecialty_multiple' => '  ']))->toBe(['data' => [], 'unreadable' => []]);
});

it('reads the none specialty, alone, as a string or a number', function (mixed $none): void {
    expect(edgeSchemaMapper()->map(['schema_medicalspecialty_multiple' => serialize([$none])])['data'])->toBe(['schema_medicalspecialty' => null]);
})->with(['a string' => ['0'], 'a number' => [0]]);

it('skips every none value in a longer list, and keeps the rest', function (): void {
    expect(edgeSchemaMapper()->map(['schema_medicalspecialty_multiple' => serialize(['0', 0, '', 'Cardiovascular'])]))
        ->toBe(['data' => ['schema_medicalspecialty' => ['Cardiovascular']], 'unreadable' => []]);
});

it('reports a member that is false or an object, without unserializing the object', function (): void {
    $object = var_export(unserialize(serialize(new stdClass), ['allowed_classes' => false]), true);

    expect(edgeSchemaMapper()->map(['schema_medicalspecialty_multiple' => serialize([false, new stdClass])])['unreadable'])->toBe([
        'schema_medicalspecialty_multiple: false is not a schema.org member name',
        "schema_medicalspecialty_multiple: {$object} is not a schema.org member name",
    ]);
});

it('reports a lone member that is false, rather than reading it as none', function (): void {
    expect(edgeSchemaMapper()->map(['schema_medicalspecialty_multiple' => serialize([false])]))
        ->toBe(['data' => [], 'unreadable' => ['schema_medicalspecialty_multiple: false is not a schema.org member name']]);
});

it('reads no row for a count of zero, and only the first for a count of one', function (string $count, array $urls): void {
    $mapped = edgeSchemaMapper()->map([
        'schema_sameas' => $count,
        'schema_sameas_-1_schema_sameas_url' => 'https://before.test/',
        'schema_sameas_0_schema_sameas_url' => 'https://zero.test/',
        'schema_sameas_1_schema_sameas_url' => 'https://one.test/',
        'schema_sameas_2_schema_sameas_url' => 'https://two.test/',
    ])['data'];
    /** @var list<array<string, mixed>> $rows */
    $rows = $mapped['same_as'] ?? [];

    expect(array_column($rows, 'url'))->toBe($urls);
})->with([
    'zero' => ['0', []],
    'one' => ['1', ['https://zero.test/']],
]);
