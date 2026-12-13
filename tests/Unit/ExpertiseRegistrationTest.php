<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Console\Commands\ImportWordPress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ExpertiseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\EntryCreator;

/**
 * Pins the three places `expertise` has to be registered for `--content-type=expertise` to reach its creator (wordpress-importer#6).
 *
 * Without the supported-type entry the command never offers the type, without the
 * collection mapping it has no destination, and without the dispatch the run throws
 * "Unsupported content type".
 *
 * @command  php vendor/bin/pest tests/Unit/ExpertiseRegistrationTest.php
 */
it('lists expertise among the content types the command imports', function (): void {
    $supported = new ReflectionMethod(ImportWordPress::class, 'supportedContentTypes')->invoke(new ReflectionClass(ImportWordPress::class)->newInstanceWithoutConstructor());

    expect($supported)->toBeArray()->toContain('expertise');
});

it('maps expertise to the clinical_expertise collection', function (): void {
    expect(ImportWordPress::getDefaultMappings()['expertise'] ?? null)->toBe([
        'type' => 'collection',
        'handle' => 'clinical_expertise',
        'name' => 'Clinical Expertise',
    ])->and(ImportWordPress::mapWordPressToStatamicHandle('expertise', 'collection'))->toBe('clinical_expertise');
});

it('hands an expertise import to the expertise creator', function (): void {
    // `getCreator()` is private and `EntryCreator`'s constructor graph does not resolve
    // outside the host app; the `expertise` branch reads no property, so this is safe
    $entryCreator = new ReflectionClass(EntryCreator::class)->newInstanceWithoutConstructor();
    $getCreator = new ReflectionMethod(EntryCreator::class, 'getCreator');

    expect($getCreator->invoke($entryCreator, 'expertise'))->toBeInstanceOf(ExpertiseEntryCreator::class);
});
