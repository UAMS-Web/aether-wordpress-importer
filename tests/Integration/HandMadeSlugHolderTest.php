<?php

declare(strict_types=1);

use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\HandMadeSlugHolder;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Which entry counts as made by hand and holding the slug of an imported one (#1302).
 *
 * @command  php vendor/bin/pest tests/Integration/HandMadeSlugHolderTest.php
 */
beforeEach(function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'health' => ['name' => 'Health', 'locale' => 'en_US', 'url' => '/health/'],
    ]);

    foreach (['people', 'pages'] as $handle) {
        $collection = Collection::make($handle);
        $collection->sites(['default', 'health']);
        $collection->save();
    }
});

it('finds an entry that no import wrote', function (string $id): void {
    slugHolderSave($id);

    expect(HandMadeSlugHolder::find(slugHolderImported())?->id())->toBe($id);
})->with([
    'a UUID' => '6f1c2f7e-8a34-4b0e-9d2a-1234567890ab',
    // The last two parts look like a post ID and a random part, but are 4 and 12 characters
    'a UUID with a part of digits' => '6f1c2f7e-8a34-4b0e-9211-1234567890ab',
    'a name' => 'probe',
    'more after a random part' => 'probe-12-abcdefghijklmnop-x',
    'no number before the last part' => 'probe-west-abcdefghijklmnop',
    'a longer last part' => 'probe-12-abcdefghijklmnopq',
]);

it('finds nothing when the other entry came from WordPress, or is another collection\'s, site\'s or slug\'s', function (string $id, array $data, string $collection, string $site, string $slug): void {
    slugHolderSave($id, $data, $collection, $site, $slug);

    expect(HandMadeSlugHolder::find(slugHolderImported()))->toBeNull();
})->with([
    'a WordPress source' => ['a-uuid', ['wordpress_source' => ['site' => 'example.test', 'id' => 5, 'type' => 'post']], 'people', 'default', 'probe'],
    'a WordPress post ID' => ['a-uuid', ['wordpress_post_id' => 5], 'people', 'default', 'probe'],
    'an ID the import gave' => ['probe-5-ABCDEFGHijklm123', [], 'people', 'default', 'probe'],
    'another collection' => ['a-uuid', [], 'pages', 'default', 'probe'],
    'another site' => ['a-uuid', [], 'people', 'health', 'probe'],
    'another slug' => ['a-uuid', [], 'people', 'default', 'probe-two'],
]);

it('looks past an imported entry with the same slug', function (): void {
    slugHolderSave('probe-5-ABCDEFGHijklm123');
    slugHolderSave('made-by-hand');

    expect(HandMadeSlugHolder::find(slugHolderImported())?->id())->toBe('made-by-hand');
});

it('describes an entry that has no ID yet without one', function (): void {
    $unsaved = EntryFacade::make();
    \assert($unsaved instanceof Entry);

    expect(HandMadeSlugHolder::describe(slugHolderImported(), $unsaved))
        ->toStartWith("the slug 'probe' is also held by entry , which was not imported;");
});

/**
 * The imported entry the search starts from.
 */
function slugHolderImported(): Entry
{
    return slugHolderSave('probe-9-abcdefghijklmnop', ['wordpress_source' => ['site' => 'example.test', 'id' => 9, 'type' => 'post']]);
}

/**
 * Save an entry.
 *
 * @param  string  $id  The ID
 * @param  array<array-key, mixed>  $data  The data beside the title
 * @param  string  $collection  The collection handle
 * @param  string  $site  The site handle
 * @param  string  $slug  The slug
 */
function slugHolderSave(string $id, array $data = [], string $collection = 'people', string $site = 'default', string $slug = 'probe'): Entry
{
    $entry = EntryFacade::make();
    \assert($entry instanceof Entry);
    $entry->collection($collection);
    $entry->locale($site);
    $entry->id($id);
    $entry->slug($slug);
    $entry->data(['title' => 'Probe', ...$data]);
    $entry->save();

    return $entry;
}
