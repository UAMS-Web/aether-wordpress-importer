<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Entries\Entry;
use Statamic\Events\CollectionTreeSaved;
use Statamic\Events\CollectionTreeSaving;
use Statamic\Events\EntrySaving;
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
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\BuildingFacilityMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\BuildingFacilityResult;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\FacilityEntryWriter;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Writes Find-a-Doc `building` terms to Building and Building Complex entries in
 * `points_of_interest`, links their parking, and places them in the tree (#55).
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

    $collection = CollectionFacade::make('points_of_interest');
    $collection->sites(['default']);
    $collection->structureContents(['max_depth' => 4]);
    $collection->save();

    $common = ['title', 'name', 'alternate_name', 'address', 'regions', 'map', 'google_business_profile_cid_query', 'google_business_profile_cid', 'brand_organization_query', 'globallocationnumber', 'same_as', 'additional_type'];
    $radio = static fn (array $options, array $if): array => ['type' => 'radio', 'options' => array_map(static fn (mixed $key): array => ['key' => $key, 'value' => $key], $options), 'if' => $if];

    $blueprints = [
        'building' => [
            ...array_fill_keys([...$common, 'parking_query', 'parking_facility', 'entrances', 'brand_organization'], []),
            'photo' => ['type' => 'assets', 'container' => 'images', 'max_files' => 1],
            'subtype_building' => $radio(['Wikidata_Building_Q41176', 'Wikidata_MedicalFacility_Q4260475'], ['schema_object' => 'equals empty']),
            'subtype_building_medicalfacility' => $radio(['Wikidata_MedicalFacility_Q4260475', 'SchemaOrg_Hospital'], ['subtype_building' => 'equals Wikidata_MedicalFacility_Q4260475']),
        ],
        'building_complex' => [
            ...array_fill_keys([...$common, 'parking_query', 'parking_facility'], []),
            'subtype_complex' => $radio(['Wikidata_BuildingComplex_Q1497364', 'Wikidata_MedicalFacility_Q4260475'], ['schema_object' => 'equals empty']),
        ],
        'building_division' => [
            ...array_fill_keys(['title', 'name', 'parking_facility_inherit_query', 'parking_facility'], []),
            'subtype_division' => $radio(['Wikidata_Building_Q41176', 'Wikidata_Wing_Q1125776'], ['schema_object' => 'equals empty']),
        ],
        'parking_facility' => array_fill_keys(['title', 'name'], []),
    ];

    foreach ($blueprints as $handle => $fields) {
        $blueprint = BlueprintFacade::make($handle);
        $blueprint->setNamespace('collections.points_of_interest');
        $blueprint->setContents(['fields' => array_map(
            static fn (string $field, array $config): array => ['handle' => $field, 'field' => $config !== [] ? $config : ['type' => match ($field) {
                'alternate_name', 'same_as', 'additional_type' => 'replicator',
                'regions' => 'terms',
                'parking_facility' => 'entries',
                'google_business_profile_cid_query', 'brand_organization_query', 'parking_query', 'parking_facility_inherit_query' => 'toggle',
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
        $blueprint = BlueprintFacade::find("collections.points_of_interest.{$handle}");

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

    $entry->collection('points_of_interest');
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
        if ($entry instanceof Entry && $entry->collectionHandle() === 'points_of_interest' && $entry->slug() === $slug) {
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
        if ($entry instanceof Entry && $entry->collectionHandle() === 'points_of_interest') {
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
    $collection = CollectionFacade::findByHandle('points_of_interest');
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
 * @param  bool  $overwrite  Whether an existing entry's data is replaced
 * @param  list<string>  $keptParking  The parking entries the parking import left as they were
 * @param  string  $sourceUrl  The site the terms were read from, for each entry's `wordpress_source`
 * @param  (Closure(int, string): ?string)|null  $photos  The photo importer a run with media passes, or null for a run without
 */
function buildingImport(array $terms, array $parking = [], bool $overwrite = true, array $keptParking = [], string $sourceUrl = '', ?Closure $photos = null): BuildingFacilityResult
{
    return new BuildingFacilityImporter()->import($terms, [buildingAdjacentParking()], $parking, [7 => 'Central Arkansas'], 'default', $overwrite, $keptParking, $sourceUrl, $photos);
}

/**
 * An address as the `address` field stores it, holding a city.
 *
 * @param  string  $city  The city
 * @param  array<string, string>  $more  Other subfields
 * @return array<string, string> The stored address
 */
function buildingAddress(string $city, array $more = []): array
{
    return ['preset' => 'american', 'city' => $city, ...$more];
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
        ->and($building->get('address'))->toBe([
            'preset' => 'american',
            'street_address' => '4301 W Markham St',
            'city' => 'Little Rock',
            'state_province_region' => 'AR',
            'postal_code' => '72205',
        ])
        ->and($building->get('regions'))->toBe('central-arkansas')
        ->and($building->get('map'))->toBe(['lat' => 34.75, 'lng' => -92.32])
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

it('keeps the subtype an entry has when the imported one is not offered by its blueprint, and reports it', function (): void {
    buildingCurated('f-wing', 'building_division', ['title' => 'F Wing', 'subtype_division' => 'Wikidata_Wing_Q1125776']);

    $result = buildingImport([buildingTerm(1, 'f-wing', 'F Wing', [
        'facility_place_subtype' => 'building',
        'facility_place_subtype_building' => 'SchemaOrg_Hospital',
    ])]);

    expect($result->unmatchedSubtypes)->toBe([['slug' => 'f-wing', 'subtype' => 'SchemaOrg_Hospital']])
        ->and(buildingEntry('f-wing')->get('subtype_division'))->toBe('Wikidata_Wing_Q1125776');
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
    buildingCurated('uams-eye-institute', 'building', ['title' => 'Eye Institute', 'address' => buildingAddress('Little Rock')]);

    $result = buildingImport([buildingTerm(1, 'eye-institute', 'Eye Institute', ['facility_name' => 'Eye Institute', 'facility_city' => 'Conway'])]);

    $entry = buildingEntry('uams-eye-institute');

    expect($result->updated)->toBe(1)
        ->and(buildingCount())->toBe(1)
        ->and($entry->get('address'))->toBe(buildingAddress('Conway'));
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

it('imports a photo through the importer a run with media passes, and reports none (#1054)', function (): void {
    $calls = [];
    $photos = static function (int $id, string $slug) use (&$calls): string {
        $calls[] = [$id, $slug];

        return "buildings/{$slug}.jpg";
    };

    $result = buildingImport([buildingTerm(1, 'arena', 'Arena', ['facility_photo' => '42'])], photos: $photos);

    expect($calls)->toBe([[42, 'arena']])
        ->and(buildingEntry('arena')->get('photo'))->toBe('buildings/arena.jpg')
        ->and($result->importedPhotos)->toBe(['arena'])
        ->and($result->photos)->toBe([]);
});

it('reports a photo the run could not import, and keeps the one the entry has (#1054)', function (?Closure $photos, string $value): void {
    buildingCurated('arena', 'building', ['title' => 'Arena', 'photo' => 'buildings/by-hand.jpg']);

    $result = buildingImport([buildingTerm(1, 'arena', 'Arena', ['facility_photo' => $value])], photos: $photos);

    expect($result->photos)->toBe(['arena'])
        ->and($result->importedPhotos)->toBe([])
        ->and(buildingEntry('arena')->get('photo'))->toBe('buildings/by-hand.jpg');
})->with([
    'a run without media' => [null, '42'],
    'an attachment that did not import' => [static fn (int $id, string $slug): ?string => null, '42'],
    'an attachment that imported to a blank path' => [static fn (int $id, string $slug): string => '', '42'],
    'a value that is not an attachment id' => [static fn (int $id, string $slug): string => throw new RuntimeException('The importer was asked for a photo with no id.'), 'photo.jpg'],
]);

it('imports no photo for a building whose term has none, and asks for none (#1054)', function (): void {
    $result = buildingImport([buildingTerm(1, 'arena', 'Arena')], photos: static fn (int $id, string $slug): string => throw new RuntimeException('The importer was asked for a photo the term does not have.'));

    expect($result->importedPhotos)->toBe([])
        ->and($result->photos)->toBe([])
        ->and(buildingEntry('arena')->get('photo'))->toBeNull();
});

it('reports the photo of an entry whose blueprint has no photo field, and asks for none (#1054)', function (): void {
    buildingCurated('wing', 'building_division', ['title' => 'Wing']);

    $result = buildingImport([buildingTerm(1, 'wing', 'Wing', ['facility_photo' => '42'])], photos: static fn (int $id, string $slug): string => throw new RuntimeException('The importer was asked for a photo the blueprint cannot hold.'));

    expect($result->photos)->toBe(['wing'])
        ->and($result->importedPhotos)->toBe([])
        ->and(buildingBlueprint(buildingEntry('wing')))->toBe('building_division');
});

it('keeps the photo of an entry whose term has none (#1294)', function (): void {
    buildingCurated('arena', 'building', ['title' => 'Arena', 'photo' => 'buildings/old.jpg']);

    $result = buildingImport([buildingTerm(1, 'arena', 'Arena')], photos: static fn (int $id, string $slug): string => 'buildings/new.jpg');

    expect(buildingEntry('arena')->get('photo'))->toBe('buildings/old.jpg')
        ->and($result->photos)->toBe([])
        ->and($result->importedPhotos)->toBe([]);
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
    $collection = CollectionFacade::findByHandle('points_of_interest');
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

    $collection = CollectionFacade::findByHandle('points_of_interest');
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

it('keeps the number the host adds to a title another entry holds', function (): void {
    // The host's title listener saves a second "Tower" as "Tower (2)" (#698)
    buildingCurated('tower', 'building', ['title' => 'Tower', 'name' => 'Tower']);
    buildingCurated('tower-annex', 'building', ['title' => 'Tower (12)', 'name' => 'Tower']);

    $result = buildingImport([buildingTerm(1, 'tower-annex', 'Tower')]);

    expect([$result->created, $result->updated, $result->unchanged])->toBe([0, 0, 1])
        ->and(buildingEntry('tower-annex')->get('title'))->toBe('Tower (12)');
});

it('keeps only the title number and still writes the fields after it', function (): void {
    // The host numbers titles alone, so a numbered name is the importer's to restore (#698)
    buildingCurated('tower', 'building', ['title' => 'Tower', 'name' => 'Tower']);
    buildingCurated('tower-annex', 'building', ['title' => 'Tower (12)', 'name' => 'Tower (3)']);

    $result = buildingImport([buildingTerm(1, 'tower-annex', 'Tower')]);

    expect([$result->created, $result->updated, $result->unchanged])->toBe([0, 1, 0])
        ->and(buildingEntry('tower-annex')->get('title'))->toBe('Tower (12)')
        ->and(buildingEntry('tower-annex')->get('name'))->toBe('Tower');
});

it('restores a numbered title when only an entry in another collection holds it', function (): void {
    // The host numbers a title only against its own collection (#698)
    CollectionFacade::make('pages')->save();
    $page = EntryFacade::make();

    if (! $page instanceof Entry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $page->collection('pages');
    $page->locale('default');
    $page->slug('tower');
    $page->data(['title' => 'Tower']);
    $page->save();
    buildingCurated('tower-annex', 'building', ['title' => 'Tower (2)', 'name' => 'Tower']);

    $result = buildingImport([buildingTerm(1, 'tower-annex', 'Tower')]);

    expect([$result->created, $result->updated, $result->unchanged])->toBe([0, 1, 0])
        ->and(buildingEntry('tower-annex')->get('title'))->toBe('Tower');
});

it('restores a numbered title no other entry holds, or one the host did not number', function (string $title, bool $held): void {
    if ($held) {
        buildingCurated('tower', 'building', ['title' => 'Tower', 'name' => 'Tower']);
    }

    buildingCurated('tower-annex', 'building', ['title' => $title, 'name' => 'Tower']);

    $result = buildingImport([buildingTerm(1, 'tower-annex', 'Tower')]);

    expect([$result->created, $result->updated, $result->unchanged])->toBe([0, 1, 0])
        ->and(buildingEntry('tower-annex')->get('title'))->toBe('Tower');
})->with([
    'no other entry holds the title' => ['Tower (2)', false],
    'text before the title' => ['East Tower (2)', true],
    'text after the number' => ['Tower (2) East', true],
    'no space before the number' => ['Tower(2)', true],
    'a word in place of the number' => ['Tower (two)', true],
    'no number' => ['Tower ()', true],
]);

it('leaves the parking link alone when the parking import did not run', function (): void {
    buildingCurated('annex', 'building', ['title' => 'Annex', 'parking_query' => true, 'parking_facility' => 'old-deck']);

    $result = new BuildingFacilityImporter()->import(
        [buildingTerm(1, 'annex', 'Annex', ['facility_city' => 'Little Rock', 'facility_parking' => 50]), buildingTerm(2, 'clinic', 'Clinic', ['facility_parking' => 51])],
        [],
        null,
        [],
        'default',
        true,
        [],
        ''
    );

    expect(buildingEntry('annex')->get('parking_facility'))->toBe('old-deck')
        ->and(buildingEntry('annex')->get('address'))->toBe(buildingAddress('Little Rock'))
        ->and(buildingEntry('clinic')->get('parking_query'))->toBeNull()
        ->and($result->unlinkedParking)->toBe([]);
});

it('leaves the parking link alone when the parking term it names was not written, and reports it', function (): void {
    buildingCurated('tower', 'building', ['title' => 'Tower', 'address' => buildingAddress('Conway'), 'parking_query' => true, 'parking_facility' => 'deck-id']);

    $result = buildingImport([buildingTerm(1, 'tower', 'Tower', ['facility_city' => 'Little Rock', 'facility_parking' => 50])]);

    expect(buildingEntry('tower')->get('parking_query'))->toBeTrue()
        ->and(buildingEntry('tower')->get('parking_facility'))->toBe('deck-id')
        ->and(buildingEntry('tower')->get('address'))->toBe(buildingAddress('Little Rock'))
        ->and($result->unlinkedParking)->toBe([['slug' => 'tower', 'parking_id' => 50]]);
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

it('leaves none of the old address fields on an entry a re-run overwrites (#1041)', function (): void {
    buildingCurated('tower', 'building', ['title' => 'Tower', 'streetaddress' => '1 Old St', 'city' => 'Conway', 'state' => 'AR', 'zip' => '72032']);

    $result = buildingImport([buildingTerm(1, 'tower', 'Tower', ['facility_streetaddress' => '4301 W Markham St', 'facility_city' => 'Little Rock'])]);
    $data = buildingEntry('tower')->data();

    expect($result->updated)->toBe(1)
        ->and($data instanceof Collection ? $data->all() : null)->toBe([
            'title' => 'Tower',
            'name' => 'Tower',
            'address' => ['preset' => 'american', 'street_address' => '4301 W Markham St', 'city' => 'Little Rock'],
        ]);
});

it('writes nothing over an address that says the same in another order or with blank subfields', function (): void {
    $saved = ['postal_code' => '72205', 'address_line_2' => null, 'country' => '', 'city' => 'Little Rock', 'preset' => 'american'];
    buildingCurated('tower', 'building', ['title' => 'Tower', 'name' => 'Tower', 'address' => $saved]);

    $result = buildingImport([buildingTerm(1, 'tower', 'Tower', ['facility_city' => 'Little Rock', 'facility_zip' => '72205'])]);

    expect([$result->created, $result->updated, $result->unchanged])->toBe([0, 0, 1])
        ->and(buildingEntry('tower')->get('address'))->toBe($saved);
});

it('writes nothing on a re-run to an entry whose only addition is the record of an edit', function (): void {
    $terms = [buildingTerm(1, 'tower', 'Tower', ['facility_city' => 'Little Rock'])];
    buildingImport($terms);

    $entry = buildingEntry('tower');
    $entry->set('updated_at', 1_765_000_000);
    $entry->set('updated_by', 'editor-id');
    $entry->save();

    $result = buildingImport($terms);
    $entry = buildingEntry('tower');

    expect([$result->created, $result->updated, $result->unchanged])->toBe([0, 0, 1])
        ->and($entry->get('updated_at'))->toBe(1_765_000_000)
        ->and($entry->get('updated_by'))->toBe('editor-id');
});

it('writes nothing when the facilities collection is missing', function (): void {
    $collection = CollectionFacade::findByHandle('points_of_interest');

    if ($collection instanceof StatamicCollection) {
        $collection->delete();
    }

    $result = buildingImport([buildingTerm(1, 'tower', 'Tower')]);

    expect($result->collectionMissing)->toBeTrue()
        ->and($result->created)->toBe(0)
        ->and($result->treeSaved)->toBeFalse();
});

/**
 * Whether a tree holds a node with children, which only the import's placing makes.
 *
 * @param  mixed  $branch  The tree
 */
function buildingNested(mixed $branch): bool
{
    foreach (is_array($branch) ? $branch : [] as $node) {
        if (is_array($node) && ($node['children'] ?? []) !== []) {
            return true;
        }
    }

    return false;
}

/**
 * Save a curated facilities entry under a given id.
 */
function buildingCuratedWithId(string $id, string $slug, string $blueprint): Entry
{
    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->id($id);
    $entry->collection('points_of_interest');
    $entry->blueprint($blueprint);
    $entry->locale('default');
    $entry->slug($slug);
    $entry->data(['title' => ucwords(str_replace('-', ' ', $slug))]);
    $entry->save();

    return $entry;
}

/**
 * Replace the facilities tree.
 *
 * @param  list<array<string, mixed>>  $branch  The tree
 */
function buildingSetTree(array $branch): void
{
    $collection = CollectionFacade::findByHandle('points_of_interest');
    $structure = $collection instanceof StatamicCollection ? $collection->structure() : null;
    $tree = $structure instanceof CollectionStructure ? ($structure->in('default') ?? $structure->makeTree('default', [])) : null;

    if (! $tree instanceof CollectionTree) {
        throw new RuntimeException('The collection has no tree.');
    }

    $tree->tree($branch);
    $tree->save();
}

it('reports only what the failed term was, matching slugs exactly', function (): void {
    Event::listen(EntrySaving::class, static function (EntrySaving $event): void {
        if ($event->entry instanceof Entry && $event->entry->slug() === '10') {
            throw new RuntimeException('The disk is full.');
        }
    });

    $arena = ['facility_place_subtype' => 'building', 'facility_place_subtype_building' => 'Wikidata_Arena_Q641226'];
    $result = buildingImport([buildingTerm(1, '10', 'Ten', $arena), buildingTerm(2, '1e1', 'Ten Again', $arena)]);

    expect(array_column($result->failed, 'slug'))->toBe(['10'])
        ->and($result->unmatchedSubtypes)->toBe([['slug' => '1e1', 'subtype' => 'Wikidata_Arena_Q641226']]);
});

it('reports a tree that cannot be saved beside the entries it wrote, and nothing it placed', function (): void {
    Event::listen(CollectionTreeSaving::class, static function (CollectionTreeSaving $event): void {
        if ($event->tree instanceof CollectionTree && buildingNested($event->tree->tree())) {
            throw new RuntimeException('The tree is locked.');
        }
    });

    $result = buildingImport([buildingTerm(1, 'campus', 'Campus'), buildingTerm(2, 'tower', 'Tower', [], 1), buildingTerm(3, 'wing', 'Wing', [], 99)]);

    expect($result->created)->toBe(3)
        ->and($result->treeError)->toBe('The tree is locked.')
        ->and($result->treeSaved)->toBeFalse()
        ->and($result->treeCycles)->toBe([])
        ->and($result->unplacedParents)->toBe([]);
});

it('saves the tree it places', function (): void {
    $nested = false;

    Event::listen(CollectionTreeSaved::class, static function (CollectionTreeSaved $event) use (&$nested): void {
        $nested = $nested || ($event->tree instanceof CollectionTree && buildingNested($event->tree->tree()));
    });

    $result = buildingImport([buildingTerm(1, 'campus', 'Campus'), buildingTerm(2, 'tower', 'Tower', [], 1)]);

    expect($result->treeSaved)->toBeTrue()
        ->and($nested)->toBeTrue();
});

it('writes the buildings and places no tree when the collection has no structure', function (): void {
    $collection = CollectionFacade::findByHandle('points_of_interest');

    if ($collection instanceof StatamicCollection) {
        $collection->delete();
    }

    $flat = CollectionFacade::make('points_of_interest');
    $flat->sites(['default']);
    $flat->save();

    $result = buildingImport([buildingTerm(1, 'campus', 'Campus'), buildingTerm(2, 'tower', 'Tower', [], 99)]);

    expect($result->created)->toBe(2)
        ->and($result->treeSaved)->toBeFalse()
        ->and($result->unplacedParents)->toBe([])
        ->and($result->treeError)->toBeNull();
});

it('places nothing by a written term with no id, and goes on to the terms after it', function (): void {
    $deck = buildingCurated('deck', 'parking_facility', ['title' => 'Deck']);

    $result = buildingImport([
        buildingTerm(0, 'loose', 'Loose', ['facility_parking' => 50]),
        buildingTerm(1, 'campus', 'Campus'),
        buildingTerm(2, 'tower', 'Tower', ['facility_parking' => 50], 1),
        buildingTerm(3, 'annex', 'Annex', ['facility_parking' => 50], 1),
    ], [50 => buildingId($deck)]);

    expect($result->created)->toBe(4)
        ->and(buildingTree())->toBe([
            ['entry' => 'loose'],
            ['entry' => 'campus', 'children' => [['entry' => 'deck'], ['entry' => 'tower'], ['entry' => 'annex']]],
        ]);
});

it('puts shared parking under the ancestor the stored tree gives buildings it could not place, whatever their ids', function (): void {
    buildingCuratedWithId('100', 'root-hall', 'building');
    buildingCuratedWithId('200', 'a-hall', 'building');
    buildingCuratedWithId('300', 'b-one', 'building');
    buildingCuratedWithId('400', 'b-two', 'building');
    buildingCuratedWithId('500', 'k-deck', 'parking_facility');
    buildingSetTree([
        ['entry' => '100', 'children' => [['entry' => '200', 'children' => [['entry' => '300']]], ['entry' => '400']]],
        ['entry' => '500'],
    ]);

    $result = buildingImport([
        buildingTerm(11, 'b-one', 'B One', ['facility_parking' => 60], 98),
        buildingTerm(12, 'b-two', 'B Two', ['facility_parking' => 60], 99),
    ], [60 => '500']);

    expect($result->unplacedParents)->toBe([['slug' => 'b-one', 'parent_id' => 98], ['slug' => 'b-two', 'parent_id' => 99]])
        ->and(buildingTree())->toBe([
            ['entry' => 'root-hall', 'children' => [
                ['entry' => 'a-hall', 'children' => [['entry' => 'b-one']]],
                ['entry' => 'b-two'],
                ['entry' => 'k-deck'],
            ]],
        ]);
});

it('keeps a place under its parent when WordPress names none, and moves it when WordPress does (#1298)', function (): void {
    buildingCuratedWithId('100', 'campus', 'building');
    buildingCuratedWithId('200', 'eye-center', 'building');
    buildingCuratedWithId('300', 'east', 'building');
    buildingCuratedWithId('400', 'west', 'building');
    buildingCuratedWithId('500', 'unnamed-deck', 'parking_facility');
    buildingCuratedWithId('600', 'split-deck', 'parking_facility');
    buildingCuratedWithId('700', 'east-deck', 'parking_facility');
    buildingSetTree([
        ['entry' => '100', 'children' => [['entry' => '200'], ['entry' => '500'], ['entry' => '600'], ['entry' => '700']]],
        ['entry' => '300'],
        ['entry' => '400'],
    ]);

    // No building names the first deck, and the two that name the second share no ancestor
    $import = static fn (int $parent = 0): BuildingFacilityResult => buildingImport([
        buildingTerm(1, 'campus', 'Campus'),
        buildingTerm(2, 'eye-center', 'Eye Center', [], $parent),
        buildingTerm(3, 'east', 'East', ['facility_parking' => 51]),
        buildingTerm(4, 'west', 'West', ['facility_parking' => 51]),
        buildingTerm(5, 'annex', 'Annex', ['facility_parking' => 52], 3),
    ], [50 => '500', 51 => '600', 52 => '700']);

    $first = $import();
    $kept = [
        ['entry' => 'campus', 'children' => [['entry' => 'eye-center'], ['entry' => 'unnamed-deck'], ['entry' => 'split-deck']]],
        ['entry' => 'east', 'children' => [['entry' => 'annex', 'children' => [['entry' => 'east-deck']]]]],
        ['entry' => 'west'],
    ];

    expect($first->unplacedParents)->toBe([])
        ->and($first->treeCycles)->toBe([])
        ->and(buildingTree())->toBe($kept)
        // A second import moves nothing
        ->and($import()->treeSaved)->toBeFalse()
        ->and(buildingTree())->toBe($kept);

    $import(4);

    expect(buildingTree())->toBe([
        ['entry' => 'campus', 'children' => [['entry' => 'unnamed-deck'], ['entry' => 'split-deck']]],
        ['entry' => 'east', 'children' => [['entry' => 'annex', 'children' => [['entry' => 'east-deck']]]]],
        ['entry' => 'west', 'children' => [['entry' => 'eye-center']]],
    ]);
});

it('puts shared parking under the ancestor of a building that only kept its place (#1298)', function (): void {
    buildingCuratedWithId('100', 'medical-center', 'building');
    buildingCuratedWithId('200', 'eye-center', 'building');
    buildingCuratedWithId('300', 'deck', 'parking_facility');
    buildingSetTree([['entry' => '100', 'children' => [['entry' => '200']]], ['entry' => '300']]);

    buildingImport([
        buildingTerm(1, 'medical-center', 'Medical Center'),
        buildingTerm(2, 'medical-towers', 'Medical Towers', ['facility_parking' => 50], 1),
        buildingTerm(3, 'eye-center', 'Eye Center', ['facility_parking' => 50]),
    ], [50 => '300']);

    expect(buildingTree())->toBe([
        ['entry' => 'medical-center', 'children' => [['entry' => 'eye-center'], ['entry' => 'deck'], ['entry' => 'medical-towers']]],
    ]);
});

it('puts shared parking where WordPress has the buildings, when one of them was under the other here (#1298)', function (): void {
    buildingCuratedWithId('100', 'wing', 'building');
    buildingCuratedWithId('200', 'tower', 'building');
    buildingCuratedWithId('300', 'deck', 'parking_facility');
    buildingSetTree([['entry' => '100', 'children' => [['entry' => '200']]], ['entry' => '300']]);

    $result = buildingImport([
        buildingTerm(1, 'wing', 'Wing', ['facility_parking' => 50], 2),
        buildingTerm(2, 'tower', 'Tower', ['facility_parking' => 50]),
    ], [50 => '300']);

    expect($result->treeCycles)->toBe([])
        ->and(buildingTree())->toBe([
            ['entry' => 'tower', 'children' => [['entry' => 'wing'], ['entry' => 'deck']]],
        ]);
});

it('stops climbing at a building already met, when two buildings name each other as parent and share parking', function (): void {
    $deck = buildingCurated('deck', 'parking_facility', ['title' => 'Deck']);

    $result = buildingImport([
        buildingTerm(1, 'east', 'East', ['facility_parking' => 50], 2),
        buildingTerm(2, 'west', 'West', ['facility_parking' => 50], 1),
    ], [50 => buildingId($deck)]);

    expect($result->treeCycles)->toBe(['east'])
        ->and(buildingTree())->toBe([
            ['entry' => 'east', 'children' => [['entry' => 'deck'], ['entry' => 'west']]],
        ]);
});

it('counts a cleared or a one-item parking link as already written', function (): void {
    $deck = buildingCurated('deck', 'parking_facility', ['title' => 'Deck']);
    buildingCurated('blank', 'building', ['title' => 'Blank', 'name' => 'Blank', 'parking_query' => true, 'parking_facility' => '']);
    buildingCurated('emptied', 'building', ['title' => 'Emptied', 'name' => 'Emptied', 'parking_query' => true, 'parking_facility' => []]);
    buildingCurated('listed', 'building', ['title' => 'Listed', 'name' => 'Listed', 'parking_query' => true, 'parking_facility' => [buildingId($deck)]]);

    $result = buildingImport([
        buildingTerm(1, 'blank', 'Blank', ['facility_parking' => 900]),
        buildingTerm(2, 'emptied', 'Emptied', ['facility_parking' => 900]),
        buildingTerm(3, 'listed', 'Listed', ['facility_parking' => 50]),
    ], [50 => buildingId($deck)]);

    expect([$result->created, $result->updated, $result->unchanged])->toBe([0, 0, 3]);
});

it('writes the mapped values as they are when a writer adds none, past a value that clears an empty field', function (): void {
    // An empty address says what an absent one does; a switch stored as false is a value, so null clears it
    buildingCurated('annex', 'building', ['title' => 'Annex', 'name' => 'Annex', 'address' => [], 'parking_query' => false]);

    $writer = new class extends FacilityEntryWriter
    {
        /**
         * The building family.
         */
        protected function family(): string
        {
            return 'building';
        }

        /**
         * The building blueprint.
         *
         * @param  int  $index  The facility's position
         */
        protected function blueprintFor(int $index): string
        {
            return 'building';
        }

        /**
         * Write the facilities to the default site.
         *
         * @param  StatamicCollection  $collection  The `points_of_interest` collection
         * @param  list<array{id: int|null, slug: string, title: string, termName: string, regionId: int|null, values: array<string, mixed>, ...}>  $facilities  The facilities
         * @return array{created: int, updated: int, unchanged: int} The counts
         */
        public function run(StatamicCollection $collection, array $facilities): array
        {
            $result = $this->write($collection, $facilities, [], 'default', true, '');

            return ['created' => $result['created'], 'updated' => $result['updated'], 'unchanged' => $result['unchanged']];
        }
    };

    $facility = BuildingFacilityMapper::map(buildingTerm(1, 'annex', 'Annex'));
    $facility['values'] = ['title' => 'Annex', 'name' => 'Annex', 'address' => null, 'globallocationnumber' => '0614141000012', 'parking_query' => null];
    $collection = CollectionFacade::findByHandle('points_of_interest');

    if (! $collection instanceof StatamicCollection) {
        throw new RuntimeException('The collection is missing.');
    }

    expect($writer->run($collection, [$facility]))->toBe(['created' => 0, 'updated' => 1, 'unchanged' => 0])
        ->and(buildingEntry('annex')->get('globallocationnumber'))->toBe('0614141000012')
        ->and(buildingEntry('annex')->get('address'))->toBeNull()
        ->and(buildingEntry('annex')->get('parking_query'))->toBeNull();
});

it('replaces what was added by hand on a re-run, keeping the id and blueprint, and publishes the entry', function (): void {
    $terms = [buildingTerm(1, 'tower', 'Tower', ['facility_city' => 'Little Rock', 'facility_parking' => 50])];
    $deck = buildingCurated('deck', 'parking_facility', ['title' => 'Deck']);
    buildingImport($terms, [50 => buildingId($deck)]);

    $entry = buildingEntry('tower');
    $id = $entry->id();
    $blueprint = buildingBlueprint($entry);
    $parking = $entry->get('parking_facility');
    $entry->set('address', buildingAddress('Conway', ['postal_code' => '72205']));
    $entry->set('parking_facility', 'another-deck');
    $entry->published(false);
    $entry->save();

    $result = buildingImport($terms, [50 => buildingId($deck)]);
    $entry = buildingEntry('tower');

    expect([$result->created, $result->updated, $result->unchanged])->toBe([0, 1, 0])
        ->and($entry->id())->toBe($id)
        ->and(buildingBlueprint($entry))->toBe($blueprint)
        ->and($entry->published())->toBeTrue()
        ->and($entry->get('address'))->toBe(buildingAddress('Little Rock'))
        ->and($parking)->not->toBeNull()
        ->and($entry->get('parking_facility'))->toBe($parking);
});

it('keeps a parking link added by hand to a building or a division that names no parking (#1294)', function (): void {
    buildingCurated('tower', 'building', ['title' => 'Tower', 'parking_query' => true, 'parking_facility' => 'by-hand']);
    buildingCurated('wing', 'building_division', ['title' => 'Wing', 'parking_facility_inherit_query' => false, 'parking_facility' => 'by-hand']);

    $terms = [buildingTerm(1, 'tower', 'Tower'), buildingTerm(2, 'wing', 'Wing')];
    buildingImport($terms);
    buildingImport($terms);

    expect(buildingEntry('tower')->get('parking_query'))->toBeTrue()
        ->and(buildingEntry('tower')->get('parking_facility'))->toBe('by-hand')
        ->and(buildingEntry('wing')->get('parking_facility_inherit_query'))->toBeFalse()
        ->and(buildingEntry('wing')->get('parking_facility'))->toBe('by-hand');
});

it('clears the parking link of a division that names parking, which it inherits (#1294)', function (): void {
    buildingCurated('wing', 'building_division', ['title' => 'Wing', 'parking_facility_inherit_query' => false, 'parking_facility' => 'deck-id']);

    buildingImport([buildingTerm(1, 'wing', 'Wing', ['facility_parking' => 50])], [50 => 'deck-id']);

    expect(buildingEntry('wing')->get('parking_facility'))->toBeNull()
        ->and(buildingEntry('wing')->get('parking_facility_inherit_query'))->toBeNull();
});

it('keeps every detail of a building whose term holds only a name, and imports it twice alike (#1294)', function (): void {
    $kept = [
        'address' => buildingAddress('Little Rock'),
        'map' => ['lat' => 34.75, 'lng' => -92.32],
        'regions' => 'central-arkansas',
        'subtype_building' => 'Wikidata_MedicalFacility_Q4260475',
        'subtype_building_medicalfacility' => 'SchemaOrg_Hospital',
        'entrances' => [['id' => 'main', 'label' => 'Main', 'is_main' => true]],
        'brand_organization' => 'arkansas-childrens',
    ];
    buildingCurated('central', 'building', ['title' => 'Central', ...$kept]);
    $terms = [buildingTerm(1, 'central', 'Central Building', ['facility_brandorg' => ['schema_brandorg' => 77]])];

    $first = buildingImport($terms);
    $second = buildingImport($terms);
    $data = buildingEntry('central')->data();

    expect([$first->updated, $second->updated, $second->unchanged])->toBe([1, 0, 1])
        ->and($data instanceof Collection ? $data->all() : null)->toEqual(['title' => 'Central Building', 'name' => 'Central Building', ...$kept]);
});

it('replaces the whole subtype, clearing the narrower one the new one does not show (#1294)', function (): void {
    buildingCurated('tower', 'building', ['title' => 'Tower', 'subtype_building' => 'Wikidata_MedicalFacility_Q4260475', 'subtype_building_medicalfacility' => 'SchemaOrg_Hospital']);

    buildingImport([buildingTerm(1, 'tower', 'Tower', ['facility_place_subtype' => 'building', 'facility_place_subtype_building' => 'Wikidata_Building_Q41176'])]);

    expect(buildingEntry('tower')->get('subtype_building'))->toBe('Wikidata_Building_Q41176')
        ->and(buildingEntry('tower')->get('subtype_building_medicalfacility'))->toBeNull();
});

it('leaves existing buildings and parking, and their places, as they are when terms are not overwritten', function (): void {
    $grounds = buildingCurated('grounds', 'building', ['title' => 'Grounds']);
    $tower = buildingCurated('tower', 'building', ['title' => 'Tower', 'address' => buildingAddress('Conway')]);
    $deck = buildingCurated('deck', 'parking_facility', ['title' => 'Deck']);
    $lot = buildingCurated('lot', 'parking_facility', ['title' => 'Lot']);
    buildingSetTree([
        ['entry' => buildingId($grounds), 'children' => [['entry' => buildingId($tower)], ['entry' => buildingId($deck)]]],
        ['entry' => buildingId($lot)],
    ]);

    $result = buildingImport([
        buildingTerm(1, 'campus', 'Campus'),
        buildingTerm(2, 'tower', 'Tower Renamed', ['facility_city' => 'Little Rock', 'facility_parking' => 50], 1),
        buildingTerm(3, 'clinic', 'Clinic', ['facility_parking' => 51], 2),
    ], [50 => buildingId($deck), 51 => buildingId($lot)], false, [buildingId($deck)]);

    // Only the new buildings, and the parking this run wrote, take a place
    expect([$result->created, $result->updated, $result->unchanged])->toBe([2, 0, 1])
        ->and(buildingEntry('tower')->get('title'))->toBe('Tower')
        ->and(buildingEntry('tower')->get('address'))->toBe(buildingAddress('Conway'))
        ->and(buildingTree())->toBe([
            ['entry' => 'grounds', 'children' => [
                ['entry' => 'tower', 'children' => [
                    ['entry' => 'clinic', 'children' => [['entry' => 'lot']]],
                ]],
                ['entry' => 'deck'],
            ]],
            ['entry' => 'campus'],
        ]);
});

it('stamps a created and a matched building with their terms, and a rerun writes nothing', function (): void {
    buildingCurated('annex', 'building', ['title' => 'Annex']);
    $terms = [buildingTerm(11, 'tower', 'Tower'), buildingTerm(12, 'annex', 'Annex')];

    $first = buildingImport($terms, sourceUrl: 'https://uamshealth.com/');
    $second = buildingImport($terms, sourceUrl: 'https://uamshealth.com/');

    expect(buildingEntry('tower')->get('wordpress_source'))->toBe(['site' => 'uamshealth.com', 'id' => 11, 'type' => 'term'])
        ->and(buildingEntry('annex')->get('wordpress_source'))->toBe(['site' => 'uamshealth.com', 'id' => 12, 'type' => 'term'])
        ->and([$first->created, $first->updated])->toBe([1, 1])
        ->and([$second->created, $second->updated, $second->unchanged])->toBe([0, 0, 2]);
});
