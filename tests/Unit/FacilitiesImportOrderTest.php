<?php

declare(strict_types=1);

/**
 * Pins the facilities import ahead of the content types (wordpress-importer#7).
 *
 * A location links to its building's `points_of_interest` entry when it is imported, so the
 * building import has to have run first. The command's run sequence is exercised only
 * by the host-bound `ImportWordPressCommandTest`, so this reads the source to keep the
 * order visible to the standalone gate.
 *
 * @command  php vendor/bin/pest tests/Unit/FacilitiesImportOrderTest.php
 */
it('imports the parking and building facilities before the content-type loop', function (): void {
    $source = file_get_contents(dirname(__DIR__, 2).'/src/Console/Commands/ImportWordPress.php');

    expect($source)->toBeString();

    $source = (string) $source;
    $parking = strpos($source, '$parking = $this->importParkingFacilities($site,');
    $buildings = strpos($source, '$this->importBuildingFacilities($site,');
    $loop = strpos($source, 'foreach ($supportedContentTypes as $unused) {');

    expect($parking)->toBeInt()
        ->and($buildings)->toBeInt()
        ->and($loop)->toBeInt()
        ->and(substr_count($source, '->importParkingFacilities('))->toBe(1)
        ->and(substr_count($source, '->importBuildingFacilities('))->toBe(1)
        ->and($parking < $buildings && $buildings < $loop)->toBeTrue();
});
