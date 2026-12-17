<?php

declare(strict_types=1);

/**
 * Tests how the location creator finds the entry a WordPress location was imported to
 * (wordpress-importer#7): by post id or by URL, within one collection and site, skipping
 * explicit copies, refusing two originals, and telling two WordPress blogs apart.
 *
 * Base class: `StatamicTestCase` (`tests/Integration`): the lookup queries saved entries.
 *
 * @command  php vendor/bin/pest tests/Integration/LocationEntryCreatorLookupTest.php
 */

use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\DeferredClinicalResourceLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\LocationEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationSpecialHoursMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * An entry, saved unless asked otherwise.
 *
 * @param  string  $id  The entry id
 * @param  string  $slug  The slug
 * @param  array<array-key, mixed>  $data  The entry's data
 * @param  string  $collection  The collection
 * @param  string  $site  The site
 * @param  bool  $save  Whether to save it
 */
function locationLookupEntry(string $id, string $slug, array $data, string $collection = 'clinical_locations', string $site = 'default', bool $save = true): Entry
{
    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $entry->id($id);
    $entry->collection($collection);
    $entry->locale($site);
    $entry->slug($slug);
    $entry->data($data);

    if ($save) {
        $entry->save();
    }

    return $entry;
}

/**
 * Find the location a WordPress post was imported to.
 *
 * @param  ?int  $postId  The WordPress post id
 * @param  string  $link  The WordPress URL
 * @param  ?string  $sourceSite  The WordPress blog
 */
function locationLookupFind(?int $postId, string $link = '', ?string $sourceSite = 'example.test'): ?Entry
{
    $found = new ReflectionMethod(LocationEntryCreator::class, 'findExistingLocation')
        ->invoke(new LocationEntryCreator, 'clinical_locations', 'default', $postId, $sourceSite, $link);

    return $found instanceof Entry || $found === null ? $found : throw new RuntimeException('Not an entry.');
}

/**
 * Whether an entry is the original import of a location on a WordPress blog.
 *
 * @param  Entry  $entry  The entry
 * @param  ?string  $sourceSite  The WordPress blog
 * @param  string  $link  The WordPress URL
 */
function locationLookupIsOriginal(Entry $entry, ?string $sourceSite, string $link = 'https://example.test/location/main-clinic/'): bool
{
    return new ReflectionMethod(LocationEntryCreator::class, 'isOriginalFromSource')->invoke(null, $entry, $sourceSite, $link) === true;
}

/**
 * Resolve the requested parents a partial export left out.
 *
 * @param  array<int|string, mixed>  $pageData  The rows the run collected
 * @param  ?string  $sourceSite  The WordPress blog
 * @return array{pageData: mixed, output: string} The rows afterwards, and what the run printed
 */
function locationLookupResolveParents(array $pageData, ?string $sourceSite = 'example.test'): array
{
    $creator = new LocationEntryCreator;
    $property = new ReflectionProperty(LocationEntryCreator::class, 'pageData');
    $property->setValue($creator, $pageData);

    $output = new BufferedOutput;

    new ReflectionMethod(LocationEntryCreator::class, 'resolveParentsOutsideExport')
        ->invoke($creator, 'clinical_locations', 'default', $sourceSite, $output);

    return ['pageData' => $property->getValue($creator), 'output' => $output->fetch()];
}

/**
 * Merge a rerun's values over a saved location's fields.
 *
 * @param  array<array-key, mixed>  $saved  The saved fields
 * @param  array<int|string, mixed>  $incoming  The rerun's values
 * @param  bool  $disabled  Whether WordPress turned the telemedicine service off
 * @param  bool  $canceled  Whether WordPress turned the telemedicine notice off
 * @return mixed The merged fields
 */
function locationLookupMerge(array $saved, array $incoming, bool $disabled = false, bool $canceled = false): mixed
{
    return new ReflectionMethod(LocationEntryCreator::class, 'mergeLocationUpdate')
        ->invoke(new LocationEntryCreator, locationLookupEntry('main', 'main-clinic', $saved, save: false), $incoming, $disabled, $canceled);
}

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();

    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'other' => ['name' => 'Other', 'locale' => 'en_US', 'url' => '/other/'],
    ]);

    foreach (['clinical_locations', 'facilities'] as $handle) {
        $collection = CollectionFacade::make($handle);
        $collection->sites(['default', 'other']);
        $collection->save();
    }
});

it('finds nothing for a location with no post id and no URL', function (): void {
    locationLookupEntry('main', 'main-clinic', ['wordpress_post_id' => 12, 'wordpress_source_site' => 'example.test', 'original_wordpress_url' => '']);

    expect(locationLookupFind(null))->toBeNull();
});

