<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationSchemaMapper;

/**
 * A schema mapper whose row ids count up from r1.
 *
 * @return LocationSchemaMapper The mapper
 */
function schemaMapper(): LocationSchemaMapper
{
    $next = 0;

    return new LocationSchemaMapper(static function () use (&$next): string {
        $next++;

        return "r{$next}";
    });
}

it('maps each schema field to its Statamic handle', function (): void {
    expect(schemaMapper()->map([
        'schema_brandorg_query' => '1',
        'schema_brandorg' => 'baptist-health',
        'schema_google_cid' => '12345678901234567890',
        'schema_localbusiness_single' => 'MedicalClinic',
        'schema_medicalspecialty_multiple' => serialize(['Musculoskeletal', 'Neurologic', 'Musculoskeletal']),
        'schema_additionalType' => '1',
        'schema_additionalType_0_schema_additionalType_uri' => 'https://www.wikidata.org/wiki/Q1',
        'schema_alternatename' => '2',
        'schema_alternatename_0_schema_alternatename_text' => 'Ortho Clinic',
        'schema_alternatename_1_schema_alternatename_text' => ' ',
        'schema_sameas' => '1',
        'schema_sameas_0_schema_sameas_url' => 'https://en.wikipedia.org/wiki/X',
    ]))->toBe([
        'data' => [
            'brand_organization_query' => true,
            'google_business_profile_cid' => '12345678901234567890',
            'schema_medicalorganization_subtype' => 'MedicalClinic',
            'schema_medicalspecialty' => ['Musculoskeletal', 'Neurologic'],
            'schema_additional_type' => [['id' => 'r1', 'type' => 'new_set', 'enabled' => true, 'uri' => 'https://www.wikidata.org/wiki/Q1']],
            'alternate_name' => [['id' => 'r2', 'type' => 'new_set', 'enabled' => true, 'text' => 'Ortho Clinic']],
            'same_as' => [['id' => 'r3', 'type' => 'new_set', 'enabled' => true, 'url' => 'https://en.wikipedia.org/wiki/X']],
        ],
        'unreadable' => [],
    ]);
});

it('maps the UAMS brand to false, and distinguishes the none specialty from empty values', function (): void {
    expect(schemaMapper()->map([
        'schema_brandorg_query' => '0',
        'schema_google_cid' => '',
        'schema_localbusiness_single' => '',
        'schema_medicalspecialty_multiple' => serialize(['0']),
        'schema_additionalType' => '',
    ]))->toBe(['data' => ['brand_organization_query' => false, 'schema_medicalspecialty' => null], 'unreadable' => []])
        ->and(schemaMapper()->map([]))->toBe(['data' => [], 'unreadable' => []]);
});

it('clears the subtype for the none choice rather than reporting it', function (): void {
    expect(schemaMapper()->map(['schema_localbusiness_single' => '0']))
        ->toBe(['data' => ['schema_medicalorganization_subtype' => null], 'unreadable' => []])
        ->and(schemaMapper()->map(['schema_localbusiness_single' => ' 0 ']))
        ->toBe(['data' => ['schema_medicalorganization_subtype' => null], 'unreadable' => []]);
});

it('reports each value the field does not accept', function (): void {
    expect(schemaMapper()->map([
        'schema_brandorg_query' => 'yes',
        'schema_google_cid' => 'cid-1',
        'schema_localbusiness_single' => 'Store',
        'schema_medicalspecialty_multiple' => serialize(['Psychiatric', 'not a member', 7]),
    ]))->toBe([
        'data' => ['schema_medicalspecialty' => ['Psychiatric']],
        'unreadable' => [
            "schema_brandorg_query: 'yes' is not 0 or 1",
            "schema_google_cid: 'cid-1' is not digits",
            "schema_localbusiness_single: 'Store' is not one of Hospital, MedicalClinic, Pharmacy, Dentist, DiagnosticLab",
            "schema_medicalspecialty_multiple: 'not a member' is not a schema.org member name",
            'schema_medicalspecialty_multiple: 7 is not a schema.org member name',
        ],
    ]);
});

it('reports a specialty value that is not a list, without unserializing an object', function (): void {
    expect(schemaMapper()->map(['schema_medicalspecialty_multiple' => 'O:8:"stdClass":0:{}'])['unreadable'])
        ->toBe(["schema_medicalspecialty_multiple: 'O:8:\"stdClass\":0:{}' is not a list"]);
});

it('names every schema field it can write, so the creator writes each one empty when the location has none (#1190)', function (): void {
    expect(LocationSchemaMapper::fields())->toBe([
        'brand_organization_query',
        'google_business_profile_cid',
        'schema_medicalorganization_subtype',
        'schema_medicalspecialty',
        'schema_additional_type',
        'alternate_name',
        'same_as',
    ]);
});
