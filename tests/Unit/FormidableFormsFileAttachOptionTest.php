<?php

declare(strict_types=1);

/**
 * Unit tests for the Formidable Forms file-field `attach` option (#658).
 *
 * Formidable's "Attach this file to the email notification" option is a
 * per-field flag. Statamic attaches uploads per form email, never per field,
 * so the importer drops the flag instead of writing an `attach_to_email` key
 * nothing reads. The option's neighbors on the same field still map, which
 * shows the drop removes only this option.
 *
 * @command  php vendor/bin/pest tests/Unit/FormidableFormsFileAttachOptionTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\FormidableForms\FieldtypeMapping;

it('writes no attach_to_email for a file field, whatever the attach option holds', function (mixed $attach): void {
    $field = [
        'type' => 'file',
        'name' => 'Upload',
        'field_options' => \json_encode(['attach' => $attach, 'prepend' => 'before'], JSON_THROW_ON_ERROR),
    ];

    expect(FieldtypeMapping::mapFieldOptions($field))
        ->not->toHaveKey('attach_to_email')
        ->toHaveKey('prepend', 'before');
})->with([
    'attach on' => [true],
    'attach off' => [false],
]);