it('finds the location by post id in its own collection and site', function (): void {
    locationLookupEntry('main', 'main-clinic', ['wordpress_post_id' => 12, 'wordpress_source_site' => 'example.test']);
    locationLookupEntry('facility', 'main-clinic', ['wordpress_post_id' => 12, 'wordpress_source_site' => 'example.test'], 'facilities');
    locationLookupEntry('elsewhere', 'main-clinic', ['wordpress_post_id' => 12, 'wordpress_source_site' => 'example.test'], 'clinical_locations', 'other');

    expect(locationLookupFind(12)?->id())->toBe('main');
});

it('finds the location by URL when there is no post id', function (): void {
    locationLookupEntry('main', 'main-clinic', ['original_wordpress_url' => 'https://example.test/location/main-clinic/']);
    locationLookupEntry('annex', 'annex', ['original_wordpress_url' => 'https://example.test/location/annex/']);

    expect(locationLookupFind(null, 'https://example.test/location/main-clinic/')?->id())->toBe('main');
});

it('skips an explicit copy to find the original', function (): void {
    locationLookupEntry('a-copy', 'main-clinic_copy-1', ['wordpress_post_id' => 12, 'wordpress_source_site' => 'example.test']);
    locationLookupEntry('b-original', 'main-clinic', ['wordpress_post_id' => 12, 'wordpress_source_site' => 'example.test']);

    expect(locationLookupFind(12)?->id())->toBe('b-original');
});

it('refuses two originals of one location', function (): void {
    locationLookupEntry('first', 'main-clinic', ['wordpress_post_id' => 12, 'wordpress_source_site' => 'example.test']);
    locationLookupEntry('second', 'main-clinic-2', ['wordpress_post_id' => 12, 'wordpress_source_site' => 'example.test']);

    locationLookupFind(12, 'https://example.test/location/main-clinic/');
})->throws(RuntimeException::class, "More than one location in 'clinical_locations' on site 'default' matches 'https://example.test/location/main-clinic/'.");

it('tells whether an entry is the original import from a WordPress blog', function (array $data, ?string $sourceSite, bool $original, string $slug = 'main-clinic'): void {
    expect(locationLookupIsOriginal(locationLookupEntry('main', $slug, $data, save: false), $sourceSite))->toBe($original);
})->with([
    'an explicit copy' => [['wordpress_source_site' => 'example.test'], 'example.test', false, 'main-clinic_copy-2'],
    'the same blog' => [['wordpress_source_site' => 'example.test'], 'example.test', true],
    'another blog' => [['wordpress_source_site' => 'other.test'], 'example.test', false],
    'no blog to compare, the same URL' => [['wordpress_source_site' => 'other.test', 'original_wordpress_url' => 'https://example.test/location/main-clinic/'], null, true],
    'no blog to compare, another URL' => [['original_wordpress_url' => 'https://example.test/location/annex/'], null, false],
    'no saved URL' => [[], 'example.test', false],
    'a blank saved URL' => [['original_wordpress_url' => ''], 'example.test', false],
    "an older import on the blog's location route" => [['original_wordpress_url' => 'https://example.test/location/annex/'], 'example.test', true],
    'an older import on another route' => [['original_wordpress_url' => 'https://example.test/news/annex/'], 'example.test', false],
    'an older import on another host' => [['original_wordpress_url' => 'https://other.test/location/annex/'], 'example.test', false],
]);

