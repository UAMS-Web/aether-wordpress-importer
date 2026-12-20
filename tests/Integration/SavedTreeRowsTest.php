<?php

declare(strict_types=1);

/**
 * Tests that a run carrying only some of a collection's entries leaves the rest of the tree in place (#1017).
 *
 * The first tests run the tree builder over a real `pages` collection whose tree has a root, as the host's has.
 * The rest call `SavedTreeRows::prepare()` with a tree the test controls, so each decision is asserted on its own.
 *
 * The last ones cover an entry moved in Statamic and one moved in WordPress (#1023).
 *
 * @command  php vendor/bin/pest tests/Integration/SavedTreeRowsTest.php
 */

use Illuminate\Support\Facades\Event;
use Statamic\Entries\Collection as EntryCollection;
use Statamic\Entries\Entry;
use Statamic\Events\CollectionTreeSaving;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\CollectionTree;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Structures\SavedTreeRows;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Structures\TreeBuilder;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    config(['statamic.search.indexes' => []]);
    Site::setSites(['default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/']]);
    TreeBuilder::resetProcessedCollections();
    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    TreeBuilder::resetProcessedCollections();
    ImportWarningManager::clearWarnings();
});

/**
 * A collection tree whose validated branches and file the test sets.
 */
final class SavedTreeRowsTree extends CollectionTree
{
    /**
     * @param  mixed  $validated  The validated tree
     * @param  mixed  $file  The tree written in the file
     */
    public function __construct(private readonly mixed $validated, private readonly mixed $file) {}

    /**
     * Read the validated tree.
     *
     * @param  mixed  $tree  Not used: these tests never save
     * @return mixed The validated tree
     */
    public function tree($tree = null)
    {
        return $this->validated;
    }

    /**
     * The tree file's data.
     *
     * @return array<string, mixed> The data
     */
    public function fileData()
    {
        return ['tree' => $this->file];
    }
}

/**
 * One row of a run.
 *
 * @param  string  $entry  The entry ID
 * @param  string  $parent  The parent's WordPress post ID, '0' for none
 * @param  int  $order  The menu order
 * @param  ?string  $link  The page's link
 * @return array{entry: string, parent: string, menu_order: int, title: string, link: string}
 */
function savedTreeRow(string $entry, string $parent = '0', int $order = 0, ?string $link = null): array
{
    return ['entry' => $entry, 'parent' => $parent, 'menu_order' => $order, 'title' => ucfirst($entry), 'link' => $link ?? "https://example.test/{$entry}/"];
}

/**
 * Save an entry in `pages`, making the collection first when needed.
 *
 * @param  string  $id  The entry ID, also its slug unless one is given
 * @param  array<string, mixed>  $data  The entry's data
 * @param  ?string  $slug  The slug
 * @param  string  $handle  The collection
 * @param  string  $site  The site
 */
function savedTreeEntry(string $id, array $data = [], ?string $slug = null, string $handle = 'pages', string $site = 'default'): void
{
    if (! CollectionFacade::findByHandle($handle) instanceof EntryCollection) {
        $collection = CollectionFacade::make($handle);
        $collection->sites(array_values(array_unique(['default', $site])));
        $collection->structureContents(['root' => true]);
        $collection->save();
    }

    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $entry->collection($handle);
    $entry->locale($site);
    $entry->id($id);
    $entry->slug($slug ?? $id);
    $entry->data(['title' => ucfirst($id), ...$data]);

    expect($entry->save())->not->toBeFalse();
}

/**
 * Save several entries in `pages`.
 *
 * @param  array<array-key, mixed>  $entries  Each entry's `data` and, when it differs from the ID, its `slug`, by ID
 */
function savedTreeEntries(array $entries): void
{
    foreach ($entries as $id => $entry) {
        $data = is_array($entry) ? ($entry['data'] ?? null) : null;
        $slug = is_array($entry) ? ($entry['slug'] ?? null) : null;

        if (! is_array($data)) {
            throw new RuntimeException("The entry '{$id}' has no data.");
        }

        $fields = [];
        foreach ($data as $handle => $value) {
            $fields[(string) $handle] = $value;
        }

        savedTreeEntry((string) $id, $fields, is_string($slug) ? $slug : null);
    }
}

/**
 * The saved `pages` tree.
 */
