<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Facades\Stache;
use Statamic\Facades\Taxonomy as TaxonomyFacade;
use Statamic\Facades\Term as TermFacade;
use Statamic\Fields\Blueprint;
use Statamic\Stache\Stores\AggregateStore;
use Statamic\Stache\Stores\Store;
use Statamic\Taxonomies\Taxonomy;
use Statamic\Taxonomies\Term;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\ParkingFacilityImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\ParkingFacilityResult;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Writes Find-a-Doc `parking` terms to Parking Facility entries in `points_of_interest` (#56).
 *
 * The blueprints carry the fields of `aether-campus`'s `parking_facility` and
 * `parking_division`, reduced to those the import writes; the division lacks most of them,
 * which is what shows a value is written only where the blueprint has the field.
 *
 * Base class: `StatamicTestCase` (`tests/Integration`). A collection, its blueprints and a
 * taxonomy are reachable under Testbench, so this runs in the standalone gate.
 *
 * @command  php vendor/bin/pest tests/Integration/ParkingFacilityImporterTest.php
 */
beforeEach(function (): void {
    config(['statamic.search.indexes' => []]);

    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
    ]);

    $collection = CollectionFacade::make('points_of_interest');
    $collection->sites(['default']);
    $collection->save();

    // `building` sorts first, so a created entry that did not name its blueprint would land there
    $fields = [
        'building' => ['title', 'name', 'address'],
        'parking_division' => ['title', 'name', 'subtype_division', 'additional_type', 'streetaddress_query', 'address', 'parking_instructions'],
        'parking_facility' => ['title', 'name', 'alternate_name', 'subtype', 'address', 'regions', 'map', 'parking_instructions', 'google_business_profile_cid_query', 'google_business_profile_cid', 'globallocationnumber', 'same_as', 'additional_type', 'pedestrian_exits'],
    ];

    foreach ($fields as $handle => $handles) {
        $blueprint = BlueprintFacade::make($handle);
        $blueprint->setNamespace('collections.points_of_interest');
        $blueprint->setContents(['fields' => array_map(
            static fn (string $field): array => ['handle' => $field, 'field' => ['type' => match ($field) {
                'parking_instructions' => 'bard',
                'alternate_name', 'same_as', 'additional_type' => 'replicator',
                'regions' => 'terms',
                'google_business_profile_cid_query', 'streetaddress_query' => 'toggle',
                default => 'text',
            }]],
            $handles
        )]);
        $blueprint->save();
    }

    $taxonomy = TaxonomyFacade::make('regions');

    if (! $taxonomy instanceof Taxonomy) {
        throw new RuntimeException('Could not make the regions taxonomy.');
    }

    $taxonomy->sites(['default']);
    $taxonomy->save();

    parkingRegion('central-arkansas', 'Central Arkansas');
});

afterEach(function (): void {
    // Blueprints are not Stache items, so their YAML outlives the process unless deleted
    foreach (['building', 'parking_division', 'parking_facility'] as $handle) {
        $blueprint = BlueprintFacade::find("collections.points_of_interest.{$handle}");

        if ($blueprint instanceof Blueprint) {
            $blueprint->delete();
        }
    }
});

/**
 * Save a `regions` term.
 */
function parkingRegion(string $slug, string $title): void
{
    $term = TermFacade::make($slug);

    if (! $term instanceof Term) {
        throw new RuntimeException('Term::make() did not return a concrete term.');
    }

    $term->taxonomy('regions');
    $term->dataForLocale('default', ['title' => $title]);
    $term->save();
}

/**
 * A parking term record with the given slug, name and `acf.names` view.
 *
 * @param  array<string, mixed>  $names  The `acf.names` members
 * @return array<string, mixed> The record
 */
function parkingTerm(int $id, string $slug, string $name, array $names = []): array
{
    return MigrationApiFixtures::record('terms/parking', [
        'id' => $id,
        'slug' => $slug,
        'name' => $name,
        'acf' => ['names' => $names + ['parking_name' => $name]],
    ]);
}

/**
 * Save a curated facilities entry.
 *
 * @param  array<array-key, mixed>  $data  The entry's data
 */
function parkingCurated(string $slug, string $blueprint, array $data): Entry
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
 * Every facilities entry, keyed by slug.
 *
 * @return array<string, Entry> The entries
 */
function parkingEntries(): array
{
    $entries = [];

    foreach (EntryFacade::all() as $entry) {
        if ($entry instanceof Entry && $entry->collectionHandle() === 'points_of_interest' && is_string($entry->slug())) {
            $entries[$entry->slug()] = $entry;
        }
    }

    return $entries;
}

/**
 * Read a facilities entry back by slug.
 */
function parkingEntry(string $slug): Entry
{
    return parkingEntries()[$slug] ?? throw new RuntimeException("No facilities entry {$slug}.");
}

/**
 * The handle of an entry's blueprint.
 */
function parkingBlueprint(Entry $entry): string
{
    $blueprint = $entry->blueprint();

    return $blueprint instanceof Blueprint ? (string) $blueprint->handle() : '';
}

/**
 * The text column of each row a replicator field holds.
 *
 * @return list<mixed> The texts
 */
function parkingRows(Entry $entry, string $handle, string $column): array
{
    $rows = $entry->get($handle);

    return array_values(array_map(static fn (mixed $row): mixed => is_array($row) ? ($row[$column] ?? null) : null, is_array($rows) ? $rows : []));
}

/**
 * Read the facilities entries from their files again, as a later run does.
 */
function parkingReadFromFiles(): void
{
    $entries = Stache::store('entries');
    $store = $entries instanceof AggregateStore ? $entries->store('points_of_interest') : null;

    if (! $store instanceof Store) {
        throw new RuntimeException('No facilities entry store.');
    }

    $store->clear();
    $store->warm();
}

/**
 * Import the terms, with the WordPress regions the cases name.
 *
 * @param  list<array<string, mixed>>  $terms  The term records
 * @param  bool  $overwrite  Whether an existing entry's data is replaced
 */
