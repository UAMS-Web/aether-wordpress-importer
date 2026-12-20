<?php

declare(strict_types=1);

/**
 * Tests that the `tests/Feature` bases refuse a request no `Http::fake()`
 * answers, and fail a test whose refusal was caught (#882).
 *
 * `WordPressImportTestCase` extends `HostTestCase`, so this file runs on the
 * further of the two and covers both.
 *
 * @command  php artisan test vendor/uams-web/aether-wordpress-importer/tests/Feature/StrayRequestRefusalTest.php
 */

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use UAMSWeb\Aether\WordPressImporter\Tests\Feature\WordPressImportTestCase;

uses(WordPressImportTestCase::class);

it('refuses a request that no fake answers', function (): void {
    expect(static fn () => Http::get('https://stray.test/file.jpg'))->toThrow(StrayRequestException::class)
        // Taken here, so the check after the test does not fail this one for the refusal it expects
        ->and($this->strayRequests->takeRefused())->toBe(['https://stray.test/file.jpg']);
});

it('fails the test when the code under test catches the refusal', function (): void {
    try {
        Http::get('https://stray.test/file.jpg');
    } catch (Exception) {
        // An import logs a failed download and carries on
    }

    // Matched on the message: PHPUnit marks the failure's class internal
    expect(fn () => $this->assertPostConditions())
        ->toThrow('caught the refusal: https://stray.test/file.jpg');
});
