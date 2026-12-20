<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\TreatmentFieldMapper;

/**
 * Pins how a Find-a-Doc treatment's plain and schema values reach `clinical_service`
 * fields (wordpress-importer#4).
 *
 * @command  php vendor/bin/pest tests/Unit/Clinical/TreatmentFieldMapperTest.php
 */

/**
 * Map a treatment's postmeta with predictable row ids.
 *
 * @param  array<string, string>  $meta  The treatment's postmeta
 * @return array{data: array<string, mixed>, unreadable: list<string>, notes: list<string>} The mapped result
 */
function treatmentFields(array $meta): array
{
    $next = 0;

    return new TreatmentFieldMapper(rowId: static function () use (&$next): string {
        $next++;

        return "row{$next}";
    })->map($meta);
}

it('maps nothing, and reports nothing, for a treatment with no values', function (): void {
    expect(treatmentFields([]))->toBe(['data' => [], 'unreadable' => [], 'notes' => []]);
});

it('reports a post body with text, which the blueprint has no field for', function (string $body, array $unreadable): void {
    expect(new TreatmentFieldMapper()->map([], $body))->toBe(['data' => [], 'unreadable' => $unreadable, 'notes' => []]);
})->with([
    'text' => ['<p>About this treatment.</p>', ['post body: the clinical_service blueprint has no body field']],
    'empty' => ['', []],
    'tags and spaces only' => ['<p> </p>', []],
]);

it('maps every value of a fully filled treatment', function (): void {
    $result = treatmentFields([
        'treatment_procedure_alternate' => '2',
        'treatment_procedure_alternate_0_text' => ' MRI scan ',
        'treatment_procedure_alternate_1_text' => 'Magnetic resonance imaging',
        'treatment_procedure_short_desc' => "  Pictures of the inside of the body.\n",
        'schema_medicalentity_subtype_availableservice' => 'MedicalTest',
        'schema_medicaltest_subtype' => 'ImagingTest',
        'treatment_procedure_schema_relevantspecialty_schema_medicalspecialty_multiple' => serialize(['Radiography', 'Oncologic']),
        'schema_medicinesystem' => serialize(['WesternConventional']),
        'schema_additionalType' => '1',
        'schema_additionalType_0_schema_additionalType_uri' => 'https://www.wikidata.org/wiki/Q161238',
        'schema_sameas' => '1',
        'schema_sameas_0_schema_sameas_url' => 'https://en.wikipedia.org/wiki/Magnetic_resonance_imaging',
        'schema_tissuesample' => '1',
        'schema_tissuesample_0_schema_tissuesample_text' => 'None',
        'schema_medicalimagingtechnique' => 'MRI',
        'schema_medicalproceduretype' => 'NoninvasiveProcedure',
    ]);

    expect($result)->toBe([
        'data' => [
            'alternate_name' => [
                ['id' => 'row1', 'type' => 'new_set', 'enabled' => true, 'text' => 'MRI scan'],
                ['id' => 'row2', 'type' => 'new_set', 'enabled' => true, 'text' => 'Magnetic resonance imaging'],
            ],
            'excerpt' => 'Pictures of the inside of the body.',
            'schema_type' => ['selections' => ['MedicalTest', 'ImagingTest'], 'value' => 'ImagingTest'],
            'schema_relevant_specialty' => ['Radiography', 'Oncologic'],
            'schema_medicine_system' => ['WesternConventional'],
            'additional_type' => [['id' => 'row3', 'type' => 'new_set', 'enabled' => true, 'uri' => 'https://www.wikidata.org/wiki/Q161238']],
            'same_as' => [['id' => 'row4', 'type' => 'new_set', 'enabled' => true, 'url' => 'https://en.wikipedia.org/wiki/Magnetic_resonance_imaging']],
            'schema_tissue_sample' => [['id' => 'row5', 'type' => 'new_set', 'enabled' => true, 'text' => 'None']],
            'schema_imaging_technique' => 'MRI',
            'schema_procedure_type' => 'NoninvasiveProcedure',
        ],
        'unreadable' => [],
        'notes' => [],
    ]);
});

it('maps the searchable switch, leaving it unset with no answer (#61)', function (): void {
    expect(treatmentFields(['treatment_procedure_searchable' => '1'])['data'])->toBe(['searchable' => true])
        ->and(treatmentFields(['treatment_procedure_searchable' => ' 0 '])['data'])->toBe(['searchable' => false])
        ->and(treatmentFields(['treatment_procedure_searchable' => ''])['data'])->not->toHaveKey('searchable')
        ->and(treatmentFields(['treatment_procedure_searchable' => 'yes']))->toBe(['data' => [], 'unreadable' => ["treatment_procedure_searchable: 'yes' is not 0 or 1"], 'notes' => []]);
});