function parkingImport(array $terms, bool $overwrite = true): ParkingFacilityResult
{
    return new ParkingFacilityImporter()->import($terms, [5625 => 'Central Arkansas', 5629 => 'Northwest Arkansas'], 'default', $overwrite, '');
}

/**
 * An address as the `address` field stores it, holding a city.
 *
 * @param  string  $city  The city
 * @param  array<string, string>  $more  Other subfields
 * @return array<string, string> The stored address
 */
function parkingAddress(string $city, array $more = []): array
{
    return ['preset' => 'american', 'city' => $city, ...$more];
}

it('overwrites the curated entry with the same slug, keeping its id and blueprint', function (): void {
    $curated = parkingCurated('uams-medical-center-parking-1', 'parking_facility', [
        'title' => 'UAMS main campus Parking 1',
        'streetaddress' => '1 Old St',
        'city' => 'Old City',
        'state' => 'AR',
        'zip' => '72205',
    ]);

    $result = parkingImport([parkingTerm(7649, 'uams-medical-center-parking-1', 'Parking 1', [
        'parking_city' => 'Little Rock',
        'parking_region' => 5625,
        'parking_map' => ['lat' => 34.75, 'lng' => -92.32],
        'parking_alternatename' => ['schema_alternatename' => [['schema_alternatename_text' => 'Lot 1']]],
        'parking_sameas' => ['schema_sameas' => [['schema_sameas_url' => 'https://example.test/p1']]],
        'parking_additionaltype' => ['schema_additionalType' => [['schema_additionalType_uri' => 'https://www.wikidata.org/wiki/Q13218805']]],
        'parking_instructions' => 'Enter from Markham.',
        'parking_google_cid_query' => '1',
        'parking_google_cid' => ['schema_google_cid' => '987'],
    ])]);

    $entry = parkingEntry('uams-medical-center-parking-1');

    expect([$result->created, $result->updated, $result->unchanged])->toBe([0, 1, 0]);
    expect($entry->id())->toBe($curated->id());
    expect(parkingBlueprint($entry))->toBe('parking_facility');
    expect($entry->get('title'))->toBe('Parking 1');
    expect($entry->get('name'))->toBe('Parking 1');
    expect($entry->get('address'))->toBe(parkingAddress('Little Rock'));
    // The fields the address replaced leave nothing behind (#1041)
    expect(array_map(static fn (string $field): mixed => $entry->get($field), ['streetaddress', 'city', 'state', 'zip']))->toBe([null, null, null, null]);
    expect($entry->get('regions'))->toBe('central-arkansas');
    expect($entry->get('map'))->toBe(['lat' => 34.75, 'lng' => -92.32]);
    expect($entry->get('google_business_profile_cid_query'))->toBeTrue();
    expect($entry->get('google_business_profile_cid'))->toBe('987');
    expect(parkingRows($entry, 'alternate_name', 'text'))->toBe(['Lot 1']);
    expect(parkingRows($entry, 'alternate_name', 'type'))->toBe(['new_set']);
    expect(parkingRows($entry, 'alternate_name', 'enabled'))->toBe([true]);
    expect(parkingRows($entry, 'same_as', 'url'))->toBe(['https://example.test/p1']);
    expect(parkingRows($entry, 'additional_type', 'uri'))->toBe(['https://www.wikidata.org/wiki/Q13218805']);
    expect($entry->get('parking_instructions'))->toBe([
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Enter from Markham.']]],
    ]);
});

it('matches by title when no entry has the slug, and keeps a division a division', function (): void {
    $curated = parkingCurated('ed-parking', 'parking_division', ['title' => 'UAMS Medical Center, Emergency Department Parking']);

    $term = array_replace(parkingTerm(7700, 'uams-medical-center-emergency-department-parking', 'Emergency Department Parking', [
        'parking_city' => 'Little Rock',
        'parking_instructions' => 'Enter from the ED drive.',
    ]), ['name' => 'UAMS Medical Center, Emergency Department Parking']);

    parkingImport([$term]);

    $entry = parkingEntry('ed-parking');

    expect(array_keys(parkingEntries()))->toBe(['ed-parking']);
    expect($entry->id())->toBe($curated->id());
    expect(parkingBlueprint($entry))->toBe('parking_division');
    expect($entry->get('title'))->toBe('Emergency Department Parking');
    expect($entry->get('address'))->toBeNull();
    expect(json_encode($entry->get('parking_instructions')))->toContain('Enter from the ED drive.');
});

it('gives a division only the street line of its address, turned on, and inherits the rest (#1041, #1293)', function (array $data): void {
    parkingCurated('ed-parking', 'parking_division', ['title' => 'ED Parking', ...$data]);
    $term = parkingTerm(7700, 'ed-parking', 'ED Parking', [
        'parking_streetaddress' => '4301 W Markham St',
        'parking_city' => 'Little Rock',
        'parking_state' => 'AR',
        'parking_zip' => '72205',
    ]);

    // A second import finds the entry as the first left it
    $result = null;

    foreach (['first', 'second'] as $pass) {
        $result = parkingImport([$term]);

        expect(parkingBlueprint(parkingEntry('ed-parking')))->toBe('parking_division', $pass)
            ->and(parkingEntry('ed-parking')->get('address'))->toBe(['preset' => 'american', 'street_address' => '4301 W Markham St'], $pass)
            ->and(parkingEntry('ed-parking')->get('streetaddress_query'))->toBeTrue($pass);
    }

    expect($result->unchanged)->toBe(1);
})->with([
    'no answer stored' => [[]],
    'the answer off' => [['streetaddress_query' => false]],
    'the answer on' => [['streetaddress_query' => true]],
]);

it('writes no value to a division whose blueprint has no field for it', function (): void {
    parkingCurated('ed-parking', 'parking_division', ['title' => 'ED Parking']);

    parkingImport([parkingTerm(7700, 'ed-parking', 'ED Parking', ['parking_place_subtype' => 'Wikidata_MultistoreyCarPark_Q13218805'])]);

    expect(parkingEntry('ed-parking')->get('subtype'))->toBeNull()
        ->and(parkingEntry('ed-parking')->get('title'))->toBe('ED Parking');
});

