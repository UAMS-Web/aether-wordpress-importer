<?php

declare(strict_types=1);

/**
 * The forms fixtures under `tests/Fixtures/migration-api/forms/` have the shape
 * the migration API's form routes serve (#70).
 *
 * `scripts/build-migration-api-fixtures.mjs` builds them from the shape of a
 * private capture, and takes the field types from
 * `tests/Fixtures/migration-api/forms-policy.json` rather than from the capture.
 * The first test holds that policy to the importer's own field-type mappings, so
 * a type the importer starts mapping is not missing from the fixtures, and one it
 * stops mapping is not kept.
 *
 * The members each form, field, action and feed must carry are the ones
 * `docs/migration-api-contract.md` lists under Forms.
 *
 * @command  php vendor/bin/pest tests/Unit/MigrationApiFormsFixtureTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\FormidableForms\FieldtypeMapping as FormidableFieldtypeMapping;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\GravityForms\FieldtypeMapping as GravityFieldtypeMapping;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\GravityForms\UserRegistrationFeed;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\NinjaForms\FieldtypeMapping as NinjaFieldtypeMapping;

/**
 * Decode a forms fixture or the forms policy strictly.
 *
 * @param  string  $name  The path under `tests/Fixtures/migration-api/`, without `.json`
 * @return array<mixed> The decoded document
 */
function migrationApiFormsJson(string $name): array
{
    $path = __DIR__.'/../Fixtures/migration-api/'.$name.'.json';
    $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    if (! is_array($decoded)) {
        throw new UnexpectedValueException("{$path} is not a JSON document.");
    }

    return $decoded;
}

/**
 * Narrow a value to an array, refusing anything else.
 *
 * @param  mixed  $value  The value
 * @param  string  $what  What it is, for the message
 * @return array<mixed> The same value
 */
function migrationApiFormsArray(mixed $value, string $what): array
{
    if (! is_array($value)) {
        throw new UnexpectedValueException("{$what} is not an array.");
    }

    return $value;
}

/**
 * Narrow a list of values to strings, refusing anything else.
 *
 * @param  array<mixed>  $values  The values
 * @return list<string> The same values, as strings
 */
function migrationApiFormsStrings(array $values): array
{
    return array_values(array_map(static fn (mixed $value): string => is_string($value) ? $value : throw new UnexpectedValueException('Expected only strings.'), $values));
}

/**
 * The policy's field types for one plugin.
 *
 * @param  string  $plugin  `gravity`, `formidable` or `ninja`
 * @return list<string> The field types
 */
function migrationApiFormsPolicyTypes(string $plugin): array
{
    $fieldTypes = migrationApiFormsArray(migrationApiFormsJson('forms-policy')['fieldTypes'] ?? null, 'fieldTypes');

    return migrationApiFormsStrings(migrationApiFormsArray($fieldTypes[$plugin] ?? null, "fieldTypes.{$plugin}"));
}

/**
 * The field types in a form's fields that the given vocabulary does not hold, or
 * that repeat an earlier field's type.
 *
 * @param  array<mixed>  $fields  The form's fields
 * @param  list<string>  $types  The field types the importer maps
 * @return list<string> Each offending type, in field order
 */
function migrationApiFormsOffendingTypes(array $fields, array $types): array
{
    $seen = [];
    $offending = [];
    foreach ($fields as $field) {
        $type = migrationApiFormsArray($field, 'A field')['type'] ?? null;
        $type = is_string($type) ? $type : '(no type)';
        if (! in_array($type, $types, true) || in_array($type, $seen, true)) {
            $offending[] = $type;
        }
        $seen[] = $type;
    }

    return $offending;
}

/**
 * The one form a plugin's fixture holds.
 *
 * @param  string  $plugin  `gravity`, `formidable` or `ninja`
 * @return array<mixed> The form
 */
function migrationApiFormsForm(string $plugin): array
{
    $forms = migrationApiFormsJson("forms/{$plugin}");

    expect($forms)->toBeList()->toHaveCount(1);

    return migrationApiFormsArray($forms[0], "forms/{$plugin}.json's form");
}

