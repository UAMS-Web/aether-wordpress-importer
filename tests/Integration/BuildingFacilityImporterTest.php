<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Entries\Entry;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy as TaxonomyFacade;
use Statamic\Facades\Term as TermFacade;
use Statamic\Fields\Blueprint;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\CollectionTree;
use Statamic\Taxonomies\Taxonomy;
use Statamic\Taxonomies\Term;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\BuildingFacilityImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\BuildingFacilityResult;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Writes Find-a-Doc `building` terms to Building and Building Complex entries in
 * `facilities`, links their parking, and places them in the tree (#55).
 *
 * The blueprints carry the fields of `aether-campus`'s `building`, `building_complex` and
 * `building_division`, reduced to those the import writes, with a two-level subtype chain;
 * the division has no `parking_query`, which is what shows it keeps inheriting its parking.
 *
 * Base class: `StatamicTestCase` (`tests/Integration`). A structured collection, its
 * blueprints and a taxonomy are reachable under Testbench, so this runs in the standalone gate.
 *
 * @command  php vendor/bin/pest tests/Integration/BuildingFacilityImporterTest.php
 */
beforeEach(function (): void {
    config(['statamic.search.indexes' => []]);

    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
    ]);

    $collection = CollectionFacade::make('facilities');
    $collection->sites(['default']);
    $collection->structureContents(['max_depth' => 4]);
    $collection->save();

    $common = ['title', 'name', 'alternate_name', 'streetaddress', 'city', 'state', 'zip', 'regions', 'map', 'google_business_profile_cid_query', 'google_business_profile_cid', 'brand_organization_query', 'globallocationnumber', 'same_as', 'additional_type'];
    $radio = static fn (array $options, array $if): array => ['type' => 'radio', 'options' => array_map(static fn (mixed $key): array => ['key' => $key, 'value' => $key], $options), 'if' => $if];

    $blueprints = [
        'building' => [
            ...array_fill_keys([...$common, 'parking_query', 'parking_facility'], []),
            'subtype_building' => $radio(['Wikidata_Building_Q41176', 'Wikidata_MedicalFacility_Q4260475'], ['schema_object' => 'equals empty']),
            'subtype_building_medicalfacility' => $radio(['Wikidata_MedicalFacility_Q4260475', 'SchemaOrg_Hospital'], ['subtype_building' => 'equals Wikidata_MedicalFacility_Q4260475']),
        ],
        'building_complex' => [
            ...array_fill_keys([...$common, 'parking_query', 'parking_facility'], []),
            'subtype_complex' => $radio(['Wikidata_BuildingComplex_Q1497364', 'Wikidata_MedicalFacility_Q4260475'], ['schema_object' => 'equals empty']),
        ],
        'building_division' => [
            ...array_fill_keys(['title', 'name', 'parking_facility'], []),
            'subtype_division' => $radio(['Wikidata_Building_Q41176'], ['schema_object' => 'equals empty']),
        ],
        'parking_facility' => array_fill_keys(['title', 'name'], []),
    ];

    foreach ($blueprints as $handle => $fields) {
        $blueprint = BlueprintFacade::make($handle);
        $blueprint->setNamespace('collections.facilities');
        $blueprint->setContents(['fields' => array_map(
            static fn (string $field, array $config): array => ['handle' => $field, 'field' => $config !== [] ? $config : ['type' => match ($field) {
                'alternate_name', 'same_as', 'additional_type' => 'replicator',
                'regions' => 'terms',
                'parking_facility' => 'entries',
                'google_business_profile_cid_query', 'brand_organization_query', 'parking_query' => 'toggle',
                default => 'text',
            }]],
            array_keys($fields),
            $fields
        )]);
        $blueprint->save();
    }

    $taxonomy = TaxonomyFacade::make('regions');

    if (! $taxonomy instanceof Taxonomy) {
        throw new RuntimeException('Could not make the regions taxonomy.');
    }

    $taxonomy->sites(['default']);
    $taxonomy->save();

    $term = TermFacade::make('central-arkansas');

    if (! $term instanceof Term) {
        throw new RuntimeException('Term::make() did not return a concrete term.');
    }

    $term->taxonomy('regions');
    $term->dataForLocale('default', ['title' => 'Central Arkansas']);
    $term->save();
});

afterEach(function (): void {
    // Blueprints are not Stache items, so their YAML outlives the process unless deleted
    foreach (['building', 'building_complex', 'building_division', 'parking_facility'] as $handle) {
        $blueprint = BlueprintFacade::find("collections.facilities.{$handle}");

        if ($blueprint instanceof Blueprint) {
            $blueprint->delete();
        }
    }
});

