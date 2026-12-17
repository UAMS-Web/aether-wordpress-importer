<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderTraineeTypeMapper;

/**
 * A provider's postmeta, leaving out each field given as null.
 *
 * @param  ?string  $resident  The `physician_resident` value
 * @param  ?string  $stored  The `physician_trainee_type` value
 * @return array<string, string> The postmeta
 */
function providerTraineeMeta(?string $resident, ?string $stored): array
{
    return array_filter(['physician_resident' => $resident, 'physician_trainee_type' => $stored], is_string(...));
}

it('maps a stored trainee type to itself, whatever the old toggle holds', function (?string $resident, string $stored): void {
    expect(new ProviderTraineeTypeMapper()->map(providerTraineeMeta($resident, $stored)))
        ->toBe(['data' => ['trainee_type' => trim($stored)], 'unreadable' => []]);
})->with([
    'no toggle' => null,
    'toggle off' => '0',
    'toggle blank' => '',
    'toggle on' => '1',
])->with(['resident', 'fellow', 'intern', 'student', 'none', ' resident ']);

it('maps a resident saved before the radio was added from the old toggle', function (?string $stored): void {
    expect(new ProviderTraineeTypeMapper()->map(providerTraineeMeta('1', $stored)))
        ->toBe(['data' => ['trainee_type' => 'resident'], 'unreadable' => []]);
})->with([
    'no radio row' => null,
    'a blank radio' => '  ',
]);

it('reads a padded toggle as on', function (): void {
    expect(new ProviderTraineeTypeMapper()->map(['physician_resident' => ' 1 ']))
        ->toBe(['data' => ['trainee_type' => 'resident'], 'unreadable' => []]);
});

it('maps a provider with neither field stored to none', function (?string $resident, ?string $stored): void {
    expect(new ProviderTraineeTypeMapper()->map(providerTraineeMeta($resident, $stored)))
        ->toBe(['data' => ['trainee_type' => 'none'], 'unreadable' => []]);
})->with([
    'no meta' => [null, null],
    'toggle off' => ['0', null],
    'toggle off, a blank radio' => ['0', '  '],
]);

it('reports a stored value it cannot read, and writes nothing', function (?string $resident, string $stored): void {
    expect(new ProviderTraineeTypeMapper()->map(providerTraineeMeta($resident, $stored)))
        ->toBe(['data' => [], 'unreadable' => ["physician_trainee_type: '{$stored}' is not none, resident, fellow, intern or student"]]);
})->with([
    'toggle off' => '0',
    'toggle on' => '1',
])->with(['attending', 'Fellow', 'Resident']);