function savedPagesTree(): CollectionTree
{
    $collection = CollectionFacade::findByHandle('pages');
    $structure = $collection instanceof EntryCollection ? $collection->structure() : null;
    $tree = $structure instanceof CollectionStructure ? ($structure->in('default') ?? $structure->makeTree('default', [])) : null;

    if (! $tree instanceof CollectionTree) {
        throw new RuntimeException('The pages collection has no tree.');
    }

    return $tree;
}

/**
 * Save entries for a tree's branches, then the tree.
 *
 * @param  list<array<string, mixed>>  $branches  The tree
 */
function savedPages(array $branches): void
{
    foreach (array_keys(SavedTreeRows::parents($branches)) as $id) {
        savedTreeEntry((string) $id);
    }

    $tree = savedPagesTree();
    $tree->tree($branches);
    $tree->save();
}

/**
 * Build the `pages` tree from a run's rows.
 *
 * @param  array<int|string, mixed>  $rows  The rows
 * @return mixed The tree saved
 */
function savedTreeRun(array $rows): mixed
{
    app(TreeBuilder::class)->buildAndSaveTree('default', 'page', 'pages', $rows, new BufferedOutput, 'https://example.test');

    $fileData = savedPagesTree()->fileData();

    return is_array($fileData) ? ($fileData['tree'] ?? null) : null;
}

/**
 * Prepare rows against a tree the test sets.
 *
 * @param  array<int|string, mixed>  $rows  The run's rows
 * @param  mixed  $file  The tree in the file
 * @param  mixed  $validated  The validated tree, the file's when not given
 * @param  bool  $expectsRoot  Whether the tree has a root
 * @param  int|string|null  $frontKey  The front page's key
 * @param  ?string  $sourceSite  The export's site key
 * @return array<int|string, mixed> The prepared rows
 */
function preparedRows(array $rows, mixed $file, mixed $validated = null, bool $expectsRoot = true, int|string|null $frontKey = null, ?string $sourceSite = null): array
{
    return new SavedTreeRows('pages', 'default', $sourceSite)->prepare($rows, new SavedTreeRowsTree($validated ?? $file, $file), $expectsRoot, $frontKey);
}

/**
 * The reasons the run gave for keeping a saved parent, by WordPress post ID.
 *
 * @return array<string, string> The reasons
 */
function savedParentReasons(): array
{
    $reasons = [];

    foreach (ImportWarningManager::getWarnings('content', 'saved_parent_kept') as $warning) {
        $postId = is_array($warning) ? ($warning['post_id'] ?? null) : null;
        $reason = is_array($warning) ? ($warning['reason'] ?? null) : null;

        if (is_string($postId) && is_string($reason)) {
            $reasons[$postId] = $reason;
        }
    }

    return $reasons;
}

it('leaves every page a run does not carry in place, the root included', function (): void {
    savedPages([
        ['entry' => 'home'],
        ['entry' => 'zoo'],
        ['entry' => 'about', 'children' => [['entry' => 'team'], ['entry' => 'leadership', 'children' => [['entry' => 'dean']]]]],
    ]);
    savedTreeEntry('new-a');
    savedTreeEntry('new-b');

    expect(savedTreeRun(['901' => savedTreeRow('new-b', order: 2), '902' => savedTreeRow('new-a', order: 1)]))->toBe([
        ['entry' => 'home'],
        ['entry' => 'zoo'],
        ['entry' => 'about', 'children' => [['entry' => 'team'], ['entry' => 'leadership', 'children' => [['entry' => 'dean']]]]],
        ['entry' => 'new-a'],
        ['entry' => 'new-b'],
    ]);
});

it('places a page under a parent an earlier run imported', function (): void {
    savedPages([['entry' => 'home'], ['entry' => 'about', 'children' => [['entry' => 'team']]]]);
    savedTreeEntry('section', ['wordpress_source' => ['site' => 'example.test', 'id' => 50, 'type' => 'post']]);
    savedTreeEntry('child');

    expect(savedTreeRun(['901' => savedTreeRow('child', parent: '50')]))->toBe([
        ['entry' => 'home'],
        ['entry' => 'about', 'children' => [['entry' => 'team']]],
        ['entry' => 'section', 'children' => [['entry' => 'child']]],
    ]);
});