/**
 * A building term record with the given slug, name, parent and `acf.names` view.
 *
 * @param  array<string, mixed>  $names  The `acf.names` members
 * @return array<string, mixed> The record
 */
function buildingTerm(int $id, string $slug, string $name, array $names = [], int $parent = 0): array
{
    return MigrationApiFixtures::record('terms/building', [
        'id' => $id,
        'slug' => $slug,
        'name' => $name,
        'parent' => $parent,
        'acf' => ['names' => $names],
    ]);
}

/**
 * The building-adjacent parking sentinel's term record.
 *
 * @return array<string, mixed> The record
 */
function buildingAdjacentParking(): array
{
    return MigrationApiFixtures::record('terms/parking', ['id' => 900, 'slug' => 'none-building-adjacent-parking', 'name' => 'None / Building-Adjacent Parking']);
}

/**
 * Save a curated facilities entry.
 *
 * @param  array<string, mixed>  $data  The entry's data
 */
function buildingCurated(string $slug, string $blueprint, array $data): Entry
{
    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->collection('facilities');
    $entry->blueprint($blueprint);
    $entry->locale('default');
    $entry->slug($slug);
    $entry->data($data);
    $entry->save();

    return $entry;
}

/**
 * Read a facilities entry back by slug.
 */
function buildingEntry(string $slug): Entry
{
    foreach (EntryFacade::all() as $entry) {
        if ($entry instanceof Entry && $entry->collectionHandle() === 'facilities' && $entry->slug() === $slug) {
            return $entry;
        }
    }

    throw new RuntimeException("No facilities entry {$slug}.");
}

/**
 * The number of facilities entries.
 */
function buildingCount(): int
{
    $count = 0;

    foreach (EntryFacade::all() as $entry) {
        if ($entry instanceof Entry && $entry->collectionHandle() === 'facilities') {
            $count++;
        }
    }

    return $count;
}

/**
 * The handle of an entry's blueprint.
 */
function buildingBlueprint(Entry $entry): string
{
    $blueprint = $entry->blueprint();

    return $blueprint instanceof Blueprint ? (string) $blueprint->handle() : '';
}

/**
 * An entry's id, which a saved entry always has.
 */
function buildingId(Entry $entry): string
{
    $id = $entry->id();

    return is_string($id) ? $id : throw new RuntimeException('The entry has no id.');
}

/**
 * The facilities tree, with each entry named by slug.
 *
 * @return list<array<string, mixed>> The tree
 */
function buildingTree(): array
{
    $collection = CollectionFacade::findByHandle('facilities');
    $structure = $collection instanceof StatamicCollection ? $collection->structure() : null;
    $tree = $structure instanceof CollectionStructure ? $structure->in('default') : null;

    if (! $tree instanceof CollectionTree) {
        return [];
    }

    $slugs = [];

    foreach (EntryFacade::all() as $entry) {
        $id = $entry instanceof Entry ? $entry->id() : null;

        if ($entry instanceof Entry && is_string($id)) {
            $slugs[$id] = $entry->slug();
        }
    }

    $name = static function (array $branch) use (&$name, $slugs): array {
        return array_map(static function (mixed $node) use ($name, $slugs): array {
            $node = is_array($node) ? $node : [];
            $id = $node['entry'] ?? null;
            $named = ['entry' => is_string($id) ? ($slugs[$id] ?? null) : null];

            if (is_array($node['children'] ?? null)) {
                $named['children'] = $name($node['children']);
            }

            return $named;
        }, array_values($branch));
    };

    $branch = $tree->tree();

    return $name(is_array($branch) ? $branch : []);
}

/**
 * Import building terms, with the given parking entries and the building-adjacent sentinel.
 *
 * @param  list<array<string, mixed>>  $terms  The building term records
 * @param  array<int, string>  $parking  The parking entry ids, keyed by WordPress term id
 */
function buildingImport(array $terms, array $parking = []): BuildingFacilityResult
{
    return new BuildingFacilityImporter()->import($terms, [buildingAdjacentParking()], $parking, [7 => 'Central Arkansas'], 'default');
}

