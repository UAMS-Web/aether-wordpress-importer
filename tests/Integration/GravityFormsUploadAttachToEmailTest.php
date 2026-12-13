<?php

declare(strict_types=1);

/**
 * Gravity Forms upload fields carry `attach_to_email` when the form attaches uploads (#769).
 *
 * Gravity Forms attaches every upload field of a form to each notification whose
 * `enableAttachments` is on. `aether-form-settings` attaches an upload only when its email's
 * `attachments` setting and the field's `attach_to_email` are both on
 * (UAMS-Web/aether-form-settings#199), so such a form's upload fields are imported with the
 * flag, and the upload fields of any other form without it.
 *
 * **Integration, because the flag is read off the saved blueprint.** `createBlueprintWithFields()`
 * ends at `$blueprint->save()`, and the per-process workbench lets the blueprint round-trip
 * inside the minimal Statamic band, as in `FormBlueprintSkipGuardTest`.
 *
 * @command  php vendor/bin/pest tests/Integration/GravityFormsUploadAttachToEmailTest.php
 */

use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\GravityForms\FormBlueprintCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\GravityForms\FormConfigurationManager;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

afterEach(function (): void {
    // The workbench keeps saved blueprints on disk, so remove the one each test wrote.
    $blueprint = BlueprintFacade::find('forms.upload_attach_form');

    if ($blueprint instanceof Blueprint) {
        $blueprint->delete();
    }
});

/**
 * Create the blueprint of a form with an upload field and a text field, and return each
 * field's type and `attach_to_email`, keyed by handle.
 *
 * @return array<string, array{type: mixed, attach_to_email: mixed}>
 */
function uploadAttachBlueprintFields(bool $uploadsAttachToEmail): array
{
    $created = (new FormBlueprintCreator)->createBlueprintWithFields(
        'upload_attach_form',
        'Upload Attach Form',
        [
            ['id' => '1', 'label' => 'Resume', 'type' => 'fileupload', 'multipleFiles' => false],
            ['id' => '2', 'label' => 'Name', 'type' => 'text'],
        ],
        'gravity-forms',
        '769',
        null,
        null,
        $uploadsAttachToEmail
    );

    expect($created)->toBeTrue();

    $blueprint = BlueprintFacade::find('forms.upload_attach_form');

    // A failed save must stop the test here, not surface as a null-method error later.
    if (! $blueprint instanceof Blueprint) {
        throw new RuntimeException('The upload attach blueprint was not saved.');
    }

    $fields = [];

    foreach ($blueprint->fields()->all() as $handle => $field) {
        if (! $field instanceof Field) {
            continue;
        }

        $fields[(string) $handle] = [
            'type' => $field->type(),
            'attach_to_email' => $field->config()['attach_to_email'] ?? null,
        ];
    }

    return $fields;
}

it('flags the upload field, and only it, when the form attaches uploads', function (): void {
    expect(uploadAttachBlueprintFields(true))->toBe([
        'resume_1' => ['type' => 'assets', 'attach_to_email' => true],
        'name_2' => ['type' => 'text', 'attach_to_email' => null],
    ]);
});

it('leaves the upload field unflagged when the form does not attach uploads', function (): void {
    expect(uploadAttachBlueprintFields(false))->toBe([
        'resume_1' => ['type' => 'assets', 'attach_to_email' => null],
        'name_2' => ['type' => 'text', 'attach_to_email' => null],
    ]);
});

it('reads whether an imported notification attaches uploads', function (mixed $notifications, bool $expected): void {
    $formData = ['id' => 7, 'title' => 'Apply'];

    if ($notifications !== 'absent') {
        $formData['notifications'] = $notifications;
    }

    expect(FormConfigurationManager::uploadsAttachToEmail($formData))->toBe($expected);
})->with([
    'attachments on, as a boolean' => [[['id' => 'a', 'enableAttachments' => true]], true],
    'attachments on, as the string true' => [[['id' => 'a', 'enableAttachments' => 'true']], true],
    'attachments on, as the string 1' => [[['id' => 'a', 'enableAttachments' => '1']], true],
    'attachments on, as an integer' => [[['id' => 'a', 'enableAttachments' => 1]], true],
    'one of two notifications attaches' => [[['id' => 'a', 'enableAttachments' => false], ['id' => 'b', 'enableAttachments' => true]], true],
    'attachments off, as a boolean' => [[['id' => 'a', 'enableAttachments' => false]], false],
    'attachments off, as the string false' => [[['id' => 'a', 'enableAttachments' => 'false']], false],
    'no attachments setting' => [[['id' => 'a']], false],
    'only a Save & Continue notification attaches' => [[['id' => 'a', 'event' => 'form_save_email_requested', 'enableAttachments' => true]], false],
    'a malformed notification' => [['not a notification'], false],
    'no notifications' => [[], false],
    'notifications not a list' => ['text', false],
    'no notifications key' => ['absent', false],
]);
