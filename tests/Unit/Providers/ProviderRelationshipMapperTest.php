<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRelationshipMapper;

/**
 * A mapper over a few imported posts, recording each lookup.
 *
 * @param  list<string>  $lookups  Each lookup made, added to
 * @return ProviderRelationshipMapper The mapper
 */
function providerRelationshipMapper(array &$lookups = []): ProviderRelationshipMapper
{
    $entries = [
        'clinical_locations::default::10' => ['loc-10'],
        'clinical_locations::default::11' => ['loc-11'],
        'clinical_expertise::default::20' => ['exp-20'],
        'clinical_conditions::default::30' => ['con-30'],
        'clinical_services::default::40' => ['svc-40'],
        'clinical_resources::default::50' => ['res-50'],
        'clinical_conditions::default::31' => ['con-31a', 'con-31b'],
    ];

    return new ProviderRelationshipMapper(static function (string $collection, string $site, string $postId) use ($entries, &$lookups): array {
        $lookups[] = "{$collection}::{$site}::{$postId}";

        return $entries["{$collection}::{$site}::{$postId}"] ?? [];
    });
}

it('resolves each link to the entry carrying its post, in WordPress order', function (): void {
    expect(providerRelationshipMapper()->map([
        'physician_locations' => serialize(['11', '10', '11']),
        'physician_expertise' => '20',
        'physician_conditions_cpt' => serialize([30]),
        'physician_treatments_cpt' => serialize(['40']),
        'physician_clinical_resources' => serialize(['50']),
    ], 'default'))->toBe([
        'data' => [
            'clinical_locations' => ['loc-11', 'loc-10'],
            'expertise' => ['exp-20'],
            'conditions' => ['con-30'],
            'treatments' => ['svc-40'],
            'clinical_resources' => ['res-50'],
        ],
        'unreadable' => [],
        'missing' => [],
    ]);
});

it('returns posts no entry carries, and reports an ambiguous post, once, and a value that is not a list', function (): void {
    expect(providerRelationshipMapper()->map([
        'physician_locations' => serialize(['10', '98', '99']),
        'physician_expertise' => serialize(['97']),
        'physician_conditions_cpt' => serialize(['31', 'x']),
        'physician_treatments_cpt' => 'forty',
    ], 'default'))->toBe([
        'data' => ['clinical_locations' => ['loc-10']],
        'unreadable' => [
            "physician_conditions_cpt: post 31 is carried by more than one clinical_conditions entry ('con-31a', 'con-31b')",
            "physician_conditions_cpt: 'x' is not a post id",
            "physician_treatments_cpt: 'forty' is not a list of post ids",
        ],
        'missing' => [
            ['key' => 'physician_locations', 'collection' => 'clinical_locations', 'posts' => ['98', '99'], 'field' => 'clinical_locations', 'slots' => [['entry' => 'loc-10'], ['post' => '98'], ['post' => '99']]],
            ['key' => 'physician_expertise', 'collection' => 'clinical_expertise', 'posts' => ['97'], 'field' => 'expertise', 'slots' => [['post' => '97']]],
        ],
    ]);
});

it('looks a resolved post up once, and a missing one again, as it can be imported later', function (): void {
    $lookups = [];
    $mapper = providerRelationshipMapper($lookups);
    $mapper->map(['physician_locations' => serialize(['10', '99'])], 'default');
    $mapper->map(['physician_locations' => serialize(['10', '99'])], 'default');

    expect($lookups)->toBe([
        'clinical_locations::default::10',
        'clinical_locations::default::99',
        'clinical_locations::default::99',
    ]);
});

it('keeps reading links after a blank or unreadable one, and reads a padded id', function (string $locations): void {
    expect(providerRelationshipMapper()->map([
        'physician_locations' => $locations,
        'physician_expertise' => ' 20 ',
    ], 'default')['data'])->toBe(['expertise' => ['exp-20']]);
})->with(['blank' => [''], 'unreadable' => ['not a list']]);

it('keeps reading a list after a value that is not a post id', function (): void {
    expect(providerRelationshipMapper()->map(['physician_expertise' => serialize(['x', '20'])], 'default'))->toBe([
        'data' => ['expertise' => ['exp-20']],
        'unreadable' => ["physician_expertise: 'x' is not a post id"],
        'missing' => [],
    ]);
});

it('looks each link up on the site the run targets (#891)', function (): void {
    $lookups = [];
    providerRelationshipMapper($lookups)->map([
        'physician_locations' => '10',
        'physician_expertise' => '20',
        'physician_conditions_cpt' => '30',
        'physician_treatments_cpt' => '40',
        'physician_clinical_resources' => '50',
    ], 'health');

    expect($lookups)->toBe([
        'clinical_locations::health::10',
        'clinical_expertise::health::20',
        'clinical_conditions::health::30',
        'clinical_services::health::40',
        'clinical_resources::health::50',
    ]);
});

it('does not rebuild an object in a serialized list', function (): void {
    $unreadable = providerRelationshipMapper()->map(['physician_expertise' => serialize([new ArrayObject([1])])], 'default')['unreadable'];

    expect($unreadable)->toHaveCount(1)
        ->and($unreadable[0])->toContain('__PHP_Incomplete_Class');
});

it('keeps two entries whose ids compare equal only loosely', function (): void {
    $mapper = new ProviderRelationshipMapper(static fn (string $collection, string $site, string $postId): array => [$postId === '20' ? '7' : '07']);

    expect($mapper->map(['physician_expertise' => serialize(['20', '21'])], 'default')['data'])->toBe(['expertise' => ['7', '07']]);
});
