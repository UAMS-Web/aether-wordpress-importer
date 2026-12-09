<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\ParkingFacilityResult;

/**
 * What a parking import with nothing to report answers (#56).
 *
 * Base class: bare `TestCase` (`tests/Unit`). The result is a value object.
 *
 * @command  php vendor/bin/pest tests/Unit/ParkingFacilityResultTest.php
 */
it('reports nothing written, skipped or failed by default', function (): void {
    $result = new ParkingFacilityResult;

    expect([
        $result->collectionMissing,
        $result->created,
        $result->updated,
        $result->unchanged,
        $result->sentinels,
        $result->unmatchedRegions,
        $result->photos,
        $result->failed,
    ])->toBe([false, 0, 0, 0, 0, [], [], []]);
});
