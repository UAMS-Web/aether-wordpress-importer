<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities;

use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\CollectionTree;

/**
 * Writes the Find-a-Doc `building` terms to Building and Building Complex entries in
 * `points_of_interest`, links each to its parking, and places them in the collection's tree (#55).
 *
 * A term with no matching building entry gets a `building` entry, or a `building_complex`
 * one when WordPress calls it a complex; a matched entry keeps its blueprint, so a Building
 * Division stays one. The parking link is written only where the blueprint asks whether
 * the facility has parking, so a division keeps inheriting its building's.
 *
 * The tree mirrors the WordPress hierarchy: each building goes under its term parent's
 * entry, and each parking entry under the lowest common ancestor of the buildings that
 * name it, or at the root when they share none. Every other entry keeps its place.
 */
final class BuildingFacilityImporter extends FacilityEntryWriter
{
    /**
     * The blueprint a new building entry is created on.
     */
    public const string BUILDING = 'building';

    /**
     * The blueprint a new building complex entry is created on.
     */
    public const string COMPLEX = 'building_complex';

    /**
     * The terms being written, in the order they are written.
     *
     * @var list<array{id: int|null, slug: string, title: string, termName: string, regionId: int|null, parentId: int|null, complex: bool, subtype: string, parkingId: int|null, photo: bool, photoId: int|null, brandOrganization: bool, values: array<string, mixed>}>
     */
    private array $buildings = [];

    /**
     * The parking entry ids, keyed by WordPress parking term id.
     *
     * @var array<int, string>
     */
    private array $parkingEntries = [];

    /**
     * The WordPress ids of the building-adjacent parking terms.
     *
     * @var array<int, true>
     */
    private array $adjacentParking = [];

    /**
     * Terms whose subtype the entry's blueprint does not offer.
     *
     * @var list<array{slug: string, subtype: string}>
     */
    private array $unmatchedSubtypes = [];

    /**
     * Terms naming a parking term no entry was written for.
     *
     * @var list<array{slug: string, parking_id: int}>
     */
    private array $unlinkedParking = [];

    /**
     * Whether the parking import ran, so its entries say which parking terms have one.
     */
    // import() sets it before anything reads it, so the default is never read
    // @pest-mutate-ignore: TrueToFalse
    private bool $parkingKnown = true;

    /**
     * Imports a building's photo, or null when the run brings no media in (#1054).
     *
     * @var (\Closure(int, string): ?string)|null
     */
    private ?\Closure $photoImporter = null;

    /**
     * The buildings whose photo was imported, keyed by the building's index.
     *
     * @var array<int, true>
     */
    private array $importedPhotos = [];

    /**
     * A subtype resolver for each blueprint, built once.
     *
     * @var array<string, PlaceSubtypeResolver>
     */
    private array $resolvers = [];