it('lists a page whose WordPress parent is the saved root at the top level', function (): void {
    savedPages([['entry' => 'home'], ['entry' => 'about']]);
    savedTreeEntry('home', ['wordpress_source' => ['site' => 'example.test', 'id' => 50, 'type' => 'post']]);
    savedTreeEntry('child');

    expect(savedTreeRun(['901' => savedTreeRow('child', parent: '50')]))
        ->toBe([['entry' => 'home'], ['entry' => 'about'], ['entry' => 'child']]);
});

it('makes the front page the root when the run carries it, and lists its children at the top level', function (): void {
    savedPages([['entry' => 'home'], ['entry' => 'front'], ['entry' => 'about']]);
    savedTreeEntry('child');

    expect(savedTreeRun([
        '901' => savedTreeRow('child', parent: '900'),
        '900' => savedTreeRow('front', link: 'https://example.test/'),
    ]))->toBe([['entry' => 'front'], ['entry' => 'home'], ['entry' => 'about'], ['entry' => 'child']]);
});

it('builds a full import into an empty collection from the rows alone', function (): void {
    foreach (['front', 'b', 'a', 'a-child'] as $id) {
        savedTreeEntry($id);
    }

    expect(savedTreeRun([
        '3' => savedTreeRow('b', order: 2),
        '4' => savedTreeRow('a-child', parent: '2'),
        '2' => savedTreeRow('a', order: 1),
        '1' => savedTreeRow('front', order: 9, link: 'https://example.test/'),
    ]))->toBe([['entry' => 'front'], ['entry' => 'a', 'children' => [['entry' => 'a-child']]], ['entry' => 'b']]);
});

it('rebuilds the tree in WordPress order when the run carries every page and the front page', function (): void {
    savedPages([['entry' => 'front'], ['entry' => 'b'], ['entry' => 'a']]);

    expect(savedTreeRun([
        '1' => savedTreeRow('front', link: 'https://example.test/'),
        '2' => savedTreeRow('a', order: 1),
        '3' => savedTreeRow('b', order: 2),
    ]))->toBe([['entry' => 'front'], ['entry' => 'a'], ['entry' => 'b']]);
});

it('refuses a saved tree it cannot read', function (mixed $validated, mixed $file): void {
    expect(fn (): array => preparedRows([], $file, $validated))
        ->toThrow(RuntimeException::class, "Could not read the saved tree of 'pages' before rebuilding it.");
})->with(['no validated tree' => ['not a tree', []], 'no tree in the file' => [[], null]]);

it('changes no row of a run that carries every page', function (): void {
    $rows = ['1' => savedTreeRow('front'), '2' => savedTreeRow('a', parent: '1'), '3' => 'not a row', '4' => ['title' => 'No entry']];

    expect(preparedRows($rows, [['entry' => 'front'], ['entry' => 'a']], frontKey: '1'))->toBe($rows);
});

it('keeps the first placed entry at the root on a run without the front page', function (): void {
    // The file still names a deleted entry first, and `b` is now a child of the root in WordPress
    $file = [['entry' => 'deleted'], ['entry' => 'home'], ['entry' => 'b']];

    expect(preparedRows([
        '3' => 'not a row',
        '1' => savedTreeRow('home', parent: '2'),
        '2' => savedTreeRow('b', parent: '1'),
        '4' => savedTreeRow('c', parent: '2'),
    ], $file, [['entry' => 'home'], ['entry' => 'b']]))->toBe([
        '3' => 'not a row',
        '1' => [...savedTreeRow('home'), 'saved_sibling_position' => 0],
        '2' => savedTreeRow('b'),
        '4' => savedTreeRow('c', parent: '2'),
    ]);
});

it('keeps no root for a tree that has none', function (): void {
    $rows = ['1' => savedTreeRow('a', parent: '2'), '2' => savedTreeRow('b', parent: '')];

    expect(preparedRows($rows, [['entry' => 'a'], ['entry' => 'b']], expectsRoot: false))->toBe($rows);
});

it('makes a carried front page the root of a partial run, with nothing below it', function (): void {
    expect(preparedRows([
        '1' => savedTreeRow('front'),
        '2' => savedTreeRow('child', parent: '1'),
    ], [['entry' => 'home'], ['entry' => 'front']], frontKey: '1'))->toBe([
        '1' => [...savedTreeRow('front'), 'saved_sibling_position' => 0],
        '2' => savedTreeRow('child'),
    ]);
});

