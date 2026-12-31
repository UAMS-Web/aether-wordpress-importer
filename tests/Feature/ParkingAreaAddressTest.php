<?php

declare(strict_types=1);

use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\CollectionTree;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\ParkingFacilityImporter;
use UAMSWeb\Aether\WordPressImporter\Tests\Feature\WordPressImportTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

/**
 * An imported parking area shows its own street, or its parent's when WordPress holds none (#1293).
 *
 * The host's `aether-campus` resolves the address from the entry, its blueprint and its place in
 * the `points_of_interest` tree, so the standalone suite cannot see it.
 *
 * @command  php artisan test vendor/uams-web/aether-wordpress-importer/tests/Feature/ParkingAreaAddressTest.php
 */
uses(WordPressImportTestCase::class);

beforeEach(function (): void {
    $this->captureSubmoduleStates();
});

afterEach(function (): void {
    // Delete the area before its parent, so the tree is never left with an orphaned branch
    foreach (['probe-area-1293', 'probe-parking-1293'] as $slug) {
        parkingAreaFind($slug)?->delete();
    }

    $this->assertSubmodulesUnchanged();
});

it('resolves the street of an imported parking area, and its parent\'s city, state and postal code', function (array $names, string $street): void {
    $parent = parkingAreaSave('probe-parking-1293', 'parking_facility', 'Probe Parking 1293');
    $area = parkingAreaSave('probe-area-1293', 'parking_division', 'Probe Area 1293');

    // Place the area under its parking facility, as an editor does
    $collection = CollectionFacade::findByHandle('points_of_interest');
    \assert($collection instanceof Collection);
    $structure = $collection->structure();
    \assert($structure instanceof CollectionStructure);
    $tree = $structure->in('default');
    \assert($tree instanceof CollectionTree);
    $tree->append($parent);
    $tree->appendTo($parent->id(), $area);
    $tree->save();

    $result = new ParkingFacilityImporter()->import([
        parkingAreaTerm(9_001_292, 'probe-parking-1293', 'Probe Parking 1293', [
            'parking_streetaddress' => '1 Parent Way',
            'parking_city' => 'Little Rock',
            'parking_state' => 'AR',
            'parking_zip' => '72205',
        ]),
        parkingAreaTerm(9_001_293, 'probe-area-1293', 'Probe Area 1293', $names),
    ], [], 'default', true, '');

    expect($result->updated)->toBe(2)
        ->and(parkingAreaAddress('probe-area-1293'))->toBe([$street, 'Little Rock', 'AR', '72205'])
        ->and(parkingAreaFind('probe-area-1293')?->value('resolved_street_address'))->toBe($street);
})->with([
    'a street in WordPress' => [['parking_streetaddress' => '2 Area Drive', 'parking_city' => 'Conway', 'parking_state' => 'TX', 'parking_zip' => '72034'], '2 Area Drive'],
    'no street in WordPress' => [['parking_city' => 'Conway'], '1 Parent Way'],
]);

/**
 * A parking term as the migration API serves it.
 *
 * @param  int  $id  The term ID
 * @param  string  $slug  The slug
 * @param  string  $name  The name
 * @param  array<array-key, mixed>  $names  The other `acf.names` members
 * @return array<string, mixed> The record
 */
function parkingAreaTerm(int $id, string $slug, string $name, array $names): array
{
    return MigrationApiFixtures::record('terms/parking', [
        'id' => $id,
        'slug' => $slug,
        'name' => $name,
        'acf' => ['names' => ['parking_name' => $name, ...$names]],
    ]);
}

/**
 * The address the host's `aether-campus` resolves for a facility.
 *
 * The add-on is not a dependency of this package, so its service is named by a string.
 *
 * @param  string  $slug  The facility's slug
 * @return list<mixed> The street, city, state and postal code
 */
function parkingAreaAddress(string $slug): array
{
    $service = app('UAMSWeb\Aether\Campus\Contracts\ResolvesFacilityAddress');
    $entry = parkingAreaFind($slug);

    return array_map(static function (string $method) use ($service, $entry): mixed {
        $resolve = [$service, $method];
        \assert(\is_callable($resolve));

        return $resolve($entry);
    }, ['resolveStreetAddress', 'resolveCity', 'resolveState', 'resolvePostalCode']);
}

/**
 * Save a facility with nothing but its title, for the import to overwrite.
 *
 * @param  string  $slug  The slug
 * @param  string  $blueprint  The blueprint
 * @param  string  $title  The title
 */
function parkingAreaSave(string $slug, string $blueprint, string $title): Entry
{
    $entry = EntryFacade::make();
    \assert($entry instanceof Entry);
    $entry->collection('points_of_interest');
    $entry->blueprint($blueprint);
    $entry->locale('default');
    $entry->slug($slug);
    $entry->published(false);
    $entry->data(['title' => $title]);
    $entry->save();

    return $entry;
}

/**
 * Find a facility by its slug.
 *
 * @param  string  $slug  The slug
 */
function parkingAreaFind(string $slug): ?Entry
{
    foreach (EntryFacade::whereCollection('points_of_interest') as $entry) {
        if ($entry instanceof Entry && $entry->slug() === $slug) {
            return $entry;
        }
    }

    return null;
}
