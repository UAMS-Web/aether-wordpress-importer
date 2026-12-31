<?php

declare(strict_types=1);

/**
 * Tests that `EntryFinder` finds an entry by id, slug or embedded WordPress id within
 * one collection, narrows to a site only when one is named, and, when asked for a
 * fresh read, forgets the cached Stache item it reads.
 *
 * Real entries in two collections and two sites, so each filter is shown to exclude
 * something. The cache forgetting is observed by replacing an entry's cached item
 * with a copy titled "stale" and checking which title a lookup returns afterwards.
 *
 * @command  php vendor/bin/pest tests/Integration/EntryFinderTest.php
 */

use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Facades\Stache as StacheFacade;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryFinder;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Save an entry with a fixed id.
 */
function entryFinderEntry(string $collection, string $site, string $id, string $slug): void
{
    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $entry->collection($collection);
    $entry->locale($site);
    $entry->id($id);
    $entry->slug($slug);
    $entry->data(['title' => $slug]);
    $entry->save();
}

/**
 * The cache key `forgetItem()` clears for an item of a collection's entry store.
 */
function entryFinderCacheKey(string $collection, string $key): string
{
    return "stache::items::entries::{$collection}::{$key}";
}

/**
 * Replace an entry's cached item with a copy whose title reads "stale", as an item
 * cached before a save elsewhere would.
 */
function entryFinderCacheStale(string $collection, string $id): void
{
    $entry = EntryFacade::find($id);

    if (! $entry instanceof Entry) {
        throw new RuntimeException("No entry {$id} to cache.");
    }

    $stale = clone $entry;
    $stale->set('title', 'stale');

    StacheFacade::cacheStore()->forever(entryFinderCacheKey($collection, $id), $stale);
}

/**
 * The title of an entry as the Stache currently serves it.
 */
function entryFinderTitle(string $id): mixed
{
    $entry = EntryFacade::find($id);

    return $entry instanceof Entry ? $entry->get('title') : null;
}

/**
 * Store the WordPress post an entry came from, on the site `example.test`.
 */
function entryFinderStamp(string $id, int $postId): void
{
    $entry = EntryFacade::find($id);

    if (! $entry instanceof Entry) {
        throw new RuntimeException("No entry {$id} to stamp.");
    }

    $entry->set('wordpress_source', ['site' => 'example.test', 'id' => $postId, 'type' => 'post']);
    $entry->save();
}

/**
 * The id of a found entry, or null when none was found.
 */
function entryFinderId(?Entry $entry): ?string
{
    $id = $entry?->id();

    return \is_string($id) ? $id : null;
}

beforeEach(function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'other' => ['name' => 'Other', 'locale' => 'en_US', 'url' => '/other/'],
    ]);

    foreach (['pages', 'news'] as $handle) {
        $collection = CollectionFacade::make($handle);
        $collection->sites(['default', 'other']);
        $collection->save();
    }

    // Ids follow the importer's {slug}-{wordpress_id}-{random} shape
    entryFinderEntry('pages', 'default', 'about-12-abc', 'about');
    entryFinderEntry('pages', 'other', 'about-13-xyz', 'about');
    entryFinderEntry('pages', 'default', 'contact-112-mno', 'contact');
    entryFinderEntry('news', 'default', 'story-12-qrs', 'story');
});

it('finds an entry by id within its collection only', function (): void {
    expect(entryFinderId(EntryFinder::findEntryById('pages', 'about-12-abc')))->toBe('about-12-abc')
        ->and(EntryFinder::findEntryById('news', 'about-12-abc'))->toBeNull()
        ->and(EntryFinder::findEntryById('pages', 'missing'))->toBeNull();
});

it('narrows an id lookup to a named site, and to none when the site is empty', function (?string $site, ?string $found): void {
    expect(entryFinderId(EntryFinder::findEntryById('pages', 'about-13-xyz', site: $site)))->toBe($found);
})->with([
    'the entry\'s site' => ['other', 'about-13-xyz'],
    'another site' => ['default', null],
    'no site' => [null, 'about-13-xyz'],
    'an empty site' => ['', 'about-13-xyz'],
]);

