<?php

declare(strict_types=1);

use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Log;
use Statamic\Entries\Entry;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy as TaxonomyFacade;
use Statamic\Facades\Term as TermFacade;
use Statamic\Taxonomies\Taxonomy;
use Statamic\Taxonomies\Term;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\ImportWordPress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MigrationApiException;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * The import command's parking facilities step: what it reads, and what it says (#56).
 *
 * The step reads the migration API through the command's own client, stood in for here by a
 * client that records the paths it was asked for. What the importer writes is
 * `ParkingFacilityImporterTest`'s; this file covers the read and the report.
 *
 * Base class: `StatamicTestCase` (`tests/Integration`).
 *
 * @command  php vendor/bin/pest tests/Integration/ParkingFacilitiesCommandTest.php
 */

/**
 * A migration API client serving canned term lists, and recording each path it is asked for.
 */
final class ParkingFacilitiesClient extends Client
{
    /**
     * The paths read, in order, each with the site it was read for.
     *
     * @var list<string>
     */
    public array $paths = [];

    /**
     * @param  array<string, array<int, mixed>|Exception>  $served  What each path answers, or the exception it throws
     */
    public function __construct(
        private readonly array $served
    ) {
        parent::__construct('https://example.test', 'shhh');
    }

    /**
     * {@inheritDoc}
     */
    public function paginate(string $path, ?int $site = null, array $query = []): array
    {
        $this->paths[] = "{$path}@{$site}";
        $answer = $this->served[$path] ?? [];

        return $answer instanceof Exception ? throw $answer : $answer;
    }
}

/**
 * Run the step through a command reading the given client, and answer what it printed on one line.
 *
 * @param  ?Client  $client  The client, or null for a file-sourced run
 * @param  string  $site  The Statamic site the run imports into
 * @param  string  $choice  How existing terms are handled
 * @param  string  $sourceUrl  The export's `wp:base_blog_url`
 */
function parkingCommandRun(?Client $client, string $site = 'default', string $choice = 'Overwrite matching terms', string $sourceUrl = ''): string
{
    $command = new ReflectionClass(ImportWordPress::class)->newInstanceWithoutConstructor();
    new ReflectionMethod(ImportWordPress::class, 'setParkingFacilitiesSource')->invoke($command, $client, 50);
    new ReflectionProperty(ImportWordPress::class, 'taxonomyOverwriteChoice')->setValue($command, $choice);

    $input = new ArrayInput([]);
    $buffer = new BufferedOutput;
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $buffer));

    new ReflectionMethod(ImportWordPress::class, 'importParkingFacilities')->invoke($command, $site, $sourceUrl);

    return (string) preg_replace('/\s+/', ' ', $buffer->fetch());
}

/**
 * A parking term record.
 *
 * @param  array<string, mixed>  $names  The `acf.names` members
 * @return array<string, mixed> The record
 */
function parkingCommandTerm(int $id, string $slug, array $names = []): array
{
    return MigrationApiFixtures::record('terms/parking', ['id' => $id, 'slug' => $slug, 'name' => $slug, 'acf' => ['names' => $names]]);
}

/**
 * Save a `regions` term.
 */
function parkingCommandRegion(string $slug, string $title): void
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
 * The one facilities entry the run wrote.
 */
function parkingCommandEntry(): Entry
{
    $entries = [];

    foreach (EntryFacade::all() as $entry) {
        if ($entry instanceof Entry && $entry->collectionHandle() === 'points_of_interest') {
            $entries[] = $entry;
        }
    }

    // Exactly one, or the field read belongs to an entry the case did not mean
    expect($entries)->toHaveCount(1);

    return $entries[0] ?? throw new RuntimeException('No facilities entry.');
}

beforeEach(function (): void {
    config(['statamic.search.indexes' => [], 'statamic.system.multisite' => true]);

    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'other' => ['name' => 'Other', 'locale' => 'en_US', 'url' => '/other/'],
    ]);

    $collection = CollectionFacade::make('points_of_interest');
    $collection->sites(['default']);
    $collection->save();

    $blueprint = BlueprintFacade::make('parking_facility');
    $blueprint->setNamespace('collections.points_of_interest');
    $blueprint->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'regions', 'field' => ['type' => 'terms']],
    ]]);
    $blueprint->save();

    $taxonomy = TaxonomyFacade::make('regions');

    if (! $taxonomy instanceof Taxonomy) {
        throw new RuntimeException('Could not make the regions taxonomy.');
    }

    $taxonomy->sites(['default']);
    $taxonomy->save();

    parkingCommandRegion('central-arkansas', 'Central Arkansas');

    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    BlueprintFacade::find('collections.points_of_interest.parking_facility')?->delete();
    ImportWarningManager::clearWarnings();
});