it('keeps a long excerpt whole and notes its length', function (): void {
    $excerpt = str_repeat('é', TreatmentFieldMapper::EXCERPT_LIMIT + 1);

    expect(treatmentFields(['treatment_procedure_short_desc' => $excerpt]))->toBe([
        'data' => ['excerpt' => $excerpt],
        'unreadable' => [],
        'notes' => ['treatment_procedure_short_desc: 161 characters, over the excerpt\'s 160'],
    ]);
});

it('keeps an excerpt of exactly the limit without a note, counting characters rather than bytes', function (): void {
    $excerpt = str_repeat('é', TreatmentFieldMapper::EXCERPT_LIMIT);

    expect(treatmentFields(['treatment_procedure_short_desc' => $excerpt])['notes'])->toBe([]);
});

it('leaves out an empty repeater row, and reads no rows from a count that is not digits', function (): void {
    expect(treatmentFields([
        'treatment_procedure_alternate' => '2',
        'treatment_procedure_alternate_0_text' => '  ',
        'treatment_procedure_alternate_1_text' => 'Kept',
        'schema_sameas' => 'two',
        'schema_sameas_0_schema_sameas_url' => 'https://example.test/',
        'schema_tissuesample' => '0',
        'schema_tissuesample_0_schema_tissuesample_text' => 'Not counted',
    ])['data'])->toBe([
        'alternate_name' => [['id' => 'row1', 'type' => 'new_set', 'enabled' => true, 'text' => 'Kept']],
    ]);
});

it('stores a radio\'s None as false', function (): void {
    expect(treatmentFields([
        'schema_medicalimagingtechnique' => '0',
        'schema_medicalproceduretype' => ' 0 ',
    ])['data'])->toBe([
        'schema_imaging_technique' => false,
        'schema_procedure_type' => false,
    ]);
});

it('reports a radio value the field does not offer', function (string $key, string $value, string $members): void {
    expect(treatmentFields([$key => $value]))->toBe([
        'data' => [],
        'unreadable' => ["{$key}: '{$value}' is not one of {$members}"],
        'notes' => [],
    ]);
})->with([
    'radiography, which the imaging field leaves out' => ['schema_medicalimagingtechnique', 'Radiography', 'CT, MRI, PET, Ultrasound, XRay'],
    'a lower-case procedure type' => ['schema_medicalproceduretype', 'noninvasiveprocedure', 'NoninvasiveProcedure, PercutaneousProcedure'],
]);

it('notes a member list WordPress set to None, which the field does not offer', function (): void {
    expect(treatmentFields([
        'treatment_procedure_schema_relevantspecialty_schema_medicalspecialty_multiple' => serialize(['0']),
        'schema_medicinesystem' => '0',
    ]))->toBe([
        'data' => [],
        'unreadable' => [],
        'notes' => [
            'treatment_procedure_schema_relevantspecialty_schema_medicalspecialty_multiple: WordPress says None, which schema_relevant_specialty does not offer; left empty',
            'schema_medicinesystem: WordPress says None, which schema_medicine_system does not offer; left empty',
        ],
    ]);
});

it('reports what the schema type and member lists could not read', function (): void {
    expect(treatmentFields([
        'schema_medicalentity_subtype_availableservice' => 'MedicalProcedure',
        'schema_medicalprocedure_subtype' => 'not a type',
        'schema_medicinesystem' => serialize(['Ayurvedic', 'bad member']),
    ]))->toBe([
        'data' => [
            'schema_type' => ['selections' => ['MedicalProcedure'], 'value' => 'MedicalProcedure'],
            'schema_medicine_system' => ['Ayurvedic'],
        ],
        'unreadable' => [
            "schema_medicalprocedure_subtype: 'not a type' is not a schema.org type name",
            "schema_medicinesystem: 'bad member' is not a schema.org member name",
        ],
        'notes' => [],
    ]);
});

