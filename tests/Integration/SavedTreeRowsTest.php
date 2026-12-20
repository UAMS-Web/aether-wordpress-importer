<?php

declare(strict_types=1);

/**
 * Tests that a run carrying only some of a collection's entries leaves the rest of the tree in place (#1017).
 *
 * The first tests run the tree builder over a real `pages` collection whose tree has a root, as the host's has.
 * The rest call `SavedTreeRows::prepare()` with a tree the test controls, so each decision is asserted on its own.
 *
 * @command  php vendor/bin/pest tests/Integration/SavedTreeRowsTest.php
 */

use Statamic\Entries\Collection as EntryCollection;
use Statamic\Entries\Entry;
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
