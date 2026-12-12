<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Console\Commands\ImportWordPress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ProviderEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\EntryCreator;

/**
 * Pins the three places `provider` has to be registered for `--content-type=provider` to reach its creator (wordpress-importer#8).
 *
 * Without the supported-type entry the command never offers the type, without the
 * collection mapping it has no destination, and without the dispatch the run throws
 * "Unsupported content type".
 *
 * @command  php vendor/bin/pest tests/Unit/ProviderRegistrationTest.php
 */
it('lists provider among the content types the command imports', function (): void {
    $supported = new ReflectionMethod(ImportWordPress::class, 'supportedContentTypes')->invoke(new ReflectionClass(ImportWordPress::class)->newInstanceWithoutConstructor());

    expect($supported)->toBeArray()->toContain('provider');
});

it('maps provider to the people collection, not the retired providers one', function (): void {
    expect(ImportWordPress::getDefaultMappings()['provider'] ?? null)->toBe([
        'type' => 'collection',
        'handle' => 'people',
        'name' => 'People',
    ])->and(ImportWordPress::mapWordPressToStatamicHandle('provider', 'collection'))->toBe('people');
});

it('hands a provider import to the provider creator', function (): void {
    // `getCreator()` is private and `EntryCreator`'s constructor graph does not resolve
    // outside the host app; the `provider` branch reads no property, so this is safe
    $entryCreator = new ReflectionClass(EntryCreator::class)->newInstanceWithoutConstructor();
    $getCreator = new ReflectionMethod(EntryCreator::class, 'getCreator');

    expect($getCreator->invoke($entryCreator, 'provider'))->toBeInstanceOf(ProviderEntryCreator::class);
});