it('maps the medical codes, devices and drugs, turning on the query the drug field is shown behind', function (): void {
    $result = treatmentFields([
        'schema_medicalentity_subtype_availableservice' => 'MedicalProcedure',
        'schema_medicalprocedure_subtype' => 'TherapeuticProcedure',
        'schema_medicalcode' => '1',
        'schema_medicalcode_0_schema_medicalcode_codingsystem' => 'MeSH',
        'schema_medicalcode_0_schema_medicalcode_codevalue' => 'D008279',
        'schema_medicalcode_0_schema_medicalcode_name' => 'Magnetic Resonance Imaging',
        'schema_drug' => '1',
        'schema_drug_0_schema_drug_proprietaryname' => '1',
        'schema_drug_0_schema_drug_proprietaryname_0_schema_drug_proprietaryname_text' => 'Lipitor',
        'schema_drug_0_schema_drug_nonproprietaryname' => '1',
        'schema_drug_0_schema_drug_nonproprietaryname_0_schema_drug_nonproprietaryname_text' => 'atorvastatin',
        'schema_drug_0_schema_drug_rxcui' => '83367',
    ]);

    expect($result['data']['schema_code'] ?? null)->toBe([
        ['id' => 'row1', 'type' => 'new_set', 'enabled' => true, 'codingsystem' => 'MeSH-descriptor-ID', 'codevalue' => 'D008279', 'name' => 'Magnetic Resonance Imaging'],
    ])
        ->and($result['data']['schema_drug'] ?? null)->toBe([
            ['id' => 'row4', 'type' => 'new_set', 'enabled' => true, 'proprietaryname' => [['id' => 'row2', 'type' => 'new_set', 'enabled' => true, 'text' => 'Lipitor']], 'nonproprietaryname' => [['id' => 'row3', 'type' => 'new_set', 'enabled' => true, 'text' => 'atorvastatin']], 'rxcui' => '83367'],
        ])
        ->and($result['data']['schema_drug_query'] ?? null)->toBeTrue()
        ->and($result['data'])->not->toHaveKey('schema_uses_device')
        ->and($result['unreadable'])->toBe([])
        ->and($result['notes'])->toBe([]);
});

/**
 * A device or drug on a type whose blueprint hides the field it lands in.
 *
 * @param  string  $type  The root type
 * @param  string  $subtype  The type chosen under it
 * @param  string  $repeater  `device` or `drug`
 * @param  string  $note  The note expected
 */
it('notes a device or drug on a type whose blueprint hides its field', function (string $type, string $subtype, string $repeater, string $note): void {
    $meta = $repeater === 'device'
        ? ['schema_medicaldevice' => '1', 'schema_medicaldevice_0_schema_medicaldevice_name' => 'Scanner']
        : [
            'schema_drug' => '1',
            'schema_drug_0_schema_drug_proprietaryname' => '1',
            'schema_drug_0_schema_drug_proprietaryname_0_schema_drug_proprietaryname_text' => 'Gadavist',
            'schema_drug_0_schema_drug_nonproprietaryname' => '1',
            'schema_drug_0_schema_drug_nonproprietaryname_0_schema_drug_nonproprietaryname_text' => 'gadobutrol',
            'schema_drug_0_schema_drug_rxcui' => '1',
        ];

    expect(treatmentFields([
        'schema_medicalentity_subtype_availableservice' => $type,
        TreatmentFieldMapper::TYPE_STEPS[$type] => $subtype,
        ...$meta,
    ])['notes'])->toBe([$note]);
})->with([
    'a device on a procedure' => ['MedicalProcedure', 'SurgicalProcedure', 'device', "schema_medicaldevice: imported, but schema_uses_device shows only for BloodTest, ImagingTest, MedicalTestPanel, PathologyTest, and an editor's save drops a hidden field"],
    'a drug on a test' => ['MedicalTest', 'ImagingTest', 'drug', "schema_drug: imported, but schema_drug shows only for TherapeuticProcedure, and an editor's save drops a hidden field"],
]);

it('leaves a device on a type that shows it un-noted', function (): void {
    expect(treatmentFields([
        'schema_medicalentity_subtype_availableservice' => 'MedicalTest',
        'schema_medicaltest_subtype' => 'ImagingTest',
        'schema_medicaldevice' => '1',
        'schema_medicaldevice_0_schema_medicaldevice_name' => 'Scanner',
    ]))->toBe([
        'data' => [
            'schema_type' => ['selections' => ['MedicalTest', 'ImagingTest'], 'value' => 'ImagingTest'],
            'schema_uses_device' => [['id' => 'row1', 'type' => 'new_set', 'enabled' => true, 'name' => 'Scanner']],
        ],
        'unreadable' => [],
        'notes' => [],
    ]);
});

