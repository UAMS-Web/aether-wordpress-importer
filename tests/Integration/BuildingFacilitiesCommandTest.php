<?php

declare(strict_types=1);

use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Entries\Entry;
use Statamic\Events\CollectionTreeSaving;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy as TaxonomyFacade;
use Statamic\Facades\Term as TermFacade;
use Statamic\Fields\Blueprint;
use Statamic\Structures\CollectionTree;
use Statamic\Structures\Page;
use Statamic\Taxonomies\Taxonomy;
use Statamic\Taxonomies\Term;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\ImportWordPress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\SameSitePolicy;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MigrationApiException;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\TemporaryFileRegistry;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * The command's building facilities step (#55): it reads the Find-a-Doc `building` terms
 * from the migration API after the parking import, imports them, and reports what needs
 * attention.
 *
 * The step runs inside the command's finalize sequence, which only the host-bound
 * `ImportWordPressCommandTest` reaches, so this calls the parking and building methods in
 * the order the command does, on a command built without its constructor.
 *
 * Base class: `StatamicTestCase` (`tests/Integration`). A structured collection, its
 * blueprints and a taxonomy are reachable under Testbench, so this runs in the standalone gate.
 *
 * @command  php vendor/bin/pest tests/Integration/BuildingFacilitiesCommandTest.php
 */

/**
 * A migration API client serving canned term lists, and recording each path it is asked for.
 */
final class BuildingFacilitiesClient extends Client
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
 * Run the parking and building steps through a command reading the given client, as the
 * command does, and answer what it printed on one line.
 *
 * @param  ?Client  $client  The client, or null for a file-sourced run
 * @param  string  $choice  How existing terms are handled
 * @param  string  $sourceUrl  The export's `wp:base_blog_url`
 * @param  string  $site  The Statamic site the run imports into
 * @param  ?AssetImporter  $assets  The run's asset importer, or null for one with uploads off, as a run without media has
 * @param  ?XmlParser  $parser  The run's export, or null for an empty one
 */
function buildingCommandRun(?Client $client, string $choice = 'Overwrite matching terms', string $sourceUrl = '', string $site = 'default', ?AssetImporter $assets = null, ?XmlParser $parser = null): string
{
    if (! $assets instanceof AssetImporter) {
        config(['wordpress-import.upload_images' => false, 'wordpress-import.upload_files' => false]);
        $assets = new AssetImporter;
    }

    $command = new ReflectionClass(ImportWordPress::class)->newInstanceWithoutConstructor();
    new ReflectionProperty(ImportWordPress::class, 'assetImporter')->setValue($command, $assets);
    new ReflectionProperty(ImportWordPress::class, 'xmlParser')->setValue($command, $parser ?? new XmlParser);
    new ReflectionMethod(ImportWordPress::class, 'setParkingFacilitiesSource')->invoke($command, $client, 50);
    new ReflectionProperty(ImportWordPress::class, 'taxonomyOverwriteChoice')->setValue($command, $choice);

    $input = new ArrayInput([]);
    $buffer = new BufferedOutput;
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $buffer));

    $parking = new ReflectionMethod(ImportWordPress::class, 'importParkingFacilities')->invoke($command, $site, $sourceUrl);
    new ReflectionMethod(ImportWordPress::class, 'importBuildingFacilities')->invoke($command, $site, $parking, $sourceUrl);

    return (string) preg_replace('/\s+/', ' ', $buffer->fetch());
}

/**
 * A building term record.
 *
 * @param  array<string, mixed>  $names  The `acf.names` members
 * @return array<string, mixed> The record
 */
function buildingCommandTerm(int $id, string $slug, array $names = [], int $parent = 0): array
{
    return MigrationApiFixtures::record('terms/building', ['id' => $id, 'slug' => $slug, 'name' => $slug, 'parent' => $parent, 'acf' => ['names' => $names]]);
}

/**
 * A parking term record.
 *
 * @param  array<string, mixed>  $names  The `acf.names` members
 * @return array<string, mixed> The record
 */