it('creates a building and a complex on the blueprint the subtype names', function (): void {
    $result = buildingImport([
        buildingTerm(1, 'outpatient-center', 'Outpatient Center', [
            'facility_name' => 'Outpatient Center',
            'facility_place_subtype' => 'building',
            'facility_place_subtype_building' => 'SchemaOrg_Hospital',
            'facility_streetaddress' => '4301 W Markham St',
            'facility_city' => 'Little Rock',
            'facility_state' => 'AR',
            'facility_zip' => '72205',
            'facility_region' => 7,
            'facility_map' => ['lat' => 34.75, 'lng' => -92.32],
            'facility_alternatename' => ['schema_alternatename' => [['schema_alternatename_text' => 'OPC']]],
            'facility_google_cid_query' => '1',
            'facility_google_cid' => ['schema_google_cid' => '123'],
            'facility_globallocationnumber' => ['schema_globallocationnumber' => '0614141000012'],
            'facility_brandorg_query' => ['schema_brandorg_query' => '0'],
        ]),
        buildingTerm(2, 'main-campus', 'Main Campus', [
            'facility_place_subtype' => 'complex',
            'facility_place_subtype_complex' => 'Wikidata_MedicalFacility_Q4260475',
        ]),
    ]);

    $building = buildingEntry('outpatient-center');
    $complex = buildingEntry('main-campus');

    expect($result->created)->toBe(2)
        ->and(buildingBlueprint($building))->toBe('building')
        ->and($building->get('title'))->toBe('Outpatient Center')
        ->and($building->get('subtype_building'))->toBe('Wikidata_MedicalFacility_Q4260475')
        ->and($building->get('subtype_building_medicalfacility'))->toBe('SchemaOrg_Hospital')
        ->and($building->get('streetaddress'))->toBe('4301 W Markham St')
        ->and($building->get('city'))->toBe('Little Rock')
        ->and($building->get('state'))->toBe('AR')
        ->and($building->get('zip'))->toBe('72205')
        ->and($building->get('regions'))->toBe('central-arkansas')
        ->and($building->get('map'))->toBe('34.75, -92.32')
        ->and($building->get('google_business_profile_cid_query'))->toBeTrue()
        ->and($building->get('google_business_profile_cid'))->toBe('123')
        ->and($building->get('globallocationnumber'))->toBe('0614141000012')
        ->and($building->get('brand_organization_query'))->toBeFalse()
        ->and($building->get('alternate_name'))->toBeArray()->toHaveCount(1)
        ->and(buildingBlueprint($complex))->toBe('building_complex')
        ->and($complex->get('title'))->toBe('Main Campus')
        ->and($complex->get('subtype_complex'))->toBe('Wikidata_MedicalFacility_Q4260475')
        ->and($result->unmatchedSubtypes)->toBe([]);
});

it('writes to the entry with the slug, keeping its blueprint', function (): void {
    buildingCurated('medical-tower', 'building_division', ['title' => 'Tower (curated)']);

    $result = buildingImport([buildingTerm(1, 'medical-tower', 'Medical Tower', ['facility_name' => 'Medical Tower', 'facility_parking' => 50])], [50 => 'deck-id']);

    $entry = buildingEntry('medical-tower');

    expect($result->created)->toBe(0)
        ->and($result->updated)->toBe(1)
        ->and(buildingCount())->toBe(1)
        ->and(buildingBlueprint($entry))->toBe('building_division')
        ->and($entry->get('title'))->toBe('Medical Tower')
        ->and($entry->get('parking_facility'))->toBeNull()
        ->and($result->unlinkedParking)->toBe([]);
});

it('writes to the building entry with the title when no slug matches', function (): void {
    buildingCurated('uams-eye-institute', 'building', ['title' => 'Eye Institute', 'city' => 'Little Rock']);

    $result = buildingImport([buildingTerm(1, 'eye-institute', 'Eye Institute', ['facility_name' => 'Eye Institute', 'facility_city' => 'Conway'])]);

    $entry = buildingEntry('uams-eye-institute');

    expect($result->updated)->toBe(1)
        ->and(buildingCount())->toBe(1)
        ->and($entry->get('city'))->toBe('Conway');
});

it('makes a bare entry from a term that carries only a name', function (): void {
    $result = buildingImport([buildingTerm(1, 'west-wing', 'West Wing &amp; Annex')]);

    $entry = buildingEntry('west-wing');

    expect($result->created)->toBe(1)
        ->and(buildingBlueprint($entry))->toBe('building')
        ->and($entry->data() instanceof Collection ? $entry->data()->all() : null)->toBe(['title' => 'West Wing & Annex', 'name' => 'West Wing & Annex']);
});