    /**
     * Import the building terms.
     *
     * @param  list<array<array-key, mixed>>  $terms  The building term records, each with its `acf` view
     * @param  list<array<array-key, mixed>>  $parkingTerms  The parking term records, to tell the building-adjacent one apart
     * @param  array<int, string>|null  $parkingEntries  The parking entry ids, keyed by WordPress parking term id, or null when the parking import did not run, so the parking link is left as it is
     * @param  array<int, string>  $regionNames  The WordPress `region` term names, keyed by term id
     * @param  string  $site  The Statamic site the entries belong to
     * @param  bool  $overwrite  Whether a matched entry's data is replaced. False leaves it, and its place in the tree, as they are
     * @param  list<string>  $keptParking  The parking entry ids the parking import left as they were, which keep their place too
     * @param  string  $sourceUrl  The `wp:base_blog_url` of the site the terms were read from, for each entry's `wordpress_source`
     * @param  (\Closure(int, string): ?string)|null  $photoImporter  Imports a photo by its WordPress attachment id for the building with the given slug, answering the asset path or null when it was not imported. Null when the run brings no media in, so every photo is reported
     * @return BuildingFacilityResult What was written
     */
    public function import(array $terms, array $parkingTerms, ?array $parkingEntries, array $regionNames, string $site, bool $overwrite, array $keptParking, string $sourceUrl, ?\Closure $photoImporter = null): BuildingFacilityResult
    {
        $collection = CollectionFacade::findByHandle(self::COLLECTION);

        if (! $collection instanceof StatamicCollection) {
            return new BuildingFacilityResult(collectionMissing: true, treeSaved: false);
        }

        $this->parkingKnown = $parkingEntries !== null;
        $this->parkingEntries = $parkingEntries ?? [];
        $this->adjacentParking = [];
        $this->unmatchedSubtypes = [];
        $this->unlinkedParking = [];
        $this->resolvers = [];
        $this->buildings = [];
        $this->photoImporter = $photoImporter;
        $this->importedPhotos = [];
        $sentinels = 0;

        foreach ($parkingTerms as $term) {
            $id = AcfValues::integer($term['id'] ?? null);

            if ($id !== null && ParkingFacilityMapper::isSentinel($term)) {
                // Only the key is read, through isset(), so the value carries nothing
                // @pest-mutate-ignore: TrueToFalse
                $this->adjacentParking[$id] = true;
            }
        }

        foreach ($terms as $term) {
            // The "None" term says a location is in no building
            if (BuildingFacilityMapper::isSentinel($term)) {
                $sentinels++;

                continue;
            }

            $this->buildings[] = BuildingFacilityMapper::map($term);
        }

        $result = $this->write($collection, $this->buildings, $regionNames, $site, $overwrite, $sourceUrl);
        $photos = [];
        $importedPhotos = [];
        $brands = [];

        foreach ($result['written'] as $index => $entry) {
            $building = $this->buildings[$index];

            // Only a written entry can take the photo or the brand organization by hand,
            // and a photo the run imported needs nothing
            if ($this->photoImported($index)) {
                $importedPhotos[] = $building['slug'];
            } elseif ($building['photo']) {
                $photos[] = $building['slug'];
            }

            if ($building['brandOrganization']) {
                $brands[] = $building['slug'];
            }
        }

        // A term that could not be written is reported as that, and nothing else
        $failedSlugs = \array_column($result['failed'], 'slug');
        $unmatchedSubtypes = self::withoutFailed($this->unmatchedSubtypes, $failedSlugs);
        $unlinkedParking = self::withoutFailed($this->unlinkedParking, $failedSlugs);

        // The entries are saved by now, so a tree that cannot be placed is reported beside them
        try {
            [$treeSaved, $cycles, $unplaced] = $this->placeInTree($collection, $result['written'], $result['kept'], $keptParking, $site);
            $treeError = null;
        } catch (\Exception $exception) {
            [$treeSaved, $cycles, $unplaced] = [false, [], []];
            $treeError = $exception->getMessage();
        }

        return new BuildingFacilityResult(
            collectionMissing: false,
            treeSaved: $treeSaved,
            created: $result['created'],
            updated: $result['updated'],
            unchanged: $result['unchanged'],
            sentinels: $sentinels,
            unmatchedRegions: $result['unmatchedRegions'],
            unmatchedSubtypes: $unmatchedSubtypes,
            unlinkedParking: $unlinkedParking,
            photos: $photos,
            brandOrganizations: $brands,
            failed: $result['failed'],
            treeCycles: $cycles,
            unplacedParents: $unplaced,
            treeError: $treeError,
            importedPhotos: $importedPhotos,
        );
    }

    /**
     * {@inheritDoc}
     */
    protected function family(): string
    {
        return 'building';
    }

    /**
     * {@inheritDoc}
     */
    protected function blueprintFor(int $index): string
    {
        return $this->buildings[$index]['complex'] ? self::COMPLEX : self::BUILDING;
    }

    /**
     * The mapped values, with the subtype spread across the blueprint's radios and the
     * parking link.
     *
     * {@inheritDoc}
     */
    protected function valuesFor(int $index, Entry $entry, array $values): array
    {
        $building = $this->buildings[$index];
        $blueprint = $entry->blueprint();

        // An entry in a collection with blueprints always resolves one, so the check only narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue, RemoveEarlyReturn
        if (! $blueprint instanceof Blueprint) {
            return $values;
        }

        if ($building['subtype'] !== '') {
            $subtypes = $this->resolver($blueprint)->resolve($building['subtype']);

            if ($subtypes === []) {
                $this->unmatchedSubtypes[] = ['slug' => $building['slug'], 'subtype' => $building['subtype']];

                // The write replaces the entry's data with these values, so a subtype the blueprint cannot
                // take would drop the one the entry has. It keeps its own instead (#892)
                $subtypes = $this->ownSubtypes($entry, $this->resolver($blueprint));
            }

            $values = [...$values, ...$subtypes];
        }

        // The photo is imported where the run brings media in. One that is not imported is left
        // to be added by hand, so the entry keeps any photo it already has (#1054)
        if ($blueprint->hasField('photo') === true && $building['photo']) {
            $values['photo'] = $this->importPhoto($index) ?? $entry->get('photo');
        }

        // Only a blueprint that asks whether there is parking takes the link
        $parkingId = $building['parkingId'];

        if ($blueprint->hasField('parking_query') !== true) {
            return $values;
        }

        // Without the parking import nothing says where the link goes, so the entry keeps its own
        if (! $this->parkingKnown) {
            return [...$values, ...self::ownParkingLink($entry)];
        }

        if ($parkingId === null) {
            return $values;
        }

        if (isset($this->adjacentParking[$parkingId])) {
            // Building-adjacent parking is parking with no facility to name
            $values['parking_query'] = true;
            $values['parking_facility'] = null;
        } elseif (isset($this->parkingEntries[$parkingId])) {
            $values['parking_query'] = true;
            $values['parking_facility'] = $this->parkingEntries[$parkingId];
        } else {
            // The parking term was not written, which says nothing about the link the entry has
            $values = [...$values, ...self::ownParkingLink($entry)];
            $this->unlinkedParking[] = ['slug' => $building['slug'], 'parking_id' => $parkingId];
        }

        return $values;
    }