function buildingCommandParking(int $id, string $slug, array $names = []): array
{
    return MigrationApiFixtures::record('terms/parking', ['id' => $id, 'slug' => $slug, 'name' => $slug, 'acf' => ['names' => $names]]);
}

/**
 * Read a facilities entry back by slug.
 */
function buildingCommandEntry(string $slug): Entry
{
    foreach (EntryFacade::all() as $entry) {
        if ($entry instanceof Entry && $entry->collectionHandle() === 'points_of_interest' && $entry->slug() === $slug) {
            return $entry;
        }
    }

    throw new RuntimeException("No facilities entry {$slug}.");
}

beforeEach(function (): void {
    config(['statamic.search.indexes' => []]);

    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
    ]);

    $collection = CollectionFacade::make('points_of_interest');
    $collection->sites(['default']);
    $collection->structureContents(['max_depth' => 4]);
    $collection->save();

    $fields = [
        'building' => [
            'title' => ['type' => 'text'],
            'regions' => ['type' => 'terms'],
            'parking_query' => ['type' => 'toggle'],
            'parking_facility' => ['type' => 'entries'],
            'photo' => ['type' => 'assets', 'container' => 'images', 'max_files' => 1],
            'subtype_building' => ['type' => 'radio', 'options' => [['key' => 'Wikidata_Building_Q41176', 'value' => 'None']], 'if' => ['schema_object' => 'equals empty']],
        ],
        'parking_facility' => [
            'title' => ['type' => 'text'],
        ],
    ];

    foreach ($fields as $handle => $config) {
        $blueprint = BlueprintFacade::make($handle);
        $blueprint->setNamespace('collections.points_of_interest');
        $blueprint->setContents(['fields' => array_map(
            static fn (string $field, array $field_config): array => ['handle' => $field, 'field' => $field_config],
            array_keys($config),
            $config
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

    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    foreach (['building', 'parking_facility'] as $handle) {
        $blueprint = BlueprintFacade::find("collections.points_of_interest.{$handle}");

        if ($blueprint instanceof Blueprint) {
            $blueprint->delete();
        }
    }

    ImportWarningManager::clearWarnings();
});

it('reads nothing and says nothing on a file-sourced run', function (): void {
    expect(buildingCommandRun(null))->toBe('')
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
});

it('says nothing for a site that serves neither taxonomy', function (string $code): void {
    $log = Log::spy();
    $unknown = MigrationApiException::fromErrorResponse('That taxonomy is not served here.', $code);
    $client = new BuildingFacilitiesClient(['terms/parking' => $unknown, 'terms/building' => $unknown]);

    expect(buildingCommandRun($client))->toBe('')
        ->and($client->paths)->toBe(['terms/parking@50', 'terms/building@50'])
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);

    $log->shouldNotHaveReceived('warning');
})->with([
    'unknown to the deployment' => 'uamswp_migration_api_unknown_taxonomy',
    'served on another site of the network (#1140)' => 'uamswp_migration_api_taxonomy_not_registered_here',
]);

it('reports any other failed read on screen and in the warning summary', function (): void {
    $client = new BuildingFacilitiesClient(['terms/building' => MigrationApiException::fromErrorResponse('The terms endpoint answered 503.', 'http_503')]);

    expect(buildingCommandRun($client))->toContain('Building facilities not imported - could not be read from the migration API: The terms endpoint answered 503.')
        ->and(ImportWarningManager::getWarnings('content', 'building_facilities_not_imported'))->toBe([[
            'site' => 'default',
            'error' => 'The terms endpoint answered 503.',
        ]]);
});

it('reports a failure that is not a failed read as a failed write, and logs it', function (): void {
    $log = Log::spy();
    $client = new BuildingFacilitiesClient(['terms/building' => new RuntimeException('The disk is full.')]);

    expect(buildingCommandRun($client))->toContain('Building facilities not imported - could not be written: The disk is full.')
        ->and(ImportWarningManager::getWarnings('content', 'building_facilities_not_imported'))->toBe([[
            'site' => 'default',
            'error' => 'The disk is full.',
        ]]);

    $log->shouldHaveReceived('warning', ['ImportWordPress::importBuildingFacilities failed', ['site' => 'default', 'error' => 'The disk is full.']])->once();
});

it('links a building to the parking entry written in the same run, and places both', function (): void {
    $client = new BuildingFacilitiesClient([
        'terms/parking' => [buildingCommandParking(7800, 'deck'), buildingCommandParking(7770, 'none-building-adjacent-parking')],
        'terms/building' => [
            buildingCommandTerm(1, 'tower', ['facility_region' => 5625, 'facility_parking' => 7800]),
            buildingCommandTerm(2, 'annex', ['facility_parking' => 7770]),
            buildingCommandTerm(3, '_none'),
        ],
        'terms/region' => [['id' => 5625, 'name' => 'Central Arkansas']],
    ]);

    $output = buildingCommandRun($client);
    $deck = buildingCommandEntry('deck');
    $tower = buildingCommandEntry('tower');

    expect($output)->toContain('Building facilities: 2 created, 0 updated, 0 unchanged.')
        ->and($output)->toContain('Skipped the "None" building term, which names no building.')
        ->and($output)->toContain('Placed the imported buildings and parking in the points_of_interest tree.')
        ->and($client->paths)->toBe(['terms/parking@50', 'terms/region@50', 'terms/building@50', 'terms/region@50'])
        ->and($tower->get('regions'))->toBe('central-arkansas')
        ->and($tower->get('parking_query'))->toBeTrue()
        ->and($tower->get('parking_facility'))->toBe($deck->id())
        ->and(buildingCommandEntry('annex')->get('parking_query'))->toBeTrue()
        ->and(buildingCommandEntry('annex')->get('parking_facility'))->toBeNull()
        ->and($deck->parent() instanceof Page ? $deck->parent()->id() : null)->toBe($tower->id());
});

it('writes a building and its parking under the default site on a run that targets another site (#1020)', function (): void {
    // A site folder appears in the path only with multisite on, as the host runs it
    config(['statamic.system.multisite' => true]);
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'health' => ['name' => 'Health', 'locale' => 'en_US', 'url' => '/health/'],
    ]);

    buildingCommandRun(new BuildingFacilitiesClient([
        'terms/parking' => [buildingCommandParking(7800, 'deck')],
        'terms/building' => [buildingCommandTerm(1, 'tower', ['facility_parking' => 7800])],
    ]), site: 'health');

    $paths = [];

    foreach (['tower', 'deck'] as $slug) {
        $path = buildingCommandEntry($slug)->path();
        $paths[$slug] = \is_string($path) ? str_replace('\\', '/', $path) : '';
    }

    expect($paths['tower'])->toEndWith('/points_of_interest/default/tower.md')
        ->and($paths['deck'])->toEndWith('/points_of_interest/default/deck.md');
});

