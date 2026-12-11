<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Console\Commands\ImportWordPress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\LocationEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\EntryCreator;

/**
 * Pins the three places `location` has to be registered for `--content-type=location` to reach its creator (wordpress-importer#7).
 *
 * Without the supported-type entry the command never offers the type, without the
 * collection mapping it has no destination, and without the dispatch the run throws
 * "Unsupported content type".
 *
 * @command  php vendor/bin/pest tests/Unit/LocationRegistrationTest.php
 */
it('lists location among the content types the command imports', function (): void {
    $supported = new ReflectionMethod(ImportWordPress::class, 'supportedContentTypes')->invoke(new ReflectionClass(ImportWordPress::class)->newInstanceWithoutConstructor());

    expect($supported)->toBeArray()->toContain('location');
});

it('maps location to the clinical_locations collection', function (): void {
    expect(ImportWordPress::getDefaultMappings()['location'] ?? null)->toBe([
        'type' => 'collection',
        'handle' => 'clinical_locations',
        'name' => 'Clinical Locations',
    ])->and(ImportWordPress::mapWordPressToStatamicHandle('location', 'collection'))->toBe('clinical_locations');
});

it('hands a location import to the location creator', function (): void {
    // `getCreator()` is private and `EntryCreator`'s constructor graph does not resolve
    // outside the host app; the `location` branch reads no property, so this is safe
    $entryCreator = new ReflectionClass(EntryCreator::class)->newInstanceWithoutConstructor();
    $getCreator = new ReflectionMethod(EntryCreator::class, 'getCreator');

    expect($getCreator->invoke($entryCreator, 'location'))->toBeInstanceOf(LocationEntryCreator::class);
});