    /**
     * Import a building's photo.
     *
     * @param  int  $index  The building's position in the list written
     * @return string|null The asset path, or null when the run brings no media in, the term
     *                     names no attachment id, or the attachment was not imported
     */
    private function importPhoto(int $index): ?string
    {
        $building = $this->buildings[$index];
        $id = $building['photoId'];

        if ($id === null || ! $this->photoImporter instanceof \Closure) {
            return null;
        }

        $path = ($this->photoImporter)($id, $building['slug']);

        if (! \is_string($path) || $path === '') {
            return null;
        }

        // Only the key is read, through isset(), so the value carries nothing
        // @pest-mutate-ignore: TrueToFalse
        $this->importedPhotos[$index] = true;

        return $path;
    }

    /**
     * Whether a building's photo was imported.
     *
     * @param  int  $index  The building's position in the list written
     */
    private function photoImported(int $index): bool
    {
        return isset($this->importedPhotos[$index]);
    }

    /**
     * The subtype an entry already has.
     *
     * @param  Entry  $entry  The entry
     * @param  PlaceSubtypeResolver  $resolver  The resolver for the entry's blueprint
     * @return array<string, mixed> The value of each subtype radio, keyed by field handle, null where the entry has none
     */
    private function ownSubtypes(Entry $entry, PlaceSubtypeResolver $resolver): array
    {
        $own = [];

        // A radio the entry leaves empty comes back null, which the write drops with every other empty value
        foreach ($resolver->handles() as $handle) {
            $own[$handle] = $entry->get($handle);
        }

        return $own;
    }

    /**
     * The parking link an entry already has.
     *
     * @param  Entry  $entry  The entry
     * @return array{parking_query: mixed, parking_facility: mixed} The two fields of the link
     */
    private static function ownParkingLink(Entry $entry): array
    {
        return ['parking_query' => $entry->get('parking_query'), 'parking_facility' => $entry->get('parking_facility')];
    }

    /**
     * The subtype resolver for a blueprint.
     *
     * @param  Blueprint  $blueprint  The blueprint
     */
    private function resolver(Blueprint $blueprint): PlaceSubtypeResolver
    {
        // A saved blueprint always has a string handle, and its fields are always fields, so the
        // cast and the check only narrow the type
        // @pest-mutate-ignore: RemoveStringCast
        $handle = (string) $blueprint->handle();

        if (! isset($this->resolvers[$handle])) {
            $fields = [];

            foreach ($blueprint->fields()->all() as $field) {
                // @pest-mutate-ignore: InstanceOfToTrue
                $fieldHandle = $field instanceof Field ? $field->handle() : null;

                if (\is_string($fieldHandle)) {
                    $fields[$fieldHandle] = $field->config();
                }
            }

            $this->resolvers[$handle] = new PlaceSubtypeResolver($fields);
        }

        return $this->resolvers[$handle];
    }

