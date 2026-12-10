<?php

declare(strict_types=1);

/**
 * Tests that a Find-a-Doc place subtype key is spread across the chain of radios a
 * facilities blueprint asks it through (#55): its parents above, its "None" below.
 *
 * The fields copy the shape of `aether-campus`'s `building.yaml` radios: each narrower
 * radio offers its parent's key first and is shown by an `if` on that parent, and the
 * government building radio is shown under two parents through `if_any`.
 *
 * @command  php vendor/bin/pest tests/Unit/PlaceSubtypeResolverTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\PlaceSubtypeResolver;

/**
 * A radio field config, as a blueprint holds it.
 *
 * @param  list<string>  $options  The option keys, in order
 * @param  array<string, string>  $if  The `if` conditions
 * @param  array<string, string>  $ifAny  The `if_any` conditions
 * @return array<string, mixed> The config
 */
function pstRadio(array $options, array $if = [], array $ifAny = []): array
{
    $config = [
        'type' => 'radio',
        'options' => array_map(static fn (string $key): array => ['key' => $key, 'value' => $key], $options),
        'if' => ['schema_object' => 'equals empty', ...array_map(static fn (string $value): string => "equals {$value}", $if)],
    ];

    if ($ifAny !== []) {
        $config['if_any'] = array_map(static fn (string $value): string => "equals {$value}", $ifAny);
    }

    return $config;
}

/**
 * The building blueprint's subtype radios, in blueprint order, among other fields.
 *
 * @return array<string, array<array-key, mixed>> The field configs, keyed by handle
 */
function pstBuildingFields(): array
{
    return [
        'title' => ['type' => 'text'],
        'subtype_building' => pstRadio(['Wikidata_Building_Q41176', 'Wikidata_CommercialBuilding', 'Wikidata_MedicalFacility_Q4260475', 'Wikidata_OfficeBuilding_Q1021645', 'Wikidata_PublicBuilding_Q294422']),
        'subtype_building_commercialbuilding' => pstRadio(['Wikidata_CommercialBuilding', 'Wikidata_RetailBuilding_Q18760388'], ['subtype_building' => 'Wikidata_CommercialBuilding']),
        'subtype_building_medicalfacility' => pstRadio(['Wikidata_MedicalFacility_Q4260475', 'SchemaOrg_Hospital'], ['subtype_building' => 'Wikidata_MedicalFacility_Q4260475']),
        'subtype_building_officebuilding' => pstRadio(['Wikidata_OfficeBuilding_Q1021645', 'Wikidata_AdministrativeBuilding_Q2519340'], ['subtype_building' => 'Wikidata_OfficeBuilding_Q1021645']),
        'subtype_building_administrativebuilding' => pstRadio(['Wikidata_AdministrativeBuilding_Q2519340', 'SchemaOrg_GovernmentBuilding'], ['subtype_building_officebuilding' => 'Wikidata_AdministrativeBuilding_Q2519340']),
        'subtype_building_publicbuilding' => pstRadio(['Wikidata_PublicBuilding_Q294422', 'SchemaOrg_CivicStructure'], ['subtype_building' => 'Wikidata_PublicBuilding_Q294422']),
        'subtype_building_civicstructure' => pstRadio(['SchemaOrg_CivicStructure', 'SchemaOrg_GovernmentBuilding'], ['subtype_building_publicbuilding' => 'SchemaOrg_CivicStructure']),
        'subtype_building_governmentbuilding' => [
            'type' => 'radio',
            'options' => [['key' => 'SchemaOrg_GovernmentBuilding', 'value' => 'None'], ['key' => 'SchemaOrg_CityHall', 'value' => 'City Hall']],
            'if_any' => [
                'subtype_building_administrativebuilding' => 'equals SchemaOrg_GovernmentBuilding',
                'subtype_building_civicstructure' => 'equals SchemaOrg_GovernmentBuilding',
            ],
        ],
    ];
}