it('keeps a root whose entry ID is numeric', function (): void {
    expect(preparedRows([
        '1' => [...savedTreeRow('home', parent: '2'), 'entry' => 42],
        '2' => savedTreeRow('b'),
    ], [['entry' => '42'], ['entry' => 'b']]))->toBe([
        '1' => [...savedTreeRow('home'), 'entry' => 42, 'saved_sibling_position' => 0],
        '2' => savedTreeRow('b'),
    ]);
});

it('lists entries no tree places after the rest', function (): void {
    expect(preparedRows(['1' => savedTreeRow('new')], [['entry' => 'home']], [['entry' => 'home'], ['entry' => 'new'], ['entry' => '42']]))->toBe([
        '1' => savedTreeRow('new'),
        'statamic:42' => ['entry' => '42', 'parent' => '0', 'menu_order' => PHP_INT_MAX],
    ]);
});

it('keeps the saved parent of a page whose WordPress parent is not on the site, and reports it', function (?string $sourceSite): void {
    $file = [['entry' => 'home'], ['entry' => 'about', 'children' => [['entry' => 'team']]]];

    expect(preparedRows(['1' => savedTreeRow('new', parent: '77'), '2' => savedTreeRow('team', parent: '77')], $file, sourceSite: $sourceSite))->toBe([
        '1' => savedTreeRow('new', parent: '77'),
        '2' => savedTreeRow('team', parent: ''),
    ])->and(ImportWarningManager::getWarnings('content', 'saved_parent_kept'))->toBe([[
        'collection' => 'pages',
        'site' => 'default',
        'post_id' => '2',
        'title' => 'Team',
        'reason' => 'its WordPress parent has not been imported',
    ]]);
})->with(['a known source site' => ['example.test'], 'an unknown one' => [null]]);

it('reports only the page whose WordPress parent is missing, after pages that need no lookup', function (): void {
    $file = [['entry' => 'home'], ['entry' => 'a', 'children' => [['entry' => 'b'], ['entry' => 'c']]]];

    expect(preparedRows(['1' => savedTreeRow('b', parent: ''), '2' => savedTreeRow('c', parent: '77')], $file))->toBe([
        '1' => savedTreeRow('b', parent: ''),
        '2' => savedTreeRow('c', parent: ''),
    ])->and(savedParentReasons())->toBe(['2' => 'its WordPress parent has not been imported']);
});

it('looks for no parent without a source site or a whole-number post ID', function (string $parent, ?string $sourceSite): void {
    savedTreeEntry('match', ['wordpress_source' => ['site' => 'example.test', 'id' => 50, 'type' => 'post']]);
    $rows = ['1' => savedTreeRow('new', parent: $parent)];

    expect(preparedRows($rows, [['entry' => 'home']], [['entry' => 'home']], sourceSite: $sourceSite))->toBe($rows);
})->with(['no source site' => ['50', null], 'not a number' => ['fifty', 'example.test']]);

it('finds no parent in another collection or on another site', function (): void {
    // Statamic gives a collection a second site only with multisite on, as the host has it
    config(['statamic.system.multisite' => true]);
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'second' => ['name' => 'Second', 'locale' => 'en_US', 'url' => '/second/'],
    ]);
    $source = ['wordpress_source' => ['site' => 'example.test', 'id' => 50, 'type' => 'post']];
    savedTreeEntry('source-collection', $source, handle: 'posts');
    savedTreeEntry('source-site', $source, site: 'second');
    savedTreeEntry('bare-collection', ['wordpress_post_id' => 50], handle: 'posts');
    savedTreeEntry('bare-site', ['wordpress_post_id' => 50], site: 'second');
    $rows = ['1' => savedTreeRow('new', parent: '50')];

    expect(preparedRows($rows, [['entry' => 'home']], sourceSite: 'example.test'))->toBe($rows);
});

