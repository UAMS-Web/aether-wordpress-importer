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

it('maps a resident to resident, with or without a stored trainee type', function (string $resident, ?string $stored): void {
    expect(new ProviderTraineeTypeMapper()->map(providerTraineeMeta($resident, $stored)))
        ->toBe(['data' => ['trainee_type' => 'resident'], 'unreadable' => []]);
})->with([
    'saved before the select was added' => ['1', null],
    'saved since, as resident' => ['1', 'resident'],
    'saved since, with a hidden leftover' => ['1', 'fellow'],
    'with an unknown leftover' => ['1', 'attending'],
    'a padded flag' => [' 1 ', null],
]);

it('maps a stored trainee type for a provider who is not a resident', function (string $resident, string $stored): void {
    expect(new ProviderTraineeTypeMapper()->map(['physician_resident' => $resident, 'physician_trainee_type' => $stored]))
        ->toBe(['data' => ['trainee_type' => trim($stored)], 'unreadable' => []]);
})->with(['not a resident' => '0', 'no flag' => ''])->with(['fellow', 'intern', 'student', 'none', ' fellow ']);

it('maps a provider with neither field stored to none', function (?string $resident, ?string $stored): void {
    expect(new ProviderTraineeTypeMapper()->map(providerTraineeMeta($resident, $stored)))
        ->toBe(['data' => ['trainee_type' => 'none'], 'unreadable' => []]);
})->with([
    'no meta' => [null, null],
    'not a resident' => ['0', null],
    'a blank select' => ['0', '  '],
]);

it('reports a stored value it cannot read, and writes nothing', function (string $stored, string $detail): void {
    expect(new ProviderTraineeTypeMapper()->map(['physician_resident' => '0', 'physician_trainee_type' => $stored]))
        ->toBe(['data' => [], 'unreadable' => [$detail]]);
})->with([
    'outside the keys' => ['attending', "physician_trainee_type: 'attending' is not none, resident, fellow, intern or student"],
    'a key in another case' => ['Fellow', "physician_trainee_type: 'Fellow' is not none, resident, fellow, intern or student"],
    'resident with the switch off' => ['resident', "physician_trainee_type: 'resident' while physician_resident is not 1"],
]);
