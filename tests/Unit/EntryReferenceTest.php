<?php

declare(strict_types=1);

/**
 * The form an entry link takes in a Link field (#1284).
 *
 * @command  php vendor/bin/pest tests/Unit/EntryReferenceTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryReference;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::setWordPressPageLink('https://example.com/page/');
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearWordPressPageLink();
});

it('names the Link fields', function (int|string $handle, bool $linkField): void {
    expect(EntryReference::isLinkField($handle))->toBe($linkField);
})->with([
    ['button_url', true],
    ['more_button_url', true],
    ['url', true],
    ['logo_link', true],
    ['external_website_url', false],
    ['original_wordpress_url', false],
    ['href', false],
    [0, false],
]);

it('gives a Link field an entry link it can resolve, and any other value as it is', function (string $converted, string $expected): void {
    expect(EntryReference::forLinkField($converted, 'https://example.com/clinic/'))->toBe($expected)
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
})->with([
    'an entry link' => ['statamic://entry::clinic', 'entry::clinic'],
    'an address' => ['https://example.com/a/?b#c', 'https://example.com/a/?b#c'],
    'a file' => ['https://statamic.test/files/a.pdf', 'https://statamic.test/files/a.pdf'],
    'nothing' => ['', ''],
]);