it('gives a division no address, turned off, when neither WordPress nor the entry has a street line for it (#1293)', function (mixed $address): void {
    parkingCurated('ed-parking', 'parking_division', ['title' => 'ED Parking', 'streetaddress_query' => true, 'address' => $address]);
    $term = parkingTerm(7700, 'ed-parking', 'ED Parking', ['parking_city' => 'Little Rock', 'parking_zip' => '72205']);

    $result = null;

    foreach (['first', 'second'] as $pass) {
        $result = parkingImport([$term]);

        expect(parkingEntry('ed-parking')->get('address'))->toBe($address, $pass)
            ->and(parkingEntry('ed-parking')->get('streetaddress_query'))->toBeFalse($pass);
    }

    expect($result->unchanged)->toBe(1);
})->with([
    'no address' => [null],
    'an address with a blank street' => [['preset' => 'american', 'street_address' => ' ']],
    'an address with no street' => [['preset' => 'american', 'city' => 'Conway']],
]);

it('keeps the street a division has, and whether it is on, when WordPress has none (#1294)', function (array $answer, bool $expected): void {
    $address = ['preset' => 'american', 'street_address' => '1 Old St'];
    parkingCurated('ed-parking', 'parking_division', ['title' => 'ED Parking', 'address' => $address, ...$answer]);
    $term = parkingTerm(7700, 'ed-parking', 'ED Parking', ['parking_city' => 'Little Rock']);

    $result = null;

    foreach (['first', 'second'] as $pass) {
        $result = parkingImport([$term]);

        expect(parkingEntry('ed-parking')->get('address'))->toBe($address, $pass)
            ->and(parkingEntry('ed-parking')->get('streetaddress_query'))->toBe($expected, $pass);
    }

    expect($result->unchanged)->toBe(1);
})->with([
    'turned on' => [['streetaddress_query' => true], true],
    'turned off by an editor' => [['streetaddress_query' => false], false],
    'no answer, as an earlier import left it' => [[], true],
]);

it('keeps what an entry holds where WordPress has no value, and imports the same entry twice (#1294)', function (): void {
    $rows = [['id' => 'row', 'text' => 'Lot 1', 'type' => 'new_set', 'enabled' => true]];
    $types = [['id' => 'type', 'uri' => 'https://example.test/type', 'type' => 'new_set', 'enabled' => true]];
    $exits = [['id' => 'exit', 'label' => 'North', 'step_free' => true]];
    parkingCurated('deck', 'parking_facility', ['title' => 'Deck', 'alternate_name' => $rows, 'pedestrian_exits' => $exits, 'regions' => 'central-arkansas']);
    parkingCurated('ed-parking', 'parking_division', ['title' => 'ED Parking', 'subtype_division' => 'Wikidata_Zone_Q219858', 'additional_type' => $types]);
    $terms = [
        // The region has no term here, so it replaces nothing
        parkingTerm(7800, 'deck', 'Deck', ['parking_city' => 'Little Rock', 'parking_region' => 9999]),
        parkingTerm(7700, 'ed-parking', 'ED Parking', ['parking_place_subtype' => 'Wikidata_MultistoreyCarPark_Q13218805']),
    ];

    $first = parkingImport($terms);
    $second = parkingImport($terms);
    $deck = parkingEntry('deck');
    $division = parkingEntry('ed-parking');

    expect([$first->updated, $second->updated, $second->unchanged])->toBe([2, 0, 2])
        ->and($deck->get('address'))->toBe(parkingAddress('Little Rock'))
        ->and($deck->get('alternate_name'))->toBe($rows)
        ->and($deck->get('pedestrian_exits'))->toBe($exits)
        ->and($deck->get('regions'))->toBe('central-arkansas')
        ->and($division->get('subtype_division'))->toBe('Wikidata_Zone_Q219858')
        ->and($division->get('additional_type'))->toBe($types);
});

it('leaves a parking entry WordPress does not have as it is, through two imports (#1347)', function (): void {
    $lot = ['title' => 'Lot 9', 'map' => ['lat' => 34.75, 'lng' => -92.32], 'address' => parkingAddress('Little Rock')];
    parkingCurated('lot-9', 'parking_facility', $lot);
    $terms = [parkingTerm(7800, 'deck', 'Deck', ['parking_city' => 'Little Rock'])];

    parkingImport($terms);
    parkingImport($terms);
    $data = parkingEntry('lot-9')->data();

    expect($data instanceof Collection ? $data->all() : null)->toBe($lot)
        ->and(parkingEntry('deck')->get('address'))->toBe(parkingAddress('Little Rock'));
});

it('gives a parking facility no answer about its own street, which only a division has (#1293)', function (): void {
    parkingImport([parkingTerm(7710, 'lot', 'Lot', ['parking_streetaddress' => '4301 W Markham St'])]);

    expect(parkingEntry('lot')->get('streetaddress_query'))->toBeNull();
});

it('matches by the parking name as well as the term name, ignoring case and surrounding space', function (): void {
    parkingCurated('lot', 'parking_facility', ['title' => '  medical towers i parking ']);

    // The term name matches nothing, so only the parking name can find the entry
    parkingImport([parkingTerm(7710, 'medical-towers-i-parking', 'Lot 7', ['parking_name' => 'Medical Towers I Parking', 'parking_city' => 'Little Rock'])]);

    expect(array_keys(parkingEntries()))->toBe(['lot']);
    expect(parkingEntry('lot')->get('address'))->toBe(parkingAddress('Little Rock'));
});

it('creates a parking_facility entry when nothing matches', function (): void {
    $result = parkingImport([parkingTerm(7800, 'kanis-medical-plaza-parking', 'Kanis Medical Plaza Parking', ['parking_city' => 'Little Rock'])]);

    $entry = parkingEntry('kanis-medical-plaza-parking');

    expect($result->collectionMissing)->toBeFalse();
    expect([$result->created, $result->updated, $result->unchanged])->toBe([1, 0, 0]);
    expect(parkingBlueprint($entry))->toBe('parking_facility');
    expect($entry->published())->toBeTrue();
    expect($entry->locale())->toBe('default');
    expect($entry->get('address'))->toBe(parkingAddress('Little Rock'));
});