it('finds the parent entry of a post by its source, or by its bare ID when it has no source', function (array $entries, ?string $expected): void {
    savedTreeEntries($entries);

    $row = preparedRows(['1' => savedTreeRow('new', parent: '50')], [['entry' => 'home']], sourceSite: 'example.test')['1'] ?? null;

    expect(is_array($row) ? ($row['requested_parent_entry'] ?? null) : null)->toBe($expected);
})->with(function (): array {
    $source = static fn (string $site, int $id = 50): array => ['wordpress_source' => ['site' => $site, 'id' => $id, 'type' => 'post']];

    return [
        'its source' => [['other' => ['data' => $source('example.test', 51)], 'match' => ['data' => $source('example.test')]], 'match'],
        'another site' => [['other' => ['data' => $source('other.test')]], null],
        'a bare id' => [['match' => ['data' => ['wordpress_post_id' => 50]]], 'match'],
        'a bare id and the same site' => [['match' => ['data' => ['wordpress_post_id' => 50, 'wordpress_source_site' => 'example.test']]], 'match'],
        'a bare id and another site' => [['other' => ['data' => ['wordpress_post_id' => 50, 'wordpress_source_site' => 'other.test']]], null],
        'a bare id beside another source' => [['other' => ['data' => ['wordpress_post_id' => 50, ...$source('other.test')]]], null],
        'a source and its own bare id' => [['match' => ['data' => ['wordpress_post_id' => 50, ...$source('example.test')]]], 'match'],
        'a copy beside the original' => [['copy' => ['data' => $source('example.test'), 'slug' => 'match_copy-2'], 'match' => ['data' => $source('example.test')]], 'match'],
        'two entries' => [['one' => ['data' => $source('example.test')], 'two' => ['data' => $source('example.test')]], null],
    ];
});

it('keeps a saved parent where the WordPress parent is below the page', function (): void {
    savedTreeEntry('child', ['wordpress_source' => ['site' => 'example.test', 'id' => 50, 'type' => 'post']]);
    $file = [['entry' => 'home'], ['entry' => 'top', 'children' => [['entry' => 'middle', 'children' => [['entry' => 'child']]]]]];

    // The run carries `top`, now below `child` in WordPress, but not `child`, which is still saved below `top`
    expect(preparedRows(['1' => savedTreeRow('top', parent: '50')], $file, sourceSite: 'example.test'))
        ->toBe(['1' => savedTreeRow('top', parent: '')])
        ->and(savedParentReasons())->toBe(['1' => 'its WordPress parent is below it in the saved tree']);
});

it('reports the page that was moved, not the one below it that keeps its place', function (): void {
    $file = [['entry' => 'home'], ['entry' => 'top', 'children' => [['entry' => 'child']]]];

    expect(preparedRows(['2' => savedTreeRow('child', parent: ''), '1' => savedTreeRow('top', parent: '2')], $file))
        ->toBe(['2' => savedTreeRow('child', parent: ''), '1' => savedTreeRow('top', parent: '')])
        ->and(savedParentReasons())->toBe(['1' => 'its WordPress parent is below it in the saved tree']);
});

it('moves a page whose new parent was moved out from below it', function (): void {
    $rows = ['1' => savedTreeRow('a', parent: '2'), '2' => savedTreeRow('b')];

    expect(preparedRows($rows, [['entry' => 'home'], ['entry' => 'a', 'children' => [['entry' => 'b']]]]))->toBe($rows)
        ->and(savedParentReasons())->toBe([]);
});

it('checks the pages again after one is given its saved parent back', function (): void {
    // `a` is placed under `c`, and `c` under the new page, so `c` going back below `b` puts `a` and `b` in a second cycle
    $file = [['entry' => 'home'], ['entry' => 'a', 'children' => [['entry' => 'b', 'children' => [['entry' => 'c']]]]]];

    expect(preparedRows([
        '1' => savedTreeRow('a', parent: '3'),
        '3' => savedTreeRow('c', parent: '4'),
        '4' => savedTreeRow('new', parent: '3'),
    ], $file))->toBe([
        '1' => savedTreeRow('a', parent: ''),
        '3' => savedTreeRow('c', parent: ''),
        '4' => savedTreeRow('new', parent: '3'),
    ])->and(array_keys(savedParentReasons()))->toBe([3, 1]);
});

it('reads no cycle through a row without an entry', function (): void {
    $rows = ['1' => savedTreeRow('a', parent: '2'), '2' => savedTreeRow('new'), '3' => savedTreeRow('', parent: '1')];

    expect(preparedRows($rows, [['entry' => 'home'], ['entry' => 'a']]))->toBe($rows)
        ->and(savedParentReasons())->toBe([]);
});