it('sets a top-level subtype and the "None" of the radio it shows', function (): void {
    expect(new PlaceSubtypeResolver(pstBuildingFields())->resolve('Wikidata_MedicalFacility_Q4260475'))->toBe([
        'subtype_building' => 'Wikidata_MedicalFacility_Q4260475',
        'subtype_building_medicalfacility' => 'Wikidata_MedicalFacility_Q4260475',
    ]);
});

it('sets a top-level subtype that shows no narrower radio on its own', function (): void {
    expect(new PlaceSubtypeResolver(pstBuildingFields())->resolve('Wikidata_Building_Q41176'))->toBe([
        'subtype_building' => 'Wikidata_Building_Q41176',
    ]);
});

it('sets a narrower subtype, every parent above it, and the "None" below it', function (): void {
    expect(new PlaceSubtypeResolver(pstBuildingFields())->resolve('Wikidata_AdministrativeBuilding_Q2519340'))->toBe([
        'subtype_building_officebuilding' => 'Wikidata_AdministrativeBuilding_Q2519340',
        'subtype_building' => 'Wikidata_OfficeBuilding_Q1021645',
        'subtype_building_administrativebuilding' => 'Wikidata_AdministrativeBuilding_Q2519340',
    ]);
});

it('sets a leaf subtype with no radio below it', function (): void {
    expect(new PlaceSubtypeResolver(pstBuildingFields())->resolve('SchemaOrg_Hospital'))->toBe([
        'subtype_building_medicalfacility' => 'SchemaOrg_Hospital',
        'subtype_building' => 'Wikidata_MedicalFacility_Q4260475',
    ]);
});

it('takes the first path in blueprint order for a subtype offered under two parents', function (): void {
    // A government building is both an administrative building and a civic structure
    expect(new PlaceSubtypeResolver(pstBuildingFields())->resolve('SchemaOrg_GovernmentBuilding'))->toBe([
        'subtype_building_administrativebuilding' => 'SchemaOrg_GovernmentBuilding',
        'subtype_building_officebuilding' => 'Wikidata_AdministrativeBuilding_Q2519340',
        'subtype_building' => 'Wikidata_OfficeBuilding_Q1021645',
        'subtype_building_governmentbuilding' => 'SchemaOrg_GovernmentBuilding',
    ]);
});

it('climbs through the first parent of a radio shown under two', function (): void {
    expect(new PlaceSubtypeResolver(pstBuildingFields())->resolve('SchemaOrg_CityHall'))->toBe([
        'subtype_building_governmentbuilding' => 'SchemaOrg_CityHall',
        'subtype_building_administrativebuilding' => 'SchemaOrg_GovernmentBuilding',
        'subtype_building_officebuilding' => 'Wikidata_AdministrativeBuilding_Q2519340',
        'subtype_building' => 'Wikidata_OfficeBuilding_Q1021645',
    ]);
});

it('resolves nothing for a key no radio offers, or offers only as a pass-through', function (string $key): void {
    expect(new PlaceSubtypeResolver(pstBuildingFields())->resolve($key))->toBe([]);
})->with([
    'an unknown key' => ['Wikidata_Stadium_Q483110'],
    'an empty key' => [''],
]);

it('reads options given as a map of key to label', function (): void {
    $resolver = new PlaceSubtypeResolver([
        'subtype_complex' => ['type' => 'radio', 'options' => ['Wikidata_BuildingComplex_Q1497364' => 'None', 'Wikidata_ShoppingCenter_Q11315' => 'Shopping Center']],
    ]);

    expect($resolver->resolve('Wikidata_ShoppingCenter_Q11315'))->toBe(['subtype_complex' => 'Wikidata_ShoppingCenter_Q11315']);
});

