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

use Statamic\Contracts\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\LocationEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * An entry, saved unless asked otherwise.
 *
 * @param  string  $id  The entry id
 * @param  string  $slug  The slug
 * @param  array<string, mixed>  $data  The entry's data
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

beforeEach(function (): void {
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
    'an older import on the blog\'s location route' => [['original_wordpress_url' => 'https://example.test/location/annex/'], 'example.test', true],
    'an older import on another route' => [['original_wordpress_url' => 'https://example.test/news/annex/'], 'example.test', false],
    'an older import on another host' => [['original_wordpress_url' => 'https://other.test/location/annex/'], 'example.test', false],
]);
