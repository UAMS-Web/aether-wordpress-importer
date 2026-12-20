<?php

declare(strict_types=1);

/**
 * Tests that `OnPublishLinkScan::withDisabled()` turns the host app's publish-time link
 * scan off for the work, puts the setting back afterwards, and leaves an application
 * without the setting alone (#1030).
 *
 * That the host still reads this setting is what `tests/Feature/ImportWordPressCommandTest.php`
 * checks, since the listener is the host's.
 *
 * @command  php vendor/bin/pest tests/Integration/OnPublishLinkScanTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\OnPublishLinkScan;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

it('turns the scan off for the work and puts the setting back after', function (mixed $configured): void {
    config(['link_health.on_publish' => ['enabled' => $configured, 'debounce_seconds' => 300]]);

    $during = OnPublishLinkScan::withDisabled(static fn (): mixed => config('link_health.on_publish'));

    expect($during)->toBe(['enabled' => false, 'debounce_seconds' => 300])
        ->and(config('link_health.on_publish'))->toBe(['enabled' => $configured, 'debounce_seconds' => 300]);
})->with(['on' => [true], 'off' => [false], 'null' => [null]]);

it('puts the setting back when the work throws', function (): void {
    config(['link_health.on_publish.enabled' => true]);

    expect(fn (): mixed => OnPublishLinkScan::withDisabled(
        static fn (): never => throw new RuntimeException('import blew up')
    ))->toThrow(RuntimeException::class, 'import blew up');

    expect(config('link_health.on_publish.enabled'))->toBeTrue();
});

it('adds no setting to an application that has none', function (): void {
    $during = OnPublishLinkScan::withDisabled(static fn (): bool => config()->has('link_health'));

    expect($during)->toBeFalse()
        ->and(config()->has('link_health'))->toBeFalse();
});
