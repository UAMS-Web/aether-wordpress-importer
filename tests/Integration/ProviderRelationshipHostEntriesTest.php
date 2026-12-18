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
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

afterEach(function (): void {
    ProcessingContext::clearSourceSite();
});

/**
 * Save an entry carrying a WordPress post id.
 *
 * @param  string  $id  The entry id, also its slug
 * @param  string  $collection  The collection handle
 * @param  int  $postId  The WordPress post id
 * @param  string  $locale  The site
 * @param  string  $type  The type `wordpress_source` carries
 * @param  bool  $bareKeyOnly  Whether to store only the bare `wordpress_post_id`, as an entry written before #928 does
 * @param  string  $sourceSite  The source site key `wordpress_source` carries
 */
function providerHostEntry(string $id, string $collection, int $postId, string $locale = 'default', string $type = 'post', bool $bareKeyOnly = false, string $sourceSite = 'uamshealth.com'): void
{
    $entry = EntryFacade::make();

    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->id($id);
    $entry->collection($collection);
    $entry->locale($locale);
    $entry->slug($id);
    $entry->data($bareKeyOnly
        ? ['title' => $id, 'wordpress_post_id' => $postId]
        : ['title' => $id, 'wordpress_source' => ['site' => $sourceSite, 'id' => $postId, 'type' => $type]]);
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

it('finds an entry that carries only the new key, and no entry that carries only the bare one', function (): void {
    providerHostEntry('exp-new', 'clinical_expertise', 20);
    // Written before #928: the bare id alone, until the backfill (#930) stamps it
    providerHostEntry('exp-old', 'clinical_expertise', 21, 'default', 'post', true);

    expect(ProviderRelationshipMapper::hostEntries('clinical_expertise', 'default', '20'))->toBe(['exp-new'])
        ->and(ProviderRelationshipMapper::hostEntries('clinical_expertise', 'default', '21'))->toBe([]);
});

it('does not read a term id as a post id', function (): void {
    providerHostEntry('exp-term', 'clinical_expertise', 20, 'default', 'term');

    expect(ProviderRelationshipMapper::hostEntries('clinical_expertise', 'default', '20'))->toBe([]);
});

it('matches the site the run imports from, so the same id on another site does not answer', function (): void {
    providerHostEntry('exp-here', 'clinical_expertise', 20, 'default', 'post', false, 'uamshealth.com');
    providerHostEntry('exp-there', 'clinical_expertise', 20, 'default', 'post', false, 'other.example');

    ProcessingContext::setSourceSite('https://UAMSHealth.com/');

    expect(ProviderRelationshipMapper::hostEntries('clinical_expertise', 'default', '20'))->toBe(['exp-here']);

    ProcessingContext::setSourceSite('https://other.example');

    expect(ProviderRelationshipMapper::hostEntries('clinical_expertise', 'default', '20'))->toBe(['exp-there']);
});

it('matches on id and type alone when the run names no site', function (): void {
    providerHostEntry('exp-here', 'clinical_expertise', 20, 'default', 'post', false, 'uamshealth.com');
    providerHostEntry('exp-there', 'clinical_expertise', 20, 'default', 'post', false, 'other.example');

    ProcessingContext::setSourceSite('not a url');

    expect(ProviderRelationshipMapper::hostEntries('clinical_expertise', 'default', '20'))->toBe(['exp-here', 'exp-there']);
});
