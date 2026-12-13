<?php

declare(strict_types=1);

/**
 * Tests how a WordPress Find-a-Doc condition's values map onto the `clinical_condition` blueprint (wordpress-importer#3).
 *
 * @command  php vendor/bin/pest tests/Unit/Conditions/ConditionFieldMapperTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\ChainedSchemaType;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Conditions\ConditionFieldMapper;

/**
 * A condition field mapper whose row ids are all `row`.
 *
 * @return ConditionFieldMapper The mapper
 */
function conditionMapper(): ConditionFieldMapper
{
    return new ConditionFieldMapper(static fn (): string => 'row');
}

/**
 * A replicator row as the mapper writes it.
 *
 * @param  array<string, string>  $values  The row's values
 * @return array<string, mixed> The row
 */
function conditionRow(array $values): array
{
    return ['id' => 'row', 'type' => 'new_set', 'enabled' => true, ...$values];
}

it('writes only the root schema type for a condition with no values', function (): void {
    expect(conditionMapper()->map([]))->toBe([
        'data' => ['schema_type' => ['value' => 'MedicalCondition', 'selections' => ['MedicalCondition']]],
        'unreadable' => [],
        'notes' => [],
    ]);
});

it('maps the repeaters to rows, skipping blank values', function (): void {
    $data = conditionMapper()->map([
        'condition_alternate' => '3',
        'condition_alternate_0_text' => ' Heart attack ',
        'condition_alternate_1_text' => '',
        'condition_alternate_2_text' => 'MI',
        'schema_sameas' => '1',
        'schema_sameas_0_schema_sameas_url' => 'https://en.wikipedia.org/wiki/Myocardial_infarction',
        'schema_additionalType' => '1',
        'schema_additionalType_0_schema_additionalType_uri' => 'https://www.wikidata.org/wiki/Q12152',
    ])['data'];

    expect($data['alternate_name'])->toBe([conditionRow(['text' => 'Heart attack']), conditionRow(['text' => 'MI'])])
        ->and($data['same_as'])->toBe([conditionRow(['url' => 'https://en.wikipedia.org/wiki/Myocardial_infarction'])])
        ->and($data['schema_additional_type'])->toBe([conditionRow(['uri' => 'https://www.wikidata.org/wiki/Q12152'])]);
});

it('reads no rows from a count that is not digits, and writes no field for rows that are all blank', function (string $count): void {
    $data = conditionMapper()->map(['condition_alternate' => $count, 'condition_alternate_0_text' => ''])['data'];

    expect($data)->not->toHaveKey('alternate_name');
})->with(['not digits' => ['two'], 'zero' => ['0'], 'one blank row' => ['1']]);

it('crosswalks each medical code system to its Statamic option', function (string $wordpress, string $statamic): void {
    $data = conditionMapper()->map([
        'schema_medicalcode' => '1',
        'schema_medicalcode_0_schema_medicalcode_codingsystem' => $wordpress,
        'schema_medicalcode_0_schema_medicalcode_codevalue' => 'I21',
    ]);

    expect($data['data']['schema_code'])->toBe([conditionRow(['codingsystem' => $statamic, 'codevalue' => 'I21'])])
        ->and($data['notes'])->toBe([]);
})->with(fn (): array => array_map(null, array_keys(ConditionFieldMapper::CODING_SYSTEMS), array_values(ConditionFieldMapper::CODING_SYSTEMS)));

it('keeps every medical code value, keeps a custom coding system as written and notes it, and skips an empty row', function (): void {
    $result = conditionMapper()->map([
        'schema_medicalcode' => '3',
        'schema_medicalcode_0_schema_medicalcode_codingsystem' => 'LOINC',
        'schema_medicalcode_0_schema_medicalcode_codevalue' => ' 1234-5 ',
        'schema_medicalcode_0_schema_medicalcode_name' => 'A test',
        'schema_medicalcode_0_schema_medicalcode_url' => 'https://loinc.org/1234-5',
        'schema_medicalcode_1_schema_medicalcode_codingsystem' => '',
        'schema_medicalcode_2_schema_medicalcode_name' => 'Name only',
    ]);

    expect($result['data']['schema_code'])->toBe([
        conditionRow(['codingsystem' => 'LOINC', 'codevalue' => '1234-5', 'name' => 'A test', 'url' => 'https://loinc.org/1234-5']),
        conditionRow(['name' => 'Name only']),
    ])->and($result['notes'])->toBe(["schema_medicalcode row 0: coding system 'LOINC' is not one of the field's options"]);
});

