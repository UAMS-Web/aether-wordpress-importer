<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\BuildingFacilityResult;

/**
 * What a building import with nothing to report answers (#55).
 *
 * Base class: bare `TestCase` (`tests/Unit`). The result is a value object.
 *
 * @command  php vendor/bin/pest tests/Unit/BuildingFacilityResultTest.php
 */
it('reports nothing written, skipped, failed or placed by default', function (): void {
    $result = new BuildingFacilityResult(collectionMissing: true);

    expect([
        $result->created,
        $result->updated,
        $result->unchanged,
        $result->sentinels,
        $result->unmatchedRegions,
        $result->unmatchedSubtypes,
        $result->unlinkedParking,
        $result->photos,
        $result->brandOrganizations,
        $result->failed,
        $result->treeSaved,
        $result->treeCycles,
        $result->unplacedParents,
        $result->treeError,
    ])->toBe([0, 0, 0, 0, [], [], [], [], [], [], false, [], [], null]);
});
