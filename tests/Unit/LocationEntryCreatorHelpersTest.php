<?php

declare(strict_types=1);

/**
 * Tests the pure helpers of the location creator (wordpress-importer#7): which mode a saved
 * temporary-change set of special hours is in, so a rerun knows which sets WordPress still
 * owns, and the key a WordPress URL is compared by, so two blogs of one host stay apart.
 *
 * @command  php vendor/bin/pest tests/Unit/LocationEntryCreatorHelpersTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\LocationEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationSpecialHoursMapper;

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

it('reads the mode of a set of special hours', function (mixed $row, string $mode): void {
    $row = $row instanceof Closure ? $row() : $row;

    expect(locationHelper('specialHoursMode', $row))->toBe($mode);
})->with([
    'not a set' => ['none', ''],
    'a holiday set' => [['type' => 'holiday', 'rules' => []], ''],
    'a set with no type' => [['rules' => []], ''],
    // Built when the case runs, so the other cases still load where the mapper does not exist
    'the WordPress telemedicine set' => [fn (): array => ['type' => 'temporary_change', 'id' => LocationSpecialHoursMapper::TELEMEDICINE_SET_ID, 'rules' => []], 'wordpress_telemedicine'],
    'a telemedicine note with no hours' => [['type' => 'temporary_change', 'rules' => [], 'telemedicine_note_only' => true], 'telemedicine'],
    'no hours and no note' => [['type' => 'temporary_change', 'rules' => []], 'in_person'],
    'no rules at all' => [['type' => 'temporary_change'], 'in_person'],
    'rules that are not a list' => [['type' => 'temporary_change', 'rules' => 'none'], 'in_person'],
    'in-person hours beside a telemedicine note' => [['type' => 'temporary_change', 'rules' => [['service_mode' => 'in_person']], 'telemedicine_note_only' => true], 'in_person'],
    'telemedicine hours' => [['type' => 'temporary_change', 'rules' => [['service_mode' => 'telemedicine'], ['service_mode' => 'telemedicine']]], 'telemedicine'],
    'telemedicine hours keyed from 3' => [['type' => 'temporary_change', 'rules' => [3 => ['service_mode' => 'telemedicine']]], 'telemedicine'],
    'two in-person rules' => [['type' => 'temporary_change', 'rules' => [['service_mode' => 'in_person'], []]], 'in_person'],
    'mixed hours' => [['type' => 'temporary_change', 'rules' => [['service_mode' => 'in_person'], ['service_mode' => 'telemedicine']]], ''],
]);

it('keys a WordPress URL by its host, port and path', function (string $url, ?string $key): void {
    expect(locationHelper('sourceUrlKey', $url))->toBe($key);
})->with([
    'a blog path' => ['https://Example.TEST/clinic/location/main/', 'example.test/clinic/location/main'],
    'a port' => ['https://example.test:8443/location/main', 'example.test:8443/location/main'],
    'no path' => ['https://example.test', 'example.test'],
    'no host' => ['/location/main/', null],
    'unparsable' => ['http:///location', null],
]);
