<?php

declare(strict_types=1);

/**
 * Tests the pure helpers of the location creator (wordpress-importer#7): the key a WordPress
 * URL is compared by, so two blogs of one host stay apart.
 *
 * @command  php vendor/bin/pest tests/Unit/LocationEntryCreatorHelpersTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\LocationEntryCreator;

/**
 * Call one of the creator's private static helpers.
 *
 * @param  string  $method  The helper
 * @param  mixed  ...$arguments  Its arguments
 */
function locationHelper(string $method, mixed ...$arguments): mixed
{
    return new ReflectionMethod(LocationEntryCreator::class, $method)->invoke(null, ...$arguments);
}

it('keys a WordPress URL by its host, port and path', function (string $url, ?string $key): void {
    expect(locationHelper('sourceUrlKey', $url))->toBe($key);
})->with([
    'a blog path' => ['https://Example.TEST/clinic/location/main/', 'example.test/clinic/location/main'],
    'a port' => ['https://example.test:8443/location/main', 'example.test:8443/location/main'],
    'no path' => ['https://example.test', 'example.test'],
    'no host' => ['/location/main/', null],
    'unparsable' => ['http:///location', null],
]);