it('matches a later term to an entry an earlier term created', function (): void {
    $result = parkingImport([
        parkingTerm(7800, 'deck', 'Deck', ['parking_city' => 'Little Rock']),
        parkingTerm(7801, 'deck', 'Deck', ['parking_city' => 'Conway']),
    ]);

    expect([$result->created, $result->updated])->toBe([1, 1]);
    expect(array_keys(parkingEntries()))->toBe(['deck']);
    expect(parkingEntry('deck')->get('address'))->toBe(parkingAddress('Conway'));
});

it('writes nothing on a re-run that reads the same values, and keeps each row id', function (): void {
    $terms = [parkingTerm(7800, 'kanis-medical-plaza-parking', 'Kanis Medical Plaza Parking', [
        'parking_alternatename' => ['schema_alternatename' => [['schema_alternatename_text' => 'Kanis lot']]],
        'parking_instructions' => 'Park next to the building.',
        'parking_region' => 5625,
        'parking_google_cid_query' => '0',
    ])];

    parkingImport($terms);
    $rowIds = parkingRows(parkingEntry('kanis-medical-plaza-parking'), 'alternate_name', 'id');
    $second = parkingImport($terms);

    expect($rowIds)->toHaveCount(1)->each->toBeString();
    expect([$second->created, $second->updated, $second->unchanged])->toBe([0, 0, 1]);
    expect(array_keys(parkingEntries()))->toBe(['kanis-medical-plaza-parking']);
    expect(parkingRows(parkingEntry('kanis-medical-plaza-parking'), 'alternate_name', 'id'))->toBe($rowIds);
});

it('writes nothing on a re-run over entries read from their files', function (): void {
    $terms = [parkingTerm(7800, 'deck', 'Deck', [
        'parking_alternatename' => ['schema_alternatename' => [['schema_alternatename_text' => 'Lot 1']]],
        'parking_instructions' => 'Park next to the building.',
        'parking_region' => 5625,
    ])];

    parkingImport($terms);
    parkingReadFromFiles();

    // An entry read from its file holds its blueprint in its data, which one just saved does not
    expect(parkingEntry('deck')->get('blueprint'))->toBe('parking_facility');

    $second = parkingImport($terms);

    expect([$second->created, $second->updated, $second->unchanged])->toBe([0, 0, 1]);
});

it('counts instructions saved with a non-breaking space as already written', function (): void {
    $stored = [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => "Park\u{00A0}here."]]]];
    parkingCurated('deck', 'parking_facility', ['title' => 'Deck', 'name' => 'Deck', 'parking_instructions' => $stored]);

    $result = parkingImport([parkingTerm(7800, 'deck', 'Deck', ['parking_instructions' => "Park\u{00A0}here."])]);

    expect([$result->created, $result->updated, $result->unchanged])->toBe([0, 0, 1])
        ->and(parkingEntry('deck')->get('parking_instructions'))->toBe($stored);
});