/**
 * An asset importer with uploads on that records each file it is asked for, and answers
 * the path an imported image would have.
 */
final class BuildingPhotoAssets extends AssetImporter
{
    /**
     * Each file asked for: its URL, the site and the container.
     *
     * @var list<array{0: string, 1: string, 2: string}>
     */
    public array $imported = [];

    /**
     * Create the importer.
     *
     * @param  bool  $uploads  Whether uploads are on, as on a run with media
     */
    public function __construct(bool $uploads = true)
    {
        config(['wordpress-import.upload_images' => $uploads, 'wordpress-import.upload_files' => $uploads]);

        parent::__construct();
    }

    /**
     * Record the file, and answer its path in the container.
     *
     * @param  string  $url  The file URL
     * @param  string  $site  The site handle
     * @param  OutputInterface  $output  Console output
     * @param  string  $container  The asset container
     * @param  SameSitePolicy  $sameSitePolicy  The same-site policy
     * @param  ?string  $pageUrl  The page URL
     * @param  ?string  $title  The file title
     * @param  ?array<int|string, mixed>  $additionalFileMetadata  Extra metadata
     * @param  ?string  $attachmentPageUrl  The attachment page URL
     * @return string The path
     */
    public function importFile(
        string $url,
        string $site,
        OutputInterface $output,
        string $container = 'files',
        SameSitePolicy $sameSitePolicy = SameSitePolicy::SKIP_DIFFERENT_SITE,
        ?string $pageUrl = null,
        ?string $title = null,
        ?array $additionalFileMetadata = null,
        ?string $attachmentPageUrl = null
    ): string {
        $this->imported[] = [$url, $site, $container];

        return 'buildings/'.\basename($url);
    }
}

