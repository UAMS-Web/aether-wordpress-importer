<?php

declare(strict_types=1);

/**
 * Tests how the tree builder merges a saved location tree into the rows of a rerun:
 * omitted entries keep their saved placement, a requested parent is resolved, a partial
 * rerun keeps the saved sibling order (#7). What a page tree adds is in `SavedTreeRowsTest` (#1017).
 *
 * @command  php vendor/bin/pest tests/Integration/TreeBuilderSavedLocationTreeTest.php
 */

use Mockery\MockInterface;
use Statamic\Contracts\Entries\CollectionRepository;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Stache\Repositories\CollectionTreeRepository;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\CollectionTree;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Structures\TreeBuilder;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

beforeEach(function (): void {
    TreeBuilder::resetProcessedCollections();
});

afterEach(function (): void {
    TreeBuilder::resetProcessedCollections();
    Mockery::close();
});

/**
 * A saved collection tree: the validated tree, the tree file, and what was saved over it.
 */
final class SavedLocationTree extends CollectionTree
{
    /**
     * The tree the builder saved.
     *
     * @var array<int|string, mixed>
     */
    public array $saved = [];

    /**
     * @param  mixed  $validated  The validated tree
     * @param  mixed  $file  The tree written in the file
     */
    public function __construct(private readonly mixed $validated, private readonly mixed $file) {}

    /**
     * Read the validated tree, or record the tree saved over it.
     *
     * @param  mixed  $tree  The tree to save, or null to read
     * @return mixed The validated tree, or this tree
     */
    public function tree($tree = null)
    {
        if ($tree === null) {
            return $this->validated;
        }

        $this->saved = is_array($tree) ? $tree : [];

        return $this;
    }

    /**
     * The tree file's data.
     *
     * @return array<string, mixed> The data
     */
    public function fileData()
    {
        return $this->file === null ? [] : ['tree' => $this->file];
    }

    /**
     * Save nothing.
     *
     * @return bool Always true
     */
    public function save()
    {
        return true;
    }
}

/**
 * A tree object that is not a collection tree.
 */
final class SavedLocationPlainTree
{
    /**
     * The tree the builder saved.
     *
     * @var array<int|string, mixed>
     */
    public array $saved = [];

    /**
     * How many times the builder saved this tree.
     */
    public int $saves = 0;

    /**
     * Record the tree saved.
     *
     * @param  array<int|string, mixed>  $tree  The tree
     * @return self This tree
     */
    public function tree(array $tree): self
    {
        $this->saved = $tree;

        return $this;
    }

    /**
     * Count a save.
     */
    public function save(): void
    {
        $this->saves++;
    }
}

/**
 * A tree builder over a repository it never uses here.
 *
 * @return TreeBuilder The builder
 */
function savedLocationBuilder(): TreeBuilder
{
    /** @var CollectionTreeRepository&MockInterface $repository */
    $repository = Mockery::mock(CollectionTreeRepository::class);

    return new TreeBuilder($repository);
}

/**
 * Merge the rows of a rerun with a saved tree.
 *
 * @param  array<int|string, mixed>  $pageData  The rows
 * @param  SavedLocationTree  $tree  The saved tree
 * @return mixed The merged rows
 */
function savedLocationMerge(array $pageData, SavedLocationTree $tree): mixed
{
    return new ReflectionMethod(TreeBuilder::class, 'mergeSavedLocationTree')->invoke(savedLocationBuilder(), $pageData, $tree);
}

/**
 * Point the `Collection` facade at a structured collection holding a tree.
 *
 * @param  object  $tree  The tree the structure holds
 */
function savedLocationCollection(object $tree): void
{
    /** @var CollectionStructure&MockInterface $structure */
    $structure = Mockery::mock(CollectionStructure::class);
    $structure->allows(['in' => $tree, 'makeTree' => $tree, 'expectsRoot' => false]);

    /** @var StatamicCollection&MockInterface $collection */
    $collection = Mockery::mock(StatamicCollection::class);
    $collection->allows(['hasStructure' => true, 'structure' => $structure, 'save' => null]);

    /** @var CollectionRepository&MockInterface $repository */
    $repository = Mockery::mock(CollectionRepository::class);
    $repository->allows(['findByHandle' => $collection]);
    CollectionFacade::swap($repository);
}

/**
 * The entries at the top of a saved tree.
 *
 * @param  array<int|string, mixed>  $tree  The tree
 * @return list<mixed> The entries
 */
function savedLocationRoots(array $tree): array
{
    return array_values(array_map(static fn (mixed $branch): mixed => is_array($branch) ? ($branch['entry'] ?? null) : null, $tree));
}

it('refuses a saved tree it cannot read', function (mixed $validated, mixed $file, string $message): void {
    expect(fn (): mixed => savedLocationMerge([], new SavedLocationTree($validated, $file)))
        ->toThrow(RuntimeException::class, $message);
})->with([
    'no validated tree' => ['not a tree', [], 'Could not read the saved location tree before rebuilding it.'],
    'no tree in the file' => [[], null, 'Could not read the saved location order before rebuilding the tree.'],
]);

