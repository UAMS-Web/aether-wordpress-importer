<?php

declare(strict_types=1);

/**
 * Tests the guard `tests/Feature` uses to keep import tests off the network
 * (#882). The bases that use it run only in the host app; the guard itself
 * needs no more than the HTTP client, so it is tested here.
 *
 * @command  php vendor/bin/pest tests/Integration/StrayRequestGuardTest.php
 */

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\StrayRequestGuard;

uses(StatamicTestCase::class);

it('refuses a request no fake answers and records its URL', function (): void {
    Http::allowStrayRequests();
    $guard = new StrayRequestGuard;
    $guard->arm();

    expect(static fn () => Http::get('https://stray.test/a.jpg'))->toThrow(StrayRequestException::class)
        ->and($guard->takeRefused())->toBe(['https://stray.test/a.jpg'])
        ->and($guard->takeRefused())->toBe([]);
});

it('fails with each refused URL when something caught the refusals', function (): void {
    $guard = new StrayRequestGuard;
    $guard->arm();

    foreach (['https://stray.test/a.jpg', 'https://stray.test/a.jpg', 'https://stray.test/b.jpg'] as $url) {
        try {
            Http::get($url);
        } catch (Exception) {
            // An import logs a failed download and carries on
        }
    }

    expect(static fn () => $guard->failOnRefused())->toThrow(
        // Matched on the message: PHPUnit marks the failure's class internal
        'caught the refusal: https://stray.test/a.jpg, https://stray.test/b.jpg'
    );
});

it('passes a faked request through, a fake registered after it included', function (): void {
    $guard = new StrayRequestGuard;
    $guard->arm();
    Http::fake(['https://faked.test/*' => Http::response('answered')]);

    expect(Http::timeout(5)->get('https://faked.test/a.jpg')->body())->toBe('answered')
        ->and($guard->takeRefused())->toBe([]);

    $guard->failOnRefused();
});
