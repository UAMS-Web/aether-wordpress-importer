<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\HeldBackUpdates;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\PostEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\TablePressShortcodeProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\WpBlockBlockProcessor;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Tests which entry an item's held-back updates belong to after its save (#1275).
 *
 * An item's internal links and reusable blocks are held back under the ID generated for the
 * run, and its tables under its WordPress post ID. `DeferredProcessingCoordinator` finds the
 * entry by the first and `tests/Feature/SecondImportTest.php` runs the whole chain; this pins
 * what `saveEntry()` leaves for it.
 *
 * @command  php vendor/bin/pest tests/Integration/SaveHeldBackUpdatesTest.php
 */
const HELD_BACK_STORED_ID = 'thing-7-AAAAAAAAAAAAAAAA';

const HELD_BACK_GENERATED_ID = 'thing-7-BBBBBBBBBBBBBBBB';

beforeEach(function (): void {
    config(['statamic.search.indexes' => []]);
    Site::setSites(['default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/']]);
    $collection = CollectionFacade::make('things');
    $collection->sites(['default']);
    $collection->save();
    heldBackClear();
});

afterEach(function (): void {
    heldBackClear();
});

/**
 * Forget every held-back update, and the warnings of a refused save.
 */
function heldBackClear(): void
{
    LinkProcessor::clearDeferredData();
    WpBlockBlockProcessor::clearDeferredWpBlockReferences();
    TablePressShortcodeProcessor::clearTableIds();
    ImportWarningManager::clearWarnings();
}

/**
 * A held-back link.
 *
 * @param  string  $name  The slug it links to
 * @return array{url: string, post_name: string, post_id: string, post_type: string, collection_handle: ?string, source_collection_handle: string, site: string, fragment: ?string, query: ?string}
 */
function heldBackLink(string $name): array
{
    return [
        'url' => "https://example.test/{$name}/",
        'post_name' => $name,
        'post_id' => '12',
        'post_type' => 'page',
        'collection_handle' => 'things',
        'source_collection_handle' => 'things',
        'site' => 'default',
        'fragment' => null,
        'query' => null,
    ];
}

/**
 * A held-back reusable block.
 *
 * @param  string  $postId  The block's WordPress post ID
 * @return array<string, string>
 */
function heldBackBlock(string $postId): array
{
    return ['wp_block_post_id' => $postId, 'collection_handle' => 'things', 'site' => 'default'];
}

/**
 * Hold back one update of each kind for the item, and one of each for another item.
 */
function heldBackHold(): void
{
    LinkProcessor::setDeferredInternalLinks([HELD_BACK_GENERATED_ID => [heldBackLink('about')], 'other-8-x' => [heldBackLink('team')]]);
    WpBlockBlockProcessor::setDeferredWpBlockReferences([HELD_BACK_GENERATED_ID => [heldBackBlock('40')], 'other-8-x' => [heldBackBlock('41')]]);
    TablePressShortcodeProcessor::addTableId('5', null, null, '7');
    TablePressShortcodeProcessor::addTableId('6', null, null, '8');
}

/**
 * Save the item through a creator.
 *
 * @param  string  $behavior  How a matching entry is handled
 */
function heldBackSave(string $behavior): ?Entry
{
    $creator = new PostEntryCreator;
    $creator->setEntryOverwriteBehavior($behavior);
    $saved = new ReflectionMethod($creator, 'saveEntry')->invoke($creator, 'things', 'default', 'thing', ['title' => 'New', 'id' => HELD_BACK_GENERATED_ID], new BufferedOutput);

    return $saved instanceof Entry ? $saved : null;
}

/**
 * Store the entry an earlier import made of the item.
 */
function heldBackStored(): void
{
    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $entry->collection('things');
    $entry->locale('default');
    $entry->slug('thing');
    $entry->id(HELD_BACK_STORED_ID);
    $entry->data(['title' => 'Stored']);
    $entry->save();
}

/**
 * What is held back: the links and the blocks by entry ID, and the tables of the two items.
 *
 * @return array{links: array<mixed>, blocks: array<mixed>, tables: list<mixed>}
 */
function heldBackHeld(): array
{
    return [
        'links' => LinkProcessor::getDeferredInternalLinks(),
        'blocks' => WpBlockBlockProcessor::getDeferredWpBlockReferences(),
        'tables' => [TablePressShortcodeProcessor::getTableIdsForPage('7'), TablePressShortcodeProcessor::getTableIdsForPage('8')],
    ];
}

/**
 * What is held back once the item's updates belong to the given entry.
 *
 * @param  string  $id  The entry's ID
 * @return array{links: array<mixed>, blocks: array<mixed>, tables: list<mixed>}
 */
function heldBackExpected(string $id): array
{
    return [
        'links' => ['other-8-x' => [heldBackLink('team')], $id => [heldBackLink('about')]],
        'blocks' => ['other-8-x' => [heldBackBlock('41')], $id => [heldBackBlock('40')]],
        'tables' => [['5'], ['6']],
    ];
}

it('holds them for the entry it overwrites, under the ID that entry keeps', function (): void {
    heldBackStored();
    heldBackHold();

    expect(heldBackSave('Overwrite matching files')?->id())->toBe(HELD_BACK_STORED_ID)
        ->and(heldBackHeld())->toBe(heldBackExpected(HELD_BACK_STORED_ID));
});

it('leaves them with an entry saved for the first time, and with an additional one', function (bool $stored): void {
    if ($stored) {
        heldBackStored();
    }

    heldBackHold();

    expect(heldBackSave('Create an additional file')?->id())->toBe(HELD_BACK_GENERATED_ID)
        ->and(heldBackHeld())->toBe(heldBackExpected(HELD_BACK_GENERATED_ID));
})->with(['first import' => [false], 'additional entry' => [true]]);

it('drops them when nothing is saved, keeping the tables to import and the other items', function (string $behavior, bool $stored): void {
    if ($stored) {
        heldBackStored();
    }

    if ($behavior !== 'Skip matching files') {
        Event::listen(EntrySaving::class, static fn (): bool => false);
    }

    heldBackHold();
    heldBackSave($behavior);

    expect(heldBackHeld())->toBe([
        'links' => ['other-8-x' => [heldBackLink('team')]],
        'blocks' => ['other-8-x' => [heldBackBlock('41')]],
        'tables' => [[], ['6']],
    ])
        ->and(TablePressShortcodeProcessor::getTableIds())->toBe(['5', '6']);
})->with([
    'the entry is skipped' => ['Skip matching files', true],
    'the site refuses the overwrite' => ['Overwrite matching files', true],
    'the site refuses the new entry' => ['Overwrite matching files', false],
]);

it('adds them after those the entry already has, and holds nothing for an item with none', function (): void {
    LinkProcessor::setDeferredInternalLinks(['new' => [heldBackLink('b'), heldBackLink('c')], 'saved' => [heldBackLink('a')]]);

    HeldBackUpdates::carry('new', 'saved');
    HeldBackUpdates::carry('none', 'also-none');

    expect(LinkProcessor::getDeferredInternalLinks())->toBe(['saved' => [heldBackLink('a'), heldBackLink('b'), heldBackLink('c')]])
        ->and(WpBlockBlockProcessor::getDeferredWpBlockReferences())->toBe([]);
});