/**
 * An export carrying one image attachment.
 *
 * @param  int  $id  The attachment id
 * @param  string  $url  The file URL
 */
function buildingCommandExport(int $id, string $url): XmlParser
{
    $path = TemporaryFileRegistry::create('building-photo');
    \file_put_contents($path, <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/">
<channel>
<wp:base_blog_url>https://example.test</wp:base_blog_url>
<item>
  <title>tower-exterior</title>
  <link>https://example.test/tower-exterior/</link>
  <wp:post_id>{$id}</wp:post_id>
  <wp:status>inherit</wp:status>
  <wp:post_type>attachment</wp:post_type>
  <wp:attachment_url>{$url}</wp:attachment_url>
</item>
</channel>
</rss>
XML);

    $parser = new XmlParser;
    $parser->parse($path);

    return $parser;
}

it('imports a building photo from the export into the images container on a run with media (#1054)', function (): void {
    $assets = new BuildingPhotoAssets;
    $url = 'https://example.test/wp-content/uploads/2024/01/tower-exterior.jpg';

    $output = buildingCommandRun(
        new BuildingFacilitiesClient(['terms/building' => [buildingCommandTerm(1, 'tower', ['facility_photo' => 812])]]),
        site: 'health',
        assets: $assets,
        parser: buildingCommandExport(812, $url)
    );

    expect(buildingCommandEntry('tower')->get('photo'))->toBe('buildings/tower-exterior.jpg')
        ->and($assets->imported)->toBe([[$url, 'default', 'images']])
        ->and($output)->toContain('Imported the photo for 1 building(s): tower.')
        ->and($output)->not->toContain('carries a photo')
        ->and(ImportWarningManager::getWarnings('content', 'building_photo_not_imported'))->toBe([]);
});

it('reports a building photo whose attachment the export does not carry, on a run with media (#1054)', function (): void {
    $assets = new BuildingPhotoAssets;

    $output = buildingCommandRun(
        new BuildingFacilitiesClient(['terms/building' => [buildingCommandTerm(1, 'tower', ['facility_photo' => 813])]]),
        assets: $assets,
        parser: buildingCommandExport(812, 'https://example.test/wp-content/uploads/2024/01/tower-exterior.jpg')
    );

    expect(buildingCommandEntry('tower')->get('photo'))->toBeNull()
        ->and($assets->imported)->toBe([])
        ->and($output)->toContain("Building 'tower' carries a photo, which was not imported - add it by hand")
        ->and(ImportWarningManager::getWarnings('content', 'building_photo_not_imported'))->toBe([['site' => 'default', 'slug' => 'tower']]);
});

it('imports no building photo on a run without media, even when the export carries it (#1054)', function (): void {
    $assets = new BuildingPhotoAssets(uploads: false);

    $output = buildingCommandRun(
        new BuildingFacilitiesClient(['terms/building' => [buildingCommandTerm(1, 'tower', ['facility_photo' => 812])]]),
        assets: $assets,
        parser: buildingCommandExport(812, 'https://example.test/wp-content/uploads/2024/01/tower-exterior.jpg')
    );

    expect(buildingCommandEntry('tower')->get('photo'))->toBeNull()
        ->and($assets->imported)->toBe([])
        ->and($output)->toContain("Building 'tower' carries a photo, which was not imported - add it by hand")
        ->and(ImportWarningManager::getWarnings('content', 'building_photo_not_imported'))->toBe([['site' => 'default', 'slug' => 'tower']]);
});

it('says nothing about the sentinel or the tree when neither applies', function (): void {
    $client = new BuildingFacilitiesClient(['terms/building' => [buildingCommandTerm(1, 'tower')]]);

    buildingCommandRun($client);

    // A second run reads the same values, so the tree is already as placed
    $output = buildingCommandRun($client);

    expect($output)->toContain('Building facilities: 0 created, 0 updated, 1 unchanged.')
        ->and($output)->not->toContain('"None"')
        ->and($output)->not->toContain('points_of_interest tree');
});

