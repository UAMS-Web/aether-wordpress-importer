<?php

declare(strict_types=1);

/**
 * A repeated import brings a form's fields up to date with WordPress (#1361).
 *
 * The form, its blueprint and the files they are stored in are real. Each test removes what it
 * wrote, because the workbench keeps saved forms and blueprints across processes.
 *
 * @command  php vendor/bin/pest tests/Integration/FormFieldsReimportTest.php
 */

use Illuminate\Support\Facades\Event;
use Statamic\Events\BlueprintSaving;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Form as FormFacade;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Forms\Form;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Creators\FormCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\GravityForms\FormBlueprintCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\GravityForms\GravityFormsCoordinator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

const FORM_FIELDS_REIMPORT_HANDLE = 'default_gravity-forms_30_screener';

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();

    $blueprint = BlueprintFacade::find('forms.'.FORM_FIELDS_REIMPORT_HANDLE);

    if ($blueprint instanceof Blueprint) {
        $blueprint->delete();
    }

    $form = FormFacade::find(FORM_FIELDS_REIMPORT_HANDLE);

    if ($form instanceof Form) {
        $form->delete();
    }
});

/**
 * Import the form with the given fields, as one run does.
 *
 * @param  list<array<string, mixed>>  $fields  The Gravity Forms fields
 */
function formFieldsReimportRun(array $fields): void
{
    // Reading a title needs none of the services the coordinator is built with
    $coordinator = (new ReflectionClass(GravityFormsCoordinator::class))->newInstanceWithoutConstructor();

    $form = (new FormCreator(new FormBlueprintCreator, $coordinator))->createForm(
        ['id' => 30, 'title' => 'Screener', 'fields' => $fields],
        'Main Site',
        'default',
        'gravity-forms'
    );

    expect($form)->toBeInstanceOf(Form::class);
}

/**
 * A Gravity Forms text question.
 *
 * @param  int  $id  The field ID
 * @param  string  $label  The question
 * @param  bool  $required  Whether an answer is required
 * @return array<string, mixed> The field
 */
function formFieldsReimportField(int $id, string $label, bool $required = false): array
{
    return ['id' => $id, 'type' => 'text', 'label' => $label, 'isRequired' => $required];
}

/**
 * The form's stored blueprint.
 *
 * @return Blueprint The blueprint
 */
function formFieldsReimportBlueprint(): Blueprint
{
    $blueprint = BlueprintFacade::find('forms.'.FORM_FIELDS_REIMPORT_HANDLE);

    return $blueprint instanceof Blueprint ? $blueprint : throw new RuntimeException('The form has no blueprint.');
}

/**
 * The stored form's fields: each handle with the field's validation rules.
 *
 * @return array<string, mixed> The fields
 */
function formFieldsReimportStored(): array
{
    $stored = [];

    foreach (formFieldsReimportBlueprint()->fields()->all() as $handle => $field) {
        if ($field instanceof Field) {
            $stored[(string) $handle] = $field->get('validate');
        }
    }

    return $stored;
}

/**
 * The warnings about forms the run would list in its summary.
 *
 * @return array<array-key, mixed> The warnings by type
 */
function formFieldsReimportWarnings(): array
{
    $warnings = ImportWarningManager::getAllWarnings()['forms'] ?? [];

    return \is_array($warnings) ? $warnings : [];
}

it("writes a first import's fields and reports nothing", function (): void {
    formFieldsReimportRun([formFieldsReimportField(1, 'Name'), formFieldsReimportField(2, 'Email', true)]);

    expect(formFieldsReimportStored())->toBe(['name_1' => null, 'email_2' => ['required']])
        ->and(formFieldsReimportWarnings())->toBe([]);
});

it('changes, adds and removes the fields WordPress did, and names them', function (): void {
    formFieldsReimportRun([formFieldsReimportField(1, 'Name'), formFieldsReimportField(2, 'Fax'), formFieldsReimportField(3, 'Email')]);

    // Reading the form is what a run does before it imports the form again, and Statamic then
    // remembers the contents
    expect(formFieldsReimportStored())->toBe(['name_1' => null, 'fax_2' => null, 'email_3' => null]);

    formFieldsReimportRun([formFieldsReimportField(1, 'Name', true), formFieldsReimportField(3, 'Email'), formFieldsReimportField(4, 'Phone')]);

    expect(formFieldsReimportStored())->toBe(['name_1' => ['required'], 'email_3' => null, 'phone_4' => null])
        ->and(formFieldsReimportWarnings())->toBe(['form_fields_replaced' => [[
            'plugin' => 'gravity-forms',
            'form_id' => '30',
            'form_handle' => FORM_FIELDS_REIMPORT_HANDLE,
            'form_title' => "Main Site \u{2014} Screener",
            'added' => ['phone_4'],
            'removed' => ['fax_2'],
            'changed' => ['name_1 (validate)'],
            'rearranged' => false,
        ]]]);
});

it('reports nothing when a repeated import finds the same fields', function (): void {
    $fields = [formFieldsReimportField(1, 'Name', true), formFieldsReimportField(2, 'Email')];

    formFieldsReimportRun($fields);
    formFieldsReimportRun($fields);

    expect(formFieldsReimportStored())->toBe(['name_1' => ['required'], 'email_2' => null])
        ->and(formFieldsReimportWarnings())->toBe([]);
});

it('replaces an edit made on the site, and names it', function (): void {
    formFieldsReimportRun([formFieldsReimportField(1, 'Name')]);

    $blueprint = formFieldsReimportBlueprint();
    $blueprint->ensureField('added_by_editor', ['type' => 'text']);
    $blueprint->save();
    expect(formFieldsReimportStored())->toHaveKey('added_by_editor');

    formFieldsReimportRun([formFieldsReimportField(1, 'Name')]);

    expect(formFieldsReimportStored())->toBe(['name_1' => null])
        ->and(data_get(formFieldsReimportWarnings(), 'form_fields_replaced.0.removed'))->toBe(['added_by_editor']);
});

it('keeps the fields of a form that has none in the source, and says so', function (): void {
    formFieldsReimportRun([formFieldsReimportField(1, 'Name')]);
    formFieldsReimportRun([]);

    expect(formFieldsReimportStored())->toBe(['name_1' => null])
        ->and(\array_keys(formFieldsReimportWarnings()))->toBe(['form_fields_kept'])
        ->and(data_get(formFieldsReimportWarnings(), 'form_fields_kept.0.form_handle'))->toBe(FORM_FIELDS_REIMPORT_HANDLE)
        ->and(data_get(formFieldsReimportWarnings(), 'form_fields_kept.0.reason'))->toContain('no fields in the source');
});

it('says nothing of a form that never had fields', function (): void {
    formFieldsReimportRun([]);
    formFieldsReimportRun([]);

    expect(formFieldsReimportWarnings())->toBe([]);
});

it('says so when the new fields cannot be written', function (): void {
    formFieldsReimportRun([formFieldsReimportField(1, 'Name')]);

    Event::listen(BlueprintSaving::class, static function (): never {
        throw new RuntimeException('The disk is full.');
    });

    formFieldsReimportRun([formFieldsReimportField(1, 'Name', true)]);

    expect(formFieldsReimportStored())->toBe(['name_1' => null])
        ->and(data_get(formFieldsReimportWarnings(), 'form_fields_kept.0.reason'))->toContain('could not be written');
});
