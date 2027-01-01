<?php

declare(strict_types=1);

/**
 * What a repeated import changed in a form's fields (#1361).
 *
 * @command  php vendor/bin/pest tests/Unit/FormFieldChangesTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\FormFieldChanges;

/**
 * A blueprint's contents with the given sections in one tab.
 *
 * @param  array<string, mixed>  ...$sections  The sections
 * @return array<string, mixed> The contents
 */
function formFieldChangesContents(array ...$sections): array
{
    return ['tabs' => ['main' => ['sections' => \array_values($sections)]]];
}

/**
 * A blueprint field of type text.
 *
 * @param  string  $handle  The handle
 * @param  array<string, mixed>  $settings  Further settings
 * @return array<string, mixed> The field
 */
function formFieldChangesField(string $handle, array $settings = []): array
{
    return ['handle' => $handle, 'field' => ['type' => 'text', ...$settings]];
}

it('finds nothing between two blueprints that are the same', function (): void {
    $contents = formFieldChangesContents(['fields' => [formFieldChangesField('name_1'), formFieldChangesField('email_2')]]);

    expect(FormFieldChanges::between($contents, $contents))->toBeNull();
});

it("ignores the order a field's and a section's settings are written in", function (): void {
    expect(FormFieldChanges::between(
        formFieldChangesContents(['display' => 'You', 'instructions' => 'Tell us', 'fields' => [['field' => ['type' => 'text', 'display' => 'Name'], 'handle' => 'name_1']]]),
        formFieldChangesContents(['fields' => [['handle' => 'name_1', 'field' => ['display' => 'Name', 'type' => 'text']]], 'instructions' => 'Tell us', 'display' => 'You'])
    ))->toBeNull();
});

it('names the fields that came, went and changed', function (): void {
    $changes = FormFieldChanges::between(
        formFieldChangesContents(['fields' => [
            formFieldChangesField('name_1', ['display' => 'Name', 'width' => 50]),
            formFieldChangesField('fax_2'),
            formFieldChangesField('email_3'),
        ]]),
        formFieldChangesContents(['fields' => [
            formFieldChangesField('name_1', ['display' => 'Full name', 'validate' => ['required']]),
            formFieldChangesField('email_3'),
            formFieldChangesField('phone_4'),
        ]])
    );

    expect($changes?->added)->toBe(['phone_4'])
        ->and($changes?->removed)->toBe(['fax_2'])
        ->and($changes?->changed)->toBe(['name_1 (display, width, validate)'])
        // The fields both have keep their order, so they were not rearranged
        ->and($changes?->rearranged)->toBeFalse();
});

it("sees a new order of a field's options", function (): void {
    $changes = FormFieldChanges::between(
        formFieldChangesContents(['fields' => [formFieldChangesField('size_1', ['options' => ['s' => 'Small', 'l' => 'Large']])]]),
        formFieldChangesContents(['fields' => [formFieldChangesField('size_1', ['options' => ['l' => 'Large', 's' => 'Small']])]])
    );

    expect($changes?->changed)->toBe(['size_1 (options)']);
});

it('says when only the arrangement differs', function (array $before, array $after): void {
    $changes = FormFieldChanges::between($before, $after);

    expect($changes?->rearranged)->toBeTrue()
        ->and($changes?->added)->toBe([])
        ->and($changes?->removed)->toBe([])
        ->and($changes?->changed)->toBe([]);
})->with([
    'another order' => [
        formFieldChangesContents(['fields' => [formFieldChangesField('a'), formFieldChangesField('b')]]),
        formFieldChangesContents(['fields' => [formFieldChangesField('b'), formFieldChangesField('a')]]),
    ],
    'another section' => [
        formFieldChangesContents(['fields' => [formFieldChangesField('a')]], ['fields' => [formFieldChangesField('b')]]),
        formFieldChangesContents(['fields' => [formFieldChangesField('a'), formFieldChangesField('b')]]),
    ],
    'the text above a section' => [
        formFieldChangesContents(['instructions' => 'Edited', 'fields' => [formFieldChangesField('a')]]),
        formFieldChangesContents(['fields' => [formFieldChangesField('a')]]),
    ],
]);

it('reads the fields of every tab', function (): void {
    $changes = FormFieldChanges::between(
        ['tabs' => [
            'main' => ['sections' => [['fields' => [formFieldChangesField('a')]]]],
            'side' => ['sections' => [['fields' => [formFieldChangesField('b')]]]],
        ]],
        formFieldChangesContents(['fields' => [formFieldChangesField('a')]])
    );

    expect($changes?->removed)->toBe(['b']);
});

it('names a field or fieldset an editor put in the form from elsewhere', function (): void {
    $changes = FormFieldChanges::between(
        formFieldChangesContents(['fields' => [
            ['handle' => 'consent', 'field' => 'common.consent', 'config' => ['width' => 50]],
            ['import' => 'address'],
            ['handle' => 'name_1', 'field' => 'common.name'],
        ]]),
        formFieldChangesContents(['fields' => [formFieldChangesField('name_1')]])
    );

    expect($changes?->removed)->toBe(['consent', 'address'])
        ->and($changes?->changed)->toBe(['name_1 (field, type)']);
});

it('names a field whose handle is a number as text', function (): void {
    $changes = FormFieldChanges::between([], formFieldChangesContents(['fields' => [formFieldChangesField('12')]]));

    expect($changes?->added)->toBe(['12']);
});

it('takes a handle written as a number and as text as the same field', function (): void {
    expect(FormFieldChanges::between(
        formFieldChangesContents(['fields' => [['handle' => 12, 'field' => ['type' => 'text']]]]),
        formFieldChangesContents(['fields' => [formFieldChangesField('12')]])
    ))->toBeNull();
});

it('names a field that has no handle with nothing, and passes over what is no field', function (): void {
    $changes = FormFieldChanges::between([], formFieldChangesContents(['fields' => ['name_1', ['field' => ['type' => 'text']]]]));

    expect($changes?->added)->toBe(['']);
});

it('reads contents that are not a blueprint as having no fields', function (array $contents): void {
    expect(FormFieldChanges::between($contents, []))->toBeNull();
})->with([
    'empty' => [[]],
    'tabs that are no list' => [['tabs' => 'main']],
    'a tab that is no list' => [['tabs' => ['main' => 'fields']]],
]);