it('takes the short description, falling back to the post excerpt stripped of markup', function (): void {
    expect(conditionMapper()->map(['condition_short_desc' => ' Short. '], '<p>Excerpt.</p>')['data']['excerpt'])->toBe('Short.')
        ->and(conditionMapper()->map(['condition_short_desc' => ' '], '<p>Excerpt.</p>')['data']['excerpt'])->toBe('Excerpt.')
        ->and(conditionMapper()->map([], ' ')['data'])->not->toHaveKey('excerpt');
});

it('notes an excerpt longer than the field accepts and keeps it', function (): void {
    $long = str_repeat('a', 161);
    $result = conditionMapper()->map(['condition_short_desc' => $long]);

    expect($result['data']['excerpt'])->toBe($long)
        ->and($result['notes'])->toBe(['excerpt: longer than 160 characters (161)'])
        ->and(conditionMapper()->map(['condition_short_desc' => str_repeat('a', 160)])['notes'])->toBe([]);
});

it('composes the schema type from the subtype', function (string $subtype, array $selections): void {
    expect(conditionMapper()->map(['schema_medicalcondition_subtype' => $subtype])['data']['schema_type'])
        ->toBe(['value' => $selections[count($selections) - 1], 'selections' => $selections]);
})->with([
    'none' => ['0', ['MedicalCondition']],
    'blank' => ['', ['MedicalCondition']],
    'infectious disease' => ['InfectiousDisease', ['MedicalCondition', 'InfectiousDisease']],
    'sign or symptom' => [' MedicalSignOrSymptom ', ['MedicalCondition', 'MedicalSignOrSymptom']],
]);

it('reports a subtype the field does not offer and keeps the root type', function (): void {
    $result = conditionMapper()->map(['schema_medicalcondition_subtype' => 'MedicalSign']);

    expect($result['data']['schema_type'])->toBe(['value' => 'MedicalCondition', 'selections' => ['MedicalCondition']])
        ->and($result['unreadable'])->toBe(["schema_medicalcondition_subtype: 'MedicalSign' is not one of InfectiousDisease, MedicalSignOrSymptom"]);
});

it('maps the infectious agent and its class, reading the class from its prefixed key', function (): void {
    $data = conditionMapper()->map([
        'schema_infectiousagent' => ' SARS-CoV-2 ',
        ConditionFieldMapper::AGENT_CLASS_KEY => 'Virus',
        'schema_infectiousagentclass' => 'Bacteria',
    ])['data'];

    expect($data['schema_infectious_agent'])->toBe('SARS-CoV-2')
        ->and($data['schema_infectious_agent_class'])->toBe('Virus');
});

it('writes no class for none, and reports a class the field does not offer', function (): void {
    expect(conditionMapper()->map([ConditionFieldMapper::AGENT_CLASS_KEY => '0'])['data'])->not->toHaveKey('schema_infectious_agent_class');

    $result = conditionMapper()->map([ConditionFieldMapper::AGENT_CLASS_KEY => 'Mold']);

    expect($result['data'])->not->toHaveKey('schema_infectious_agent_class')
        ->and($result['unreadable'])->toBe([ConditionFieldMapper::AGENT_CLASS_KEY.": 'Mold' is not one of Bacteria, Fungus, MulticellularParasite, Prion, Protozoa, Virus"]);
});

it('maps the search switch, and reports a value that is not 0 or 1', function (): void {
    expect(conditionMapper()->map(['condition_searchable' => '1'])['data']['searchable'])->toBeTrue()
        ->and(conditionMapper()->map(['condition_searchable' => ' 0 '])['data']['searchable'])->toBeFalse()
        ->and(conditionMapper()->map(['condition_searchable' => ''])['data'])->not->toHaveKey('searchable')
        ->and(conditionMapper()->map(['condition_searchable' => 'yes'])['unreadable'])->toBe(["condition_searchable: 'yes' is not 0 or 1"]);
});

it('reports a post body with text, which the blueprint has no field for', function (): void {
    expect(conditionMapper()->map([], '', '<p>About this condition.</p>')['unreadable'])->toBe(['post body: the clinical_condition blueprint has no body field'])
        ->and(conditionMapper()->map([], '', '<p> </p>')['unreadable'])->toBe([]);
});

it('composes a chained value down to the first blank subtype', function (): void {
    expect(ChainedSchemaType::compose('MedicalCondition', ['MedicalSignOrSymptom', ' MedicalSign ', '']))
        ->toBe(['value' => 'MedicalSign', 'selections' => ['MedicalCondition', 'MedicalSignOrSymptom', 'MedicalSign']])
        ->and(ChainedSchemaType::compose('MedicalCondition', ['0', 'MedicalSign']))
        ->toBe(['value' => 'MedicalCondition', 'selections' => ['MedicalCondition']])
        ->and(ChainedSchemaType::compose('MedicalTherapy'))
        ->toBe(['value' => 'MedicalTherapy', 'selections' => ['MedicalTherapy']]);
});
