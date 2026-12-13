<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderContactMapper;

/**
 * A provider's contact rows as postmeta.
 *
 * @param  list<array{string, string}>  $rows  Each row's type and information
 * @return array<string, string> The postmeta
 */
function providerContactMeta(array $rows): array
{
    $meta = ['physician_contact_information' => (string) count($rows)];

    foreach ($rows as $index => [$type, $information]) {
        $meta["physician_contact_information_{$index}_type"] = $type;
        $meta["physician_contact_information_{$index}_information"] = $information;
    }

    return $meta;
}

it('routes each contact row to its field, phones in E.164', function (): void {
    expect((new ProviderContactMapper)->map(providerContactMeta([
        ['phone', '501-686-8000'],
        ['mobile', '1 (501) 555-0100'],
        ['fax', '501-6868001'],
        ['email', 'leonard.mccoy@example.org'],
    ])))->toBe([
        'data' => ['telephone' => '+15016868000', 'telephone_mobile' => '+15015550100', 'fax' => '+15016868001', 'email' => 'leonard.mccoy@example.org'],
        'unreadable' => [],
    ]);
});

it('reports a second row of a type, an invalid value and a type with no field, and skips a blank row', function (): void {
    expect((new ProviderContactMapper)->map(providerContactMeta([
        ['phone', ''],
        ['phone', '501-686-8000'],
        ['phone', '501-686-8001'],
        ['fax', '686-8002'],
        ['email', 'not an address'],
        ['sms', '501-555-0100'],
    ])))->toBe([
        'data' => ['telephone' => '+15016868000'],
        'unreadable' => [
            "physician_contact_information: kept the first phone, and left out '501-686-8001', because telephone holds one",
            "physician_contact_information: '686-8002' is not a valid fax",
            "physician_contact_information: 'not an address' is not a valid email",
            "physician_contact_information: '501-555-0100' has the type 'sms', which has no field",
        ],
    ]);
});

it('writes nothing for no rows', function (string $count): void {
    expect((new ProviderContactMapper)->map(['physician_contact_information' => $count]))->toBe(['data' => [], 'unreadable' => []]);
})->with(['zero' => '0', 'empty' => '', 'only spaces' => ' ']);

it('reads a single padded row', function (): void {
    expect((new ProviderContactMapper)->map([
        'physician_contact_information' => ' 1 ',
        'physician_contact_information_0_type' => ' email ',
        'physician_contact_information_0_information' => ' leonard.mccoy@example.org ',
    ]))->toBe(['data' => ['email' => 'leonard.mccoy@example.org'], 'unreadable' => []]);
});

it('keeps reading rows after one with a type that has no field', function (): void {
    expect((new ProviderContactMapper)->map(providerContactMeta([
        ['sms', '501-555-0100'],
        ['phone', '501-686-8000'],
    ]))['data'])->toBe(['telephone' => '+15016868000']);
});

it('reports a row saved with no type, and skips one saved with no value', function (): void {
    expect((new ProviderContactMapper)->map([
        'physician_contact_information' => '2',
        'physician_contact_information_0_information' => '501-686-8000',
        'physician_contact_information_1_type' => 'phone',
    ]))->toBe([
        'data' => [],
        'unreadable' => ["physician_contact_information: '501-686-8000' has the type '', which has no field"],
    ]);
});

it('reads no rows for a count that is not digits, and reports it (#780)', function (): void {
    expect((new ProviderContactMapper)->map([
        'physician_contact_information' => ' 1x ',
        'physician_contact_information_0_type' => 'email',
        'physician_contact_information_0_information' => 'leonard.mccoy@example.org',
    ]))->toBe(['data' => [], 'unreadable' => ["physician_contact_information: row count '1x' is not digits"]]);
});