it('lists exactly the field types and add-ons the importer maps', function (): void {
    $policy = migrationApiFormsJson('forms-policy');

    expect(migrationApiFormsPolicyTypes('gravity'))->toBe(migrationApiFormsStrings(array_keys(GravityFieldtypeMapping::getMapping())))
        ->and(migrationApiFormsPolicyTypes('formidable'))->toBe(migrationApiFormsStrings(array_keys(FormidableFieldtypeMapping::getMapping())))
        ->and(migrationApiFormsPolicyTypes('ninja'))->toBe(migrationApiFormsStrings(array_keys(NinjaFieldtypeMapping::getMapping())))
        ->and($policy['feedAddons'] ?? null)->toBe([UserRegistrationFeed::ADDON_SLUG])
        ->and($policy['errorCodes'] ?? null)->toBe(['uamswp_migration_api_forms_plugin_not_active']);
});

it('refuses a field type the importer does not map, and a repeated one', function (): void {
    // The control: planted types are reported, so an empty result below means something
    expect(migrationApiFormsOffendingTypes([['type' => 'text'], ['type' => 'invented'], ['type' => 'text'], []], ['text']))
        ->toBe(['invented', 'text', '(no type)']);
});

it('holds one field of each mapped type, and no other', function (string $plugin): void {
    $fields = migrationApiFormsArray(migrationApiFormsForm($plugin)['fields'] ?? null, "forms/{$plugin}.json's fields");

    expect($fields)->not->toBe([])
        ->and(migrationApiFormsOffendingTypes($fields, migrationApiFormsPolicyTypes($plugin)))->toBe([]);
})->with(['gravity', 'formidable', 'ninja']);

it('gives each form the members its route serves', function (string $plugin, array $members): void {
    expect(migrationApiFormsForm($plugin))->toHaveKeys(migrationApiFormsStrings($members));
})->with([
    // `GFAPI::get_form()` output; the contract names no member list, so these are the ones the importer reads
    'gravity' => ['gravity', ['id', 'title', 'fields', 'notifications', 'confirmations']],
    'formidable' => ['formidable', ['id', 'form_key', 'name', 'description', 'parent_form_id', 'status', 'is_template', 'default_template', 'logged_in', 'editable', 'created_at', 'options', 'fields', 'actions']],
    'ninja' => ['ninja', ['id', 'key', 'title', 'settings', 'fields', 'actions']],
]);

it('gives each Formidable field and action the members the payload serves', function (): void {
    $form = migrationApiFormsForm('formidable');
    $actions = migrationApiFormsArray($form['actions'] ?? null, 'actions');

    foreach (migrationApiFormsArray($form['fields'] ?? null, 'fields') as $field) {
        expect($field)->toHaveKeys(['id', 'field_key', 'name', 'description', 'type', 'default_value', 'field_order', 'required', 'form_id', 'created_at', 'options', 'field_options'])
            ->and(migrationApiFormsArray($field, 'A field')['form_id'] ?? null)->toBe($form['id'] ?? null);
    }

    expect($actions)->not->toBe([]);
    foreach ($actions as $action) {
        expect($action)->toHaveKeys(['id', 'type', 'title', 'name', 'status', 'created_at', 'form_id', 'settings', 'denied'])
            ->and(migrationApiFormsArray($action, 'An action')['form_id'] ?? null)->toBe($form['id'] ?? null);
    }
});

it('points each Gravity field at its form', function (): void {
    $form = migrationApiFormsForm('gravity');

    foreach (migrationApiFormsArray($form['fields'] ?? null, 'fields') as $field) {
        expect(migrationApiFormsArray($field, 'A field')['formId'] ?? null)->toBe($form['id'] ?? null);
    }
});

it('gives each Gravity feed the members the feeds route serves', function (): void {
    $feeds = migrationApiFormsJson('forms/gravity-feeds');

    expect($feeds)->toBeList()->not->toBe([]);
    foreach ($feeds as $feed) {
        $feed = migrationApiFormsArray($feed, 'A feed');
        expect(array_keys($feed))->toEqualCanonicalizing(['id', 'form_id', 'addon_slug', 'meta_readable', 'is_active', 'feed_order', 'event_type', 'meta', 'denied'])
            ->and($feed['addon_slug'])->toBe(UserRegistrationFeed::ADDON_SLUG)
            ->and($feed['meta'])->toBeArray()
            ->and($feed['denied'])->toBeArray()->toHaveKeys(['total', 'by_name', 'by_shape']);
    }
});

it('answers an inactive plugin with the API error object', function (): void {
    expect(migrationApiFormsJson('forms/plugin-not-active'))->toBe([
        'code' => 'uamswp_migration_api_forms_plugin_not_active',
        'message' => 'Example message: the form plugin is not active on this site.',
        'data' => ['status' => 404],
    ]);
});
