<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\FindADocSchemaTypeComposer;

/**
 * Tests that Find-a-Doc schema meta composes into `schema_type` values (wordpress-importer#3,
 * wordpress-importer#4): a chained path from the subtype radios, and a list of enumeration
 * members from a checkbox or multiple select.
 *
 * The radios are the treatment group's, as `group_uamswp_treatments_cpt.json` clones them
 * from `group_uamswp_schema.json` with `prefix_name` off.
 *
 * @command  php vendor/bin/pest tests/Unit/Clinical/FindADocSchemaTypeComposerTest.php
 */
const TREATMENT_ROOT = 'schema_medicalentity_subtype_availableservice';

const TREATMENT_STEPS = [
    'MedicalProcedure' => 'schema_medicalprocedure_subtype',
    'MedicalTest' => 'schema_medicaltest_subtype',
    'TherapeuticProcedure' => 'schema_therapeuticprocedure_subtype',
    'MedicalTherapy' => 'schema_medicaltherapy_subtype',
];

/**
 * Compose the treatment root type's chained value.
 *
 * @param  array<int|string, mixed>  $meta  The postmeta, from a dataset; anything but string keys and values is a broken fixture
 * @return array{value: array{selections: list<string>, chain_complete?: true, value: string}|null, unreadable: list<string>} What the composer returns
 */
function composeTreatmentType(array $meta): array
{
    $postmeta = [];

    foreach ($meta as $key => $value) {
        if (! \is_string($key) || ! \is_string($value)) {
            throw new InvalidArgumentException('Postmeta fixtures map string keys to string values.');
        }

        $postmeta[$key] = $value;
    }

    return (new FindADocSchemaTypeComposer)->chained($postmeta, TREATMENT_ROOT, TREATMENT_STEPS);
}

it('composes the chosen path down the subtype radios', function (array $meta, array $selections): void {
    expect(composeTreatmentType($meta))->toBe([
        'value' => ['selections' => $selections, 'value' => $selections[\count($selections) - 1]],
        'unreadable' => [],
    ]);
})->with([
    'four levels' => [[
        TREATMENT_ROOT => 'MedicalProcedure',
        'schema_medicalprocedure_subtype' => 'TherapeuticProcedure',
        'schema_therapeuticprocedure_subtype' => 'MedicalTherapy',
        'schema_medicaltherapy_subtype' => 'PhysicalTherapy',
    ], ['MedicalProcedure', 'TherapeuticProcedure', 'MedicalTherapy', 'PhysicalTherapy']],
    'a test' => [[
        TREATMENT_ROOT => 'MedicalTest',
        'schema_medicaltest_subtype' => 'ImagingTest',
    ], ['MedicalTest', 'ImagingTest']],
    'an unanswered radio ends the path' => [[
        TREATMENT_ROOT => 'MedicalProcedure',
        'schema_medicalprocedure_subtype' => ' ',
    ], ['MedicalProcedure']],
    'a radio missing from the postmeta ends the path' => [[
        TREATMENT_ROOT => 'MedicalTest',
    ], ['MedicalTest']],
    'a stale answer off the path is not read' => [[
        TREATMENT_ROOT => 'MedicalProcedure',
        'schema_medicalprocedure_subtype' => 'SurgicalProcedure',
        'schema_medicaltest_subtype' => 'BloodTest',
        'schema_therapeuticprocedure_subtype' => 'MedicalTherapy',
    ], ['MedicalProcedure', 'SurgicalProcedure']],
    'padded answers' => [[
        TREATMENT_ROOT => ' MedicalTest ',
        'schema_medicaltest_subtype' => " BloodTest\n",
    ], ['MedicalTest', 'BloodTest']],
]);

it('ends the path at a "None" subtype as a complete chain, the flag the fieldtype needs to save it', function (array $meta, array $selections): void {
    expect(composeTreatmentType($meta))->toBe([
        'value' => ['selections' => $selections, 'chain_complete' => true, 'value' => $selections[\count($selections) - 1]],
        'unreadable' => [],
    ]);
})->with([
    'after two types' => [[
        TREATMENT_ROOT => 'MedicalProcedure',
        'schema_medicalprocedure_subtype' => 'TherapeuticProcedure',
        'schema_therapeuticprocedure_subtype' => '0',
        'schema_medicaltherapy_subtype' => 'PhysicalTherapy',
    ], ['MedicalProcedure', 'TherapeuticProcedure']],
    'at the root' => [[
        TREATMENT_ROOT => 'MedicalTest',
        'schema_medicaltest_subtype' => '0',
    ], ['MedicalTest']],
    'padded' => [[
        TREATMENT_ROOT => 'MedicalTest',
        'schema_medicaltest_subtype' => ' 0 ',
    ], ['MedicalTest']],
]);

