<?php

declare(strict_types=1);

/**
 * Tests that the Find-a-Doc ontology removal rules are read from the `/options` payload's ACF
 * view (#71), and that a site that never saved the options page is told apart from one that saved it with no rules.
 *
 * @command  php vendor/bin/pest tests/Unit/FindADocRemovalRulesTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\FindADocRemovalRules;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MigrationApiException;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

/**
 * An `/options` payload whose ACF view carries the removal page with these fields.
 *
 * The row count ACF stores is the number of repeater rows, as a saved page carries it, unless
 * one is given; null leaves it out, as on a page never saved.
 *
 * @param  array<string, mixed>  $names  The page's fields, by name
 * @param  int|string|false|null  $count  The stored row count, false to derive it, or null to leave it out
 * @return array<string, mixed>
 */
function fadRulesPayload(array $names, int|string|false|null $count = false): array
{
    $rows = $names['remove_ontology_criteria'] ?? null;

    if ($count === false) {
        $count = (string) (is_array($rows) ? count($rows) : 0);
    }

    return [
        'options' => $count === null ? [] : ['options_remove_ontology_criteria' => $count],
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

it('reads only an empty value as placing no condition', function (mixed $value): void {
    $rules = FindADocRemovalRules::fromPayload(fadRulesPayload([
        'remove_ontology_criteria' => [['remove_service_lines' => $value, 'remove_regions' => ['21']]],
    ]));

    expect($rules)->toBe([['service_lines' => [], 'regions' => ['21']]]);
})->with([
    'null' => [null],
    'false' => [false],
    'an empty string' => [''],
    'an empty list' => [[]],
    'a list of empty values' => [[null, '', false]],
    'a list holding an empty list' => [[[]]],
]);

it('keeps a value that is not a term id, so it fails to resolve instead of widening the rule', function (mixed $value, array $kept): void {
    $rules = FindADocRemovalRules::fromPayload(fadRulesPayload([
        'remove_ontology_criteria' => [['remove_service_lines' => ['11'], 'remove_regions' => $value]],
    ]));

    expect($rules)->toBe([['service_lines' => ['11'], 'regions' => $kept]]);
})->with([
    'zero' => ['0', ['0']],
    'a negative id' => ['-4', ['-4']],
    'a name' => ['northwest', ['northwest']],
    'a float' => [4.5, ['4.5']],
    'a nested list' => [[['4']], ['["4"]']],
    'an id after an empty value' => [['', '5286'], ['5286']],
    'an id with surrounding spaces' => [' 5286 ', ['5286']],
    'an integer id' => [5286, ['5286']],
]);

it('refuses a row without both sub-fields, which would read as matching any value', function (mixed $row): void {
    $payload = fadRulesPayload(['remove_ontology_criteria' => [['remove_service_lines' => ['11'], 'remove_regions' => ['21']], $row]]);

    expect(static fn (): ?array => FindADocRemovalRules::fromPayload($payload))
        ->toThrow(MigrationApiException::class, 'The options endpoint serves remove_ontology_criteria row 2 without both remove_service_lines and remove_regions.');
})->with([
    'no regions' => [['remove_service_lines' => ['11']]],
    'no service lines' => [['remove_regions' => ['21']]],
    'not an array' => ['1'],
]);

it('reads a page saved with no rules as an empty list, not as a site with none of its own', function (mixed $repeater): void {
    expect(FindADocRemovalRules::fromPayload(fadRulesPayload(['remove_ontology_criteria' => $repeater], '0')))->toBe([]);
})->with([
    'an empty repeater' => [[]],
    'a repeater ACF returns as false' => [false],
    'a repeater ACF returns as null' => [null],
]);

it('reads a page never saved as a site with no rules of its own', function (array $names): void {
    /** @var array<string, mixed> $names */
    expect(FindADocRemovalRules::fromPayload(fadRulesPayload($names, null)))->toBeNull();
})->with([
    'a null repeater' => [['remove_ontology_criteria' => null]],
    'a false repeater' => [['remove_ontology_criteria' => false]],
    'no repeater' => [['other_field' => 'x']],
    'an empty repeater' => [['remove_ontology_criteria' => []]],
]);

it('refuses rows with no count to check them against', function (?string $count): void {
    $payload = fadRulesPayload(['remove_ontology_criteria' => [['remove_service_lines' => ['11'], 'remove_regions' => ['21']]]], $count);

    expect(static fn (): ?array => FindADocRemovalRules::fromPayload($payload))
        ->toThrow(MigrationApiException::class, 'The options endpoint serves 1 remove_ontology_criteria row(s) but no options_remove_ontology_criteria count to check them against.');
})->with([
    'no count' => [null],
    'a value that is not a count' => ['one'],
]);

it('reads the rows ACF counts', function (int|string $count): void {
    $payload = fadRulesPayload(['remove_ontology_criteria' => [
        ['remove_service_lines' => '', 'remove_regions' => ['21']],
        ['remove_service_lines' => ['11'], 'remove_regions' => ''],
    ]], $count);

    expect(FindADocRemovalRules::fromPayload($payload))->toHaveCount(2);
})->with([
    'a string count' => ['2'],
    'an integer count' => [2],
]);

it('refuses rows that disagree with the count ACF stores', function (string $count, array $rows, string $message): void {
    $payload = fadRulesPayload(['remove_ontology_criteria' => $rows], $count);

    expect(static fn (): ?array => FindADocRemovalRules::fromPayload($payload))
        ->toThrow(MigrationApiException::class, $message);
})->with([
    'a row lost' => ['2', [['remove_service_lines' => '', 'remove_regions' => ['21']]], 'The options endpoint serves 1 remove_ontology_criteria row(s) where options_remove_ontology_criteria counts 2.'],
    'every row lost' => ['1', [], 'The options endpoint serves 0 remove_ontology_criteria row(s) where options_remove_ontology_criteria counts 1.'],
    'a row too many' => ['0', [['remove_service_lines' => '', 'remove_regions' => ['21']]], 'The options endpoint serves 1 remove_ontology_criteria row(s) where options_remove_ontology_criteria counts 0.'],
]);

it('reads a site without the removal options page as null', function (array $payload): void {
    expect(FindADocRemovalRules::fromPayload($payload))->toBeNull();
})->with([
    'no ACF view' => [['options' => []]],
    'an empty ACF view' => [['options' => [], 'acf' => []]],
    'another options page only' => [['acf' => ['uamswp-fad-settings' => ['names' => []]]]],
    'a page that is not an array' => [['acf' => ['uamswp-fad-remove-ontology' => 'x']]],
    // A count left by another site's page does not stand in for this one
    'a count with no page' => [['options' => ['options_remove_ontology_criteria' => '0'], 'acf' => []]],
]);

it('numbers a refused row by its position, whatever the rows are keyed by', function (): void {
    $payload = fadRulesPayload(['remove_ontology_criteria' => [
        'first' => ['remove_service_lines' => ['11'], 'remove_regions' => ['21']],
        'second' => ['remove_service_lines' => ['12']],
    ]]);

    expect(static fn (): ?array => FindADocRemovalRules::fromPayload($payload))
        ->toThrow(MigrationApiException::class, 'The options endpoint serves remove_ontology_criteria row 2 without both remove_service_lines and remove_regions.');
});

it('reads term names keyed by id, decoding the HTML WordPress stores', function (): void {
    $names = FindADocRemovalRules::namesFromRecords([
        ['id' => 5285, 'name' => 'Lab &amp; Pathology', 'slug' => 'lab-and-pathology'],
        ['id' => '5629', 'name' => 'Northwest Arkansas'],
        ['id' => 7, 'name' => 'Women&#039;s &apos;Health&apos;'],
        ['id' => 1, 'name' => null],
        ['name' => 'No id'],
        'not a record',
    ]);

    expect($names)->toBe(['5285' => 'Lab & Pathology', '5629' => 'Northwest Arkansas', '7' => "Women's 'Health'"]);
});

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
    'a page never saved' => ['fad-never-saved', null],
    'no removal options page' => ['posts-page', null],
]);
