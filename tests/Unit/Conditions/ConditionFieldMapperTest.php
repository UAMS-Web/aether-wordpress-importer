<?php

declare(strict_types=1);

/**
 * Tests how a WordPress Find-a-Doc condition's values map onto the `clinical_condition` blueprint (wordpress-importer#3).
 *
 * @command  php vendor/bin/pest tests/Unit/Conditions/ConditionFieldMapperTest.php
 */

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
        'data' => ['schema_type' => ['selections' => ['MedicalCondition'], 'value' => 'MedicalCondition']],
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

it('reads only the rows the count names, whatever other rows the postmeta holds', function (string $count, array $rows): void {
    $data = conditionMapper()->map([
        'condition_alternate' => $count,
        'condition_alternate_-1_text' => 'Before',
        'condition_alternate_0_text' => 'First',
        'condition_alternate_1_text' => 'Second',
        'condition_alternate_2_text' => 'Third',
    ])['data'];

    expect($data['alternate_name'] ?? [])->toBe($rows);
})->with([
    'zero' => ['0', []],
    'one' => ['1', [conditionRow(['text' => 'First'])]],
    'two' => ['2', [conditionRow(['text' => 'First']), conditionRow(['text' => 'Second'])]],
    'digits then letters' => ['2x', []],
]);

it('writes no row for a repeater row whose value is missing', function (): void {
    expect(conditionMapper()->map(['condition_alternate' => '1'])['data'])->not->toHaveKey('alternate_name');
});

it('gives each row a random 8-character id by default', function (): void {
    $rows = (new ConditionFieldMapper)->map(['condition_alternate' => '2', 'condition_alternate_0_text' => 'A', 'condition_alternate_1_text' => 'B'])['data']['alternate_name'];

    expect($rows)->toBeArray()->toHaveCount(2);
    \assert(\is_array($rows) && \is_array($rows[0]) && \is_array($rows[1]));

    expect($rows[0]['id'])->toBeString()->toHaveLength(8)
        ->and($rows[1]['id'])->toBeString()->toHaveLength(8)
        ->and($rows[0]['id'])->not->toBe($rows[1]['id']);
});

it('crosswalks each medical code system to its Statamic option', function (string $wordpress, string $statamic): void {
    $data = conditionMapper()->map([
        'schema_medicalcode' => '1',
        'schema_medicalcode_0_schema_medicalcode_codingsystem' => $wordpress,
        'schema_medicalcode_0_schema_medicalcode_codevalue' => 'I21',
        'schema_medicalcode_0_schema_medicalcode_name' => 'Acute myocardial infarction',
    ]);

    expect($data['data']['schema_code'])->toBe([conditionRow(['codingsystem' => $statamic, 'codevalue' => 'I21', 'name' => 'Acute myocardial infarction'])])
        ->and($data['notes'])->toBe([]);
})->with([
    // Written out rather than read from the constant, so a system dropped from it fails here
    'DiseasesDB' => ['DiseasesDB', 'DiseasesDB'],
    'ICD-10-CM' => ['ICD-10-CM', 'ICD-10-CM-code'],
    'ICD-10-PCS' => ['ICD-10-PCS', 'ICD-10-PCS-code'],
    'ICD-11' => ['ICD-11', 'ICD-11-code'],
    'ICHI' => ['ICHI', 'ICHI-procedure-code'],
    'ICPC-3' => ['ICPC-3', 'ICPC-3-ID'],
    'MeSH' => ['MeSH', 'MeSH-descriptor-ID'],
    'SNOMED-CT' => ['SNOMED-CT', 'SNOMED-CT-ID'],
    'RxNorm' => ['RxNorm', 'RxNorm-ID'],
]);

it('trims each medical code value and its coding system', function (): void {
    $result = conditionMapper()->map([
        'schema_medicalcode' => '1',
        'schema_medicalcode_0_schema_medicalcode_codingsystem' => ' MeSH ',
        'schema_medicalcode_0_schema_medicalcode_codevalue' => 'D009203',
        'schema_medicalcode_0_schema_medicalcode_name' => ' Myocardial Infarction ',
        'schema_medicalcode_0_schema_medicalcode_url' => ' https://meshb.nlm.nih.gov/record/ui?ui=D009203 ',
    ]);

    expect($result['data']['schema_code'])->toBe([conditionRow(['codingsystem' => 'MeSH-descriptor-ID', 'codevalue' => 'D009203', 'name' => 'Myocardial Infarction', 'url' => 'https://meshb.nlm.nih.gov/record/ui?ui=D009203'])])
        ->and($result['notes'])->toBe([]);
});

