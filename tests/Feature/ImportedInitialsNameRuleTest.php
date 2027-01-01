<?php

declare(strict_types=1);

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Validator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderFieldMapper;
use UAMSWeb\Aether\WordPressImporter\Tests\Feature\HostTestCase;

/**
 * The host's `name` rule accepts the initials the import stores (#1387).
 *
 * @command  php artisan test vendor/uams-web/aether-wordpress-importer/tests/Feature/ImportedInitialsNameRuleTest.php
 */
uses(HostTestCase::class);

it("stores initials in a form the host's name rule accepts", function (string $part): void {
    // The rule is the host's, so its class is named by a string
    $rule = app('App\Rules\Name');
    \assert($rule instanceof ValidationRule);
    $passes = static fn (mixed $name): bool => Validator::make(['name' => $name], ['name' => $rule])->passes();

    $mapped = (new ProviderFieldMapper)->map(['physician_middle_name' => $part, 'physician_last_name' => 'McCoy']);

    // Refused as WordPress has it, and accepted as stored
    expect($passes($part))->toBeFalse()
        ->and($passes(data_get($mapped['data'], 'person_name.middle_name.text')))->toBeTrue();
})->with(['L.', 'É.', 'A. B.', 'J.R.', 'A. B. C.']);
