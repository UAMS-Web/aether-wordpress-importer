<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Console\Commands\ImportWordPress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\TreatmentEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\EntryCreator;

/**
 * Pins the three places `treatment` has to be registered for `--content-type=treatment` to reach its creator (wordpress-importer#4).
 *
 * Without the supported-type entry the command never offers the type, without the
 * collection mapping it has no destination, and without the dispatch the run throws
 * "Unsupported content type".
 *
 * @command  php vendor/bin/pest tests/Unit/TreatmentRegistrationTest.php
 */
it('lists treatment among the content types the command imports', function (): void {
    $supported = new ReflectionMethod(ImportWordPress::class, 'supportedContentTypes')->invoke(new ReflectionClass(ImportWordPress::class)->newInstanceWithoutConstructor());

    expect($supported)->toBeArray()->toContain('treatment');
});

it('maps treatment to the clinical services collection', function (): void {
    expect(ImportWordPress::getDefaultMappings()['treatment'] ?? null)->toBe([
        'type' => 'collection',
        'handle' => 'clinical_services',
        'name' => 'Clinical Services',
    ])->and(ImportWordPress::mapWordPressToStatamicHandle('treatment', 'collection'))->toBe('clinical_services');
});

it('hands a treatment import to the treatment creator', function (): void {
    // `getCreator()` is private and `EntryCreator`'s constructor graph does not resolve
    // outside the host app; the `treatment` branch reads no property, so this is safe
    $entryCreator = new ReflectionClass(EntryCreator::class)->newInstanceWithoutConstructor();
    $getCreator = new ReflectionMethod(EntryCreator::class, 'getCreator');

    expect($getCreator->invoke($entryCreator, 'treatment'))->toBeInstanceOf(TreatmentEntryCreator::class);
});
