<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Console\Commands\ImportWordPress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ClinicalResourceEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\EntryCreator;

/**
 * Pins the three places `clinical-resource` has to be registered for `--content-type=clinical-resource` to reach its creator (wordpress-importer#5).
 *
 * Without the supported-type entry the command never offers the type, without the
 * collection mapping it has no destination, and without the dispatch the run throws
 * "Unsupported content type".
 *
 * @command  php vendor/bin/pest tests/Unit/ClinicalResourceRegistrationTest.php
 */
it('lists clinical-resource among the content types the command imports', function (): void {
    $supported = new ReflectionMethod(ImportWordPress::class, 'supportedContentTypes')->invoke(new ReflectionClass(ImportWordPress::class)->newInstanceWithoutConstructor());

    expect($supported)->toBeArray()->toContain('clinical-resource');
});

it('maps clinical-resource to the clinical_resources collection', function (): void {
    expect(ImportWordPress::getDefaultMappings()['clinical-resource'] ?? null)->toBe([
        'type' => 'collection',
        'handle' => 'clinical_resources',
        'name' => 'Clinical Resources',
    ])->and(ImportWordPress::mapWordPressToStatamicHandle('clinical-resource', 'collection'))->toBe('clinical_resources');
});

it('hands a clinical resource import to the clinical resource creator', function (): void {
    // `getCreator()` is private and `EntryCreator`'s constructor graph does not resolve
    // outside the host app; the `clinical-resource` branch reads no property, so this is safe
    $entryCreator = new ReflectionClass(EntryCreator::class)->newInstanceWithoutConstructor();
    $getCreator = new ReflectionMethod(EntryCreator::class, 'getCreator');

    expect($getCreator->invoke($entryCreator, 'clinical-resource'))->toBeInstanceOf(ClinicalResourceEntryCreator::class);
});