it('replaces the characters an earlier version stored for a non-breaking space', function (): void {
    parkingCurated('deck', 'parking_facility', ['title' => 'Deck', 'name' => 'Deck', 'parking_instructions' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Park\_here.']]]]]);

    $result = parkingImport([parkingTerm(7800, 'deck', 'Deck', ['parking_instructions' => "Park\u{00A0}here."])]);

    expect([$result->created, $result->updated, $result->unchanged])->toBe([0, 1, 0])
        ->and(parkingEntry('deck')->get('parking_instructions'))->toBe([['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => "Park\u{00A0}here."]]]]);
});

it('rewrites instructions whose text changed beside a non-breaking space', function (): void {
    parkingCurated('deck', 'parking_facility', ['title' => 'Deck', 'name' => 'Deck', 'parking_instructions' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => "Park\u{00A0}there."]]]]]);

    $result = parkingImport([parkingTerm(7800, 'deck', 'Deck', ['parking_instructions' => "Park\u{00A0}here."])]);

    expect([$result->created, $result->updated, $result->unchanged])->toBe([0, 1, 0]);
});

it('counts a curated region held in a one-item list as already written', function (): void {
    parkingCurated('deck', 'parking_facility', ['title' => 'Deck', 'name' => 'Deck', 'regions' => ['central-arkansas']]);

    $result = parkingImport([parkingTerm(7800, 'deck', 'Deck', ['parking_region' => 5625])]);

    expect([$result->updated, $result->unchanged])->toBe([0, 1]);
});

it('rewrites the rows when the texts change', function (): void {
    parkingCurated('deck', 'parking_facility', ['title' => 'Deck', 'alternate_name' => [['id' => 'kept', 'text' => 'Old', 'type' => 'new_set', 'enabled' => true]]]);

    $result = parkingImport([parkingTerm(7800, 'deck', 'Deck', ['parking_alternatename' => ['schema_alternatename' => [['schema_alternatename_text' => 'New']]]])]);

    expect($result->updated)->toBe(1);
    expect(parkingRows(parkingEntry('deck'), 'alternate_name', 'text'))->toBe(['New']);
    expect(parkingRows(parkingEntry('deck'), 'alternate_name', 'id'))->not->toBe(['kept']);
});

it('counts rows that say the same as already written', function (array $row): void {
    parkingCurated('deck', 'parking_facility', ['title' => 'Deck', 'name' => 'Deck', 'alternate_name' => [$row]]);

    $result = parkingImport([parkingTerm(7800, 'deck', 'Deck', ['parking_alternatename' => ['schema_alternatename' => [['schema_alternatename_text' => 'Lot 1']]]])]);

    expect([$result->updated, $result->unchanged])->toBe([0, 1])
        ->and(parkingEntry('deck')->get('alternate_name'))->toBe([$row]);
})->with([
    'the keys in another order' => [['type' => 'new_set', 'enabled' => true, 'text' => 'Lot 1', 'id' => 'kept']],
    'a row that does not say it is on' => [['id' => 'kept', 'text' => 'Lot 1', 'type' => 'new_set']],
]);

it('rewrites rows changed by hand, keeping the id of each row whose text matches', function (array $rows): void {
    parkingCurated('deck', 'parking_facility', ['title' => 'Deck', 'name' => 'Deck', 'alternate_name' => $rows]);

    $result = parkingImport([parkingTerm(7800, 'deck', 'Deck', ['parking_alternatename' => ['schema_alternatename' => [['schema_alternatename_text' => 'Lot 1']]]])]);

    expect($result->updated)->toBe(1)
        ->and(parkingEntry('deck')->get('alternate_name'))->toBe([['id' => 'kept', 'text' => 'Lot 1', 'type' => 'new_set', 'enabled' => true]]);
})->with([
    'a row switched off' => [[['id' => 'kept', 'text' => 'Lot 1', 'type' => 'new_set', 'enabled' => false]]],
    'a value added to a row' => [[['id' => 'kept', 'text' => 'Lot 1', 'type' => 'new_set', 'enabled' => true, 'note' => 'By hand']]],
    'a row added with no text' => [[['id' => 'kept', 'text' => 'Lot 1', 'type' => 'new_set', 'enabled' => true], ['id' => 'added', 'type' => 'new_set', 'enabled' => true]]],
]);

it('skips the building-adjacent sentinel and leaves a curated entry no term names alone', function (): void {
    parkingCurated('visitor-lot', 'parking_facility', ['title' => 'Visitor lot', 'address' => parkingAddress('Conway')]);

    $result = parkingImport([parkingTerm(7770, 'none-building-adjacent-parking', 'None / Building-Adjacent Parking')]);

    expect($result->sentinels)->toBe(1);
    expect([$result->created, $result->updated, $result->unchanged])->toBe([0, 0, 0]);
    expect(array_keys(parkingEntries()))->toBe(['visitor-lot']);
    expect(parkingEntry('visitor-lot')->get('address'))->toBe(parkingAddress('Conway'));
});

it('reports a region with no regions term of the same title, and writes no region', function (): void {
    $result = parkingImport([
        parkingTerm(7900, 'butterfield-trail-village-parking', 'Butterfield Trail Village parking', ['parking_region' => 5629]),
        parkingTerm(7901, 'deck', 'Deck', ['parking_region' => 9999]),
    ]);

    expect($result->unmatchedRegions)->toBe([
        ['slug' => 'butterfield-trail-village-parking', 'region' => 'Northwest Arkansas'],
        ['slug' => 'deck', 'region' => 'term 9999'],
    ]);
    expect(parkingEntry('butterfield-trail-village-parking')->get('regions'))->toBeNull();
});

it('refuses a slug a building holds rather than writing parking onto it', function (): void {
    parkingCurated('shared-slug', 'building', ['title' => 'A building', 'address' => parkingAddress('Conway')]);

    $result = parkingImport([parkingTerm(8000, 'shared-slug', 'Deck', ['parking_city' => 'Little Rock'])]);

    expect($result->failed)->toBe([['slug' => 'shared-slug', 'term_id' => 8000, 'error' => 'the slug is held by a building entry, not a parking one']]);
    expect(parkingEntry('shared-slug')->get('address'))->toBe(parkingAddress('Conway'));
});

it('does not match a building by title', function (): void {
    parkingCurated('a-building', 'building', ['title' => 'Deck', 'address' => parkingAddress('Conway')]);

    parkingImport([parkingTerm(8050, 'deck', 'Deck', ['parking_city' => 'Little Rock'])]);

    expect(parkingEntry('a-building')->get('address'))->toBe(parkingAddress('Conway'));
    expect(parkingEntry('deck')->get('address'))->toBe(parkingAddress('Little Rock'));
});

it('refuses a title two parking entries share rather than picking one', function (): void {
    parkingCurated('deck-a', 'parking_facility', ['title' => 'Deck']);
    parkingCurated('deck-b', 'parking_facility', ['title' => 'Deck']);

    $result = parkingImport([parkingTerm(8100, 'deck', 'Deck', ['parking_city' => 'Little Rock'])]);

    expect($result->failed)->toBe([['slug' => 'deck', 'term_id' => 8100, 'error' => '2 parking entries carry the title Deck']]);
    expect(parkingEntry('deck-a')->get('address'))->toBeNull();
    expect(parkingEntry('deck-b')->get('address'))->toBeNull();
});

it('refuses a term with no slug and goes on to the next', function (): void {
    $result = parkingImport([parkingTerm(8150, '', 'Nameless'), parkingTerm(8151, 'deck', 'Deck')]);

    expect($result->failed)->toBe([['slug' => '(no slug)', 'term_id' => 8150, 'error' => 'the term has no slug']]);
    expect($result->created)->toBe(1);
});

it('reports a written term carrying a photo, and not a refused one', function (): void {
    parkingCurated('held', 'building', ['title' => 'A building']);

    $result = parkingImport([
        parkingTerm(8200, 'deck', 'Deck', ['parking_photo' => 812]),
        parkingTerm(8201, 'held', 'Held', ['parking_photo' => 813]),
    ]);

    expect($result->photos)->toBe(['deck']);
});

it('does not let a title take the entry another term holds by slug', function (): void {
    $terms = [
        parkingTerm(8400, 'lot-a', 'Lot A', ['parking_city' => 'Little Rock']),
        parkingTerm(8401, 'lot-a-2', 'Lot A', ['parking_city' => 'Conway']),
    ];

    $first = parkingImport($terms);
    $second = parkingImport($terms);

    expect([$first->created, $first->updated])->toBe([2, 0]);
    expect([$second->updated, $second->unchanged])->toBe([0, 2]);
    expect(parkingEntry('lot-a')->get('address'))->toBe(parkingAddress('Little Rock'));
    expect(parkingEntry('lot-a-2')->get('address'))->toBe(parkingAddress('Conway'));
});

it('does not let a title take the entry another term holds by slug, whichever term comes first', function (): void {
    // The entry exists before the run, and the term naming it only by title comes first
    parkingCurated('lot-b', 'parking_facility', ['title' => 'Lot B']);

    $result = parkingImport([
        parkingTerm(8410, 'lot-b-2', 'Lot B', ['parking_city' => 'Conway']),
        parkingTerm(8411, 'lot-b', 'Lot B', ['parking_city' => 'Little Rock']),
    ]);

    expect([$result->created, $result->updated])->toBe([1, 1]);
    expect(parkingEntry('lot-b')->get('address'))->toBe(parkingAddress('Little Rock'));
    expect(parkingEntry('lot-b-2')->get('address'))->toBe(parkingAddress('Conway'));
});

it('gives a curated entry to the first term whose title matches it, and a new entry to the next', function (): void {
    parkingCurated('curated-deck', 'parking_facility', ['title' => 'Deck']);

    $result = parkingImport([
        parkingTerm(8420, 'deck-east', 'Deck', ['parking_city' => 'Little Rock']),
        parkingTerm(8421, 'deck-west', 'Deck', ['parking_city' => 'Conway']),
    ]);

    expect([$result->created, $result->updated])->toBe([1, 1]);
    expect(parkingEntry('curated-deck')->get('address'))->toBe(parkingAddress('Little Rock'));
    expect(parkingEntry('deck-west')->get('address'))->toBe(parkingAddress('Conway'));
});

it('refuses to create an entry when the collection has no parking_facility blueprint', function (): void {
    BlueprintFacade::find('collections.points_of_interest.parking_facility')?->delete();

    $result = parkingImport([parkingTerm(8250, 'deck', 'Deck'), parkingTerm(8251, 'lot', 'Lot')]);

    expect($result->failed)->toBe([
        ['slug' => 'deck', 'term_id' => 8250, 'error' => 'the collection has no parking_facility blueprint'],
        ['slug' => 'lot', 'term_id' => 8251, 'error' => 'the collection has no parking_facility blueprint'],
    ]);
    expect(parkingEntries())->toBe([]);
});

it('writes nothing when the facilities collection does not exist', function (): void {
    CollectionFacade::findByHandle('points_of_interest')?->delete();

    expect(parkingImport([parkingTerm(8300, 'deck', 'Deck')])->collectionMissing)->toBeTrue();
});

it('goes on to the next term after one whose title it refuses', function (): void {
    parkingCurated('deck-a', 'parking_facility', ['title' => 'Deck']);
    parkingCurated('deck-b', 'parking_facility', ['title' => 'Deck']);

    $result = parkingImport([parkingTerm(8500, 'deck', 'Deck'), parkingTerm(8501, 'lot', 'Lot')]);

    expect(array_column($result->failed, 'slug'))->toBe(['deck']);
    expect($result->created)->toBe(1);
});

it('reports a term whose write throws, logs it, and goes on to the next', function (): void {
    $log = Log::spy();

    Event::listen(EntrySaving::class, static function (EntrySaving $event): void {
        if ($event->entry instanceof Entry && $event->entry->slug() === 'deck') {
            throw new RuntimeException('The disk is full.');
        }
    });

    $result = parkingImport([parkingTerm(8510, 'deck', 'Deck'), parkingTerm(8511, 'lot', 'Lot')]);

    expect($result->failed)->toBe([['slug' => 'deck', 'term_id' => 8510, 'error' => 'The disk is full.']]);
    expect($result->created)->toBe(1);
    $log->shouldHaveReceived('warning', [
        'ParkingFacilityImporter::import: a parking term could not be written',
        ['slug' => 'deck', 'term_id' => 8510, 'error' => 'The disk is full.'],
    ])->once();
});

it('leaves an entry in another collection alone, whatever its slug', function (): void {
    CollectionFacade::make('pages')->save();

    $page = EntryFacade::make();

    if (! $page instanceof Entry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $page->collection('pages');
    $page->locale('default');
    $page->slug('deck');
    $page->data(['title' => 'Deck']);
    $page->save();

    $result = parkingImport([parkingTerm(8520, 'deck', 'Deck')]);

    expect($result->failed)->toBe([]);
    expect($result->created)->toBe(1);
});

it('leaves an entry in another site alone, whatever its slug', function (): void {
    config(['statamic.system.multisite' => true]);
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'other' => ['name' => 'Other', 'locale' => 'en_US', 'url' => '/other/'],
    ]);

    $collection = CollectionFacade::findByHandle('points_of_interest');
    $collection?->sites(['default', 'other']);
    $collection?->save();

    $other = EntryFacade::make();

    if (! $other instanceof Entry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $other->collection('points_of_interest');
    $other->blueprint('parking_facility');
    $other->locale('other');
    $other->slug('deck');
    $other->data(['title' => 'Deck', 'address' => parkingAddress('Conway')]);
    $other->save();

    $result = parkingImport([parkingTerm(8530, 'deck', 'Deck', ['parking_city' => 'Little Rock'])]);

    expect([$result->created, $result->updated])->toBe([1, 0]);
    $kept = EntryFacade::find($other->id());

    expect($kept instanceof Entry ? $kept->get('address') : null)->toBe(parkingAddress('Conway'));
});

it('writes a new entry into the site the run names', function (): void {
    config(['statamic.system.multisite' => true]);
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'other' => ['name' => 'Other', 'locale' => 'en_US', 'url' => '/other/'],
    ]);

    $collection = CollectionFacade::findByHandle('points_of_interest');
    $collection?->sites(['default', 'other']);
    $collection?->save();

    $result = new ParkingFacilityImporter()->import([parkingTerm(8531, 'deck', 'Deck')], [], 'other', true, '');

    expect($result->created)->toBe(1)
        ->and(parkingEntry('deck')->locale())->toBe('other');
});

