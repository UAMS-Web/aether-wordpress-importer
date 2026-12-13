<?php

declare(strict_types=1);

/**
 * Unit tests for the Formidable Forms file-field `attach` option (#658, #769).
 *
 * Formidable's "Attach this file to the email notification" option is a per-field flag.
 * `aether-form-settings` attaches an upload only when its field carries `attach_to_email`
 * (UAMS-Web/aether-form-settings#199), so an attached field is imported with the flag and
 * any other field without the key. The option's neighbor on the same field still maps,
 * which shows the mapping touches only this option.
 *
 * @command  php vendor/bin/pest tests/Unit/FormidableFormsFileAttachOptionTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\FormidableForms\FieldtypeMapping;

/**
 * The mapped options of a file field whose `field_options` carry the given `attach` value.
 *
 * @param  array<string, mixed>  $options  The field options besides `prepend`
 * @return array<int|string, mixed>
 */
function formidableFileFieldOptions(array $options): array
{
    $field = [
        'type' => 'file',
        'name' => 'Upload',
        'field_options' => \json_encode([...$options, 'prepend' => 'before'], JSON_THROW_ON_ERROR),
    ];

    return FieldtypeMapping::mapFieldOptions($field);
}

it('flags a file field with attach on', function (mixed $attach): void {
    expect(formidableFileFieldOptions(['attach' => $attach]))
        ->toHaveKey('attach_to_email', true)
        ->toHaveKey('prepend', 'before');
})->with([
    'a boolean' => [true],
    'an integer' => [1],
    'a string' => ['1'],
]);

it('writes no attach_to_email for a file field with attach off or absent', function (mixed $attach): void {
    expect(formidableFileFieldOptions($attach === 'absent' ? [] : ['attach' => $attach]))
        ->not->toHaveKey('attach_to_email')
        ->toHaveKey('prepend', 'before');
})->with([
    'a boolean' => [false],
    'an integer' => [0],
    'a string' => ['0'],
    'null' => [null],
    'absent' => ['absent'],
]);