it('reads no regions when the site serves no building terms', function (): void {
    $client = new BuildingFacilitiesClient(['terms/building' => []]);

    expect(buildingCommandRun($client))->toContain('Building facilities: 0 created, 0 updated, 0 unchanged.')
        ->and($client->paths)->toBe(['terms/parking@50', 'terms/building@50']);
});

it('names each item that needs attention, on screen and in the warning summary', function (): void {
    $client = new BuildingFacilitiesClient([
        'terms/building' => [
            buildingCommandTerm(1, 'tower', [
                'facility_region' => 5629,
                'facility_place_subtype' => 'building',
                'facility_place_subtype_building' => 'Wikidata_Arena_Q641226',
                'facility_parking' => 7900,
                'facility_photo' => 812,
                'facility_brandorg' => ['schema_brandorg' => 77],
            ], 2),
            buildingCommandTerm(2, 'wing', [], 1),
            buildingCommandTerm(3, ''),
        ],
        'terms/region' => [['id' => 5629, 'name' => 'Northwest Arkansas']],
    ]);

    $output = buildingCommandRun($client);

    expect($output)->toContain("Building 'tower' names the region 'Northwest Arkansas', which matches no regions term - left out")
        ->and($output)->toContain("Building 'tower' has the subtype 'Wikidata_Arena_Q641226', which its blueprint does not offer - left out")
        ->and($output)->toContain("Building 'tower' names parking term 7900, which has no parking entry - not linked")
        ->and($output)->toContain("Building 'tower' carries a photo, which was not imported - add it by hand")
        ->and($output)->toContain("Building 'tower' names a brand organization, which is not imported - set it by hand")
        ->and($output)->toContain("Facility 'tower' would sit under an entry placed under it - put at the root of the tree")
        ->and($output)->toContain("Building '(no slug)' (term 3) not imported - the term has no slug")
        ->and(ImportWarningManager::getWarnings('content', 'building_region_unmatched'))->toBe([['site' => 'default', 'slug' => 'tower', 'region' => 'Northwest Arkansas']])
        ->and(ImportWarningManager::getWarnings('content', 'building_subtype_unmatched'))->toBe([['site' => 'default', 'slug' => 'tower', 'subtype' => 'Wikidata_Arena_Q641226']])
        ->and(ImportWarningManager::getWarnings('content', 'building_parking_unlinked'))->toBe([['site' => 'default', 'slug' => 'tower', 'parking_id' => 7900]])
        ->and(ImportWarningManager::getWarnings('content', 'building_photo_not_imported'))->toBe([['site' => 'default', 'slug' => 'tower']])
        ->and(ImportWarningManager::getWarnings('content', 'building_brand_organization_not_imported'))->toBe([['site' => 'default', 'slug' => 'tower']])
        ->and(ImportWarningManager::getWarnings('content', 'building_tree_cycle'))->toBe([['site' => 'default', 'slug' => 'tower']])
        ->and(ImportWarningManager::getWarnings('content', 'building_facility_not_imported'))->toBe([['site' => 'default', 'slug' => '(no slug)', 'term_id' => 3, 'error' => 'the term has no slug']]);
});

it('reports no broken parking links when the parking import failed', function (): void {
    $client = new BuildingFacilitiesClient([
        'terms/parking' => MigrationApiException::fromErrorResponse('The terms endpoint answered 503.', 'http_503'),
        'terms/building' => [buildingCommandTerm(1, 'tower', ['facility_parking' => 7800])],
    ]);

    $output = buildingCommandRun($client);

    expect($output)->toContain('Parking facilities not imported')
        ->and($output)->toContain('Building facilities: 1 created, 0 updated, 0 unchanged.')
        ->and($output)->not->toContain('no parking entry')
        ->and(ImportWarningManager::getWarnings('content', 'building_parking_unlinked'))->toBe([]);
});