it('writes a later value after earlier rows and a region that already match', function (): void {
    parkingCurated('deck', 'parking_facility', [
        'title' => 'Deck',
        'name' => 'Deck',
        'alternate_name' => [['id' => 'kept', 'text' => 'Lot 1', 'type' => 'new_set', 'enabled' => true]],
        'regions' => ['central-arkansas'],
    ]);

    $result = parkingImport([parkingTerm(8540, 'deck', 'Deck', [
        'parking_alternatename' => ['schema_alternatename' => [['schema_alternatename_text' => 'Lot 1']]],
        'parking_region' => 5625,
        'parking_instructions' => 'Enter from Markham.',
    ])]);

    expect($result->updated)->toBe(1);
    expect(json_encode(parkingEntry('deck')->get('parking_instructions')))->toContain('Enter from Markham.');
});

it('reports every region as unmatched when the regions taxonomy does not exist', function (): void {
    $taxonomy = TaxonomyFacade::findByHandle('regions');

    if ($taxonomy instanceof Taxonomy) {
        $taxonomy->delete();
    }

    $result = parkingImport([parkingTerm(8550, 'deck', 'Deck', ['parking_region' => 5625])]);

    expect($result->unmatchedRegions)->toBe([['slug' => 'deck', 'region' => 'Central Arkansas']]);
    expect($result->created)->toBe(1);
});

