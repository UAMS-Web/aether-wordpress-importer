<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\UsPhoneNumber;

it('converts a U.S. number in any punctuation to E.164', function (string $value): void {
    expect(UsPhoneNumber::toE164($value))->toBe('+15016868000');
})->with([
    'dashes' => '501-686-8000',
    'parentheses' => '(501) 686-8000',
    'dots' => '501.686.8000',
    'bare digits' => '5016868000',
    'leading country code' => '1-501-686-8000',
    'E.164 already' => '+15016868000',
]);

it('refuses a value that is not ten digits, or eleven starting with 1', function (string $value): void {
    expect(UsPhoneNumber::toE164($value))->toBeNull();
})->with([
    'empty' => '',
    'nine digits' => '501-686-800',
    'eleven digits not starting with 1' => '2-501-686-8000',
    'twelve digits' => '1-501-686-80001',
    'an extension' => '501-686-8000 ext 12',
    'words' => 'example location_fax 1',
]);
