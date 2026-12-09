<?php

declare(strict_types=1);

/**
 * Tests that a Find-a-Doc settings result with only an outcome reports nothing written,
 * left out or replaced (#71), which is what the outcomes that stop before a write return.
 *
 * @command  php vendor/bin/pest tests/Unit/FindADocSettingsResultTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\FindADocSettingsOutcome;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\FindADocSettingsResult;

it('reports no rows, no unresolved terms, no empty rules and no previous rows by default', function (): void {
    $result = new FindADocSettingsResult(FindADocSettingsOutcome::NoOptionsPage);

    expect($result->outcome)->toBe(FindADocSettingsOutcome::NoOptionsPage)
        ->and($result->rows)->toBe(0)
        ->and($result->unresolved)->toBe([])
        ->and($result->emptyRules)->toBe(0)
        ->and($result->previousRows)->toBe(0);
});
