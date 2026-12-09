<?php

declare(strict_types=1);

/**
 * Tests that the Find-a-Doc ontology removal rules are read from the `/options` payload's ACF
 * view (#71), and that a site without the options page is told apart from one with no rules.
 *
 * @command  php vendor/bin/pest tests/Unit/FindADocRemovalRulesTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\FindADocRemovalRules;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MigrationApiException;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

/**
 * An `/options` payload whose ACF view carries the removal page with these fields.
 *
 * @param  array<string, mixed>  $names  The page's fields, by name
 * @return array<string, mixed>
 */
function fadRulesPayload(array $names): array
{
    return [
        'options' => [],
        'acf' => [
            'uamswp-fad-remove-ontology' => ['keys' => [], 'names' => $names, 'name_collisions' => []],
        ],
    ];
}

it('reads each row as the term ids of its two sub-fields', function (): void {
    $rules = FindADocRemovalRules::fromPayload(fadRulesPayload([
        'remove_ontology_criteria' => [
            ['remove_service_lines' => ['5286'], 'remove_regions' => ['5629']],
            ['remove_service_lines' => [5290, '5291'], 'remove_regions' => false],
            ['remove_service_lines' => '', 'remove_regions' => '5625'],
        ],
    ]));

    expect($rules)->toBe([
        ['service_lines' => ['5286'], 'regions' => ['5629']],
        ['service_lines' => ['5290', '5291'], 'regions' => []],
        ['service_lines' => [], 'regions' => ['5625']],
    ]);
});

it('drops values that do not name a term', function (mixed $value): void {
    $rules = FindADocRemovalRules::fromPayload(fadRulesPayload([
        'remove_ontology_criteria' => [['remove_service_lines' => $value]],
    ]));

    expect($rules)->toBe([['service_lines' => [], 'regions' => []]]);
})->with([
    'null' => [null],
    'zero' => ['0'],
    'a negative id' => ['-4'],
    'a name' => ['surgical'],
    'a float' => [4.0],
    'a nested list' => [[['4']]],
]);

it('reads a row that is not an array as naming nothing', function (): void {
    $rules = FindADocRemovalRules::fromPayload(fadRulesPayload([
        'remove_ontology_criteria' => ['1'],
    ]));

    expect($rules)->toBe([['service_lines' => [], 'regions' => []]]);
});

it('reads a page with no rules as an empty list, not as an absent page', function (mixed $repeater): void {
    expect(FindADocRemovalRules::fromPayload(fadRulesPayload(['remove_ontology_criteria' => $repeater])))->toBe([]);
})->with([
    'an empty repeater' => [[]],
    'a repeater ACF returns as false' => [false],
    'a row count' => ['0'],
]);

it('reads a page without the repeater as having no rules', function (): void {
    expect(FindADocRemovalRules::fromPayload(fadRulesPayload(['other_field' => 'x'])))->toBe([]);
});

it('reads a site without the removal options page as null', function (array $payload): void {
    expect(FindADocRemovalRules::fromPayload($payload))->toBeNull();
})->with([
    'no ACF view' => [['options' => []]],
    'an empty ACF view' => [['options' => [], 'acf' => []]],
    'another options page only' => [['acf' => ['uamswp-fad-settings' => ['names' => []]]]],
    'a page that is not an array' => [['acf' => ['uamswp-fad-remove-ontology' => 'x']]],
]);

it('reads term names keyed by id, decoding the HTML WordPress stores', function (): void {
    $names = FindADocRemovalRules::namesFromRecords([
        ['id' => 5285, 'name' => 'Lab &amp; Pathology', 'slug' => 'lab-and-pathology'],
        ['id' => '5629', 'name' => 'Northwest Arkansas'],
        ['id' => 1, 'name' => null],
        ['name' => 'No id'],
        'not a record',
    ]);

    expect($names)->toBe(['5285' => 'Lab & Pathology', '5629' => 'Northwest Arkansas']);
});

it('reads the rows ACF counts', function (mixed $count): void {
    $payload = fadRulesPayload(['remove_ontology_criteria' => [['remove_regions' => ['21']], ['remove_service_lines' => ['11']]]]);
    $payload['options'] = ['options_remove_ontology_criteria' => $count];

    expect(FindADocRemovalRules::fromPayload($payload))->toHaveCount(2);
})->with([
    'a string count' => ['2'],
    'an integer count' => [2],
    // Not a count, so nothing to check against
    'a value that is not a count' => ['two'],
]);

it('refuses rows that disagree with the count ACF stores', function (string $count, array $rows, string $message): void {
    $payload = fadRulesPayload(['remove_ontology_criteria' => $rows]);
    $payload['options'] = ['options_remove_ontology_criteria' => $count];

    expect(static fn (): ?array => FindADocRemovalRules::fromPayload($payload))
        ->toThrow(MigrationApiException::class, $message);
})->with([
    'a row lost' => ['2', [['remove_regions' => ['21']]], 'The options endpoint serves 1 remove_ontology_criteria row(s) where options_remove_ontology_criteria counts 2.'],
    'every row lost' => ['1', [], 'The options endpoint serves 0 remove_ontology_criteria row(s) where options_remove_ontology_criteria counts 1.'],
    'a row too many' => ['0', [['remove_regions' => ['21']]], 'The options endpoint serves 1 remove_ontology_criteria row(s) where options_remove_ontology_criteria counts 0.'],
]);

it('reads the fixture payloads', function (string $fixture, ?array $rules): void {
    expect(FindADocRemovalRules::fromPayload(MigrationApiFixtures::options($fixture)))->toBe($rules);
})->with([
    'a both-criteria, a region-only, a service-line-only and an all-empty rule' => ['fad-removal-rules', [
        ['service_lines' => ['11'], 'regions' => ['21']],
        ['service_lines' => [], 'regions' => ['22']],
        ['service_lines' => ['12'], 'regions' => []],
        ['service_lines' => [], 'regions' => []],
    ]],
    'no rules' => ['fad-no-removal-rules', []],
    'no removal options page' => ['posts-page', null],
]);