it('keeps the saved placement and order of entries a partial rerun omits', function (): void {
    $saved = ['not a branch', ['children' => []], ['entry' => 'a', 'children' => [['entry' => '42']]], ['entry' => 'c']];

    expect(savedLocationMerge(['201' => ['entry' => 'a', 'parent' => ''], '203' => ['entry' => 'c', 'parent' => '0']], new SavedLocationTree($saved, $saved)))->toBe([
        '201' => ['entry' => 'a', 'parent' => '0', 'saved_sibling_position' => 0],
        '203' => ['entry' => 'c', 'parent' => '0', 'saved_sibling_position' => 2],
        'statamic:42' => ['entry' => '42', 'parent' => '201', 'saved_sibling_position' => 1],
    ]);
});

it('sorts an entry moved to another parent with the new arrivals there', function (): void {
    $saved = [['entry' => 'a', 'children' => [['entry' => 'b']]], ['entry' => 'c']];

    expect(savedLocationMerge(['202' => ['entry' => 'b', 'parent' => '203'], '203' => ['entry' => 'c', 'parent' => '0']], new SavedLocationTree($saved, $saved)))->toBe([
        '202' => ['entry' => 'b', 'parent' => '203'],
        '203' => ['entry' => 'c', 'parent' => '0', 'saved_sibling_position' => 2],
        'statamic:a' => ['entry' => 'a', 'parent' => '0', 'saved_sibling_position' => 0],
    ]);
});

it('resolves a requested parent among the saved entries on a full rerun', function (): void {
    $validated = [['entry' => 'a', 'children' => [['entry' => 'b']]]];

    // The file still lists an entry the validated tree has dropped
    $file = [...$validated, ['entry' => 'ghost']];

    expect(savedLocationMerge([
        '201' => ['entry' => 'a', 'parent' => ''],
        '202' => ['entry' => 'b', 'parent' => ''],
        '300' => ['title' => 'No entry', 'parent' => '0'],
        '301' => ['entry' => 'c', 'parent' => '0', 'requested_parent_entry' => ''],
        '302' => ['entry' => 'd', 'parent' => '0', 'requested_parent_entry' => 'missing'],
        '303' => ['entry' => 'e', 'parent' => '0', 'requested_parent_entry' => 'a'],
    ], new SavedLocationTree($validated, $file)))->toBe([
        '201' => ['entry' => 'a', 'parent' => '0'],
        '202' => ['entry' => 'b', 'parent' => '201'],
        '300' => ['title' => 'No entry', 'parent' => '0'],
        '301' => ['entry' => 'c', 'parent' => '0', 'requested_parent_entry' => ''],
        '302' => ['entry' => 'd', 'parent' => '0', 'requested_parent_entry' => 'missing'],
        '303' => ['entry' => 'e', 'parent' => '201', 'requested_parent_entry' => 'a'],
    ]);
});

it('refuses rows whose parents form a cycle', function (array $pageData, string $key): void {
    expect(fn (): mixed => savedLocationMerge($pageData, new SavedLocationTree([], [])))
        ->toThrow(RuntimeException::class, "Could not update the location tree: a parent cycle includes '{$key}'.");
})->with([
    'its own parent' => [['201' => ['entry' => 'a', 'parent' => '201']], '201'],
    'a loop below a root' => [['201' => ['entry' => 'a', 'parent' => '202'], '202' => ['entry' => 'b', 'parent' => '203'], '203' => ['entry' => 'c', 'parent' => '202']], '202'],
]);

it('accepts rows that end at the root or at a parent outside the run', function (): void {
    $pageData = ['201' => ['entry' => 'a', 'parent' => '0'], '202' => ['entry' => 'b', 'parent' => '201'], '203' => ['entry' => 'c', 'parent' => '999']];

    expect(savedLocationMerge($pageData, new SavedLocationTree([], [])))->toBe($pageData);
});

it('merges the saved tree for a location and for a page', function (string $contentType, array $expected): void {
    $saved = [['entry' => 'old']];
    $tree = new SavedLocationTree($saved, $saved);
    savedLocationCollection($tree);

    savedLocationBuilder()->buildAndSaveTree('default', $contentType, 'clinical_locations', [
        '201' => ['entry' => 'new', 'parent' => '0', 'menu_order' => 0, 'title' => 'New', 'link' => 'https://example.test/new/'],
    ], new BufferedOutput);

    expect(savedLocationRoots($tree->saved))->toBe($expected);
})->with([
    'a location' => ['location', ['old', 'new']],
    'a page' => ['page', ['old', 'new']],
]);

it('builds a location tree held by an object that is not a collection tree', function (): void {
    $tree = new SavedLocationPlainTree;
    savedLocationCollection($tree);

    savedLocationBuilder()->buildAndSaveTree('default', 'location', 'clinical_locations', [
        '201' => ['entry' => 'new', 'parent' => '0', 'menu_order' => 0, 'title' => 'New', 'link' => 'https://example.test/new/'],
    ], new BufferedOutput);

    expect(savedLocationRoots($tree->saved))->toBe(['new'])
        ->and($tree->saves)->toBe(1);
});