it('finds an entry by slug within its collection and the named site', function (): void {
    expect(entryFinderId(EntryFinder::findEntryBySlug('pages', 'about', site: 'other')))->toBe('about-13-xyz')
        ->and(entryFinderId(EntryFinder::findEntryBySlug('pages', 'about', site: 'default')))->toBe('about-12-abc')
        ->and(EntryFinder::findEntryBySlug('news', 'about'))->toBeNull()
        ->and(EntryFinder::findEntryBySlug('pages', 'contact', site: 'other'))->toBeNull();
});

it('looks a slug up in every site when the site is empty', function (): void {
    // Both sites carry this slug, so only which collection and slug it has is pinned
    $entry = EntryFinder::findEntryBySlug('pages', 'about', site: '');

    expect($entry?->slug())->toBe('about')
        ->and($entry?->collectionHandle())->toBe('pages')
        ->and(EntryFinder::findEntryBySlug('pages', 'contact', site: ''))->not->toBeNull();
});

it('finds an entry by the WordPress id embedded in its id', function (): void {
    // 112 ends in 12 and story-12 shares the number in another collection; neither matches
    expect(entryFinderId(EntryFinder::findEntryByWordPressId('pages', '12')))->toBe('about-12-abc')
        ->and(entryFinderId(EntryFinder::findEntryByWordPressId('pages', '112')))->toBe('contact-112-mno')
        ->and(entryFinderId(EntryFinder::findEntryByWordPressId('news', '12')))->toBe('story-12-qrs')
        ->and(EntryFinder::findEntryByWordPressId('pages', '999'))->toBeNull();
});

it('treats a WordPress id as literal text, not a pattern', function (): void {
    // Unquoted, `1.` would match the `12` in about-12-abc
    expect(EntryFinder::findEntryByWordPressId('pages', '1.'))->toBeNull();
});

it('narrows a WordPress id lookup to a named site, and to none when the site is empty', function (?string $site, ?string $found): void {
    expect(entryFinderId(EntryFinder::findEntryByWordPressId('pages', '13', site: $site)))->toBe($found);
})->with([
    'the entry\'s site' => ['other', 'about-13-xyz'],
    'another site' => ['default', null],
    'no site' => [null, 'about-13-xyz'],
    'an empty site' => ['', 'about-13-xyz'],
]);

it('reads past a stale cached item by id only when a fresh read is asked for', function (): void {
    entryFinderCacheStale('pages', 'about-12-abc');

    $cached = EntryFinder::findEntryById('pages', 'about-12-abc')?->get('title');
    $fresh = EntryFinder::findEntryById('pages', 'about-12-abc', forceFresh: true)?->get('title');

    expect($cached)->toBe('stale')
        ->and($fresh)->toBe('about');
});

it('reads past a stale cached item by slug only when a fresh read is asked for', function (): void {
    entryFinderCacheStale('pages', 'about-12-abc');

    expect(EntryFinder::findEntryBySlug('pages', 'about', site: 'default')?->get('title'))->toBe('stale')
        ->and(EntryFinder::findEntryBySlug('pages', 'about', forceFresh: true, site: 'default')?->get('title'))->toBe('about');
});

it('forgets only the cached item of the entry a fresh slug lookup finds', function (): void {
    entryFinderCacheStale('pages', 'about-12-abc');
    entryFinderCacheStale('pages', 'contact-112-mno');

    EntryFinder::findEntryBySlug('pages', 'about', forceFresh: true, site: 'default');

    expect(entryFinderTitle('about-12-abc'))->toBe('about')
        ->and(entryFinderTitle('contact-112-mno'))->toBe('stale');
});

it('finds nothing from a fresh slug lookup of a slug no entry has', function (): void {
    expect(EntryFinder::findEntryBySlug('pages', 'missing', forceFresh: true, site: 'default'))->toBeNull();
});

