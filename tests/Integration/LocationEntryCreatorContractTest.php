<?php

declare(strict_types=1);

/**
 * Tests the location creator's answers to the import command's creator contract:
 * locations carry no ShowPeople shortcodes and record no post categories (#707).
 *
 * @command  php vendor/bin/pest tests/Integration/LocationEntryCreatorContractTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\LocationEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

it('uses no ShowPeople functionality and records no categories', function (): void {
    $creator = new LocationEntryCreator;

    expect($creator->hasShowPeople())->toBeFalse()
        ->and($creator->getPostCategories())->toBe([]);
});