it('does not mark a chain complete that ends on a leaf, a blank radio or a missing one', function (array $meta): void {
    $composed = composeTreatmentType($meta);

    expect($composed['value'])->toBeArray()
        ->and($composed['value'] ?? [])->not->toHaveKey('chain_complete');
})->with([
    'a leaf' => [[
        TREATMENT_ROOT => 'MedicalProcedure',
        'schema_medicalprocedure_subtype' => 'TherapeuticProcedure',
        'schema_therapeuticprocedure_subtype' => 'MedicalTherapy',
        'schema_medicaltherapy_subtype' => 'PhysicalTherapy',
    ]],
    'a blank radio' => [[
        TREATMENT_ROOT => 'MedicalProcedure',
        'schema_medicalprocedure_subtype' => 'TherapeuticProcedure',
        'schema_therapeuticprocedure_subtype' => '',
    ]],
    'a missing radio' => [[
        TREATMENT_ROOT => 'MedicalProcedure',
        'schema_medicalprocedure_subtype' => 'TherapeuticProcedure',
    ]],
    'an unreadable subtype' => [[
        TREATMENT_ROOT => 'MedicalTest',
        'schema_medicaltest_subtype' => 'blood test',
    ]],
]);

it('composes nothing when no root type is chosen', function (array $meta): void {
    expect(composeTreatmentType($meta))
        ->toBe(['value' => null, 'unreadable' => []]);
})->with([
    'absent' => [['schema_medicalprocedure_subtype' => 'TherapeuticProcedure']],
    'blank' => [[TREATMENT_ROOT => '  ']],
    'none' => [[TREATMENT_ROOT => '0', 'schema_medicaltest_subtype' => 'BloodTest']],
]);

it('reports a root that is not a type name, and composes nothing', function (): void {
    expect((new FindADocSchemaTypeComposer)->chained([TREATMENT_ROOT => 'medical procedure'], TREATMENT_ROOT, TREATMENT_STEPS))->toBe([
        'value' => null,
        'unreadable' => [TREATMENT_ROOT.": 'medical procedure' is not a schema.org type name"],
    ]);
});

it('reports a subtype that is not a type name, and keeps the path above it', function (string $subtype): void {
    expect((new FindADocSchemaTypeComposer)->chained([
        TREATMENT_ROOT => 'MedicalTest',
        'schema_medicaltest_subtype' => $subtype,
    ], TREATMENT_ROOT, TREATMENT_STEPS))->toBe([
        'value' => ['selections' => ['MedicalTest'], 'value' => 'MedicalTest'],
        'unreadable' => ["schema_medicaltest_subtype: '{$subtype}' is not a schema.org type name"],
    ]);
})->with(['lower case' => ['bloodTest'], 'a digit' => ['Blood2'], 'a trailing line' => ["BloodTest\nX"], 'one letter' => ['B']]);

it('stops at a type already on the path rather than walking it again', function (): void {
    expect((new FindADocSchemaTypeComposer)->chained([
        'root' => 'MedicalTherapy',
        'therapy' => 'MedicalTherapy',
    ], 'root', ['MedicalTherapy' => 'therapy', 'MedicalTest' => 'test']))->toBe([
        'value' => ['selections' => ['MedicalTherapy'], 'value' => 'MedicalTherapy'],
        'unreadable' => ["therapy: 'MedicalTherapy' is already on the path MedicalTherapy"],
    ]);
});

it('reads a list of members in WordPress order, once each', function (string $stored, ?array $members): void {
    expect((new FindADocSchemaTypeComposer)->members(['specialty' => $stored], 'specialty'))
        ->toBe(['value' => $members, 'unreadable' => []]);
})->with([
    'a list' => [serialize(['Oncologic', 'Cardiovascular', 'Oncologic']), ['Oncologic', 'Cardiovascular']],
    'a bare value' => ['WesternConventional', ['WesternConventional']],
    'none alone' => [serialize(['0']), null],
    'none alone, as a number' => [serialize([0]), null],
    'a bare none' => ['0', null],
    'none beside a choice' => [serialize(['0', 'Renal', '']), ['Renal']],
    'none as a number beside a choice' => [serialize([0, 'Renal']), ['Renal']],
    'empty list' => [serialize([]), []],
    'blank' => [' ', []],
]);

it('reads nothing when the key is absent', function (): void {
    expect((new FindADocSchemaTypeComposer)->members([], 'specialty'))->toBe(['value' => [], 'unreadable' => []]);
});

it('reports a value that is not a list, and a member that is not a name', function (): void {
    $composer = new FindADocSchemaTypeComposer;

    expect($composer->members(['specialty' => 'a:1:{broken}'], 'specialty'))->toBe([
        'value' => [],
        'unreadable' => ["specialty: 'a:1:{broken}' is not a list"],
    ])->and($composer->members(['specialty' => serialize(['Renal', 'renal', "Renal\n", 7, ['Renal']])], 'specialty'))->toBe([
        'value' => ['Renal'],
        'unreadable' => [
            "specialty: 'renal' is not a schema.org member name",
            "specialty: 'Renal\n' is not a schema.org member name",
            'specialty: 7 is not a schema.org member name',
            "specialty: array (\n  0 => 'Renal',\n) is not a schema.org member name",
        ],
    ]);
});

it('does not rebuild an object in a serialized list', function (): void {
    $unreadable = (new FindADocSchemaTypeComposer)->members(['specialty' => serialize([new ArrayObject([1])])], 'specialty')['unreadable'];

    expect($unreadable)->toHaveCount(1)
        ->and($unreadable[0])->toContain('__PHP_Incomplete_Class');
});