it('leaves out and reports a code row with an unlisted coding system or a missing value, keeps a complete one without a URL, and skips an empty row', function (): void {
    $result = conditionMapper()->map([
        'schema_medicalcode' => '5',
        'schema_medicalcode_0_schema_medicalcode_codingsystem' => 'LOINC',
        'schema_medicalcode_0_schema_medicalcode_codevalue' => ' 1234-5 ',
        'schema_medicalcode_0_schema_medicalcode_name' => 'A test',
        'schema_medicalcode_0_schema_medicalcode_url' => 'https://loinc.org/1234-5',
        'schema_medicalcode_1_schema_medicalcode_codingsystem' => '',
        'schema_medicalcode_2_schema_medicalcode_name' => 'Name only',
        'schema_medicalcode_3_schema_medicalcode_codingsystem' => 'ICD-10-CM',
        'schema_medicalcode_3_schema_medicalcode_codevalue' => 'I21',
        'schema_medicalcode_4_schema_medicalcode_codingsystem' => 'ICD-10-CM',
        'schema_medicalcode_4_schema_medicalcode_codevalue' => 'I21.9',
        'schema_medicalcode_4_schema_medicalcode_name' => 'Acute myocardial infarction, unspecified',
    ]);

    expect($result['data']['schema_code'])->toBe([
        conditionRow(['codingsystem' => 'ICD-10-CM-code', 'codevalue' => 'I21.9', 'name' => 'Acute myocardial infarction, unspecified']),
    ])->and($result['unreadable'])->toBe([
        "schema_medicalcode_0_schema_medicalcode_codingsystem: 'LOINC' is not one of DiseasesDB, ICD-10-CM, ICD-10-PCS, ICD-11, ICHI, ICPC-3, MeSH, SNOMED-CT, RxNorm, so the row is not imported",
        'schema_medicalcode_2: not imported without codingsystem, codevalue, which the field requires',
        'schema_medicalcode_3: not imported without name, which the field requires',
    ])->and($result['notes'])->toBe([]);
});

it('writes no code field when every code row is left out', function (): void {
    expect(conditionMapper()->map([
        'schema_medicalcode' => '1',
        'schema_medicalcode_0_schema_medicalcode_codingsystem' => 'LOINC',
        'schema_medicalcode_0_schema_medicalcode_codevalue' => '1234-5',
        'schema_medicalcode_0_schema_medicalcode_name' => 'A test',
    ])['data'])->not->toHaveKey('schema_code');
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
        ->toBe(['selections' => $selections, 'value' => $selections[count($selections) - 1]]);
})->with([
    'blank' => ['', ['MedicalCondition']],
    'infectious disease' => ['InfectiousDisease', ['MedicalCondition', 'InfectiousDisease']],
    'sign or symptom' => [' MedicalSignOrSymptom ', ['MedicalCondition', 'MedicalSignOrSymptom']],
]);

it('reports a subtype the field does not offer and keeps the root type', function (): void {
    $result = conditionMapper()->map(['schema_medicalcondition_subtype' => 'MedicalSign']);

    expect($result['data']['schema_type'])->toBe(['selections' => ['MedicalCondition'], 'value' => 'MedicalCondition'])
        ->and($result['unreadable'])->toBe(["schema_medicalcondition_subtype: 'MedicalSign' is not one of InfectiousDisease, MedicalSignOrSymptom"]);
});

it('maps the infectious agent and its class, reading the class from its prefixed key', function (): void {
    $data = conditionMapper()->map([
        'schema_infectiousagent' => ' SARS-CoV-2 ',
        ConditionFieldMapper::AGENT_CLASS_KEY => 'Virus',
        'schema_infectiousagentclass' => 'Bacteria',
    ])['data'];

    expect(conditionMapper()->map([ConditionFieldMapper::AGENT_CLASS_KEY => ' Prion '])['data']['schema_infectious_agent_class'])->toBe('Prion');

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

it('reports a repeater or medical code count that is not digits, and reads a blank one as no rows without a report', function (string $count, array $unreadable): void {
    $result = conditionMapper()->map([
        'condition_alternate' => $count,
        'condition_alternate_0_text' => 'Unread',
        'schema_medicalcode' => $count,
        'schema_medicalcode_0_schema_medicalcode_name' => 'Unread',
    ]);

    expect($result['data'])->not->toHaveKeys(['alternate_name', 'schema_code'])
        ->and($result['unreadable'])->toBe($unreadable);
})->with([
    'letters' => ['two', [
        "condition_alternate: row count 'two' is not digits",
        "schema_medicalcode: row count 'two' is not digits",
    ]],
    'blank' => ['', []],
]);

it('composes a "None" subtype as a complete chain ending at MedicalCondition (#784)', function (): void {
    expect(conditionMapper()->map(['schema_medicalcondition_subtype' => '0'])['data']['schema_type'])
        ->toBe(['selections' => ['MedicalCondition'], 'chain_complete' => true, 'value' => 'MedicalCondition']);
});

it('lists every field it writes for a condition that fills them all, so the creator can write the empty ones (#1186)', function (): void {
    $data = (new ConditionFieldMapper)->map([
        'condition_alternate' => '1',
        'condition_alternate_0_text' => 'Another name',
        'schema_sameas' => '1',
        'schema_sameas_0_schema_sameas_url' => 'https://example.test/same',
        'schema_additionalType' => '1',
        'schema_additionalType_0_schema_additionalType_uri' => 'https://example.test/type',
        'schema_medicalcode' => '1',
        'schema_medicalcode_0_schema_medicalcode_codingsystem' => 'ICD-10-CM',
        'schema_medicalcode_0_schema_medicalcode_codevalue' => 'U07.1',
        'schema_medicalcode_0_schema_medicalcode_name' => 'COVID-19',
        'condition_short_desc' => 'A description.',
        'schema_medicalcondition_subtype' => 'InfectiousDisease',
        'schema_infectiousagent' => 'SARS-CoV-2',
        ConditionFieldMapper::AGENT_CLASS_KEY => 'Virus',
        'condition_searchable' => '1',
    ])['data'];

    $written = \array_keys($data);
    $fields = ConditionFieldMapper::FIELDS;

    \sort($written);
    \sort($fields);

    expect($written)->toBe($fields);
});
