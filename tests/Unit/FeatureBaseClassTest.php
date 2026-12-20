<?php

declare(strict_types=1);

/**
 * Tests that every `tests/Feature` file runs on a base that refuses stray
 * requests (#882). Those files run only in the host app, so a file bound to
 * the host's own `Tests\TestCase` would reach the network with nothing in this
 * package's suites to say so.
 *
 * @command  php vendor/bin/pest tests/Unit/FeatureBaseClassTest.php
 */
it('binds every Feature file to a base that refuses stray requests', function (): void {
    $files = glob(__DIR__.'/../Feature/*Test.php');
    $files = $files === false ? [] : $files;
    $unguarded = [];

    foreach ($files as $file) {
        // Reads the other files' source and boots no app, so it has no HTTP client to guard
        if (basename($file) === 'ProviderCaseCountGuardTest.php') {
            continue;
        }

        // The first class passed to `uses()` is the base
        if (preg_match('/^uses\((HostTestCase|WordPressImportTestCase)::class/m', (string) file_get_contents($file)) !== 1) {
            $unguarded[] = basename($file);
        }
    }

    expect($files)->not->toBeEmpty()
        ->and($unguarded)->toBe([])
        ->and((string) file_get_contents(__DIR__.'/../Feature/WordPressImportTestCase.php'))
        ->toContain('class WordPressImportTestCase extends HostTestCase');
});