it('leaves a cycle among new pages to the tree builder', function (): void {
    $rows = ['1' => savedTreeRow('x', parent: '2'), '2' => savedTreeRow('y', parent: '1'), '3' => savedTreeRow('a', parent: '1')];

    expect(preparedRows($rows, [['entry' => 'home'], ['entry' => 'a']]))->toBe($rows)
        ->and(savedParentReasons())->toBe([]);
});

it('indexes the parent of each entry, numeric IDs included, and skips what is not a branch', function (): void {
    expect(SavedTreeRows::parents(['not a branch', ['children' => [['entry' => 'lost']]], ['entry' => '7', 'children' => [['entry' => '8'], ['entry' => 'a']]], ['entry' => 'b', 'children' => 'none']]))
        ->toBe([7 => null, 8 => '7', 'a' => '7', 'b' => null]);
});

/**
 * One row of a run that carries a saved entry, as a creator gives it.
 *
 * @param  string  $id  The entry ID
 * @param  string  $parent  The parent's WordPress post ID, '0' for none
 * @param  ?int  $stored  The WordPress parent the entry stores, or null for none
 * @param  bool  $skips  Whether the run skips existing entries
 * @param  int  $order  The menu order
 * @param  ?string  $link  The page's link
 * @return array<string, mixed> The row
 */
function carriedTreeRow(string $id, string $parent = '0', ?int $stored = null, bool $skips = false, int $order = 0, ?string $link = null): array
{
    $entry = savedTreeFind($id);

    if ($stored !== null) {
        $entry->set('wordpress_parent', $stored);
        expect($entry->save())->not->toBeFalse();
    }

    return [...savedTreeRow($id, $parent, $order, $link), 'entry_object' => $entry, 'skip_existing' => $skips];
}

/**
 * A saved entry.
 *
 * @param  string  $id  The entry ID
 */
function savedTreeFind(string $id): Entry
{
    $entry = EntryFacade::find($id);

    if (! $entry instanceof Entry) {
        throw new RuntimeException("There is no entry '{$id}'.");
    }

    return $entry;
}

/**
 * The tree the next tests start from: `child` was imported below `a`, and moved below `b` in Statamic.
 *
 * @return list<array<string, mixed>> The tree
 */
function handMovedTree(): array
{
    return [
        ['entry' => 'home'],
        ['entry' => 'a', 'children' => [['entry' => 'other']]],
        ['entry' => 'b', 'children' => [['entry' => 'kid'], ['entry' => 'child']]],
    ];
}

/**
 * The rows of a run that carries every page of that tree, each with the WordPress parent it was imported with.
 *
 * In WordPress order `child` comes before `kid`.
 *
 * @param  bool  $skips  Whether the run skips existing entries
 * @return array<int, array<string, mixed>> The rows
 */
function handMovedRows(bool $skips): array
{
    return [
        1 => carriedTreeRow('home', stored: 0, skips: $skips, link: 'https://example.test/'),
        2 => carriedTreeRow('a', stored: 0, skips: $skips),
        3 => carriedTreeRow('b', stored: 0, skips: $skips),
        4 => carriedTreeRow('child', '2', 2, $skips),
        5 => carriedTreeRow('other', '2', 2, $skips),
        6 => carriedTreeRow('kid', '3', 3, $skips, 5),
    ];
}

it('keeps a page moved in Statamic where it is while its WordPress parent is the same (#1023)', function (bool $skips, array $carried): void {
    savedPages(handMovedTree());

    expect(savedTreeRun(array_intersect_key(handMovedRows($skips), array_flip(array_filter($carried, is_int(...))))))->toBe(handMovedTree())
        ->and(savedParentReasons())->toBe([])
        ->and(savedTreeFind('child')->get('wordpress_parent'))->toBe(2);
})->with([
    'skipping, every page' => [true, [1, 2, 3, 4, 5, 6]],
    'skipping, that page alone' => [true, [4]],
    'overwriting, that page alone' => [false, [4]],
    'overwriting, its siblings too' => [false, [4, 6]],
]);

