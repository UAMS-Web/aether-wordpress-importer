<?php

declare(strict_types=1);

/**
 * Tests the WordPress parent kept on an entry (#1023). What the tree does with it is in `SavedTreeRowsTest`.
 *
 * @command  php vendor/bin/pest tests/Integration/WordPressParentTest.php
 */

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Stache;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressParent;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    config(['statamic.search.indexes' => []]);
});

/**
 * An entry holding the given data.
 *
 * @param  array<string, mixed>  $data  The data
 */
function wordPressParentEntry(array $data): Entry
{
    $entry = new Entry;
    $entry->data($data);

    return $entry;
}

/**
 * Everything an entry stores.
 *
 * @param  Entry  $entry  The entry
 * @return array<mixed> The data
 */
function wordPressParentData(Entry $entry): array
{
    $data = $entry->data();

    return $data instanceof Collection ? $data->all() : [];
}

/**
 * The saved entry.
 *
 * @param  string  $id  The entry ID
 */
function wordPressParentSaved(string $id): Entry
{
    $entry = EntryFacade::find($id);

    if (! $entry instanceof Entry) {
        throw new RuntimeException("There is no entry '{$id}'.");
    }

    return $entry;
}

it('stores a whole-number post ID, and nothing for any other text', function (string $postId, array $expected): void {
    expect(WordPressParent::stamp($postId))->toBe($expected);
})->with([
    'a parent' => ['12', ['wordpress_parent' => 12]],
    'the top level' => ['0', ['wordpress_parent' => 0]],
    'blank' => ['', []],
    'text' => ['twelve', []],
]);

it('reads the parent an entry stores', function (array $data, ?string $expected): void {
    $fields = [];
    foreach ($data as $key => $value) {
        $fields[(string) $key] = $value;
    }

    expect(WordPressParent::stored(wordPressParentEntry($fields)))->toBe($expected);
})->with([
    'a number' => [['wordpress_parent' => 12], '12'],
    'digits' => [['wordpress_parent' => '12'], '12'],
    'the top level' => [['wordpress_parent' => 0], '0'],
    'nothing' => [[], null],
    'blank' => [['wordpress_parent' => ''], null],
    'a list' => [['wordpress_parent' => [12]], null],
    'a negative number' => [['wordpress_parent' => -1], null],
]);

it('gives an overwrite the parent the entry already stores', function (): void {
    $data = ['title' => 'New', 'wordpress_parent' => 7];

    expect(WordPressParent::carry($data, wordPressParentEntry(['wordpress_parent' => '5'])))->toBe(['title' => 'New', 'wordpress_parent' => 5])
        ->and(WordPressParent::carry($data, wordPressParentEntry([])))->toBe(['title' => 'New']);
});

it('records a parent on the saved entry, quietly, keeping what the run wrote since', function (): void {
    CollectionFacade::make('pages')->save();
    $entry = wordPressParentEntry(['title' => 'Kept']);
    $entry->collection('pages');
    $entry->id('page');
    $entry->slug('page');
    $entry->save();
    Event::listen(EntrySaving::class, static fn (): bool => false);

    $held = wordPressParentEntry(['title' => 'Held by the run']);
    $held->id('page');
    WordPressParent::record($held, '7');
    Stache::clear();

    // Statamic writes the blueprint with any entry it saves
    expect(wordPressParentData(wordPressParentSaved('page')))->toBe(['blueprint' => 'page', 'title' => 'Kept', 'wordpress_parent' => 7]);

    // An entry that already stores the parent is not saved again
    $held->set('wordpress_parent', 9);
    WordPressParent::record($held, '9');

    expect(wordPressParentSaved('page')->get('wordpress_parent'))->toBe(7);
});

it('records nothing for an entry that is no longer there', function (): void {
    $entry = wordPressParentEntry([]);
    $entry->id('gone');

    WordPressParent::record($entry, '7');

    expect(EntryFacade::find('gone'))->toBeNull();
});