it('reads nothing and says nothing on a file-sourced run', function (): void {
    expect(parkingCommandRun(null))->toBe('')
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
});

it('says nothing for a site that does not serve the taxonomy', function (string $code): void {
    $log = Log::spy();
    $client = new ParkingFacilitiesClient(['terms/parking' => MigrationApiException::fromErrorResponse('That taxonomy is not served here.', $code)]);

    expect(parkingCommandRun($client))->toBe('')
        ->and($client->paths)->toBe(['terms/parking@50'])
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);

    $log->shouldNotHaveReceived('warning');
})->with([
    'unknown to the deployment' => 'uamswp_migration_api_unknown_taxonomy',
    'served on another site of the network (#1140)' => 'uamswp_migration_api_taxonomy_not_registered_here',
]);

it('reports any other failed read on screen and in the warning summary', function (): void {
    $client = new ParkingFacilitiesClient(['terms/parking' => MigrationApiException::fromErrorResponse('The terms endpoint answered 503.', 'http_503')]);

    expect(parkingCommandRun($client))->toContain('Parking facilities not imported - could not be read from the migration API: The terms endpoint answered 503.')
        ->and(ImportWarningManager::getWarnings('content', 'parking_facilities_not_imported'))->toBe([[
            'site' => 'default',
            'error' => 'The terms endpoint answered 503.',
        ]]);
});

it('reports a failure that is not a failed read as a failed write, and logs it', function (): void {
    $log = Log::spy();
    $client = new ParkingFacilitiesClient(['terms/parking' => new RuntimeException('The disk is full.')]);

    expect(parkingCommandRun($client))->toContain('Parking facilities not imported - could not be written: The disk is full.')
        ->and(ImportWarningManager::getWarnings('content', 'parking_facilities_not_imported'))->toBe([[
            'site' => 'default',
            'error' => 'The disk is full.',
        ]]);

    $log->shouldHaveReceived('warning', ['ImportWordPress::importParkingFacilities failed', ['site' => 'default', 'error' => 'The disk is full.']])->once();
});

it('answers the region names keyed by id, decoded, and only for records with both', function (): void {
    $command = new ReflectionClass(ImportWordPress::class)->newInstanceWithoutConstructor();
    new ReflectionMethod(ImportWordPress::class, 'setParkingFacilitiesSource')->invoke($command, new ParkingFacilitiesClient([
        'terms/parking' => [parkingCommandTerm(7649, 'deck')],
        'terms/region' => [
            ['id' => 5700, 'name' => 'Ozarks &amp; River Valley'],
            ['id' => 5702, 'name' => 'St. Mary&#039;s'],
            ['id' => '5701', 'name' => 'A string id'],
            ['id' => 5703],
            ['name' => 'No id'],
            'not a record',
        ],
    ]), 50);

    $read = new ReflectionMethod(ImportWordPress::class, 'readParkingFacilities')->invoke($command);

    expect(is_array($read) ? $read['regions'] : null)->toBe([5700 => 'Ozarks & River Valley', 5702 => "St. Mary's"]);
});

it('reads the parking terms, then the regions they name, for the site the run reads', function (): void {
    $client = new ParkingFacilitiesClient([
        'terms/parking' => [parkingCommandTerm(7649, 'deck', ['parking_region' => 5625])],
        'terms/region' => [['id' => 5625, 'name' => 'Central Arkansas']],
    ]);

    expect(parkingCommandRun($client))->toContain('Parking facilities: 1 created, 0 updated, 0 unchanged.')
        ->and($client->paths)->toBe(['terms/parking@50', 'terms/region@50'])
        ->and(parkingCommandEntry()->get('regions'))->toBe('central-arkansas');
});

it('reads no regions when the site serves no parking terms', function (): void {
    $client = new ParkingFacilitiesClient(['terms/parking' => []]);

    expect(parkingCommandRun($client))->toContain('Parking facilities: 0 created, 0 updated, 0 unchanged.')
        ->and($client->paths)->toBe(['terms/parking@50']);
});

it('decodes the region names WordPress stores escaped, and ignores records without an id or name', function (): void {
    parkingCommandRegion('ozarks-and-river-valley', 'Ozarks & River Valley');

    $client = new ParkingFacilitiesClient([
        'terms/parking' => [parkingCommandTerm(7649, 'deck', ['parking_region' => 5700])],
        'terms/region' => [['id' => 5700, 'name' => 'Ozarks &amp; River Valley'], ['id' => '5701', 'name' => 'Ignored'], ['name' => 'No id'], 'not a record'],
    ]);

    parkingCommandRun($client);

    expect(parkingCommandEntry()->get('regions'))->toBe('ozarks-and-river-valley');
});