it('does not match an untitled entry to a term with no name', function (): void {
    parkingCurated('untitled', 'parking_facility', ['title' => '  ', 'address' => parkingAddress('Conway')]);

    // With no name either way the entry is titled with the slug, and the blank term name matches nothing
    $result = parkingImport([array_replace(parkingTerm(8560, 'deck', '', ['parking_city' => 'Little Rock']), ['name' => ''])]);

    expect($result->created)->toBe(1);
    expect(parkingEntry('untitled')->get('address'))->toBe(parkingAddress('Conway'));
});

it('matches only a parking entry carrying the title', function (): void {
    parkingCurated('other-lot', 'parking_facility', ['title' => 'Other', 'address' => parkingAddress('Conway')]);

    $result = parkingImport([parkingTerm(8570, 'deck', 'Deck', ['parking_city' => 'Little Rock'])]);

    expect($result->created)->toBe(1);
    expect(parkingEntry('other-lot')->get('address'))->toBe(parkingAddress('Conway'));
});

it('looks past an entry another term holds by slug to the next one with the title', function (): void {
    parkingCurated('held', 'parking_facility', ['title' => 'Deck']);
    parkingCurated('free', 'parking_facility', ['title' => 'Deck']);

    $result = parkingImport([
        parkingTerm(8580, 'deck-new', 'Deck', ['parking_city' => 'Little Rock']),
        parkingTerm(8581, 'held', 'Held'),
    ]);

    expect($result->created)->toBe(0);
    expect(parkingEntry('free')->get('address'))->toBe(parkingAddress('Little Rock'));
});

it('looks past an entry an earlier term wrote to the next one with the title', function (): void {
    parkingCurated('alpha', 'parking_facility', ['title' => 'Alpha']);
    parkingCurated('beta', 'parking_facility', ['title' => 'Beta']);

    // The second term names both titles; the first term has already taken alpha
    $result = parkingImport([
        parkingTerm(8590, 't1', 'Alpha', ['parking_city' => 'Conway']),
        array_replace(parkingTerm(8591, 't2', 'Alpha', ['parking_name' => 'Beta', 'parking_city' => 'Little Rock']), ['name' => 'Alpha']),
    ]);

    expect($result->created)->toBe(0);
    expect(parkingEntry('alpha')->get('address'))->toBe(parkingAddress('Conway'));
    expect(parkingEntry('beta')->get('address'))->toBe(parkingAddress('Little Rock'));
});

it('keys no written entry under a term with no id', function (): void {
    $result = parkingImport([parkingTerm(0, 'deck', 'Deck'), parkingTerm(8100, 'lot', 'Lot')]);

    expect($result->created)->toBe(2)
        ->and(array_keys($result->entries))->toBe([8100]);
});

it('replaces a value changed by hand on a re-run, drops one in no field, and publishes the entry', function (): void {
    $terms = [parkingTerm(7800, 'deck', 'Deck', ['parking_city' => 'Little Rock'])];
    parkingImport($terms);

    $entry = parkingEntry('deck');
    $id = $entry->id();
    $entry->set('address', parkingAddress('Conway', ['postal_code' => '72205']));
    $entry->set('photo', 'by-hand.jpg');
    $entry->set('updated_by', 'an-editor');
    $entry->published(false);
    $entry->save();

    $result = parkingImport($terms);
    $entry = parkingEntry('deck');

    expect([$result->created, $result->updated, $result->unchanged])->toBe([0, 1, 0])
        ->and($result->kept)->toBe([])
        ->and($entry->id())->toBe($id)
        ->and($entry->published())->toBeTrue()
        ->and($entry->get('address'))->toBe(parkingAddress('Little Rock'))
        ->and($entry->get('photo'))->toBeNull()
        ->and($entry->get('updated_by'))->toBe('an-editor');
});

it('publishes an entry whose data already matches', function (): void {
    $terms = [parkingTerm(7800, 'deck', 'Deck')];
    parkingImport($terms);
    $entry = parkingEntry('deck');
    $entry->published(false);
    $entry->save();

    expect(parkingImport($terms)->updated)->toBe(1)
        ->and(parkingEntry('deck')->published())->toBeTrue();
});

