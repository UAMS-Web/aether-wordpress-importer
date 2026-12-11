<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\NinjaForms\Validator;

/**
 * Validation of the Ninja Forms definitions the migration API serves (#10, #77).
 *
 * The endpoint serves a list of forms, each an object of `settings` / `fields` / `actions`.
 * A `.nff` export is one such object on its own, and since the file path was removed (#77)
 * nothing hands the validator one, so a bare object is rejected like any other non-list.
 *
 * @command  vendor/bin/pest --testsuite=Unit tests/Unit/NinjaFormsValidatorTest.php
 */

/**
 * Build a minimal Ninja Forms definition.
 *
 * @param  array<string, mixed>  $settings  Settings to merge over the defaults.
 * @return array<string, mixed>
 */
function ninjaDefinition(array $settings = []): array
{
    return [
        'settings' => \array_merge(['title' => 'T-Shirt Reservation'], $settings),
        'fields' => [['key' => 'firstname_1', 'type' => 'firstname']],
        'actions' => [['type' => 'email', 'active' => 1]],
    ];
}

it('accepts the list of definitions the API serves', function (array $forms): void {
    expect((new Validator)->validate($forms))->toBeTrue();
})->with([
    'one form' => [[ninjaDefinition()]],
    'several forms' => [[ninjaDefinition(), ninjaDefinition()]],
]);

it('rejects data that is not a list of Ninja Forms definitions', function (mixed $data): void {
    expect((new Validator)->validate($data))->toBeFalse();
})->with([
    'a single definition, not in a list' => [ninjaDefinition()],
    'a Gravity Forms list' => [[['id' => 5, 'title' => 'Contact']]],
    'settings without fields' => [[['settings' => ['title' => 'x']]]],
    'fields that are not an array' => [[['settings' => ['title' => 'x'], 'fields' => 'nope']]],
    'settings that are not an array' => [[['settings' => 'nope', 'fields' => []]]],
    'an empty array' => [[]],
    'a string' => ['nope'],
    'null' => [null],
]);

it('names its plugin for logging', function (): void {
    expect((new ReflectionProperty(Validator::class, 'pluginName'))->getValue(new Validator))->toBe('NinjaForms');
});

it('rejects a definition missing either key without reading the missing key', function (array $data): void {
    // Warnings become exceptions, so a read of an absent key fails rather than warns
    set_error_handler(static function (int $severity, string $message): never {
        throw new ErrorException($message, 0, $severity);
    });

    try {
        expect((new Validator)->validate($data))->toBeFalse();
    } finally {
        restore_error_handler();
    }
})->with([
    'settings without fields' => [[['settings' => ['title' => 'x']]]],
    'fields without settings' => [[['fields' => []]]],
]);
