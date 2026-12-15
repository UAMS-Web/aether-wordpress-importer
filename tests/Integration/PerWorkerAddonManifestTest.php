<?php

declare(strict_types=1);

use Statamic\Addons\Manifest;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

/**
 * Pins the per-worker add-on manifest (issue #840).
 *
 * Testbench gives each parallel worker its own `services.php` and `packages.php`,
 * but not Statamic's `addons.php`, so workers share one file unless the test base
 * sets `STATAMIC_ADDONS_CACHE` before the providers register. The suite passes
 * identically without the setting, so without this file the change would be
 * invisible to the gate.
 *
 * @command  php vendor/bin/pest tests/Integration/PerWorkerAddonManifestTest.php --parallel --processes=4
 */
it('names an add-on manifest per parallel worker', function (): void {
    // A worker token names its own file, and no token leaves Statamic's path alone
    expect(StatamicTestCase::addonsCachePath('2'))->toBe('bootstrap/cache/test_2_addons.php')
        ->and(StatamicTestCase::addonsCachePath(3))->toBe('bootstrap/cache/test_3_addons.php')
        ->and(StatamicTestCase::addonsCachePath(null))->toBeNull();
});

it("boots Statamic on this worker's own add-on manifest", function (): void {
    // Boot again from a clean variable, as the first test in a worker does
    unset($_SERVER['STATAMIC_ADDONS_CACHE']);
    $this->refreshApplication();

    // In a parallel run the worker's own file, and Statamic's usual one in a serial run
    $expected = StatamicTestCase::addonsCachePath($_SERVER['TEST_TOKEN'] ?? null) ?? 'bootstrap/cache/addons.php';

    expect(app(Manifest::class)->manifestPath)->toBe(app()->basePath($expected));
});