    /**
     * Place the written buildings, and the parking entries they name, in the tree.
     *
     * @param  StatamicCollection  $collection  The `points_of_interest` collection
     * @param  array<int, Entry>  $written  The written entries, keyed by the building's index
     * @param  array<int, Entry>  $kept  The entries left as they were, keyed by the building's index
     * @param  list<string>  $keptParking  The parking entry ids left as they were
     * @param  string  $site  The Statamic site
     * @return array{0: bool, 1: list<string>, 2: list<array{slug: string, parent_id: int}>} Whether the tree was saved, the slugs placed at the root to avoid a cycle, and the buildings whose parent term has no entry
     *
     * @throws \Exception When the stored tree is not valid or cannot be saved
     */
    private function placeInTree(StatamicCollection $collection, array $written, array $kept, array $keptParking, string $site): array
    {
        $structure = $collection->structure();

        if (! $structure instanceof CollectionStructure) {
            return [false, [], []];
        }

        $tree = $structure->in($site) ?? $structure->makeTree($site, []);

        // A structure always answers a tree for the site, stored or made, so the check only narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue, RemoveEarlyReturn, FalseToTrue, RemoveArrayItem
        if (! $tree instanceof CollectionTree) {
            return [false, [], []];
        }

        $current = $tree->tree();

        // A stored tree is already a list, so array_values() only narrows the type
        // @pest-mutate-ignore: UnwrapArrayValues
        $current = \is_array($current) ? \array_values($current) : [];

        $placer = new FacilityTreePlacer;
        $currentParents = $placer->parentsOf($current);

        // Each building's entry id, keyed by its WordPress term id. One left as it was is here
        // too, so a new building finds it as a parent
        $entryByTerm = [];
        $slugs = [];

        foreach ($written + $kept as $index => $entry) {
            $id = $entry->id();
            $termId = $this->buildings[$index]['id'];

            // A saved entry's id is always a string. A term with no id is never read back from
            // the index, since the loops below skip it, so indexing it under '' changes nothing
            // @pest-mutate-ignore: BooleanAndToBooleanOr
            if (\is_string($id) && $termId !== null) {
                $entryByTerm[$termId] = $id;
                $slugs[$id] = $this->buildings[$index]['slug'];
            }
        }

        // A building goes under its term parent's entry, or at the root. One whose parent term
        // has no entry stays where it is, a new one at the root, and is reported
        $parents = [];
        $unplaced = [];

        foreach ($written as $index => $entry) {
            $building = $this->buildings[$index];
            $id = $building['id'] === null ? null : ($entryByTerm[$building['id']] ?? null);

            if ($id === null) {
                continue;
            }

            $parentId = $building['parentId'];

            if ($parentId === null) {
                $parents[$id] = null;
            } elseif (isset($entryByTerm[$parentId])) {
                $parents[$id] = $entryByTerm[$parentId];
            } else {
                $parents[$id] = $currentParents[$id] ?? null;
                $unplaced[] = ['slug' => $building['slug'], 'parent_id' => $parentId];
            }
        }

        // The buildings' ancestors, as the tree will hold them. A union rather than a spread,
        // because a spread renumbers the integer keys PHP makes of numeric entry ids
        $parentOf = $parents + $currentParents;

        // A parking entry goes under the lowest common ancestor of the buildings naming it
        /** @var array<string, list<string>> $namedBy */
        $namedBy = [];

        foreach (\array_keys($written + $kept) as $index) {
            $building = $this->buildings[$index];
            $parkingId = $building['parkingId'];
            $id = $building['id'] === null ? null : ($entryByTerm[$building['id']] ?? null);

            if ($id !== null && $parkingId !== null && isset($this->parkingEntries[$parkingId])) {
                $namedBy[$this->parkingEntries[$parkingId]][] = $id;
            }
        }

        // A parking entry no building names goes to the root
        foreach (\array_diff($this->parkingEntries, $keptParking) as $parking) {
            $parents[$parking] = isset($namedBy[$parking]) ? self::commonAncestor($namedBy[$parking], $parentOf) : null;
        }

        $placed = $placer->place($current, $parents);
        $cycles = \array_map(static fn (string $id): string => $slugs[$id] ?? $id, $placer->cycles());

        if ($placed === $current) {
            return [false, $cycles, $unplaced];
        }

        $tree->tree($placed);
        $tree->save();

        return [true, $cycles, $unplaced];
    }

    /**
     * The items that name none of the failed terms.
     *
     * @template T of array{slug: string}
     *
     * @param  list<T>  $items  The items, each naming a term by slug
     * @param  list<string>  $failedSlugs  The slugs of the terms that could not be written
     * @return list<T> The items
     */
    private static function withoutFailed(array $items, array $failedSlugs): array
    {
        return \array_values(\array_filter($items, static fn (array $item): bool => ! \in_array($item['slug'], $failedSlugs, true)));
    }

    /**
     * The lowest entry every one of the buildings is, or sits under.
     *
     * @param  list<string>  $buildings  The building entry ids
     * @param  array<array-key, string|null>  $parentOf  Each entry's parent entry id
     * @return string|null The entry id, or null when they share none
     */
    private static function commonAncestor(array $buildings, array $parentOf): ?string
    {
        // Each building's chain, from itself up to the root; PHP turns a numeric id key into an int
        /** @var list<array<array-key, true>> $chains */
        $chains = [];

        foreach ($buildings as $building) {
            $chain = [];
            $id = $building;

            // With `||` a null id never ends the walk, so a test can only time out on it, never fail
            // @pest-mutate-ignore: BooleanAndToBooleanOr
            while ($id !== null && ! isset($chain[$id])) {
                // Only the key is read, through isset(), so the value carries nothing
                // @pest-mutate-ignore: TrueToFalse
                $chain[$id] = true;
                $id = $parentOf[$id] ?? null;
            }

            $chains[] = $chain;
        }

        // The first entry up the first chain that every chain holds
        foreach (\array_keys($chains[0]) as $candidate) {
            foreach ($chains as $chain) {
                if (! isset($chain[$candidate])) {
                    continue 2;
                }
            }

            return (string) $candidate;
        }

        return null;
    }
}
