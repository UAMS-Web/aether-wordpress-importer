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

it('decides a resident from the stored radio first, and the old toggle only without a key (#874)', function (?string $resident, ?string $stored, ?bool $radio, bool $isResident): void {
    $meta = providerTraineeMeta($resident, $stored);

    expect(ProviderTraineeTypeMapper::storedResident($meta))->toBe($radio)
        ->and(ProviderTraineeTypeMapper::isResident($meta))->toBe($isResident);
})->with([
    'a stored resident with no toggle' => [null, 'resident', true, true],
    'a padded stored resident with the toggle off' => ['0', ' resident ', true, true],
    'a stored fellow with the toggle on' => ['1', 'fellow', false, false],
    'a stored none with the toggle on' => ['1', 'none', false, false],
    'the toggle on with no radio' => ['1', null, null, true],
    'a padded toggle with a blank radio' => [' 1 ', '  ', null, true],
    'the toggle on with a value outside the keys' => ['1', 'attending', null, true],
    'the toggle off with no radio' => ['0', null, null, false],
    'neither field' => [null, null, null, false],
]);