it('names each item that needs attention, on screen and in the warning summary', function (): void {
    $client = new ParkingFacilitiesClient([
        'terms/parking' => [
            parkingCommandTerm(7770, 'none-building-adjacent-parking'),
            parkingCommandTerm(7800, 'deck', ['parking_region' => 5629, 'parking_photo' => 812]),
            parkingCommandTerm(7900, ''),
        ],
        'terms/region' => [['id' => 5629, 'name' => 'Northwest Arkansas']],
    ]);

    $output = parkingCommandRun($client);

    expect($output)->toContain('Parking facilities: 1 created, 0 updated, 0 unchanged.')
        ->and($output)->toContain('Skipped the "None / Building-Adjacent Parking" term, which names no facility.')
        ->and($output)->toContain("Parking facility 'deck' names the region 'Northwest Arkansas', which matches no regions term - left out")
        ->and($output)->toContain("Parking facility 'deck' carries a photo, which is not imported - add it by hand")
        ->and($output)->toContain("Parking facility '(no slug)' (term 7900) not imported - the term has no slug")
        ->and(ImportWarningManager::getWarnings('content', 'parking_region_unmatched'))->toBe([['site' => 'default', 'slug' => 'deck', 'region' => 'Northwest Arkansas']])
        ->and(ImportWarningManager::getWarnings('content', 'parking_photo_not_imported'))->toBe([['site' => 'default', 'slug' => 'deck']])
        ->and(ImportWarningManager::getWarnings('content', 'parking_facility_not_imported'))->toBe([['site' => 'default', 'slug' => '(no slug)', 'term_id' => 7900, 'error' => 'the term has no slug']]);
});

it('says nothing about the sentinel when no term is one', function (): void {
    $client = new ParkingFacilitiesClient(['terms/parking' => [parkingCommandTerm(7800, 'deck')]]);

    expect(parkingCommandRun($client))->not->toContain('Building-Adjacent');
});

it('warns when the facilities collection is missing', function (): void {
    CollectionFacade::findByHandle('points_of_interest')?->delete();

    $client = new ParkingFacilitiesClient(['terms/parking' => [parkingCommandTerm(7800, 'deck')]]);

    expect(parkingCommandRun($client))->toContain('The points_of_interest collection was not found - skipping the parking facilities')
        ->and(ImportWarningManager::getWarnings('content', 'parking_facilities_not_imported'))->toBe([['site' => 'default', 'reason' => 'collection_missing']]);
});

it('writes to the collection\'s own site when the run imports into a site it is not enabled in', function (): void {
    $client = new ParkingFacilitiesClient(['terms/parking' => [parkingCommandTerm(7800, 'deck')]]);

    parkingCommandRun($client, 'other');

    expect(parkingCommandEntry()->locale())->toBe('default');
});

it('writes to the default site even when the collection lists the run\'s site first', function (): void {
    $collection = CollectionFacade::findByHandle('points_of_interest');
    $collection?->sites(['other', 'default']);
    $collection?->save();

    parkingCommandRun(new ParkingFacilitiesClient(['terms/parking' => [parkingCommandTerm(7800, 'deck')]]), 'other');

    expect(parkingCommandEntry()->locale())->toBe('default');
});

it('replaces an existing parking entry only when terms are overwritten', function (string $choice, string $printed, string $title): void {
    $client = new ParkingFacilitiesClient(['terms/parking' => [parkingCommandTerm(7800, 'deck')]]);
    parkingCommandRun($client);
    $entry = parkingCommandEntry();
    $entry->set('title', 'Renamed by hand');
    $entry->save();

    expect(parkingCommandRun($client, choice: $choice))->toContain($printed)
        ->and(parkingCommandEntry()->get('title'))->toBe($title);
})->with([
    ['Overwrite matching terms', 'Parking facilities: 0 created, 1 updated, 0 unchanged.', 'deck'],
    ['Skip matching terms', 'Parking facilities: 0 created, 0 updated, 1 unchanged.', 'Renamed by hand'],
    ['Create an additional term', 'Parking facilities: 0 created, 0 updated, 1 unchanged.', 'Renamed by hand'],
]);

it('stamps each entry with the term and the export site it was read from', function (): void {
    $client = new ParkingFacilitiesClient(['terms/parking' => [parkingCommandTerm(7800, 'deck')], 'terms/region' => []]);

    parkingCommandRun($client, 'default', 'Overwrite matching terms', 'https://uamshealth.com/');

    expect(parkingCommandEntry()->get('wordpress_source'))->toBe(['site' => 'uamshealth.com', 'id' => 7800, 'type' => 'term']);
});