it('names a building whose parent term has no entry', function (): void {
    $client = new BuildingFacilitiesClient(['terms/building' => [buildingCommandTerm(1, 'wing', [], 99)]]);

    expect(buildingCommandRun($client))->toContain("Building 'wing' names parent term 99, which has no entry - left where it was in the points_of_interest tree")
        ->and(ImportWarningManager::getWarnings('content', 'building_parent_unplaced'))->toBe([['site' => 'default', 'slug' => 'wing', 'parent_id' => 99]]);
});

it('warns when the facilities collection is missing', function (): void {
    $collection = CollectionFacade::findByHandle('points_of_interest');

    if ($collection instanceof StatamicCollection) {
        $collection->delete();
    }

    $client = new BuildingFacilitiesClient(['terms/building' => [buildingCommandTerm(1, 'tower')]]);

    expect(buildingCommandRun($client))->toContain('The points_of_interest collection was not found - skipping the building facilities')
        ->and(ImportWarningManager::getWarnings('content', 'building_facilities_not_imported'))->toBe([['site' => 'default', 'reason' => 'collection_missing']]);
});

it('names a facilities tree that could not be placed', function (): void {
    Event::listen(CollectionTreeSaving::class, static function (CollectionTreeSaving $event): void {
        $branch = $event->tree instanceof CollectionTree ? $event->tree->tree() : null;

        foreach (is_array($branch) ? $branch : [] as $node) {
            if (is_array($node) && ($node['children'] ?? []) !== []) {
                throw new RuntimeException('The tree is locked.');
            }
        }
    });

    $client = new BuildingFacilitiesClient(['terms/building' => [buildingCommandTerm(1, 'campus'), buildingCommandTerm(2, 'tower', [], 1)]]);

    expect(buildingCommandRun($client))->toContain('The points_of_interest tree could not be placed - The tree is locked.')
        ->and(ImportWarningManager::getWarnings('content', 'building_tree_not_placed'))->toBe([['site' => 'default', 'error' => 'The tree is locked.']]);
});

it('replaces existing facilities, and moves them, only when terms are overwritten', function (string $choice, string $printed, string $title, bool $under): void {
    $first = new BuildingFacilitiesClient([
        'terms/parking' => [buildingCommandParking(7800, 'deck')],
        'terms/building' => [buildingCommandTerm(1, 'tower')],
    ]);
    buildingCommandRun($first);
    $tower = buildingCommandEntry('tower');
    $tower->set('title', 'Renamed by hand');
    $tower->save();

    // WordPress now puts the deck under the tower
    $second = new BuildingFacilitiesClient([
        'terms/parking' => [buildingCommandParking(7800, 'deck')],
        'terms/building' => [buildingCommandTerm(1, 'tower', ['facility_parking' => 7800])],
    ]);
    $output = buildingCommandRun($second, $choice);
    $parent = buildingCommandEntry('deck')->parent();

    expect($output)->toContain($printed)
        ->and(buildingCommandEntry('tower')->get('title'))->toBe($title)
        ->and($parent instanceof Page && $parent->id() === $tower->id())->toBe($under);
})->with([
    ['Overwrite matching terms', 'Building facilities: 0 created, 1 updated, 0 unchanged.', 'tower', true],
    ['Skip matching terms', 'Building facilities: 0 created, 0 updated, 1 unchanged.', 'Renamed by hand', false],
]);

it('stamps a building and the parking it links to with their terms and the export site', function (): void {
    $client = new BuildingFacilitiesClient([
        'terms/parking' => [buildingCommandParking(7800, 'deck')],
        'terms/building' => [buildingCommandTerm(11, 'tower', ['facility_parking' => 7800])],
        'terms/region' => [],
    ]);

    buildingCommandRun($client, 'Overwrite matching terms', 'https://uamshealth.com');

    expect(buildingCommandEntry('tower')->get('wordpress_source'))->toBe(['site' => 'uamshealth.com', 'id' => 11, 'type' => 'term'])
        ->and(buildingCommandEntry('deck')->get('wordpress_source'))->toBe(['site' => 'uamshealth.com', 'id' => 7800, 'type' => 'term']);
});