it('puts a page moved in Statamic back in WordPress order when the run overwrites every page', function (): void {
    savedPages(handMovedTree());

    expect(savedTreeRun(handMovedRows(false)))->toBe([
        ['entry' => 'home'],
        ['entry' => 'a', 'children' => [['entry' => 'child'], ['entry' => 'other']]],
        ['entry' => 'b', 'children' => [['entry' => 'kid']]],
    ]);
});

it('lists a new page after the ones a full run skips', function (): void {
    savedPages(handMovedTree());
    $rows = handMovedRows(true);
    savedTreeEntry('fresh');
    $rows[7] = carriedTreeRow('fresh', '3', skips: true, order: -1);

    expect(savedTreeRun($rows))->toBe([
        ['entry' => 'home'],
        ['entry' => 'a', 'children' => [['entry' => 'other']]],
        ['entry' => 'b', 'children' => [['entry' => 'kid'], ['entry' => 'child'], ['entry' => 'fresh']]],
    ])->and(savedTreeFind('fresh')->get('wordpress_parent'))->toBe(3);
});

it('moves a page that moved in WordPress, and records its new parent', function (bool $skips, array $carried): void {
    savedPages([
        ['entry' => 'home'],
        ['entry' => 'a', 'children' => [['entry' => 'child'], ['entry' => 'other']]],
        ['entry' => 'b', 'children' => [['entry' => 'kid']]],
    ]);
    $rows = handMovedRows($skips);
    $rows[4] = carriedTreeRow('child', '3', 2, $skips);

    expect(savedTreeRun(array_intersect_key($rows, array_flip(array_filter($carried, is_int(...))))))->toBe(handMovedTree())
        ->and(savedTreeFind('child')->get('wordpress_parent'))->toBe(3)
        ->and(savedTreeFind('child')->get('title'))->toBe('Child')
        ->and(savedParentReasons())->toBe([]);
})->with([
    'skipping, every page' => [true, [1, 2, 3, 4, 5, 6]],
    'skipping, some pages' => [true, [3, 4]],
    'overwriting, some pages' => [false, [3, 4]],
]);

it('records the top level for a page moved there in WordPress', function (): void {
    savedPages(handMovedTree());

    expect(savedTreeRun([3 => savedTreeRow('b'), 4 => carriedTreeRow('child', '0', 3)]))->toBe([
        ['entry' => 'home'],
        ['entry' => 'a', 'children' => [['entry' => 'other']]],
        ['entry' => 'b', 'children' => [['entry' => 'kid']]],
        ['entry' => 'child'],
    ])->and(savedTreeFind('child')->get('wordpress_parent'))->toBe(0);
});

it('keeps a page with no recorded parent in place, and reports it when WordPress places it elsewhere', function (): void {
    savedPages([...handMovedTree(), ['entry' => 'top']]);

    // `kid` names no parent, `a` is below the home page in WordPress, and the home page is below `a`
    expect(savedTreeRun([
        1 => carriedTreeRow('home', '2'),
        6 => carriedTreeRow('kid', ''),
        2 => carriedTreeRow('a', '1'),
        5 => carriedTreeRow('other', '2'),
        4 => carriedTreeRow('child', '2'),
        7 => carriedTreeRow('top'),
    ]))->toBe([...handMovedTree(), ['entry' => 'top']])
        ->and(savedParentReasons())->toBe(['4' => 'its WordPress parent is another one, and no earlier run recorded whether it moved in WordPress'])
        ->and(savedTreeFind('child')->get('wordpress_parent'))->toBe(2)
        ->and(savedTreeFind('other')->get('wordpress_parent'))->toBe(2)
        ->and(savedTreeFind('a')->get('wordpress_parent'))->toBe(1)
        ->and(savedTreeFind('kid')->get('wordpress_parent'))->toBeNull();
});

