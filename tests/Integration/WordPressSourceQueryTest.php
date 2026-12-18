<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Statamic\Entries\Entry as ConcreteEntry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Tests that `WordPressSource::constrain()` narrows an entry query to the entries stamped with a WordPress
 * object (#929): by id and type always, and by site when the caller names one.
 *
 * @command  php vendor/bin/pest tests/Integration/WordPressSourceQueryTest.php
 */
beforeEach(function (): void {
    Site::setSites(['default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/']]);

    $collection = CollectionFacade::make('posts');
    $collection->sites(['default']);
    $collection->save();
});

/**
 * Save an entry stamped with a WordPress object.
 *
 * @param  string  $slug  The entry slug, also its id
 * @param  string  $site  The source site key
 * @param  int  $id  The WordPress id
 * @param  string  $type  The stamped type
 */
function stampedEntry(string $slug, string $site, int $id, string $type): void
{
    $entry = EntryFacade::make();

    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->id($slug);
    $entry->collection('posts');
    $entry->locale('default');
    $entry->slug($slug);
    $entry->data(['title' => $slug, 'wordpress_source' => ['site' => $site, 'id' => $id, 'type' => $type]]);
    $entry->save();
}

/**
 * The entry ids a constrained query finds, sorted.
 *
 * @param  string  $type  The type to match
 * @param  ?string  $site  The source site key, or null for any
 * @return list<string> The entry ids
 */
function constrainedIds(string $type, ?string $site): array
{
    $query = EntryQueryHelper::query();
    $query->where('collection', 'posts');
    WordPressSource::constrain($query, 20, $type, $site);

    $found = $query->get();
    $ids = [];

    // An entry query answers a collection of entries; the check only narrows the type
    foreach ($found instanceof Collection ? $found->all() : [] as $entry) {
        $id = $entry instanceof ConcreteEntry ? $entry->id() : null;

        if (\is_string($id)) {
            $ids[] = $id;
        }
    }

    sort($ids);

    return $ids;
}

it('matches the id and type, whatever the site, when no site is named', function (): void {
    stampedEntry('main-post', 'uamshealth.com', 20, 'post');
    stampedEntry('north-post', 'uamshealth.com/northwest', 20, 'post');
    stampedEntry('main-term', 'uamshealth.com', 20, 'term');
    stampedEntry('main-other-id', 'uamshealth.com', 21, 'post');

    expect(constrainedIds('post', null))->toBe(['main-post', 'north-post'])
        ->and(constrainedIds('term', null))->toBe(['main-term']);
});

it('also matches the site when one is named', function (): void {
    stampedEntry('main-post', 'uamshealth.com', 20, 'post');
    stampedEntry('north-post', 'uamshealth.com/northwest', 20, 'post');

    expect(constrainedIds('post', 'uamshealth.com/northwest'))->toBe(['north-post'])
        ->and(constrainedIds('post', 'uamshealth.com'))->toBe(['main-post'])
        ->and(constrainedIds('post', 'other.example'))->toBe([]);
});