it('links a building to its parking entry, and building-adjacent parking to none', function (): void {
    buildingCurated('annex', 'building', ['title' => 'Annex', 'parking_query' => true, 'parking_facility' => 'old-deck']);

    $result = buildingImport([
        buildingTerm(1, 'tower', 'Tower', ['facility_parking' => 50]),
        buildingTerm(2, 'annex', 'Annex', ['facility_parking' => 900]),
        buildingTerm(3, 'clinic', 'Clinic', ['facility_parking' => 51]),
    ], [50 => 'deck-id']);

    expect(buildingEntry('tower')->get('parking_query'))->toBeTrue()
        ->and(buildingEntry('tower')->get('parking_facility'))->toBe('deck-id')
        ->and(buildingEntry('annex')->get('parking_query'))->toBeTrue()
        ->and(buildingEntry('annex')->get('parking_facility'))->toBeNull()
        ->and(buildingEntry('clinic')->get('parking_query'))->toBeNull()
        ->and($result->unlinkedParking)->toBe([['slug' => 'clinic', 'parking_id' => 51]]);
});

it('skips the None term', function (): void {
    $result = buildingImport([buildingTerm(1, '_none', 'None'), buildingTerm(2, 'tower', 'Tower')]);

    expect($result->sentinels)->toBe(1)
        ->and($result->created)->toBe(1)
        ->and(buildingCount())->toBe(1);
});

it('reports a subtype the blueprint does not offer, a photo and a brand organization', function (): void {
    $result = buildingImport([buildingTerm(1, 'arena', 'Arena', [
        'facility_place_subtype' => 'building',
        'facility_place_subtype_building' => 'Wikidata_Arena_Q641226',
        'facility_photo' => 42,
        'facility_brandorg' => ['schema_brandorg' => 77],
    ])]);

    expect($result->unmatchedSubtypes)->toBe([['slug' => 'arena', 'subtype' => 'Wikidata_Arena_Q641226']])
        ->and($result->photos)->toBe(['arena'])
        ->and($result->brandOrganizations)->toBe(['arena'])
        ->and(buildingEntry('arena')->get('subtype_building'))->toBeNull();
});

it('places buildings under their term parents and parking under the buildings that share it', function (): void {
    $curated = buildingCurated('curated-garage', 'parking_facility', ['title' => 'Curated Garage']);
    $shared = buildingCurated('shared-deck', 'parking_facility', ['title' => 'Shared Deck']);
    $own = buildingCurated('own-deck', 'parking_facility', ['title' => 'Own Deck']);
    $unnamed = buildingCurated('unnamed-deck', 'parking_facility', ['title' => 'Unnamed Deck']);
    $stray = buildingCurated('stray-deck', 'parking_facility', ['title' => 'Stray Deck']);

    // The stray deck sits under the curated garage, and moves under the one building naming it.
    // Saved entries are already in the structured collection's tree, so they come before the
    // entries the import places
    $collection = CollectionFacade::findByHandle('facilities');
    $structure = $collection instanceof StatamicCollection ? $collection->structure() : null;

    if (! $structure instanceof CollectionStructure) {
        throw new RuntimeException('The collection has no structure.');
    }

    $tree = $structure->in('default') ?? $structure->makeTree('default', []);

    if (! $tree instanceof CollectionTree) {
        throw new RuntimeException('The collection has no tree.');
    }

    $tree->tree([['entry' => buildingId($curated), 'children' => [['entry' => buildingId($stray)]]]]);
    $tree->save();

    $result = buildingImport([
        buildingTerm(1, 'campus', 'Campus'),
        buildingTerm(2, 'tower-one', 'Tower One', ['facility_parking' => 50], 1),
        buildingTerm(3, 'tower-two', 'Tower Two', ['facility_parking' => 50], 1),
        buildingTerm(4, 'clinic', 'Clinic', ['facility_parking' => 51], 2),
        buildingTerm(5, 'outlier', 'Outlier', ['facility_parking' => 52], 99),
    ], [50 => buildingId($shared), 51 => buildingId($own), 52 => buildingId($stray), 53 => buildingId($unnamed)]);

    expect($result->treeSaved)->toBeTrue()
        ->and(buildingTree())->toBe([
            ['entry' => 'curated-garage'],
            ['entry' => 'unnamed-deck'],
            ['entry' => 'campus', 'children' => [
                ['entry' => 'shared-deck'],
                ['entry' => 'tower-one', 'children' => [
                    ['entry' => 'clinic', 'children' => [['entry' => 'own-deck']]],
                ]],
                ['entry' => 'tower-two'],
            ]],
            ['entry' => 'outlier', 'children' => [['entry' => 'stray-deck']]],
        ])
        ->and($result->unplacedParents)->toBe([['slug' => 'outlier', 'parent_id' => 99]]);
});

