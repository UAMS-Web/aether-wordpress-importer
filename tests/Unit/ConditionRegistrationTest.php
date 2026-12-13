<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Console\Commands\ImportWordPress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ConditionEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\EntryCreator;

/**
 * Pins the three places `condition` has to be registered for `--content-type=condition` to reach its creator (wordpress-importer#3).
 *
 * Without the supported-type entry the command never offers the type, without the
 * collection mapping it has no destination, and without the dispatch the run throws
 * "Unsupported content type".
 *
 * @command  php vendor/bin/pest tests/Unit/ConditionRegistrationTest.php
 */
it('lists condition among the content types the command imports', function (): void {
    $supported = new ReflectionMethod(ImportWordPress::class, 'supportedContentTypes')->invoke(new ReflectionClass(ImportWordPress::class)->newInstanceWithoutConstructor());

    expect($supported)->toBeArray()->toContain('condition');
});

it('maps condition to the clinical_conditions collection', function (): void {
    expect(ImportWordPress::getDefaultMappings()['condition'] ?? null)->toBe([
        'type' => 'collection',
        'handle' => 'clinical_conditions',
        'name' => 'Clinical Conditions',
    ])->and(ImportWordPress::mapWordPressToStatamicHandle('condition', 'collection'))->toBe('clinical_conditions');
});

it('hands a condition import to the condition creator', function (): void {
    // `getCreator()` is private and `EntryCreator`'s constructor graph does not resolve
    // outside the host app; the `condition` branch reads no property, so this is safe
    $entryCreator = new ReflectionClass(EntryCreator::class)->newInstanceWithoutConstructor();
    $getCreator = new ReflectionMethod(EntryCreator::class, 'getCreator');

    expect($getCreator->invoke($entryCreator, 'condition'))->toBeInstanceOf(ConditionEntryCreator::class);
});