it('returns an entry whose id is not a string from a fresh slug lookup', function (): void {
    // An entry file whose YAML reads `id: 123` loads with an integer id, which no
    // cached item can be forgotten by
    $legacy = CollectionFacade::make('legacy');
    $legacy->sites(['default']);
    $legacy->save();

    $numbered = EntryFacade::make();

    if (! $numbered instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $numbered->collection('legacy');
    $numbered->locale('default');
    $numbered->id(123);
    $numbered->slug('numbered');
    $numbered->data(['title' => 'numbered']);
    $numbered->save();

    expect(EntryFinder::findEntryBySlug('legacy', 'numbered', forceFresh: true)?->slug())->toBe('numbered');
});

it('forgets and reads again only the entry a fresh WordPress id lookup matches (#906)', function (): void {
    foreach (['about-12-abc', 'contact-112-mno'] as $id) {
        entryFinderCacheStale('pages', $id);
    }

    $found = EntryFinder::findEntryByWordPressId('pages', '12', forceFresh: true);

    expect($found?->get('title'))->toBe('about')
        ->and(entryFinderTitle('contact-112-mno'))->toBe('stale');
});

it('forgets no cached item when a fresh WordPress id lookup matches nothing', function (): void {
    entryFinderCacheStale('pages', 'about-12-abc');

    expect(EntryFinder::findEntryByWordPressId('pages', '999', forceFresh: true))->toBeNull()
        ->and(entryFinderTitle('about-12-abc'))->toBe('stale');
});

it('passes over an entry whose id is not a string, and keeps looking', function (bool $fresh): void {
    // An entry file whose YAML reads `id: 123` loads with an integer id; saved first,
    // it is read before the entry that matches
    $legacy = CollectionFacade::make('legacy');
    $legacy->sites(['default']);
    $legacy->save();

    $numbered = EntryFacade::make();

    if (! $numbered instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $numbered->collection('legacy');
    $numbered->locale('default');
    $numbered->id(123);
    $numbered->slug('numbered');
    $numbered->data(['title' => 'numbered']);
    $numbered->save();

    entryFinderEntry('legacy', 'default', 'kept-12-abc', 'kept');

    expect(entryFinderId(EntryFinder::findEntryByWordPressId('legacy', '12', forceFresh: $fresh)))->toBe('kept-12-abc');
})->with([
    'a plain read' => [false],
    'a fresh read' => [true],
]);

it('keeps the cached items in a WordPress id lookup that is not fresh', function (): void {
    entryFinderCacheStale('pages', 'about-12-abc');

    EntryFinder::findEntryByWordPressId('pages', '999');

    expect(entryFinderTitle('about-12-abc'))->toBe('stale');
});

it('finds an entry made by hand by the WordPress post it stores, on the site of the run only (#1303)', function (string $collection, ?string $site, string $postId, ?string $runSite, ?string $found): void {
    entryFinderEntry('pages', 'default', 'by-hand', 'by-hand');
    entryFinderStamp('by-hand', 777);
    ProcessingContext::setSourceSite($runSite);

    try {
        expect(entryFinderId(EntryFinder::findEntryByWordPressId($collection, $postId, false, $site)))->toBe($found);
    } finally {
        ProcessingContext::setSourceSite(null);
    }
})->with([
    'the post' => ['pages', 'default', '777', 'https://example.test/', 'by-hand'],
    'every site' => ['pages', null, '777', 'https://example.test/', 'by-hand'],
    'every site, given as empty' => ['pages', '', '777', 'https://example.test/', 'by-hand'],
    'another post' => ['pages', 'default', '778', 'https://example.test/', null],
    'no post' => ['pages', 'default', 'abc', 'https://example.test/', null],
    'another WordPress site' => ['pages', 'default', '777', 'https://other.test/', null],
    'a run that names no WordPress site' => ['pages', 'default', '777', null, null],
    'another site' => ['pages', 'other', '777', 'https://example.test/', null],
    'another collection' => ['news', 'default', '777', 'https://example.test/', null],
]);

it('finds the entry of the named collection and site when others store the same WordPress post (#1303)', function (string $collection, string $site, string $found): void {
    foreach ([['news', 'default', 'a-news'], ['pages', 'other', 'b-other'], ['pages', 'default', 'c-page']] as [$ofCollection, $ofSite, $id]) {
        entryFinderEntry($ofCollection, $ofSite, $id, $id);
        entryFinderStamp($id, 777);
    }

    ProcessingContext::setSourceSite('https://example.test/');

    try {
        expect(entryFinderId(EntryFinder::findEntryByWordPressId($collection, '777', false, $site)))->toBe($found);
    } finally {
        ProcessingContext::setSourceSite(null);
    }
})->with([
    ['news', 'default', 'a-news'],
    ['pages', 'other', 'b-other'],
    ['pages', 'default', 'c-page'],
]);

it('reads past a stale cached item of an entry found by the WordPress post it stores only when asked to (#1303)', function (): void {
    entryFinderEntry('pages', 'default', 'by-hand', 'by-hand');
    entryFinderStamp('by-hand', 777);
    $title = entryFinderTitle('by-hand');
    entryFinderCacheStale('pages', 'by-hand');
    ProcessingContext::setSourceSite('https://example.test/');

    try {
        $cached = EntryFinder::findEntryByWordPressId('pages', '777', false, 'default')?->get('title');
        $fresh = EntryFinder::findEntryByWordPressId('pages', '777', true, 'default')?->get('title');
    } finally {
        ProcessingContext::setSourceSite(null);
    }

    expect($cached)->not->toBe($title)->and($fresh)->toBe($title);
});

it('finds a link\'s entry by the post\'s id before one that shares its slug (#1285)', function (): void {
    entryFinderEntry('pages', 'default', 'faq-1-abc', 'faq');
    entryFinderEntry('pages', 'default', 'faq-2-abc', 'faq');

    $find = static fn (string $id, string $slug = 'faq', string $site = 'default'): ?string => entryFinderId(
        EntryFinder::findEntryForLink('pages', $id, $slug, 'https://wp.test/faq/', true, $site)
    );

    expect([$find('1'), $find('2')])->toBe(['faq-1-abc', 'faq-2-abc']);
});

it('finds no entry by an empty slug, even one that has none (#1285)', function (): void {
    entryFinderEntry('pages', 'default', 'plain', '');

    expect(entryFinderId(EntryFinder::findEntryForLink('pages', '9', '', 'https://wp.test/faq/', false, 'default')))->toBeNull();
});

it('finds a link\'s entry by slug only when it came from the link\'s page (#1285)', function (mixed $origin, string $address, bool $found): void {
    entryFinderEntry('pages', 'default', 'other-3-abc', 'faq');
    entryFinderEntry('pages', 'default', 'plain', 'faq');

    foreach (['other-3-abc' => 'https://wp.test/elsewhere/faq/', 'plain' => $origin] as $id => $value) {
        $entry = EntryFacade::find($id);

        if (! $entry instanceof Entry) {
            throw new RuntimeException('No entry.');
        }

        $entry->set('original_wordpress_url', $value);
        $entry->save();
    }

    $find = static fn (string $collection, string $slug, string $site): ?string => entryFinderId(
        EntryFinder::findEntryForLink($collection, '9', $slug, $address, false, $site)
    );

    expect($find('pages', 'faq', 'default'))->toBe($found ? 'plain' : null)
        ->and($find('pages', '', 'default'))->toBeNull()
        ->and($find('pages', 'faqs', 'default'))->toBeNull()
        ->and($find('posts', 'faq', 'default'))->toBeNull()
        ->and($find('pages', 'faq', 'nowhere'))->toBeNull();
})->with([
    'no address' => [null, 'https://wp.test/faq/', true],
    'an empty address' => ['', 'https://wp.test/faq/', true],
    'an address that is no text' => [['x'], 'https://wp.test/faq/', false],
    'a zero for an address' => [0, 'https://wp.test/faq/', false],
    'the same address' => ['https://wp.test/faq/', 'https://wp.test/faq/', true],
    'the same page written another way' => ['http://wp.test/faq/', 'https://WP.test/faq?a=1#b', true],
    'another page' => ['https://wp.test/trials/faq/', 'https://wp.test/faq/', false],
    'a draft address' => ['https://wp.test/?page_id=5', 'https://wp.test/faq/', false],
    'the same draft address' => ['https://wp.test/?page_id=5', 'https://wp.test/?page_id=5#x', true],
    'the same draft address, its own fragment' => ['https://wp.test/?page_id=5#x', 'https://wp.test/?page_id=5', true],
    'another draft address' => ['https://wp.test/?page_id=5', 'https://wp.test/?page_id=6', false],
    'a link that is no web address' => ['https://wp.test/faq/', 'faq', false],
    'an entry address that is no web address' => ['faq', 'https://wp.test/faq/', false],
]);