it('leaves existing entries as they are when terms are not overwritten, and still creates new ones', function (): void {
    $curated = parkingCurated('deck', 'parking_facility', ['title' => 'Deck', 'address' => parkingAddress('Conway')]);
    $curated->published(false);
    $curated->save();

    $result = parkingImport([
        parkingTerm(7800, 'deck', 'Renamed', ['parking_city' => 'Little Rock', 'parking_photo' => 812]),
        parkingTerm(7801, 'lot', 'Lot', ['parking_city' => 'Little Rock']),
        // A second term for the entry this run created, which is not one it found
        parkingTerm(7802, 'lot', 'Lot', ['parking_city' => 'Conway']),
    ], false);

    expect([$result->created, $result->updated, $result->unchanged])->toBe([1, 0, 2])
        ->and($result->kept)->toBe([$curated->id()])
        ->and($result->photos)->toBe([])
        ->and($result->entries[7800] ?? null)->toBe($curated->id())
        ->and($result->entries[7802] ?? null)->toBe(parkingEntry('lot')->id())
        ->and(parkingEntry('deck')->get('title'))->toBe('Deck')
        ->and(parkingEntry('deck')->get('address'))->toBe(parkingAddress('Conway'))
        ->and(parkingEntry('deck')->published())->toBeFalse()
        ->and(parkingEntry('lot')->get('address'))->toBe(parkingAddress('Little Rock'));
});

it('gives an entry left as it is to one term only', function (): void {
    parkingCurated('curated-deck', 'parking_facility', ['title' => 'Deck', 'address' => parkingAddress('Conway')]);

    $result = parkingImport([
        parkingTerm(8420, 'deck-east', 'Deck', ['parking_city' => 'Little Rock']),
        parkingTerm(8421, 'deck-west', 'Deck', ['parking_city' => 'Benton']),
    ], false);

    expect([$result->created, $result->unchanged])->toBe([1, 1])
        ->and(parkingEntry('curated-deck')->get('address'))->toBe(parkingAddress('Conway'))
        ->and(parkingEntry('deck-west')->get('address'))->toBe(parkingAddress('Benton'));
});

/**
 * Import the terms from a site, as the command does with the export's `wp:base_blog_url`.
 *
 * @param  list<array<string, mixed>>  $terms  The term records
 * @param  string  $sourceUrl  The site the terms were read from
 * @param  bool  $overwrite  Whether an existing entry's data is replaced
 */
function parkingImportFrom(array $terms, string $sourceUrl, bool $overwrite = true): ParkingFacilityResult
{
    return new ParkingFacilityImporter()->import($terms, [], 'default', $overwrite, $sourceUrl);
}

it('stamps a created entry with the term it came from', function (): void {
    parkingImportFrom([parkingTerm(7800, 'deck', 'Deck')], 'https://UAMShealth.com/');

    expect(parkingEntry('deck')->get('wordpress_source'))->toBe(['site' => 'uamshealth.com', 'id' => 7800, 'type' => 'term']);
});

it('stamps an entry it matched, and keeps the values it writes', function (): void {
    parkingCurated('deck', 'parking_facility', ['title' => 'Deck', 'address' => parkingAddress('Conway')]);

    $result = parkingImportFrom([parkingTerm(7800, 'deck', 'Deck', ['parking_city' => 'Little Rock'])], 'https://uamshealth.com');

    expect($result->updated)->toBe(1)
        ->and(parkingEntry('deck')->get('wordpress_source'))->toBe(['site' => 'uamshealth.com', 'id' => 7800, 'type' => 'term'])
        ->and(parkingEntry('deck')->get('address'))->toBe(parkingAddress('Little Rock'));
});

it('counts a missing stamp as a change once, then writes nothing, also over entries read from their files', function (): void {
    $terms = [parkingTerm(7800, 'deck', 'Deck')];

    parkingImportFrom($terms, '');
    $stamped = parkingImportFrom($terms, 'https://uamshealth.com');
    parkingReadFromFiles();
    $again = parkingImportFrom($terms, 'https://uamshealth.com');

    expect(parkingEntry('deck')->get('wordpress_source'))->toBe(['site' => 'uamshealth.com', 'id' => 7800, 'type' => 'term'])
        ->and([$stamped->created, $stamped->updated, $stamped->unchanged])->toBe([0, 1, 0])
        ->and([$again->created, $again->updated, $again->unchanged])->toBe([0, 0, 1]);
});

it('corrects a stamp that names another term or site', function (string $sourceUrl, int $id): void {
    parkingImportFrom([parkingTerm(7800, 'deck', 'Deck')], 'https://uamshealth.com');

    $result = parkingImportFrom([parkingTerm($id, 'deck', 'Deck')], $sourceUrl);

    expect($result->updated)->toBe(1)
        ->and(parkingEntry('deck')->get('wordpress_source'))->toBe(['site' => parse_url($sourceUrl, PHP_URL_HOST), 'id' => $id, 'type' => 'term']);
})->with([
    'another term' => ['https://uamshealth.com', 7801],
    'another site' => ['https://example.org', 7800],
]);

it('keeps the stamp an entry holds when a run names no site', function (): void {
    $terms = [parkingTerm(7800, 'deck', 'Deck')];
    parkingImportFrom($terms, 'https://uamshealth.com');

    $result = parkingImportFrom([parkingTerm(7800, 'deck', 'Deck', ['parking_city' => 'Conway'])], '');

    expect($result->updated)->toBe(1)
        ->and(parkingEntry('deck')->get('wordpress_source'))->toBe(['site' => 'uamshealth.com', 'id' => 7800, 'type' => 'term'])
        ->and(parkingEntry('deck')->get('address'))->toBe(parkingAddress('Conway'));
});

it('stamps nothing for a term with no id or a site with no host', function (): void {
    parkingImportFrom([parkingTerm(0, 'deck', 'Deck')], 'https://uamshealth.com');
    parkingImportFrom([parkingTerm(7801, 'lot', 'Lot')], 'not a url');

    expect(parkingEntry('deck')->get('wordpress_source'))->toBeNull()
        ->and(parkingEntry('lot')->get('wordpress_source'))->toBeNull();
});

it('does not stamp an entry it leaves as it is', function (): void {
    parkingCurated('deck', 'parking_facility', ['title' => 'Deck']);

    $result = parkingImportFrom([parkingTerm(7800, 'deck', 'Deck')], 'https://uamshealth.com', false);

    expect($result->unchanged)->toBe(1)
        ->and(parkingEntry('deck')->get('wordpress_source'))->toBeNull();
});
