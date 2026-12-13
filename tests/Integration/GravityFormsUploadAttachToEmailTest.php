<?php

declare(strict_types=1);

/**
 * Gravity Forms upload fields carry `attach_to_email` when the form attaches uploads (#769).
 *
 * Gravity Forms attaches every field of type `fileupload` to each notification whose
 * `enableAttachments` is on, and no other field: its notification code selects them by `type`
 * alone. `aether-form-settings` attaches an upload only when its email's `attachments` setting
 * and the field's `attach_to_email` are both on (UAMS-Web/aether-form-settings#199), so such a
 * form's `fileupload` fields are imported with the flag. The other sources the importer maps to
 * `assets` (`post_image`, `rcwdupload`, and a `post_custom_field` whose input is a file upload)
 * are not, and neither are the upload fields of a form that attaches nothing.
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
 * Create the blueprint of a form with a `fileupload` field, the three other sources that map
 * to `assets`, and a text field, and return each field's type and `attach_to_email`, keyed by
 * handle.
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
            ['id' => '3', 'label' => 'Photo', 'type' => 'post_image'],
            ['id' => '4', 'label' => 'Brochure', 'type' => 'rcwdupload'],
            ['id' => '5', 'label' => 'Attachment', 'type' => 'post_custom_field', 'inputType' => 'fileupload'],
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

it('flags the fileupload field, and only it, when the form attaches uploads', function (): void {
    expect(uploadAttachBlueprintFields(true))->toBe([
        'resume_1' => ['type' => 'assets', 'attach_to_email' => true],
        'name_2' => ['type' => 'text', 'attach_to_email' => null],
        'photo_3' => ['type' => 'assets', 'attach_to_email' => null],
        'brochure_4' => ['type' => 'assets', 'attach_to_email' => null],
        'attachment_5' => ['type' => 'assets', 'attach_to_email' => null],
    ]);
});

it('leaves every upload field unflagged when the form does not attach uploads', function (): void {
    expect(uploadAttachBlueprintFields(false))->toBe([
        'resume_1' => ['type' => 'assets', 'attach_to_email' => null],
        'name_2' => ['type' => 'text', 'attach_to_email' => null],
        'photo_3' => ['type' => 'assets', 'attach_to_email' => null],
        'brochure_4' => ['type' => 'assets', 'attach_to_email' => null],
        'attachment_5' => ['type' => 'assets', 'attach_to_email' => null],
    ]);
});

it('leaves the fileupload field unflagged when the caller passes no attachment flag', function (): void {
    expect((new FormBlueprintCreator)->createBlueprintWithFields(
        'upload_attach_form',
        'Upload Attach Form',
        [['id' => '1', 'label' => 'Resume', 'type' => 'fileupload', 'multipleFiles' => false]],
        'gravity-forms',
        '769'
    ))->toBeTrue();

    $blueprint = BlueprintFacade::find('forms.upload_attach_form');

    // A failed save must stop the test here, not surface as a null-method error later.
    if (! $blueprint instanceof Blueprint) {
        throw new RuntimeException('The upload attach blueprint was not saved.');
    }

    $field = $blueprint->field('resume_1');

    // A missing field must stop the test here, not surface as a null-method error later.
    if (! $field instanceof Field) {
        throw new RuntimeException('The upload field is not on the blueprint.');
    }

    expect($field->type())->toBe('assets')
        ->and($field->config())->not->toHaveKey('attach_to_email');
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
    'a Save & Continue notification before one that attaches' => [[['id' => 'a', 'event' => 'form_save_email_requested', 'enableAttachments' => true], ['id' => 'b', 'enableAttachments' => true]], true],
    'a malformed notification before one that attaches' => [['not a notification', ['id' => 'b', 'enableAttachments' => true]], true],
    'attachments off, as a boolean' => [[['id' => 'a', 'enableAttachments' => false]], false],
    'attachments off, as the string false' => [[['id' => 'a', 'enableAttachments' => 'false']], false],
    'no attachments setting' => [[['id' => 'a']], false],
    'only a Save & Continue notification attaches' => [[['id' => 'a', 'event' => 'form_save_email_requested', 'enableAttachments' => true]], false],
    'a malformed notification' => [['not a notification'], false],
    'no notifications' => [[], false],
    'notifications not a list' => ['text', false],
    'no notifications key' => ['absent', false],
]);
