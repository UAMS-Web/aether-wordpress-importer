<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Statamic\Facades\Blueprint;
use Statamic\Fields\Fields;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryReference;
use UAMSWeb\Aether\WordPressImporter\Tests\Feature\HostTestCase;

/**
 * The host's Link field accepts the query and fragment an import stores after an entry (#1288).
 *
 * The rule belongs to the host's `aether-fieldtypes`, which this package does not require. The Control
 * Panel saves an entry only when its fields pass this validation.
 *
 * @command  php artisan test vendor/uams-web/aether-wordpress-importer/tests/Feature/ButtonEndingValidationTest.php
 */
uses(HostTestCase::class);

it('passes the validation of the Control Panel with the ending an import stores', function (string $ending, string $stored): void {
    $value = EntryReference::inLinkField('clinic', $ending);

    expect($value)->toBe('entry::clinic'.$stored)
        ->and(buttonEndingErrors($value))->toBe([]);

    // The host refuses the same ending as WordPress wrote it
    if ($stored !== $ending) {
        expect(buttonEndingErrors('entry::clinic'.$ending))->not->toBe([]);
    }
})->with([
    'a query and a fragment' => ['?a=1#map', '?a=1#map'],
    'a space' => ['?q=a b#c d', '?q=a%20b#c%20d'],
    'brackets, braces, a pipe, a backslash, a caret and a backtick' => ['#<a>{b}|\\^`', '#%3Ca%3E%7Bb%7D%7C%5C%5E%60'],
    'a lone percent sign' => ['?a=5%&b=1', '?a=5%25&b=1'],
    'a second number sign' => ['#a#b', '#a%23b'],
]);

/**
 * The errors the Control Panel shows for a button.
 *
 * @param  ?string  $value  The value of its Link field
 * @return array<array-key, mixed> The errors, by field
 */
function buttonEndingErrors(?string $value): array
{
    $fields = Blueprint::makeFromFields(['button' => ['type' => 'link']])->fields()->addValues(['button' => $value]);
    \assert($fields instanceof Fields);

    try {
        $fields->validate();
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    return [];
}