it('tries a move again once the WordPress parent is imported', function (): void {
    savedPages(handMovedTree());
    savedTreeEntry('new', ['wordpress_parent' => 77]);

    expect(savedTreeRun([
        4 => carriedTreeRow('child', '77', 2),
        8 => carriedTreeRow('new', '77'),
    ]))->toBe([...handMovedTree(), ['entry' => 'new']])
        ->and(savedParentReasons())->toBe(['4' => 'its WordPress parent has not been imported'])
        ->and(savedTreeFind('child')->get('wordpress_parent'))->toBe(2)
        ->and(savedTreeFind('new')->get('wordpress_parent'))->toBe(0);

    savedTreeEntry('late', ['wordpress_source' => ['site' => 'example.test', 'id' => 77, 'type' => 'post']]);
    TreeBuilder::resetProcessedCollections();

    expect(savedTreeRun([
        4 => carriedTreeRow('child', '77'),
        8 => carriedTreeRow('new', '77'),
    ]))->toBe([
        ['entry' => 'home'],
        ['entry' => 'a', 'children' => [['entry' => 'other']]],
        ['entry' => 'b', 'children' => [['entry' => 'kid']]],
        ['entry' => 'late', 'children' => [['entry' => 'child'], ['entry' => 'new']]],
    ])->and(savedTreeFind('child')->get('wordpress_parent'))->toBe(77)
        ->and(savedTreeFind('new')->get('wordpress_parent'))->toBe(77);
});

it('records no parent when the site refuses the tree', function (): void {
    savedPages(handMovedTree());
    $rows = [4 => carriedTreeRow('child', '0', 2)];
    Event::listen(CollectionTreeSaving::class, static fn (): bool => false);

    savedTreeRun($rows);

    expect(savedTreeFind('child')->get('wordpress_parent'))->toBe(2);
});

it('lists the pages below a page at the top level when that page becomes the home page', function (?int $stored, array $carried): void {
    savedPages([['entry' => 'home'], ['entry' => 'front', 'children' => [['entry' => 'child']]]]);
    $rows = [
        1 => carriedTreeRow('home', stored: 0, skips: true),
        2 => carriedTreeRow('front', stored: 0, skips: true, link: 'https://example.test/'),
        3 => carriedTreeRow('child', '2', $stored, true),
    ];

    expect(savedTreeRun(array_intersect_key($rows, array_flip(array_filter($carried, is_int(...))))))
        ->toBe([['entry' => 'front'], ['entry' => 'home'], ['entry' => 'child']])
        ->and(savedTreeFind('child')->get('wordpress_parent'))->toBe(2)
        ->and(savedParentReasons())->toBe([]);
})->with([
    'every page' => [2, [1, 2, 3]],
    'some pages' => [2, [2, 3]],
    'no recorded parent' => [null, [1, 2, 3]],
]);

it('places the entries of a type that stores no WordPress parent as before', function (): void {
    savedPages(handMovedTree());
    $row = carriedTreeRow('child', '2');
    unset($row['skip_existing']);

    expect(savedTreeRun([2 => savedTreeRow('a'), 4 => $row]))->toBe([
        ['entry' => 'home'],
        ['entry' => 'a', 'children' => [['entry' => 'other'], ['entry' => 'child']]],
        ['entry' => 'b', 'children' => [['entry' => 'kid']]],
    ])->and(savedTreeFind('child')->get('wordpress_parent'))->toBeNull();
});

it('compares no WordPress parent for a row whose entry is not one', function (): void {
    $rows = ['1' => [...savedTreeRow('a', '2'), 'entry_object' => 'not an entry', 'skip_existing' => true], '2' => savedTreeRow('b')];

    expect(preparedRows($rows, [['entry' => 'home'], ['entry' => 'a'], ['entry' => 'b']]))->toBe($rows);
});

it('keeps the front page at the root, with nothing below it, when a run skips every page', function (): void {
    $front = [...savedTreeRow('front'), 'skip_existing' => true];
    $child = [...savedTreeRow('a', '1'), 'skip_existing' => true];

    expect(preparedRows(['1' => $front, '2' => $child], [['entry' => 'front'], ['entry' => 'a']], frontKey: '1'))->toBe([
        '1' => [...$front, 'saved_sibling_position' => 0],
        '2' => [...$child, 'parent' => '0'],
    ]);
});

it('moves a page that keeps its saved parent to the top level when that parent becomes the root', function (): void {
    $front = savedTreeRow('front');
    $child = savedTreeRow('child', '');

    expect(preparedRows(['1' => $front, '2' => $child], [['entry' => 'home'], ['entry' => 'front', 'children' => [['entry' => 'child']]]], frontKey: '1'))->toBe([
        '1' => [...$front, 'saved_sibling_position' => 0],
        '2' => [...$child, 'parent' => '0'],
    ]);
});