it('keeps every report from the radios, codes, devices and drugs together, in that order', function (): void {
    $result = treatmentFields([
        'treatment_procedure_short_desc' => str_repeat('a', 161),
        'schema_medicalproceduretype' => 'Invasive',
        'schema_medicalcode' => '1',
        'schema_medicalcode_0_schema_medicalcode_codingsystem' => 'Other',
        'schema_medicalcode_0_schema_medicalcode_codevalue' => 'C1',
        'schema_medicalcode_0_schema_medicalcode_name' => 'Code',
        'schema_medicaldevice' => '1',
        'schema_medicaldevice_0_schema_medicaldevice_code_schema_medicalcode' => '2',
        'schema_medicaldevice_0_schema_medicaldevice_code_schema_medicalcode_0_schema_medicalcode_codingsystem' => 'MeSH',
        'schema_medicaldevice_0_schema_medicaldevice_code_schema_medicalcode_1_schema_medicalcode_codingsystem' => 'MeSH',
        'schema_medicaldevice_0_schema_medicaldevice_code_schema_medicalcode_1_schema_medicalcode_codevalue' => 'D2',
        'schema_medicaldevice_0_schema_medicaldevice_code_schema_medicalcode_1_schema_medicalcode_name' => 'Kept',
        'schema_drug' => '1',
        'schema_drug_0_schema_drug_rxcui' => 'RX',
        'schema_drug_0_schema_drug_prescriptionstatus' => 'OTC',
    ]);

    expect($result['unreadable'])->toBe([
        "schema_medicalproceduretype: 'Invasive' is not one of NoninvasiveProcedure, PercutaneousProcedure",
        "schema_medicalcode_0_schema_medicalcode_codingsystem: 'Other' is not one of DiseasesDB, ICD-10-CM, ICD-10-PCS, ICD-11, ICHI, ICPC-3, MeSH, SNOMED-CT, RxNorm, so the row is not imported",
        'schema_medicaldevice_0_schema_medicaldevice_code_schema_medicalcode_0: not imported without codevalue, name, which the field requires',
        "schema_drug_0_schema_drug_rxcui: 'RX' is not digits",
    ])
        ->and($result['notes'])->toBe([
            "treatment_procedure_short_desc: 161 characters, over the excerpt's 160",
            'schema_medicaldevice_0: imported without name, which the field requires',
            'schema_drug_0: imported without proprietaryname, which the field requires',
            'schema_drug_0: imported without nonproprietaryname, which the field requires',
            'schema_drug_0: imported without rxcui, which the field requires',
            "schema_medicaldevice: imported, but schema_uses_device shows only for BloodTest, ImagingTest, MedicalTestPanel, PathologyTest, and an editor's save drops a hidden field",
            "schema_drug: imported, but schema_drug shows only for TherapeuticProcedure, and an editor's save drops a hidden field",
        ]);
});

it('chains a type through the therapeutic procedure and medical therapy radios', function (): void {
    expect(treatmentFields([
        'schema_medicalentity_subtype_availableservice' => 'MedicalProcedure',
        'schema_medicalprocedure_subtype' => 'TherapeuticProcedure',
        'schema_therapeuticprocedure_subtype' => 'MedicalTherapy',
        'schema_medicaltherapy_subtype' => 'RadiationTherapy',
    ])['data']['schema_type'] ?? null)->toBe([
        'selections' => ['MedicalProcedure', 'TherapeuticProcedure', 'MedicalTherapy', 'RadiationTherapy'],
        'value' => 'RadiationTherapy',
    ]);
});

it('gives each row a random 8-character id by default', function (): void {
    $rows = new TreatmentFieldMapper()->map([
        'treatment_procedure_alternate' => '1',
        'treatment_procedure_alternate_0_text' => 'MRI scan',
    ])['data']['alternate_name'] ?? [];

    expect(\is_array($rows) && \is_array($rows[0] ?? null) && \is_string($rows[0]['id'] ?? null) ? \strlen($rows[0]['id']) : null)->toBe(8);
});

it('reads a repeater\'s rows from 0 up to its count, and none from a count that is not digits', function (string $count, array $texts): void {
    $result = treatmentFields([
        'treatment_procedure_alternate' => $count,
        'treatment_procedure_alternate_-1_text' => 'before the first row',
        'treatment_procedure_alternate_1_text' => 'second',
        'treatment_procedure_alternate_2_text' => 'past the count',
    ]);
    $rows = $result['data']['alternate_name'] ?? [];

    expect(\is_array($rows) ? array_column($rows, 'text') : null)->toBe($texts);
})->with([
    'two rows, the first absent' => ['2', ['second']],
    'no rows' => ['0', []],
    'digits then letters' => ['2x', []],
]);

it('reports a text repeater count that is not digits, and reads a blank or absent count as no rows without a report', function (string $count, array $unreadable): void {
    $result = treatmentFields([
        'treatment_procedure_alternate' => $count,
        'treatment_procedure_alternate_0_text' => 'Unread',
        'schema_sameas' => $count,
        'schema_sameas_0_schema_sameas_url' => 'https://unread.test/',
    ]);

    expect($result['data'])->toBe([])
        ->and($result['unreadable'])->toBe($unreadable);
})->with([
    'letters' => ['two', [
        "treatment_procedure_alternate: row count 'two' is not digits",
        "schema_sameas: row count 'two' is not digits",
    ]],
    'digits then letters' => ['2x', [
        "treatment_procedure_alternate: row count '2x' is not digits",
        "schema_sameas: row count '2x' is not digits",
    ]],
    'blank' => ['', []],
]);

it('reads an absent repeater count as no rows without a report', function (): void {
    expect(treatmentFields(['treatment_procedure_alternate_0_text' => 'Unread'])['unreadable'])->toBe([]);
});