it('ignores fields that are not radios, and conditions that are not on a value', function (): void {
    $resolver = new PlaceSubtypeResolver([
        'kind' => ['type' => 'select', 'options' => [['key' => 'a']]],
        'top' => ['type' => 'radio', 'options' => [['key' => 'a'], ['key' => 'b']], 'if' => ['other' => 'not empty', 'schema_object' => 'equals empty']],
    ]);

    expect($resolver->resolve('a'))->toBe(['top' => 'a']);
});

it('resolves nothing for a key a narrower radio offers first, when no radio above offers it', function (): void {
    $resolver = new PlaceSubtypeResolver([
        'top' => pstRadio(['a', 'b']),
        'child' => pstRadio(['z', 'c'], ['top' => 'b']),
    ]);

    expect($resolver->resolve('z'))->toBe([]);
});

it('matches keys and conditions exactly, never as numbers', function (): void {
    $resolver = new PlaceSubtypeResolver([
        'top' => pstRadio(['a', '1e1']),
        'child' => pstRadio(['n', 'm'], ['top' => '1e1']),
        'other' => pstRadio(['p', '10']),
        'below' => pstRadio(['q', 'r'], ['other' => '1e1']),
    ]);

    expect($resolver->resolve('10'))->toBe(['other' => '10']);
});

it('sets the "None" of each radio below, all the way down, past a radio with no options', function (): void {
    $resolver = new PlaceSubtypeResolver([
        'top' => pstRadio(['a', 'b']),
        'empty' => pstRadio([], ['top' => 'b']),
        'child' => pstRadio(['b', 'x'], ['top' => 'b']),
        'grandchild' => pstRadio(['b', 'y'], ['child' => 'b']),
    ]);

    expect($resolver->resolve('b'))->toBe(['top' => 'b', 'child' => 'b', 'grandchild' => 'b']);
});

it('stops climbing at a radio already set, when two radios show each other', function (): void {
    $resolver = new PlaceSubtypeResolver([
        'a' => pstRadio(['x', 'y'], ['b' => 'p']),
        'b' => pstRadio(['p', 'q'], ['a' => 'y']),
    ]);

    expect($resolver->resolve('y'))->toBe(['a' => 'y', 'b' => 'p']);
});

it('keeps the subtype it was given when the climb comes back to its own radio on another value', function (): void {
    $resolver = new PlaceSubtypeResolver([
        'a' => pstRadio(['x', 'y'], ['b' => 'p']),
        'b' => pstRadio(['p', 'q'], ['a' => 'x']),
    ]);

    expect($resolver->resolve('y'))->toBe(['a' => 'y', 'b' => 'p']);
});

it('reads only non-empty string option keys', function (): void {
    $resolver = new PlaceSubtypeResolver([
        'top' => pstRadio(['a', 'b']),
        'mapped' => ['type' => 'radio', 'options' => [7 => 'Seven', 'n' => 'None'], 'if' => ['top' => 'equals b']],
        'listed' => ['type' => 'radio', 'options' => [['key' => ''], ['key' => 'm']], 'if' => ['top' => 'equals b']],
    ]);

    expect($resolver->resolve('b'))->toBe(['top' => 'b', 'mapped' => 'n', 'listed' => 'm']);
});

it('reads a parent from an equals condition named by a field handle, past conditions it skips', function (): void {
    $resolver = new PlaceSubtypeResolver([
        'top' => ['type' => 'radio', 'options' => [['key' => 'a'], ['key' => 'b']], 'if' => [0 => 'equals x', 'kind' => 'equals ']],
        'child' => ['type' => 'radio', 'options' => [['key' => 'b'], ['key' => 'c']], 'if' => ['other' => 'not empty', 'top' => 'equals b ']],
    ]);

    expect($resolver->resolve('a'))->toBe(['top' => 'a'])
        ->and($resolver->resolve('c'))->toBe(['child' => 'c', 'top' => 'b'])
        ->and($resolver->resolve('b'))->toBe(['top' => 'b', 'child' => 'b']);
});
