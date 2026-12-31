<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities;

/**
 * Places the imported entries in the `points_of_interest` structure tree, and leaves every other
 * entry where it is (#55).
 *
 * The import owns only the entries it imports, so the importer's whole-tree writers do not
 * fit here: they would drop every curated entry the import does not know. This reads the
 * tree as each entry's parent, moves only the imported entries, and builds the tree again.
 * An entry that is not imported keeps its parent, so one under an imported entry moves with
 * it. Siblings keep their order, and an entry new to the tree comes after them.
 */
final class FacilityTreePlacer
{
    /**
     * The entries that could not go under their parent, because the parent sits under them.
     *
     * @var list<string>
     */
    private array $cycles = [];

    /**
     * Place the imported entries.
     *
     * @param  list<mixed>  $tree  The tree, as a collection tree holds it
     * @param  array<array-key, string|null>  $parents  The parent of each imported entry, keyed by entry id; null when WordPress names none
     * @return list<array<array-key, mixed>> The tree
     */
    public function place(array $tree, array $parents): array
    {
        $this->cycles = [];

        // Each entry's parent and the order entries appear in, read from the tree. PHP turns a
        // numeric id key into an int, so the keys are cast back to the strings the tree holds
        /** @var array<array-key, string|null> $parentOf */
        $parentOf = [];
        /** @var array<array-key, array<array-key, mixed>> $nodes */
        $nodes = [];
        $this->flatten($tree, null, $parentOf, $nodes);

        foreach (\array_keys($parents) as $id) {
            // Here the id is only an array key, which PHP stores the same either way
            // @pest-mutate-ignore: RemoveStringCast
            $id = (string) $id;

            if (! \array_key_exists($id, $nodes)) {
                $nodes[$id] = [];
            }
        }

        $parentOf = $this->withParents($parentOf, $parents);

        // An imported entry may not go under an entry that sits under it
        foreach (\array_keys($parents) as $id) {
            $id = (string) $id;

            if ($this->isUnder($parentOf[$id], $id, $parentOf)) {
                $parentOf[$id] = null;
                $this->cycles[] = $id;
            }
        }

        // A parent missing from the tree leaves its child at the root
        $children = [];

        foreach (\array_keys($nodes) as $id) {
            $id = (string) $id;
            $parent = $parentOf[$id] ?? null;
            $children[$parent !== null && isset($nodes[$parent]) ? $parent : ''][] = $id;
        }

        return $this->build('', $children, $nodes);
    }

    /**
     * Each entry's parent, as the tree will hold it once the imported entries are placed.
     *
     * @param  list<mixed>  $tree  The tree, as a collection tree holds it
     * @param  array<array-key, string|null>  $parents  The parent of each imported entry, keyed by entry id; null when WordPress names none
     * @return array<array-key, string|null> The parent entry id of each entry, keyed by entry id; null at the root
     */
    public function parentsOf(array $tree, array $parents): array
    {
        /** @var array<array-key, string|null> $parentOf */
        $parentOf = [];
        /** @var array<array-key, array<array-key, mixed>> $nodes */
        $nodes = [];
        $this->flatten($tree, null, $parentOf, $nodes);

        return $this->withParents($parentOf, $parents);
    }

    /**
     * Give each imported entry the parent WordPress names, or its present one when WordPress names none.
     *
     * @param  array<array-key, string|null>  $parentOf  Each entry's parent in the tree
     * @param  array<array-key, string|null>  $parents  The parent of each imported entry; null when WordPress names none
     * @return array<array-key, string|null> Each entry's parent; null at the root
     */
    private function withParents(array $parentOf, array $parents): array
    {
        foreach ($parents as $id => $parent) {
            $parentOf[$id] = $parent ?? $parentOf[$id] ?? null;
        }

        // A present parent that WordPress now puts under the entry gives way, so the entry goes to the root
        foreach (\array_keys($parents) as $id) {
            if ($parents[$id] === null && $this->isUnder($parentOf[$id], (string) $id, $parentOf)) {
                $parentOf[$id] = null;
            }
        }

        return $parentOf;
    }

    /**
     * The entries the last placement put at the root instead of under their parent, because
     * the parent sits under them.
     *
     * @return list<string> The entry ids
     */
    public function cycles(): array
    {
        return $this->cycles;
    }

    /**
     * Read each entry's parent, and its other keys, from a branch of the tree.
     *
     * @param  array<array-key, mixed>  $branch  The branch
     * @param  string|null  $parent  The entry the branch hangs from, or null at the root
     * @param  array<array-key, string|null>  $parentOf  Each entry's parent, filled in
     * @param  array<array-key, array<array-key, mixed>>  $nodes  Each entry's other keys, in tree order, filled in
     */
    private function flatten(array $branch, ?string $parent, array &$parentOf, array &$nodes): void
    {
        foreach ($branch as $node) {
            $id = \is_array($node) ? ($node['entry'] ?? null) : null;

            // A node that names no entry is not the import's to read or keep, and neither is
            // anything under it: a collection tree names an entry on every node
            if (! \is_string($id) && ! \is_int($id)) {
                continue;
            }

            $id = (string) $id;
            $parentOf[$id] = $parent;
            // array_diff_key() compares keys only, so the values carry nothing
            // @pest-mutate-ignore: TrueToFalse
            $nodes[$id] = \array_diff_key($node, ['entry' => true, 'children' => true]);

            $this->flatten(\is_array($node['children'] ?? null) ? $node['children'] : [], $id, $parentOf, $nodes);
        }
    }

    /**
     * Whether an entry is the given entry or sits under it.
     *
     * @param  string|null  $id  The entry to start from
     * @param  string  $ancestor  The entry to look for
     * @param  array<array-key, string|null>  $parentOf  Each entry's parent
     */
    private function isUnder(?string $id, string $ancestor, array $parentOf): bool
    {
        $seen = [];

        // With `||` a null id never ends the walk, so a test can only time out on it, never fail
        // @pest-mutate-ignore: BooleanAndToBooleanOr
        while ($id !== null && ! isset($seen[$id])) {
            if ($id === $ancestor) {
                return true;
            }

            // Only the key is read, through isset(), so the value carries nothing
            // @pest-mutate-ignore: TrueToFalse
            $seen[$id] = true;
            $id = $parentOf[$id] ?? null;
        }

        return false;
    }

    /**
     * Build the branch under an entry.
     *
     * @param  string  $parent  The entry, or '' for the root
     * @param  array<array-key, list<string>>  $children  Each entry's children, in order
     * @param  array<array-key, array<array-key, mixed>>  $nodes  Each entry's other keys
     * @return list<array<array-key, mixed>> The branch
     */
    private function build(string $parent, array $children, array $nodes): array
    {
        $branch = [];

        foreach ($children[$parent] ?? [] as $id) {
            $node = ['entry' => $id, ...$nodes[$id]];
            $below = $this->build($id, $children, $nodes);

            if ($below !== []) {
                $node['children'] = $below;
            }

            $branch[] = $node;
        }

        return $branch;
    }
}
