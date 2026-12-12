<?php

declare(strict_types=1);

/**
 * Tests that a provider link finds the host entries carrying a WordPress post id
 * (wordpress-importer#8): in the named collection and site only, sorted by id.
 *
 * @command  php vendor/bin/pest tests/Integration/ProviderRelationshipHostEntriesTest.php
 */

use Statamic\Entries\Entry as ConcreteEntry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Save an entry carrying a WordPress post id.
 *
 * @param  string  $id  The entry id, also its slug
 * @param  string  $collection  The collection handle
 * @param  int  $postId  The WordPress post id
 * @param  string  $locale  The site
 */
function providerHostEntry(string $id, string $collection, int $postId, string $locale = 'default'): void
{
    $entry = EntryFacade::make();

    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->id($id);
    $entry->collection($collection);
    $entry->locale($locale);
    $entry->slug($id);
    $entry->data(['title' => $id, 'wordpress_post_id' => $postId]);
    $entry->save();
}

beforeEach(function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'second' => ['name' => 'Second', 'locale' => 'en_US', 'url' => '/second/'],
    ]);

    foreach (['clinical_expertise', 'clinical_locations'] as $handle) {
        $collection = CollectionFacade::make($handle);
        $collection->sites(['default', 'second']);
        $collection->save();
    }
});

it('finds the entries carrying a post in one collection and site, sorted by id', function (): void {
    providerHostEntry('exp-b', 'clinical_expertise', 20);
    providerHostEntry('exp-a', 'clinical_expertise', 20);
    providerHostEntry('exp-other-post', 'clinical_expertise', 21);
    providerHostEntry('loc-same-post', 'clinical_locations', 20);
    providerHostEntry('exp-other-site', 'clinical_expertise', 20, 'second');

    expect(ProviderRelationshipMapper::hostEntries('clinical_expertise', 'default', '20'))->toBe(['exp-a', 'exp-b']);
});

it('finds nothing for a post no entry carries', function (): void {
    providerHostEntry('exp-a', 'clinical_expertise', 20);

    expect(ProviderRelationshipMapper::hostEntries('clinical_expertise', 'default', '99'))->toBe([]);
});

it('resolves a link through the host entries by default', function (): void {
    providerHostEntry('exp-a', 'clinical_expertise', 20);

    expect((new ProviderRelationshipMapper)->map(['physician_expertise' => '20'], 'default')['data'])->toBe(['expertise' => ['exp-a']]);
});