it('links a requested parent outside the export to its saved location, and reports one it cannot find', function (): void {
    locationLookupEntry('parent-12', 'main-clinic', ['wordpress_post_id' => 12, 'wordpress_source_site' => 'example.test']);
    locationLookupEntry('parent-13', 'annex', ['wordpress_post_id' => 13, 'wordpress_source_site' => 'example.test']);

    $result = locationLookupResolveParents([
        '1' => 'not a row',
        '2' => ['parent' => ''],
        '3' => ['parent' => '0'],
        '4' => ['parent' => '9'],
        '5' => ['parent' => 'abc'],
        '6' => ['parent' => 12],
        '7' => ['parent' => '12', 'title' => 'First'],
        '8' => ['parent' => '13'],
        '9' => ['parent' => '12'],
        '10' => ['parent' => '77', 'title' => 'Lost'],
        '11' => ['parent' => '78'],
    ]);

    expect($result['pageData'])->toBe([
        '1' => 'not a row',
        '2' => ['parent' => ''],
        '3' => ['parent' => '0'],
        '4' => ['parent' => '9'],
        '5' => ['parent' => 'abc'],
        '6' => ['parent' => 12],
        '7' => ['parent' => '12', 'title' => 'First', 'requested_parent_entry' => 'parent-12'],
        '8' => ['parent' => '13', 'requested_parent_entry' => 'parent-13'],
        '9' => ['parent' => '12', 'requested_parent_entry' => 'parent-12'],
        '10' => ['parent' => '', 'title' => 'Lost'],
        '11' => ['parent' => ''],
    ])->and(ImportWarningManager::getWarnings('content', 'location_values_not_imported'))->toBe([
        ['site' => 'default', 'post_id' => '10', 'title' => 'Lost', 'detail' => 'location parent 77: no matching location from this WordPress site'],
        ['site' => 'default', 'post_id' => '11', 'title' => '', 'detail' => 'location parent 78: no matching location from this WordPress site'],
    ])->and($result['output'])->toContain("Location 10 'Lost': location parent 77: no matching location from this WordPress site; keeping the saved parent when available.");
});

it('looks up no parent when the export names no WordPress blog', function (): void {
    locationLookupEntry('parent-12', 'main-clinic', ['wordpress_post_id' => 12, 'wordpress_source_site' => 'example.test']);

    expect(locationLookupResolveParents(['7' => ['parent' => '12']], null)['pageData'])->toBe(['7' => ['parent' => '']]);
});

it('applies populated rerun values, keeps saved values for blank ones, and clears an explicit none', function (): void {
    $merged = locationLookupMerge(
        ['phone' => '1', 'fax' => '2', 'email' => '3', 'list' => ['a'], 'facility' => 'f', 'kept' => 'k'],
        ['phone' => '9', 'fax' => '', 'email' => '  ', 'list' => [], 'facility' => null, 'count' => 0, 'new' => 'n'],
    );

    expect($merged)->toBe(['phone' => '9', 'fax' => '2', 'email' => '3', 'list' => ['a'], 'kept' => 'k', 'count' => 0, 'new' => 'n']);
});

it('replaces only the description sections of each incoming type, in their saved place', function (): void {
    $merged = locationLookupMerge(
        ['description_sections' => [['type' => 'a', 'n' => 1], 'loose', ['type' => '', 'n' => 2], ['type' => 'b', 'n' => 3]]],
        ['description_sections' => [['type' => 'b', 'n' => 4], ['n' => 5]]],
    );

    expect($merged)->toBe(['description_sections' => [['type' => 'a', 'n' => 1], ['n' => 5], ['type' => 'b', 'n' => 4]]]);
});

it('drops the telemedicine weekly hours when WordPress turned the service off', function (array $incoming, array $hours): void {
    $telemedicine = ['service_mode' => 'telemedicine', 'n' => 0];
    $merged = locationLookupMerge(['regular_hours' => [$telemedicine, ['service_mode' => 'in_person', 'n' => 1]]], $incoming, disabled: true);

    expect($merged)->toBe(['regular_hours' => $hours]);
})->with([
    'with new in-person hours' => [['regular_hours' => [['service_mode' => 'in_person', 'n' => 2]]], [['service_mode' => 'in_person', 'n' => 2]]],
    'with no new hours' => [[], [['service_mode' => 'in_person', 'n' => 1]]],
]);

it('drops the WordPress telemedicine notice when WordPress canceled it', function (): void {
    $notice = ['type' => 'temporary_change', 'id' => LocationSpecialHoursMapper::TELEMEDICINE_SET_ID, 'rules' => []];
    $holiday = ['type' => 'holiday', 'n' => 1];
    $change = ['type' => 'temporary_change', 'rules' => [['service_mode' => 'in_person']], 'n' => 2];

    $merged = locationLookupMerge(['special_hours' => [$notice, $holiday]], ['special_hours' => [$change]], canceled: true);

    expect($merged)->toBe(['special_hours' => [$holiday, $change]]);
});

it('adds the saved links after the new ones, reading the new ones as a list of ids', function (): void {
    $merged = locationLookupMerge(
        ['conditions' => ['kept', 'added']],
        ['conditions' => [3 => 'new', 4 => 7, 5 => 'added']]
    );

    expect($merged)->toBe(['conditions' => ['new', 'added', 'kept']]);
});

it('keeps a saved link whose id only reads as the same number as a new one', function (): void {
    expect(DeferredClinicalResourceLinks::withSavedLinks(['10'], ['1e1', '10', 7]))->toBe(['10', '1e1']);
});