it('leaves a building in place when its parent term was not written, and refuses a slug a parking entry holds', function (): void {
    $grounds = buildingCurated('grounds', 'building', ['title' => 'Grounds']);
    $tower = buildingCurated('tower', 'building', ['title' => 'Tower']);
    buildingCurated('campus', 'parking_facility', ['title' => 'Campus Deck']);

    $collection = CollectionFacade::findByHandle('facilities');
    $structure = $collection instanceof StatamicCollection ? $collection->structure() : null;
    $tree = $structure instanceof CollectionStructure ? ($structure->in('default') ?? $structure->makeTree('default', [])) : null;

    if (! $tree instanceof CollectionTree) {
        throw new RuntimeException('The collection has no tree.');
    }

    $tree->tree([['entry' => buildingId($grounds), 'children' => [['entry' => buildingId($tower)]]]]);
    $tree->save();

    $result = buildingImport([
        buildingTerm(1, 'campus', 'Campus'),
        buildingTerm(2, 'tower', 'Tower', ['facility_place_subtype' => 'building', 'facility_place_subtype_building' => 'Wikidata_Arena_Q641226'], 1),
    ]);

    expect(array_column($result->failed, 'slug'))->toBe(['campus'])
        ->and(buildingEntry('campus')->get('title'))->toBe('Campus Deck')
        ->and(buildingBlueprint(buildingEntry('campus')))->toBe('parking_facility')
        ->and($result->unplacedParents)->toBe([['slug' => 'tower', 'parent_id' => 1]])
        ->and(buildingTree())->toBe([
            ['entry' => 'grounds', 'children' => [['entry' => 'tower']]],
            ['entry' => 'campus'],
        ]);
});

it('matches a title among the building entries only', function (): void {
    buildingCurated('eye-deck', 'parking_facility', ['title' => 'Eye Institute']);

    $result = buildingImport([buildingTerm(1, 'eye-institute', 'Eye Institute', ['facility_name' => 'Eye Institute'])]);

    expect($result->created)->toBe(1)
        ->and(buildingBlueprint(buildingEntry('eye-institute')))->toBe('building')
        ->and(buildingEntry('eye-deck')->get('name'))->toBeNull();
});

it('leaves the parking link alone when the parking import did not run', function (): void {
    buildingCurated('annex', 'building', ['title' => 'Annex', 'parking_query' => true, 'parking_facility' => 'old-deck']);

    $result = new BuildingFacilityImporter()->import(
        [buildingTerm(1, 'annex', 'Annex', ['facility_parking' => 50]), buildingTerm(2, 'clinic', 'Clinic', ['facility_parking' => 51])],
        [],
        null,
        [],
        'default'
    );

    expect(buildingEntry('annex')->get('parking_facility'))->toBe('old-deck')
        ->and(buildingEntry('clinic')->get('parking_query'))->toBeNull()
        ->and($result->unlinkedParking)->toBe([]);
});

it('writes nothing on a re-run that reads the same values', function (): void {
    $deck = buildingCurated('deck', 'parking_facility', ['title' => 'Deck']);
    $terms = [
        buildingTerm(1, 'campus', 'Campus', ['facility_place_subtype' => 'complex', 'facility_place_subtype_complex' => 'Wikidata_BuildingComplex_Q1497364']),
        buildingTerm(2, 'tower', 'Tower', ['facility_region' => 7, 'facility_parking' => 50, 'facility_alternatename' => ['schema_alternatename' => [['schema_alternatename_text' => 'T']]]], 1),
        buildingTerm(3, 'annex', 'Annex', ['facility_parking' => 900], 1),
    ];

    buildingImport($terms, [50 => buildingId($deck)]);
    $tree = buildingTree();
    $result = buildingImport($terms, [50 => buildingId($deck)]);

    expect($result->created)->toBe(0)
        ->and($result->updated)->toBe(0)
        ->and($result->unchanged)->toBe(3)
        ->and($result->treeSaved)->toBeFalse()
        ->and(buildingCount())->toBe(4)
        ->and(buildingTree())->toBe($tree);
});

it('writes nothing when the facilities collection is missing', function (): void {
    $collection = CollectionFacade::findByHandle('facilities');

    if ($collection instanceof StatamicCollection) {
        $collection->delete();
    }

    $result = buildingImport([buildingTerm(1, 'tower', 'Tower')]);

    expect($result->collectionMissing)->toBeTrue()
        ->and($result->created)->toBe(0);
});
