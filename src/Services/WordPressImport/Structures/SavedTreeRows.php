<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Structures;

use RuntimeException;
use Statamic\Entries\Entry;
use Statamic\Structures\CollectionTree;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressParent;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;

/**
 * Prepares a run's rows to be merged into the tree a collection already has (#1017).
 *
 * A run can carry only some of a collection's entries. {@see TreeBuilder} merges the saved tree into the rows, so
 * the entries the run does not carry stay where they are. This class decides what that merge cannot read from the
 * rows alone: the parent an earlier run imported, the root a run without the front page must keep, and a parent
 * that would put an entry below itself.
 *
 * It also tells an entry moved in Statamic from one moved in WordPress, by the parent {@see WordPressParent} keeps
 * on each entry (#1023). An entry that did not move in WordPress keeps its saved place when the run skips existing
 * entries or carries only some of them. A run that overwrites every entry rebuilds the tree in WordPress order.
 *
 * A location's creator finds the parents the run does not carry, so locations take {@see self::prepareLocations()}.
 */
final readonly class SavedTreeRows
{
    /**
     * @param  string  $collection  The collection handle
     * @param  string  $site  The Statamic site handle
     * @param  ?string  $sourceSite  The export's site key, as {@see WordPressSource::siteKey()} gives it, or null when unknown
     */
    public function __construct(
        private string $collection,
        private string $site,
        private ?string $sourceSite
    ) {}

    /**
     * Prepare the rows of a run for the merge with the saved tree.
     *
     * @param  array<int|string, mixed>  $rows  The run's rows, keyed by WordPress post ID
     * @param  CollectionTree  $tree  The saved tree
     * @param  bool  $expectsRoot  Whether the first entry of the tree is its root, which holds no children
     * @param  int|string|null  $frontKey  The key of the front page's row, or null when the run does not carry it
     * @return array<int|string, mixed> The prepared rows
     *
     * @throws RuntimeException When the saved tree cannot be read
     */
    public function prepare(
        array $rows,
        CollectionTree $tree,
        bool $expectsRoot,
        int|string|null $frontKey
    ): array {
        [$present, $saved] = $this->placements($tree);
        $keys = self::keysByEntry($rows);
        $keeps = self::keepsPlace($rows, $saved, $keys);

        $rows = $this->findParents(self::keepUnmoved($rows, $keeps), $saved);

        // A run that overwrites every placed entry, the front page included, is built as it always was
        if ($frontKey === null) {
            $root = $expectsRoot ? \array_key_first($saved) : null;
        } else {
            $partial = \array_diff_key($saved, $keys) !== [];
            $root = $partial || self::skipsExisting($rows[$frontKey] ?? null) ? self::text($rows[$frontKey] ?? null, 'entry') : null;
        }

        // Entry IDs can be numeric, which an array key gives back as an integer
        $root = (string) $root;
        $rows = $this->keepUnrecorded($rows, $saved, $keeps, $root);

        if ($root !== '') {
            $rows = self::keepRoot($rows, $saved, $root);
        }

        $rows = $this->keepParentsOutOfCycles($rows, $keys, $saved, \array_intersect_key($keys, $saved));

        // Entries no tree places go last, as Statamic lists them
        foreach (\array_keys(\array_diff_key($present, $saved, $keys)) as $entry) {
            $rows['statamic:'.$entry] = ['entry' => (string) $entry, 'parent' => '0', 'menu_order' => PHP_INT_MAX];
        }

        return $rows;
    }

    /**
     * Prepare the rows of a location run, whose creator already found the parents the run does not carry.
     *
     * @param  array<int|string, mixed>  $rows  The run's rows, keyed by WordPress post ID
     * @param  CollectionTree  $tree  The saved tree
     * @return array<int|string, mixed> The prepared rows
     *
     * @throws RuntimeException When the saved tree cannot be read
     */
    public function prepareLocations(
        array $rows,
        CollectionTree $tree
    ): array {
        [, $saved] = $this->placements($tree);
        $keeps = self::keepsPlace($rows, $saved, self::keysByEntry($rows));

        return $this->keepUnrecorded(self::keepUnmoved($rows, $keeps), $saved, $keeps, null);
    }

    /**
     * The WordPress parent each entry is placed by once the prepared rows are saved.
     *
     * An entry that keeps its place because its parent could not be applied is left out, so its stored parent still
     * differs from the export's and a later run tries again. A new entry in that position is at the top level.
     *
     * @param  array<int|string, mixed>  $rows  The run's rows, as the creator gave them
     * @param  array<int|string, mixed>  $prepared  The same rows, prepared
     * @param  CollectionTree  $tree  The saved tree, before the run replaces it
     * @return list<array{Entry, string}> Each entry, and the post ID of its parent
     *
     * @throws RuntimeException When the saved tree cannot be read
     */
    public function placedBy(
        array $rows,
        array $prepared,
        CollectionTree $tree
    ): array {
        [, $saved] = $this->placements($tree);
        $placed = [];

        foreach ($rows as $key => $row) {
            $entry = self::trackedEntry($row);

            if (! $entry instanceof Entry) {
                continue;
            }

            $after = $prepared[$key] ?? null;
            $parent = self::text($after, 'parent');

            if (
                self::text($after, 'record_parent') !== ''
                || $parent === '0'
                || self::requestedParent($after, $prepared) !== ''
            ) {
                $placed[] = [$entry, self::text($row, 'parent')];
            } elseif (! \array_key_exists(self::text($row, 'entry'), $saved)) {
                $placed[] = [$entry, '0'];
            }
        }

        return $placed;
    }

    /**
     * Whether a row comes from a run that leaves existing entries as they are.
     *
     * @param  mixed  $row  The row
     */
    public static function skipsExisting(
        mixed $row
    ): bool {
        return \is_array($row) && ($row['skip_existing'] ?? false) === true;
    }

    /**
     * The entry of a row whose content type stores the WordPress parent.
     *
     * Only such a row says whether the run skips existing entries. The other types have no WordPress parent to compare.
     *
     * @param  mixed  $row  The row
     * @return ?Entry The entry, or null when the row has none or its type stores no parent
     */
    private static function trackedEntry(
        mixed $row
    ): ?Entry {
        $entry = \is_array($row) && isset($row['skip_existing']) ? ($row['entry_object'] ?? null) : null;

        return $entry instanceof Entry ? $entry : null;
    }

    /**
     * Read where the saved tree places each entry.
     *
     * @param  CollectionTree  $tree  The saved tree
     * @return array{array<int|string, ?string>, array<int|string, ?string>} The parent of each entry there is, and of each one the tree file places
     *
     * @throws RuntimeException When the saved tree cannot be read
     */
    private function placements(
        CollectionTree $tree
    ): array {
        $validated = $tree->tree();
        $fileData = $tree->fileData();
        $written = \is_array($fileData) ? ($fileData['tree'] ?? null) : null;

        if (! \is_array($validated) || ! \is_array($written)) {
            throw new RuntimeException("Could not read the saved tree of '{$this->collection}' before rebuilding it.");
        }

        // The validated tree also lists entries the file does not place, and leaves out deleted ones
        $present = self::parents($validated);

        return [$present, \array_intersect_key(self::parents($written), $present)];
    }

    /**
     * Index the row key of each entry a run carries.
     *
     * @param  array<int|string, mixed>  $rows  The run's rows
     * @return array<int|string, int|string> Row keys by entry ID
     */
    private static function keysByEntry(
        array $rows
    ): array {
        $keys = [];

        foreach ($rows as $key => $row) {
            $keys[self::text($row, 'entry')] = $key;
        }

        return $keys;
    }

    /**
     * Find the carried entries that move only when they moved in WordPress.
     *
     * Those are the placed entries of a run that skips existing entries, or that carries only some of them.
     *
     * @param  array<int|string, mixed>  $rows  The run's rows
     * @param  array<int|string, ?string>  $saved  The parent of each placed entry
     * @param  array<int|string, int|string>  $keys  The row key of each entry the run carries
     * @return array<int|string, ?string> The WordPress parent each one stores, or null for none, by row key
     */
    private static function keepsPlace(
        array $rows,
        array $saved,
        array $keys
    ): array {
        $partial = \array_diff_key($saved, $keys) !== [];
        $keeps = [];

        foreach (\array_intersect_key($keys, $saved) as $key) {
            $row = $rows[$key];
            $entry = self::trackedEntry($row);

            if ($entry instanceof Entry && ($partial || self::skipsExisting($row))) {
                $keeps[$key] = WordPressParent::stored($entry);
            }
        }

        return $keeps;
    }

    /**
     * Keep the saved parent of each entry whose WordPress parent is the one it was last placed by.
     *
     * @param  array<int|string, mixed>  $rows  The run's rows
     * @param  array<int|string, ?string>  $keeps  The stored parent of each entry that can keep its place, by row key
     * @return array<int|string, mixed> The rows
     */
    private static function keepUnmoved(
        array $rows,
        array $keeps
    ): array {
        foreach ($keeps as $key => $stored) {
            if (self::text($rows[$key], 'parent') === $stored) {
                $rows[$key] = self::withSavedParent($rows[$key]);
            }
        }

        return $rows;
    }

    /**
     * Keep the saved parent of each entry that stores no WordPress parent, and report the ones WordPress places elsewhere.
     *
     * Nothing tells whether such an entry moved here or in WordPress. Its parent is stored from this run on.
     *
     * @param  array<int|string, mixed>  $rows  The run's rows
     * @param  array<int|string, ?string>  $saved  The parent of each placed entry
     * @param  array<int|string, ?string>  $keeps  The stored parent of each entry that can keep its place, by row key
     * @param  ?string  $root  The root's entry ID, empty when the run keeps none and null when the tree never has one
     * @return array<int|string, mixed> The rows
     */
    private function keepUnrecorded(
        array $rows,
        array $saved,
        array $keeps,
        ?string $root
    ): array {
        foreach ($keeps as $key => $stored) {
            $row = $rows[$key];
            $entry = self::text($row, 'entry');

            // A blank parent already keeps the saved one, and the root is placed by its own rule
            if ($stored !== null || ! \is_array($row) || self::text($row, 'parent') === '' || $entry === $root) {
                continue;
            }

            $requested = self::requestedParent($row, $rows);
            $current = self::text($saved, $entry);

            // An entry below the root is listed at the top level, so the two name the same place
            if (($requested === $root ? '' : $requested) !== ($current === $root ? '' : $current)) {
                $this->reportKeptParent($key, $row, 'its WordPress parent is another one, and no earlier run recorded whether it moved in WordPress');
            }

            $rows[$key] = [...self::withSavedParent($row), 'record_parent' => '1'];
        }

        return $rows;
    }

    /**
     * Make a row keep the parent the saved tree gives its entry.
     *
     * @param  mixed  $row  The row
     * @return array<array-key, mixed> The row
     */
    private static function withSavedParent(
        mixed $row
    ): array {
        $kept = \is_array($row) ? $row : [];
        unset($kept['requested_parent_entry']);

        return [...$kept, 'parent' => ''];
    }

    /**
     * Find the parents the run names but does not carry.
     *
     * An entry whose parent cannot be found keeps the parent it has, and a new one is left to the tree builder,
     * which lists it at the top level.
     *
     * @param  array<int|string, mixed>  $rows  The run's rows
     * @param  array<int|string, ?string>  $saved  The parent of each placed entry
     * @return array<int|string, mixed> The rows, each with the parent entry found for it
     */
    private function findParents(
        array $rows,
        array $saved
    ): array {
        $found = [];

        foreach ($rows as $key => $row) {
            $parent = self::text($row, 'parent');

            if (! \is_array($row) || $parent === '' || $parent === '0' || isset($rows[$parent])) {
                continue;
            }

            // Siblings name the same parent, so look each one up once
            if (! \array_key_exists($parent, $found)) {
                $found[$parent] = $this->importedEntry($parent);
            }

            if ($found[$parent] !== null) {
                $rows[$key] = [...$row, 'requested_parent_entry' => $found[$parent]];
            } elseif (\array_key_exists(self::text($row, 'entry'), $saved)) {
                $rows[$key] = [...$row, 'parent' => ''];
                $this->reportKeptParent($key, $row, 'its WordPress parent has not been imported');
            }
        }

        return $rows;
    }

    /**
     * The entry an earlier run imported a WordPress post into.
     *
     * An entry is matched on its `wordpress_source`. One imported before that key existed holds only the bare post
     * ID, so it is matched on that. Copies made with "Create an additional file" are not the post's own entry, and
     * a post more than one entry claims is not guessed at.
     *
     * @param  string  $postId  The WordPress post ID
     * @return ?string The entry's ID, or null when no single entry is the post's
     */
    private function importedEntry(
        string $postId
    ): ?string {
        $id = WordPressSource::id($postId);

        if ($id === null || $this->sourceSite === null) {
            return null;
        }

        $stamped = EntryQueryHelper::query();
        $stamped->where('collection', $this->collection);
        $stamped->where('site', $this->site);
        WordPressSource::constrain($stamped, $id, WordPressSource::POST, $this->sourceSite);

        $bare = EntryQueryHelper::query();
        $bare->where('collection', $this->collection);
        $bare->where('site', $this->site);
        $bare->where('wordpress_post_id', $id);

        $matches = [];

        foreach ([[$stamped, true], [$bare, false]] as [$query, $hasSource]) {
            $entries = $query->get();

            // A query answers a collection of entries; the two checks only state the types
            // @pest-mutate-ignore: RemoveFunctionCall
            \assert(\is_iterable($entries));

            foreach ($entries as $entry) {
                // @pest-mutate-ignore: InstanceOfToTrue
                if (! $entry instanceof Entry) {
                    // @pest-mutate-ignore: ContinueToBreak
                    continue;
                }

                $slug = $entry->slug();

                if (\is_string($slug) && \preg_match('/_copy-\d+$/D', $slug) === 1) {
                    continue;
                }

                // An entry with a source is matched on it alone, whatever bare ID it also holds
                if ($hasSource || $this->isOlderImport($entry)) {
                    $matches[] = $entry->id();
                }
            }
        }

        return \count($matches) === 1 && \is_string($matches[0]) ? $matches[0] : null;
    }

    /**
     * Whether an entry holding a bare post ID can be the post's: it has no source, and names no other site.
     *
     * @param  Entry  $entry  The entry
     */
    private function isOlderImport(
        Entry $entry
    ): bool {
        $storedSite = $entry->get('wordpress_source_site');

        return WordPressSource::read($entry->get(WordPressSource::KEY)) === null
            && (! \is_string($storedSite) || $storedSite === $this->sourceSite);
    }

    /**
     * Keep an entry at the root, and nothing below it.
     *
     * Statamic refuses a root with children, so an entry whose parent is the root is listed at the top level.
     *
     * @param  array<int|string, mixed>  $rows  The run's rows
     * @param  array<int|string, ?string>  $saved  The parent of each placed entry
     * @param  string  $root  The root's entry ID
     * @return array<int|string, mixed> The rows
     */
    private static function keepRoot(
        array $rows,
        array $saved,
        string $root
    ): array {
        foreach ($rows as $key => $row) {
            if (! \is_array($row)) {
                continue;
            }

            $entry = self::text($row, 'entry');
            $isRoot = $entry === $root;

            // An entry that keeps its saved parent can be below a page that is only now the root
            $parent = self::text($row, 'parent') === '' ? self::text($saved, $entry) : self::requestedParent($row, $rows);

            if ($isRoot || $parent === $root) {
                unset($row['requested_parent_entry']);
                $rows[$key] = [...$row, 'parent' => '0', ...($isRoot ? ['saved_sibling_position' => 0] : [])];
            }
        }

        return $rows;
    }

    /**
     * Give an entry back its saved parent where the run would put it below itself.
     *
     * A run that carries a moved page but not the page it traded places with names a parent that is still saved
     * below it. The saved tree has no cycle, so each entry given its saved parent back is one step out of one. A
     * cycle among new entries alone has no saved parent to fall back on, and the tree builder reports it.
     *
     * @param  array<int|string, mixed>  $rows  The run's rows
     * @param  array<int|string, int|string>  $keys  The row key of each entry the run carries
     * @param  array<int|string, ?string>  $saved  The parent of each placed entry
     * @param  array<int|string, int|string>  $movable  The row key of each carried entry that still can be given its saved parent back
     * @return array<int|string, mixed> The rows
     */
    private function keepParentsOutOfCycles(
        array $rows,
        array $keys,
        array $saved,
        array $movable
    ): array {
        foreach ($movable as $entry => $key) {
            $row = $rows[$key];

            if (! \is_array($row) || self::text($row, 'parent') === '' || ! self::isBelowItself((string) $entry, $rows, $keys, $saved)) {
                continue;
            }

            unset($movable[$entry]);
            $rows[$key] = self::withSavedParent($row);
            $this->reportKeptParent($key, $row, 'its WordPress parent is below it in the saved tree');

            // The saved parent can close a cycle through an entry already passed, so check the others again
            return $this->keepParentsOutOfCycles($rows, $keys, $saved, $movable);
        }

        return $rows;
    }

    /**
     * Whether following an entry's parents leads back to it.
     *
     * @param  string  $entry  The entry ID
     * @param  array<int|string, mixed>  $rows  The run's rows
     * @param  array<int|string, int|string>  $keys  The row key of each entry the run carries
     * @param  array<int|string, ?string>  $saved  The parent of each placed entry
     */
    private static function isBelowItself(
        string $entry,
        array $rows,
        array $keys,
        array $saved
    ): bool {
        $at = $entry;

        // Each entry is passed once, so the walk ends even in a cycle the entry is not part of
        $left = $keys + $saved;
        unset($left['']);

        while (\array_key_exists($at, $left)) {
            unset($left[$at]);
            $row = isset($keys[$at]) ? $rows[$keys[$at]] : null;

            // An entry the run does not carry, or gives no parent, keeps its saved one
            $at = self::text($row, 'parent') === ''
                ? self::text($saved, $at)
                : self::requestedParent($row, $rows);

            if ($at === $entry) {
                return true;
            }
        }

        return false;
    }

    /**
     * The entry a row asks to be placed under.
     *
     * @param  mixed  $row  The row
     * @param  array<int|string, mixed>  $rows  The run's rows
     * @return string The parent's entry ID, or an empty string when the row names none the run or an earlier one imported
     */
    private static function requestedParent(
        mixed $row,
        array $rows
    ): string {
        $parent = self::text($row, 'requested_parent_entry');

        return $parent !== '' ? $parent : self::text($rows[self::text($row, 'parent')] ?? null, 'entry');
    }

    /**
     * Report an entry that keeps its saved parent instead of the one WordPress names.
     *
     * @param  int|string  $postId  The WordPress post ID
     * @param  array<array-key, mixed>  $row  The entry's row
     * @param  string  $reason  Why the WordPress parent was not applied
     */
    private function reportKeptParent(
        int|string $postId,
        array $row,
        string $reason
    ): void {
        ImportWarningManager::addWarning('content', 'saved_parent_kept', [
            'collection' => $this->collection,
            'site' => $this->site,
            'post_id' => (string) $postId,
            'title' => self::text($row, 'title'),
            'reason' => $reason,
        ]);
    }

    /**
     * Index the parent of each entry of a tree, in tree order.
     *
     * @param  array<mixed>  $branches  A level of the tree
     * @param  ?string  $parent  The entry above the level, or null for the top
     * @return array<int|string, ?string> Parent entry IDs by entry ID, with null for the top level
     */
    public static function parents(
        array $branches,
        ?string $parent = null
    ): array {
        $parents = [];

        foreach ($branches as $branch) {
            $entry = self::text($branch, 'entry');

            if (! \is_array($branch) || $entry === '') {
                continue;
            }

            $parents[$entry] = $parent;
            $children = $branch['children'] ?? null;

            // Entry IDs can be numeric, so the two lists are joined by key and not renumbered
            if (\is_array($children)) {
                $parents += self::parents($children, $entry);
            }
        }

        return $parents;
    }

    /**
     * Read a scalar value of a row as text.
     *
     * @param  mixed  $row  The row
     * @param  string  $key  The value's key
     * @return string The value, or an empty string when the row has none
     */
    private static function text(
        mixed $row,
        string $key
    ): string {
        $value = \is_array($row) ? ($row[$key] ?? null) : null;

        return \is_scalar($value) ? (string) $value : '';
    }
}
