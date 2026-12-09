<?php

declare(strict_types=1);

use Statamic\Entries\Entry;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy as TaxonomyFacade;
use Statamic\Facades\Term as TermFacade;
use Statamic\Fields\Blueprint;
use Statamic\Taxonomies\Taxonomy;
use Statamic\Taxonomies\Term;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\ParkingFacilityImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\ParkingFacilityResult;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Writes Find-a-Doc `parking` terms to Parking Facility entries in `facilities` (#56).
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

    $collection = CollectionFacade::make('facilities');
    $collection->sites(['default']);
    $collection->save();

    // `building` sorts first, so a created entry that did not name its blueprint would land there
    $fields = [
        'building' => ['title', 'name', 'city'],
        'parking_division' => ['title', 'name', 'parking_instructions'],
        'parking_facility' => ['title', 'name', 'alternate_name', 'subtype', 'streetaddress', 'city', 'state', 'zip', 'regions', 'map', 'parking_instructions', 'google_business_profile_cid_query', 'google_business_profile_cid', 'globallocationnumber', 'same_as', 'additional_type'],
    ];

    foreach ($fields as $handle => $handles) {
        $blueprint = BlueprintFacade::make($handle);
        $blueprint->setNamespace('collections.facilities');
        $blueprint->setContents(['fields' => array_map(
            static fn (string $field): array => ['handle' => $field, 'field' => ['type' => match ($field) {
                'parking_instructions' => 'bard',
                'alternate_name', 'same_as', 'additional_type' => 'replicator',
                'regions' => 'terms',
                'google_business_profile_cid_query' => 'toggle',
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
        $blueprint = BlueprintFacade::find("collections.facilities.{$handle}");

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
 * @param  array<string, mixed>  $data  The entry's data
 */
function parkingCurated(string $slug, string $blueprint, array $data): Entry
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
 * Every facilities entry, keyed by slug.
 *
 * @return array<string, Entry> The entries
 */
function parkingEntries(): array
{
    $entries = [];

    foreach (EntryFacade::all() as $entry) {
        if ($entry instanceof Entry && $entry->collectionHandle() === 'facilities' && is_string($entry->slug())) {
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
 * Import the terms, with the WordPress regions the cases name.
 *
 * @param  list<array<string, mixed>>  $terms  The term records
 */
function parkingImport(array $terms): ParkingFacilityResult
{
    return new ParkingFacilityImporter()->import($terms, [5625 => 'Central Arkansas', 5629 => 'Northwest Arkansas'], 'default');
}

it('overwrites the curated entry with the same slug, keeping its id and blueprint', function (): void {
    $curated = parkingCurated('uams-medical-center-parking-1', 'parking_facility', [
        'title' => 'UAMS main campus Parking 1',
        'city' => 'Old City',
        'zip' => '72205',
    ]);

    $result = parkingImport([parkingTerm(7649, 'uams-medical-center-parking-1', 'Parking 1', [
        'parking_city' => 'Little Rock',
        'parking_region' => 5625,
        'parking_map' => ['lat' => 34.75, 'lng' => -92.32],
        'parking_alternatename' => ['schema_alternatename' => [['schema_alternatename_text' => 'Lot 1']]],
        'parking_sameas' => ['schema_sameas' => [['schema_sameas_url' => 'https://example.test/p1']]],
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
    expect($entry->get('city'))->toBe('Little Rock');
    expect($entry->get('zip'))->toBe('72205');
    expect($entry->get('regions'))->toBe('central-arkansas');
    expect($entry->get('map'))->toBe('34.75, -92.32');
    expect($entry->get('google_business_profile_cid_query'))->toBeTrue();
    expect($entry->get('google_business_profile_cid'))->toBe('987');
    expect(parkingRows($entry, 'alternate_name', 'text'))->toBe(['Lot 1']);
    expect(parkingRows($entry, 'alternate_name', 'type'))->toBe(['new_set']);
    expect(parkingRows($entry, 'alternate_name', 'enabled'))->toBe([true]);
    expect(parkingRows($entry, 'same_as', 'url'))->toBe(['https://example.test/p1']);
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
    expect($entry->get('city'))->toBeNull();
    expect(json_encode($entry->get('parking_instructions')))->toContain('Enter from the ED drive.');
});

it('matches by the parking name as well as the term name, ignoring case', function (): void {
    parkingCurated('lot', 'parking_facility', ['title' => 'medical towers i parking']);

    parkingImport([parkingTerm(7710, 'medical-towers-i-parking', 'Medical Towers I Parking', ['parking_city' => 'Little Rock'])]);

    expect(array_keys(parkingEntries()))->toBe(['lot']);
    expect(parkingEntry('lot')->get('city'))->toBe('Little Rock');
});

it('creates a parking_facility entry when nothing matches', function (): void {
    $result = parkingImport([parkingTerm(7800, 'kanis-medical-plaza-parking', 'Kanis Medical Plaza Parking', ['parking_city' => 'Little Rock'])]);

    $entry = parkingEntry('kanis-medical-plaza-parking');

    expect([$result->created, $result->updated, $result->unchanged])->toBe([1, 0, 0]);
    expect(parkingBlueprint($entry))->toBe('parking_facility');
    expect($entry->published())->toBeTrue();
    expect($entry->locale())->toBe('default');
    expect($entry->get('city'))->toBe('Little Rock');
});

it('matches a later term to an entry an earlier term created', function (): void {
    $result = parkingImport([
        parkingTerm(7800, 'deck', 'Deck', ['parking_city' => 'Little Rock']),
        parkingTerm(7801, 'deck', 'Deck', ['parking_city' => 'Conway']),
    ]);

    expect([$result->created, $result->updated])->toBe([1, 1]);
    expect(array_keys(parkingEntries()))->toBe(['deck']);
    expect(parkingEntry('deck')->get('city'))->toBe('Conway');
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

    expect([$second->created, $second->updated, $second->unchanged])->toBe([0, 0, 1]);
    expect(array_keys(parkingEntries()))->toBe(['kanis-medical-plaza-parking']);
    expect(parkingRows(parkingEntry('kanis-medical-plaza-parking'), 'alternate_name', 'id'))->toBe($rowIds);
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

it('skips the building-adjacent sentinel and leaves a curated entry no term names alone', function (): void {
    parkingCurated('visitor-lot', 'parking_facility', ['title' => 'Visitor lot', 'city' => 'Conway']);

    $result = parkingImport([parkingTerm(7770, 'none-building-adjacent-parking', 'None / Building-Adjacent Parking')]);

    expect($result->sentinels)->toBe(1);
    expect([$result->created, $result->updated, $result->unchanged])->toBe([0, 0, 0]);
    expect(array_keys(parkingEntries()))->toBe(['visitor-lot']);
    expect(parkingEntry('visitor-lot')->get('city'))->toBe('Conway');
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
    parkingCurated('shared-slug', 'building', ['title' => 'A building', 'city' => 'Conway']);

    $result = parkingImport([parkingTerm(8000, 'shared-slug', 'Deck', ['parking_city' => 'Little Rock'])]);

    expect($result->failed)->toBe([['slug' => 'shared-slug', 'term_id' => 8000, 'error' => 'the slug is held by a building entry, not a parking one']]);
    expect(parkingEntry('shared-slug')->get('city'))->toBe('Conway');
});

it('does not match a building by title', function (): void {
    parkingCurated('a-building', 'building', ['title' => 'Deck', 'city' => 'Conway']);

    parkingImport([parkingTerm(8050, 'deck', 'Deck', ['parking_city' => 'Little Rock'])]);

    expect(parkingEntry('a-building')->get('city'))->toBe('Conway');
    expect(parkingEntry('deck')->get('city'))->toBe('Little Rock');
});

it('refuses a title two parking entries share rather than picking one', function (): void {
    parkingCurated('deck-a', 'parking_facility', ['title' => 'Deck']);
    parkingCurated('deck-b', 'parking_facility', ['title' => 'Deck']);

    $result = parkingImport([parkingTerm(8100, 'deck', 'Deck', ['parking_city' => 'Little Rock'])]);

    expect($result->failed)->toBe([['slug' => 'deck', 'term_id' => 8100, 'error' => '2 parking entries carry the title Deck']]);
    expect(parkingEntry('deck-a')->get('city'))->toBeNull();
    expect(parkingEntry('deck-b')->get('city'))->toBeNull();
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
    expect(parkingEntry('lot-a')->get('city'))->toBe('Little Rock');
    expect(parkingEntry('lot-a-2')->get('city'))->toBe('Conway');
});

it('does not let a title take the entry another term holds by slug, whichever term comes first', function (): void {
    // The entry exists before the run, and the term naming it only by title comes first
    parkingCurated('lot-b', 'parking_facility', ['title' => 'Lot B']);

    $result = parkingImport([
        parkingTerm(8410, 'lot-b-2', 'Lot B', ['parking_city' => 'Conway']),
        parkingTerm(8411, 'lot-b', 'Lot B', ['parking_city' => 'Little Rock']),
    ]);

    expect([$result->created, $result->updated])->toBe([1, 1]);
    expect(parkingEntry('lot-b')->get('city'))->toBe('Little Rock');
    expect(parkingEntry('lot-b-2')->get('city'))->toBe('Conway');
});

it('gives a curated entry to the first term whose title matches it, and a new entry to the next', function (): void {
    parkingCurated('curated-deck', 'parking_facility', ['title' => 'Deck']);

    $result = parkingImport([
        parkingTerm(8420, 'deck-east', 'Deck', ['parking_city' => 'Little Rock']),
        parkingTerm(8421, 'deck-west', 'Deck', ['parking_city' => 'Conway']),
    ]);

    expect([$result->created, $result->updated])->toBe([1, 1]);
    expect(parkingEntry('curated-deck')->get('city'))->toBe('Little Rock');
    expect(parkingEntry('deck-west')->get('city'))->toBe('Conway');
});

it('refuses to create an entry when the collection has no parking_facility blueprint', function (): void {
    BlueprintFacade::find('collections.facilities.parking_facility')?->delete();

    $result = parkingImport([parkingTerm(8250, 'deck', 'Deck')]);

    expect($result->failed)->toBe([['slug' => 'deck', 'term_id' => 8250, 'error' => 'the collection has no parking_facility blueprint']]);
    expect(parkingEntries())->toBe([]);
});

it('writes nothing when the facilities collection does not exist', function (): void {
    CollectionFacade::findByHandle('facilities')?->delete();

    expect(parkingImport([parkingTerm(8300, 'deck', 'Deck')])->collectionMissing)->toBeTrue();
});
