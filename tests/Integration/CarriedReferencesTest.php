<?php

declare(strict_types=1);

use App\Services\BardContentSanitizer;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Statamic\Contracts\Entries\QueryBuilder;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaved;
use Statamic\Events\EntrySaving;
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
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\ClinicalResources\ClinicalResourceFieldMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\CarriedReferences;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\DeferredProcessingCoordinator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\UnresolvedFindADocLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ClinicalResourceEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ConditionEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ExpertiseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\PageEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ProviderEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\EntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\RevisionParents;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\UnresolvedReferenceCollector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\UnresolvedReferenceMarkers;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

/**
 * Tests that a Find-a-Doc block's references to content imported after its page are kept on the page's entry and
 * filled in by the final pass of a later invocation, in WordPress order, or reported when nothing answers them (#998).
 *
 * Base class: `StatamicTestCase` (`tests/Integration`). Collections, taxonomies and the Stache are reachable under
 * Testbench.
 *
 * @command  php vendor/bin/pest tests/Integration/CarriedReferencesTest.php
 */
uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

// The page converter builds the host app's sanitizer, which a standalone run does not have
if (! class_exists(BardContentSanitizer::class)) {
    require_once __DIR__.'/../Support/IdeStubs/App/Services/BardContentSanitizer.php';
}

/**
 * Forget everything one invocation's process holds, as the end of the process does.
 */
function carriedEndProcess(): void
{
    LinkProcessor::clearDeferredData();
    UnresolvedFindADocLinks::clear();
    UnresolvedReferenceMarkers::clear();
    BaseEntryCreator::clearTaxonomyCaches();
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearXmlPath();
    ProcessingContext::clearWordPressPageLink();
    ProcessingContext::clearStatamicEntryId();
    ProcessingContext::clearCollectionHandle();
    ProcessingContext::clearSourceSite();
    RevisionParents::clear();
}

beforeEach(function (): void {
    config([
        'statamic.search.indexes' => [],
        'wordpress-import.upload_images' => false,
        'wordpress-import.upload_files' => false,
    ]);
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'other' => ['name' => 'Other', 'locale' => 'en_US', 'url' => '/other'],
    ]);

    foreach (['pages', 'people', 'clinical_locations', 'clinical_expertise', 'clinical_resources'] as $handle) {
        $collection = CollectionFacade::make($handle);
        $collection->sites(['default', 'other']);
        $collection->save();
    }

    foreach (['pages.basic_page', 'pages.landing_page', 'clinical_expertise.clinical_expertise'] as $handle) {
        [$collection, $name] = explode('.', $handle);
        $blueprint = BlueprintFacade::make($name);
        $blueprint->setNamespace("collections.{$collection}");
        $blueprint->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]);
        $blueprint->save();
    }

    carriedEndProcess();
});

afterEach(function (): void {
    carriedEndProcess();

    foreach (['pages.basic_page', 'pages.landing_page', 'clinical_expertise.clinical_expertise'] as $handle) {
        $blueprint = BlueprintFacade::find("collections.{$handle}");

        if ($blueprint instanceof Blueprint) {
            $blueprint->delete();
        }
    }
});

/**
 * The `wordpress_source` of an object on the site the pages come from.
 *
 * @param  int  $id  The WordPress id
 * @param  string  $type  `post` or `term`
 * @param  string  $site  The source site
 * @return array{site: string, id: int, type: string} The value
 */
function carriedSource(int $id, string $type = 'post', string $site = 'uamshealth.com'): array
{
    return ['site' => $site, 'id' => $id, 'type' => $type];
}

/**
 * Save an entry.
 *
 * @param  string  $collection  The collection
 * @param  string  $id  The entry id, also its slug
 * @param  array<string, mixed>  $data  Its data
 * @param  string  $site  The Statamic site
 */
function carriedEntry(string $collection, string $id, array $data, string $site = 'default'): void
{
    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Could not make the entry.');
    }

    $entry->collection($collection);
    $entry->locale($site);
    $entry->id($id);
    $entry->slug($id);
    $entry->data(['title' => $id, ...$data]);
    $entry->save();
}

/**
 * Save a term stamped with a WordPress term.
 *
 * @param  string  $taxonomy  The taxonomy, made when absent
 * @param  string  $slug  The slug
 * @param  array{site: string, id: int, type: string}  $source  The stamp
 */
function carriedTerm(string $taxonomy, string $slug, array $source): void
{
    if (TaxonomyFacade::findByHandle($taxonomy) === null) {
        $made = TaxonomyFacade::make($taxonomy);

        if (! $made instanceof Taxonomy) {
            throw new RuntimeException('Could not make the taxonomy.');
        }

        $made->sites(['default']);
        $made->save();
    }

    $term = TermFacade::make($slug);

    if (! $term instanceof Term) {
        throw new RuntimeException('Could not make the term.');
    }

    $term->taxonomy($taxonomy);
    $term->dataForLocale('default', ['title' => $slug, 'wordpress_source' => $source]);
    $term->save();
}

/**
 * A saved entry's data.
 *
 * @param  string  $id  The entry id
 * @return array<int|string, mixed> The data
 */
function carriedData(string $id): array
{
    $entry = EntryFacade::find($id);
    $data = $entry instanceof Entry ? $entry->data() : null;

    if (! $data instanceof Collection) {
        throw new RuntimeException("No entry '{$id}'.");
    }

    return $data->all();
}

/**
 * The one entry of a collection.
 *
 * @param  string  $collection  The collection
 * @return string The entry's id
 */
function carriedOnlyId(string $collection): string
{
    $found = EntryFacade::whereCollection($collection);
    $entries = $found->all();
    $entry = reset($entries);
    $id = $entry instanceof Entry ? $entry->id() : null;

    if (\count($entries) !== 1 || ! \is_string($id)) {
        throw new RuntimeException("Expected one '{$collection}' entry.");
    }

    return $id;
}

/**
 * An asset importer reading from the site the pages come from.
 */
function carriedImporter(): AssetImporter
{
    $importer = new AssetImporter;
    $importer->setBaseBlogUrl('https://uamshealth.com');

    return $importer;
}

/**
 * A parser over an export of one post.
 *
 * @param  string  $type  The post type
 * @param  array<string, mixed>  $post  The post's members to replace
 */
function carriedExport(string $type, array $post): XmlParser
{
    $parser = new XmlParser;
    $parser->parse(MigrationApiFixtures::wxr([$type => [
        MigrationApiFixtures::post($type, ['status' => 'publish', 'content' => '', 'excerpt' => '', 'meta' => [], 'parent' => 0, ...$post]),
    ]], [], 'https://uamshealth.com/'));
    ProcessingContext::setSourceSite('https://uamshealth.com');

    return $parser;
}

/**
 * Some fields of each block of a page.
 *
 * @param  string  $id  The entry id
 * @param  list<string>  $fields  The fields to read from each block
 * @return list<array<int|string, mixed>> Each block's fields
 */
function carriedBlocks(string $id, array $fields): array
{
    $blocks = carriedData($id)['page_builder'] ?? [];
    $read = [];

    foreach (\is_array($blocks) ? $blocks : [] as $block) {
        if (\is_array($block)) {
            $read[] = array_intersect_key($block, array_flip($fields));
        }
    }

    return $read;
}

/**
 * Save a page whose one block waits for locations.
 *
 * @param  array<int|string, mixed>  $order  The order of the `locations` field
 * @param  array<int|string, mixed>|null  $locations  What the field holds, or null for nothing
 * @param  array<string, mixed>  $record  Members of the record to replace
 * @param  string  $site  The Statamic site
 */
function carriedPage(array $order, ?array $locations = null, array $record = [], string $site = 'default'): void
{
    carriedEntry('pages', "page-{$site}", [
        'original_wordpress_url' => 'https://uamshealth.com/northwest/',
        'page_builder' => [
            ['id' => 'other001', 'type' => 'text'],
            ['id' => 'block001', 'type' => 'uamsweb_block_fad_locations', ...($locations === null ? [] : ['clinical_locations' => $locations])],
        ],
        'wordpress_unresolved_references' => [['set' => 'block001', 'field' => 'clinical_locations', 'wordpress_type' => 'location', 'order' => $order, ...$record]],
    ], $site);
}

/**
 * What the `locations` field of the block {@see carriedPage()} makes holds now.
 *
 * @param  string  $id  The page's entry id
 */
function carriedLocations(string $id = 'page-default'): mixed
{
    return carriedBlocks($id, ['clinical_locations'])[1]['clinical_locations'] ?? null;
}

it('fills in a page\'s block references in the invocation that imports their targets (#998)', function (): void {
    // One location and one region are there already; everything else the two blocks name comes later
    carriedEntry('clinical_locations', 'main-clinic-7', ['wordpress_source' => carriedSource(7)]);
    carriedTerm('regions', 'south', carriedSource(43, 'term'));

    $content = '<!-- wp:acf/fad-locations '.json_encode(['name' => 'acf/fad-locations', 'data' => [
        'block_fad_locations_heading' => 'Clinics',
        'block_fad_locations_description' => 'Near you',
        'block_fad_locations_filter_type' => ['31'],
        'block_fad_locations_filter_aoe' => ['518'],
        'block_fad_locations_filter_region' => ['43', '41'],
        'block_fad_locations_filter_ids' => ['9', '7', '8', '9'],
    ]]).' /-->'."\n\n"
        .'<!-- wp:acf/fad-providers '.json_encode(['name' => 'acf/fad-providers', 'data' => [
            'block_fad_providers_heading' => 'Doctors',
            'block_fad_providers_description' => 'Near you',
            'block_fad_providers_filter_aoe' => ['518'],
            'block_fad_providers_filter_location' => ['7', '8'],
            'block_fad_providers_filter_region' => ['43', '42', '41'],
            'block_fad_providers_filter_ids' => ['55'],
        ]]).' /-->';

    // Invocation 1 imports only the page
    (new PageEntryCreator((new ReflectionClass(EntryCreator::class))->newInstanceWithoutConstructor()))->createEntries(
        'default',
        'pages',
        carriedExport('page', ['id' => 100, 'slug' => 'northwest', 'title' => 'Northwest', 'content' => $content]),
        carriedImporter(),
        new BufferedOutput,
        new MetadataMapper,
        new ContentProcessor
    );
    (new DeferredProcessingCoordinator)->processFinal('default', new BufferedOutput);

    $page = carriedOnlyId('pages');
    $fields = ['type', 'location_types', 'expertise', 'regions', 'clinical_locations', 'providers'];

    expect(carriedBlocks($page, $fields))->toBe([
        ['type' => 'uamsweb_block_fad_locations', 'regions' => ['south'], 'clinical_locations' => ['main-clinic-7']],
        ['type' => 'uamsweb_block_fad_providers', 'clinical_locations' => ['main-clinic-7'], 'regions' => ['south', 'term-42', 'term-41']],
    ])
        // The order kept holds what was found too, so a late one can go beside it
        ->and(array_column(array_filter(UnresolvedReferenceMarkers::records(carriedData($page)['wordpress_unresolved_references'] ?? null), static fn (array $record): bool => $record['field'] === 'regions'), 'order'))->toEqual([
            [['value' => 'south'], ['source' => carriedSource(41, 'term')]],
            [['value' => 'south'], ['value' => 'term-42', 'source' => carriedSource(42, 'term')], ['value' => 'term-41', 'source' => carriedSource(41, 'term')]],
        ])
        // Each reference still open is reported once for the page
        ->and(array_column(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_post'), 'post_id'))->toEqualCanonicalizing(['518', '9', '8', '55'])
        ->and(array_column(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_term'), 'term_id'))->toEqualCanonicalizing(['31', '41', '42']);

    // The process ends: nothing stays in memory
    carriedEndProcess();

    // Invocation 2 imports the area of expertise, and the other targets are there by then too
    (new ExpertiseEntryCreator)->createEntries(
        'default',
        'clinical_expertise',
        carriedExport('expertise', ['id' => 518, 'slug' => 'urology', 'title' => 'Urology']),
        carriedImporter(),
        new BufferedOutput,
        new MetadataMapper,
        new ContentProcessor
    );
    $expertise = carriedOnlyId('clinical_expertise');

    carriedEntry('clinical_locations', 'north-8', ['wordpress_source' => carriedSource(8)]);
    carriedEntry('clinical_locations', 'south-9', ['wordpress_source' => carriedSource(9)]);
    carriedEntry('people', 'dr-smith-55', ['wordpress_source' => carriedSource(55)]);
    carriedTerm('location_types', 'hospital', carriedSource(31, 'term'));
    carriedTerm('regions', 'northwest-arkansas', carriedSource(41, 'term'));
    carriedTerm('regions', 'central', carriedSource(42, 'term'));

    $output = new BufferedOutput;
    (new DeferredProcessingCoordinator)->processFinal('default', $output);

    expect(carriedBlocks($page, $fields))->toEqual([
        [
            'type' => 'uamsweb_block_fad_locations',
            'location_types' => ['hospital'],
            'expertise' => [$expertise],
            'regions' => ['south', 'northwest-arkansas'],
            'clinical_locations' => ['south-9', 'main-clinic-7', 'north-8'],
        ],
        [
            'type' => 'uamsweb_block_fad_providers',
            'expertise' => [$expertise],
            'regions' => ['south', 'central', 'northwest-arkansas'],
            'clinical_locations' => ['main-clinic-7', 'north-8'],
            'providers' => ['dr-smith-55'],
        ],
    ])->and(carriedData($page))->not->toHaveKey('wordpress_unresolved_references')
        ->and(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_post'))->toBe([])
        ->and(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_term'))->toBe([])
        ->and($output->fetch())->toContain("Filled in 10 reference(s) of 'northwest' to content imported after it.");
});

it('puts a resolved reference where WordPress had it, around what an editor changed', function (array $order, ?array $held, array $expected): void {
    carriedEntry('clinical_locations', 'loc-8', ['wordpress_source' => carriedSource(8)]);
    carriedEntry('clinical_locations', 'loc-9', ['wordpress_source' => carriedSource(9)]);
    carriedPage($order, $held);

    CarriedReferences::resolve('default', new BufferedOutput);

    expect(carriedLocations())->toBe($expected)
        ->and(carriedData('page-default'))->not->toHaveKey('wordpress_unresolved_references');
})->with([
    'between two others' => [[['value' => 'a'], ['source' => carriedSource(8)], ['value' => 'b']], ['a', 'b'], ['a', 'loc-8', 'b']],
    'first' => [[['source' => carriedSource(8)], ['value' => 'a']], ['a'], ['loc-8', 'a']],
    'first of several' => [[['source' => carriedSource(8)], ['value' => 'a'], ['value' => 'b']], ['a', 'b'], ['loc-8', 'a', 'b']],
    'a field stored with keys' => [[['value' => 'a'], ['source' => carriedSource(8)]], ['first' => 'a'], ['a', 'loc-8']],
    'last' => [[['value' => 'a'], ['value' => 'b'], ['source' => carriedSource(8)]], ['a', 'b'], ['a', 'b', 'loc-8']],
    'two in a row' => [[['value' => 'a'], ['source' => carriedSource(9)], ['source' => carriedSource(8)], ['value' => 'b']], ['a', 'b'], ['a', 'loc-9', 'loc-8', 'b']],
    'the one before it removed' => [[['value' => 'a'], ['value' => 'b'], ['source' => carriedSource(8)]], ['a', 'mine'], ['a', 'loc-8', 'mine']],
    'every one before it removed' => [[['value' => 'a'], ['source' => carriedSource(8)], ['value' => 'b']], ['mine', 'b'], ['loc-8', 'mine', 'b']],
    'the field emptied' => [[['value' => 'a'], ['source' => carriedSource(8)]], null, ['loc-8']],
    'added by the editor already' => [[['source' => carriedSource(8)], ['value' => 'a']], ['a', 'loc-8'], ['a', 'loc-8']],
    'in its placeholder\'s place' => [[['value' => 'hold-8', 'source' => carriedSource(8)], ['value' => 'a']], ['mine', 'hold-8', 'a'], ['mine', 'loc-8', 'a']],
    'its placeholder removed' => [[['value' => 'a'], ['value' => 'hold-8', 'source' => carriedSource(8)]], ['a', 'mine'], ['a', 'loc-8', 'mine']],
    'after the exact value, not one that only reads as the same number' => [[['value' => '7'], ['source' => carriedSource(8)]], ['7', 'mine', '07'], ['7', 'loc-8', 'mine', '07']],
    'after the exact value when the other comes first' => [[['value' => '7'], ['source' => carriedSource(8)]], ['07', 'mine', '7'], ['07', 'mine', '7', 'loc-8']],
    'in the exact placeholder\'s place' => [[['value' => '7', 'source' => carriedSource(8)]], ['07', '7'], ['07', 'loc-8']],
    'a placeholder beside the same reference' => [[['value' => 'hold-8', 'source' => carriedSource(8)]], ['hold-8', 'loc-8', 'a'], ['loc-8', 'a']],
]);

it('does not take a value that only reads as the same number for the reference', function (): void {
    carriedEntry('clinical_locations', '08', ['wordpress_source' => carriedSource(8)]);
    carriedPage([['source' => carriedSource(8)], ['value' => '8']], ['8']);

    CarriedReferences::resolve('default', new BufferedOutput);

    expect(carriedLocations())->toBe(['08', '8']);
});

it('keeps what is still open, and reports it with the page and the id', function (): void {
    carriedEntry('clinical_locations', 'loc-8', ['wordpress_source' => carriedSource(8)]);
    carriedPage([['value' => 'a'], ['source' => carriedSource(9)], ['source' => carriedSource(8)]], ['a']);
    ProcessingContext::setWordPressPageLink('https://uamshealth.com/the-last-page-imported/');

    $output = new BufferedOutput;
    CarriedReferences::resolve('default', $output);
    $warnings = ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_post');

    expect(carriedLocations())->toBe(['a', 'loc-8'])
        ->and(carriedData('page-default')['wordpress_unresolved_references'] ?? null)->toBe([
            ['set' => 'block001', 'field' => 'clinical_locations', 'wordpress_type' => 'location', 'order' => [['value' => 'a'], ['source' => carriedSource(9)], ['value' => 'loc-8']]],
        ])
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0])->toMatchArray(['site' => 'default', 'page_slug' => 'page-default', 'page_url' => 'https://uamshealth.com/northwest/', 'post_type' => 'location', 'post_id' => '9'])
        ->and(ProcessingContext::getWordPressPageLink())->toBe('https://uamshealth.com/the-last-page-imported/')
        ->and($output->fetch())->toBe("Filled in 1 reference(s) of 'page-default' to content imported after it.".PHP_EOL);
});

it('counts a carried reference to a deleted post instead of reporting it, on the run\'s site only (#1091)', function (): void {
    ProcessingContext::setSourceSite('https://uamshealth.com');
    RevisionParents::set(static fn (int $id): array => $id === 9
        ? ['id' => 9, 'kind' => 'missing', 'post' => null]
        : ['id' => $id, 'kind' => 'post', 'post' => ['id' => $id, 'type' => 'location']]);
    carriedPage([['source' => carriedSource(9)], ['source' => carriedSource(7)], ['source' => carriedSource(9, 'post', 'other.uams.edu')]], []);

    CarriedReferences::resolve('default', new BufferedOutput);
    $skipped = ImportWarningManager::getWarnings('content', 'find_a_doc_deleted_post_skipped');

    expect(array_column(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_post'), 'post_id'))->toBe(['7', '9'])
        ->and($skipped)->toHaveCount(1)
        ->and(\is_array($skipped[0] ?? null) ? $skipped[0]['references'] ?? null : null)->toBe(1);
});

it('checks the posts nothing carries many at a time, and still resolves a revision and counts a deleted post (#1240)', function (): void {
    ProcessingContext::setSourceSite('https://uamshealth.com');
    $read = [];
    $counted = [];
    RevisionParents::set(
        function (int $id) use (&$read): array {
            $read[] = $id;

            return match ($id) {
                20 => ['id' => 20, 'kind' => 'revision', 'post' => ['id' => 8, 'type' => 'location']],
                30 => ['id' => 30, 'kind' => 'missing', 'post' => null],
                default => ['id' => $id, 'kind' => 'post', 'post' => ['id' => $id, 'type' => 'location']],
            };
        },
        function (string $type, array $ids) use (&$counted): int {
            $counted[] = [$type, $ids];

            // Halving a group must end; this case needs two counts
            if (count($counted) > 20) {
                throw new LogicException('The groups are split without end.');
            }

            return count(array_diff($ids, [20, 30]));
        }
    );
    carriedEntry('clinical_locations', 'loc-8', ['wordpress_source' => carriedSource(8)]);
    carriedEntry('clinical_locations', 'loc-6', ['wordpress_source' => carriedSource(6)]);
    carriedPage([
        ['source' => carriedSource(5)],
        ['source' => carriedSource(6)],
        ['source' => carriedSource(8)],
        ['source' => carriedSource(10)],
        ['source' => carriedSource(10)],
        ['source' => carriedSource(11)],
        ['source' => carriedSource(12, 'post', 'other.uams.edu')],
        ['source' => carriedSource(13, 'term')],
        ['source' => carriedSource(20)],
        ['source' => carriedSource(30)],
    ], []);
    carriedEntry('pages', 'also-waiting', ['wordpress_unresolved_references' => [
        ['set' => null, 'field' => 'regions', 'wordpress_type' => 'region', 'order' => [['source' => carriedSource(41, 'term')]]],
        ['set' => null, 'field' => 'people', 'wordpress_type' => 'provider', 'order' => [['value' => 'dr-smith'], ['source' => carriedSource(11)]]],
    ]]);

    CarriedReferences::resolve('default', new BufferedOutput);
    $skipped = ImportWarningManager::getWarnings('content', 'find_a_doc_deleted_post_skipped');

    // The first id goes alone, then the rest in one group, whose first half is all posts and second half has none
    expect($counted)->toBe([['location', [5, 10, 20, 30]], ['location', [5, 10]]])
        ->and($read)->toBe([11, 20, 30])
        ->and(carriedLocations())->toBe(['loc-6', 'loc-8'])
        ->and(\is_array($skipped[0] ?? null) ? $skipped[0]['references'] ?? null : null)->toBe(1)
        ->and(ImportWarningManager::getWarnings('content', 'find_a_doc_revision_resolved'))->toHaveCount(1);
});

it('reports each page linked through a revision, and once a page that names it twice (#1243)', function (bool $batched): void {
    ProcessingContext::setSourceSite('https://uamshealth.com');
    $read = [];
    RevisionParents::set(
        function (int $id) use (&$read): array {
            $read[] = $id;

            return ['id' => $id, 'kind' => 'revision', 'post' => ['id' => 8, 'type' => 'location']];
        },
        $batched ? static fn (string $type, array $ids): int => 0 : null
    );
    // Two entries carry the parent, so the tie between them is reported as well
    carriedEntry('clinical_locations', 'loc-8', ['wordpress_source' => carriedSource(8)]);
    carriedEntry('clinical_locations', 'loc-9', ['wordpress_source' => carriedSource(8)]);
    $waiting = [['source' => carriedSource(20)]];

    foreach (['a' => [...$waiting, ...$waiting], 'b' => $waiting, 'c' => [['source' => carriedSource(21)]]] as $page => $order) {
        carriedEntry('pages', $page, [
            'original_wordpress_url' => "https://uamshealth.com/{$page}/",
            'wordpress_unresolved_references' => [['set' => null, 'field' => 'clinical_locations', 'wordpress_type' => 'location', 'order' => $order]],
        ]);
    }

    CarriedReferences::resolve('default', new BufferedOutput);
    $reported = array_map(
        static fn (mixed $warning): array => \is_array($warning) ? [$warning['page_url'] ?? null, $warning['revision_id'] ?? null, $warning['entry_id'] ?? null] : [],
        ImportWarningManager::getWarnings('content', 'find_a_doc_revision_resolved')
    );

    expect($reported)->toEqualCanonicalizing([
        ['https://uamshealth.com/a/', '20', 'loc-8'],
        ['https://uamshealth.com/b/', '20', 'loc-8'],
        ['https://uamshealth.com/c/', '21', 'loc-8'],
    ])
        ->and($read)->toEqualCanonicalizing([20, 21])
        ->and(carriedData('a')['clinical_locations'])->toBe(['loc-8'])
        ->and(carriedData('b')['clinical_locations'])->toBe(['loc-8'])
        ->and(carriedData('c')['clinical_locations'])->toBe(['loc-8'])
        ->and(ImportWarningManager::getWarnings('content', 'ambiguous_wordpress_post_id'))->toHaveCount(1);
})->with(['checked many at a time' => [true], 'asked about one at a time' => [false]]);

it('looks a target up once, however many pages wait for it (#1243)', function (): void {
    $queries = 0;
    app()->resolving(QueryBuilder::class, static function () use (&$queries): void {
        $queries++;
    });
    $marker = static fn (string $page): array => ['original_wordpress_url' => "https://uamshealth.com/{$page}/", 'wordpress_unresolved_references' => [
        ['set' => null, 'field' => 'clinical_locations', 'wordpress_type' => 'location', 'order' => [['source' => carriedSource(9)]]],
    ]];
    carriedEntry('pages', 'first', $marker('first'));
    $queries = 0;
    CarriedReferences::resolve('default', new BufferedOutput);
    $forOne = $queries;

    carriedEntry('pages', 'second', $marker('second'));
    carriedEntry('pages', 'third', $marker('third'));
    $queries = 0;
    CarriedReferences::resolve('default', new BufferedOutput);

    expect($forOne)->toBeGreaterThan(0)
        ->and($queries)->toBe($forOne)
        ->and(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_post'))->toHaveCount(3);
});

it('does not report a revision named only in a block an editor deleted (#1243)', function (): void {
    ProcessingContext::setSourceSite('https://uamshealth.com');
    RevisionParents::set(static fn (int $id): array => ['id' => $id, 'kind' => 'revision', 'post' => ['id' => 8, 'type' => 'location']]);
    carriedEntry('clinical_locations', 'loc-8', ['wordpress_source' => carriedSource(8)]);
    carriedPage([['source' => carriedSource(20)]], null, ['set' => 'deleted1']);

    CarriedReferences::resolve('default', new BufferedOutput);

    expect(carriedLocations())->toBeNull()
        ->and(ImportWarningManager::getWarnings('content', 'find_a_doc_revision_resolved'))->toBe([]);
});

it('saves nothing when nothing resolved, and reports a page that stores no address', function (): void {
    carriedEntry('pages', 'bare', ['regions' => ['term-41'], 'wordpress_unresolved_references' => [
        ['set' => null, 'field' => 'regions', 'wordpress_type' => 'region', 'order' => [['value' => 'term-41', 'source' => carriedSource(41, 'term')]]],
    ]]);
    $saves = 0;
    Event::listen(EntrySaving::class, static function () use (&$saves): void {
        $saves++;
    });
    $output = new BufferedOutput;

    CarriedReferences::resolve('default', $output);
    $warnings = ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_term');

    expect($saves)->toBe(0)
        ->and($output->fetch())->toBe('')
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0])->toMatchArray(['page_slug' => 'bare', 'page_url' => null, 'taxonomy' => 'region', 'term_id' => '41']);
});

it('fills in a field of the entry itself when the record names no block', function (): void {
    carriedTerm('regions', 'central', carriedSource(41, 'term'));
    carriedEntry('pages', 'bare', ['regions' => ['term-41', 'north'], 'wordpress_unresolved_references' => [
        ['field' => 'regions', 'wordpress_type' => 'region', 'order' => [['value' => 'term-41', 'source' => carriedSource(41, 'term')], ['value' => 'north']]],
    ]]);

    CarriedReferences::resolve('default', new BufferedOutput);

    expect(carriedData('bare'))->toBe(['title' => 'bare', 'regions' => ['central', 'north']]);
});

it('drops the references of a block an editor deleted, without reporting them', function (): void {
    carriedEntry('clinical_locations', 'loc-8', ['wordpress_source' => carriedSource(8)]);
    carriedPage([['source' => carriedSource(8)], ['source' => carriedSource(9)]], null, ['set' => 'deleted1']);
    $output = new BufferedOutput;

    CarriedReferences::resolve('default', $output);

    expect(carriedLocations())->toBeNull()
        ->and(carriedData('page-default'))->not->toHaveKey('wordpress_unresolved_references')
        ->and(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_post'))->toBe([])
        ->and($output->fetch())->toBe('');
});

it('counts only what it filled in when another block is gone', function (): void {
    carriedEntry('clinical_locations', 'loc-8', ['wordpress_source' => carriedSource(8)]);
    carriedEntry('pages', 'two', ['wordpress_unresolved_references' => [
        ['set' => 'deleted1', 'field' => 'clinical_locations', 'wordpress_type' => 'location', 'order' => [['source' => carriedSource(8)]]],
        ['field' => 'clinical_locations', 'wordpress_type' => 'location', 'order' => [['source' => carriedSource(8)]]],
    ]]);
    $output = new BufferedOutput;

    CarriedReferences::resolve('default', $output);

    expect(carriedData('two'))->toBe(['title' => 'two', 'clinical_locations' => ['loc-8']])
        ->and($output->fetch())->toBe("Filled in 1 reference(s) of 'two' to content imported after it.".PHP_EOL);
});

it('matches a target on the site the page came from, whatever site the run imports', function (): void {
    carriedEntry('clinical_locations', 'theirs-8', ['wordpress_source' => carriedSource(8, 'post', 'uamshealth.com/northwest')]);
    carriedTerm('regions', 'theirs', carriedSource(41, 'term', 'uamshealth.com/northwest'));
    carriedEntry('pages', 'two', ['wordpress_unresolved_references' => [
        ['field' => 'clinical_locations', 'wordpress_type' => 'location', 'order' => [['source' => carriedSource(8)], ['source' => carriedSource(8, 'post', 'uamshealth.com/northwest')]]],
        ['field' => 'regions', 'wordpress_type' => 'region', 'order' => [['source' => carriedSource(41, 'term')], ['source' => carriedSource(41, 'term', 'uamshealth.com/northwest')]]],
    ]]);
    ProcessingContext::setSourceSite('https://uamshealth.com/health');

    CarriedReferences::resolve('default', new BufferedOutput);

    expect(carriedData('two'))->toMatchArray(['clinical_locations' => ['theirs-8'], 'regions' => ['theirs']])
        ->and(array_column(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_post'), 'post_id'))->toBe(['8'])
        ->and(array_column(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_term'), 'term_id'))->toBe(['41']);
});

it('takes up only the entries of the site it is asked about', function (): void {
    foreach (['default', 'other'] as $site) {
        carriedEntry('clinical_locations', "loc-8-{$site}", ['wordpress_source' => carriedSource(8)], $site);
        carriedPage([['source' => carriedSource(8)]], null, [], $site);
    }

    CarriedReferences::resolve('other', new BufferedOutput);

    expect(carriedLocations('page-other'))->toBe(['loc-8-other'])
        ->and(carriedLocations('page-default'))->toBeNull()
        ->and(carriedData('page-default'))->toHaveKey('wordpress_unresolved_references');
});

it('leaves an entry as it was when the site refuses the save, and says so', function (): void {
    carriedEntry('clinical_locations', 'loc-8', ['wordpress_source' => carriedSource(8)]);
    carriedPage([['source' => carriedSource(8)]]);
    $before = carriedData('page-default');
    Event::listen(EntrySaving::class, static fn (): bool => false);
    $output = new BufferedOutput;

    CarriedReferences::resolve('default', $output);

    expect(carriedData('page-default'))->toBe($before)
        ->and(ImportWarningManager::getWarnings('content', 'overwrite_refused'))->toBe([
            ['collection' => 'pages', 'slug' => 'page-default', 'entry_id' => 'page-default'],
        ])
        ->and($output->fetch())->toBe("Left entry 'page-default' as it was: the site refused the save that fills in its references.".PHP_EOL);
});

it('reads only the well-formed records and references of a stored marker', function (): void {
    $slot = ['value' => 'a'];

    expect(UnresolvedReferenceMarkers::records(null))->toBe([])
        ->and(UnresolvedReferenceMarkers::records([
            'not a record',
            ['field' => 1, 'wordpress_type' => 'location', 'order' => [$slot]],
            ['field' => 'clinical_locations', 'wordpress_type' => 1, 'order' => [$slot]],
            ['field' => 'clinical_locations', 'wordpress_type' => 'location', 'order' => 'a'],
            ['field' => 'clinical_locations', 'wordpress_type' => 'location', 'order' => ['a', [], ['value' => 1], ['source' => ['id' => 8]]]],
            ['set' => 1, 'field' => 'clinical_locations', 'wordpress_type' => 'location', 'order' => ['a', $slot, ['source' => ['site' => 'uamshealth.com', 'id' => '8', 'type' => 'post']]]],
        ]))->toBe([
            ['set' => null, 'field' => 'clinical_locations', 'wordpress_type' => 'location', 'order' => [$slot, ['source' => carriedSource(8)]]],
        ]);
});

it('puts a held record on the data that holds its block, and drops a marker from an earlier import', function (): void {
    ProcessingContext::setSourceSite('https://uamshealth.com');

    foreach (['held0001', 'held0002'] as $set) {
        $references = new UnresolvedReferenceCollector;
        $references->found('clinical_locations', 'a');
        $references->found('clinical_locations', 'a');
        $references->found('clinical_locations', '7');
        $references->found('clinical_locations', '07');
        $references->found('expertise', 'b');
        expect($references->missing('clinical_locations', 'post', 'location', '8'))->toBeTrue()
            ->and($references->missing('clinical_locations', 'post', 'location', '8'))->toBeTrue();
        $references->hold(['id' => $set]);
    }

    $stale = ['wordpress_unresolved_references' => ['stale']];
    $record = static fn (string $set): array => ['set' => $set, 'field' => 'clinical_locations', 'wordpress_type' => 'location', 'order' => [['value' => 'a'], ['value' => '7'], ['value' => '07'], ['source' => carriedSource(8)]]];
    $nested = ['id' => 'page', 'page_builder' => [['id' => 'held0002', 'inner' => [['id' => 'held0001']]]]];

    expect(UnresolvedReferenceMarkers::stamp([...$nested, ...$stale]))->toBe([...$nested, 'wordpress_unresolved_references' => [$record('held0002'), $record('held0001')]])
        ->and(UnresolvedReferenceMarkers::stamp(['id' => 'page', ...$stale]))->toBe(['id' => 'page']);

    UnresolvedReferenceMarkers::clear();

    expect(UnresolvedReferenceMarkers::stamp([...$nested, ...$stale]))->toBe($nested);
});

it('cannot keep a reference without a WordPress id, or in a run that names no source site', function (?string $site, string $id, bool $kept): void {
    ProcessingContext::setSourceSite($site);

    expect((new UnresolvedReferenceCollector)->missing('clinical_locations', 'post', 'location', $id))->toBe($kept);
})->with([
    'a post id' => ['https://uamshealth.com', '8', true],
    'not an id' => ['https://uamshealth.com', 'main', false],
    'zero' => ['https://uamshealth.com', '0', false],
    'no source site' => [null, '8', false],
]);

it('forgets the held records at the end of the final pass', function (): void {
    ProcessingContext::setSourceSite('https://uamshealth.com');
    $references = new UnresolvedReferenceCollector;
    $references->missing('clinical_locations', 'post', 'location', '8');
    $references->hold(['id' => 'held0001']);

    (new DeferredProcessingCoordinator)->processFinal('default', new BufferedOutput);

    expect(UnresolvedReferenceMarkers::stamp(['id' => 'held0001']))->toBe(['id' => 'held0001']);
});

it('fills in an entry\'s relationship in the invocation after the one that imports the entry (#955)', function (): void {
    $conditions = CollectionFacade::make('clinical_conditions');
    $conditions->sites(['default']);
    $conditions->save();

    // Invocation 1 imports a condition that names an area of expertise not imported yet
    (new ConditionEntryCreator)->createEntries(
        'default',
        'clinical_conditions',
        carriedExport('condition', ['id' => 700, 'slug' => 'stones', 'title' => 'Stones', 'meta' => ['condition_expertise' => 'a:1:{i:0;i:518;}']]),
        carriedImporter(),
        new BufferedOutput,
        new MetadataMapper,
        new ContentProcessor
    );
    (new DeferredProcessingCoordinator)->processFinal('default', new BufferedOutput);
    $condition = carriedOnlyId('clinical_conditions');

    expect(carriedData($condition)['clinical_expertise'] ?? null)->toBeNull()
        ->and(carriedData($condition)['wordpress_unresolved_references'] ?? null)->toEqual([
            ['set' => null, 'field' => 'clinical_expertise', 'wordpress_type' => 'expertise', 'order' => [['source' => carriedSource(518)]]],
        ])
        // This run's link is reported once, by the pass that reports the run's links
        ->and(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_post'))->toBe([]);

    carriedEndProcess();

    // Invocation 2 imports the area of expertise
    (new ExpertiseEntryCreator)->createEntries(
        'default',
        'clinical_expertise',
        carriedExport('expertise', ['id' => 518, 'slug' => 'urology', 'title' => 'Urology']),
        carriedImporter(),
        new BufferedOutput,
        new MetadataMapper,
        new ContentProcessor
    );
    (new DeferredProcessingCoordinator)->processFinal('default', new BufferedOutput);

    expect(carriedData($condition)['clinical_expertise'] ?? null)->toBe([carriedOnlyId('clinical_expertise')])
        ->and(carriedData($condition))->not->toHaveKey('wordpress_unresolved_references');
});

it('keeps each open field on its entry, replacing the one it had and leaving the rest (#955)', function (): void {
    $block = ['set' => 'abc', 'field' => 'expertise', 'wordpress_type' => 'expertise', 'order' => [['source' => carriedSource(1)]]];
    $old = ['set' => null, 'field' => 'clinical_expertise', 'wordpress_type' => 'expertise', 'order' => [['source' => carriedSource(2)]]];
    $other = ['set' => null, 'field' => 'clinical_services', 'wordpress_type' => 'treatment', 'order' => [['source' => carriedSource(3)]]];
    carriedEntry('pages', 'holder', ['wordpress_source' => carriedSource(700), 'wordpress_unresolved_references' => [$block, $old, $other]]);
    ProcessingContext::setSourceSite('https://uamshealth.com');

    $link = ['source' => 'pages', 'site' => 'default', 'post_id' => '700', 'collection' => 'clinical_expertise', 'field' => 'clinical_expertise', 'slots' => [['entry' => 'found'], ['post' => '518'], ['post' => '0']]];

    CarriedReferences::keep([$link], 'default');

    expect(carriedData('holder')['wordpress_unresolved_references'])->toEqual([
        $block,
        $other,
        ['set' => null, 'field' => 'clinical_expertise', 'wordpress_type' => 'expertise', 'order' => [['value' => 'found'], ['source' => carriedSource(518)]]],
    ]);
});

it('keeps nothing it could not fill in later', function (string $site, string $collection, string $postId, string $slot, ?string $sourceSite): void {
    carriedEntry('pages', 'holder', ['wordpress_source' => carriedSource(700)]);

    if ($sourceSite !== null) {
        ProcessingContext::setSourceSite($sourceSite);
    }

    $slots = $slot === 'entry' ? [['entry' => 'found']] : [['post' => '518']];

    $saves = 0;
    Event::listen(EntrySaved::class, static function () use (&$saves): void {
        $saves++;
    });

    CarriedReferences::keep([
        ['source' => 'pages', 'site' => $site, 'post_id' => $postId, 'collection' => $collection, 'field' => 'clinical_expertise', 'slots' => $slots],
    ], 'default');

    expect(carriedData('holder'))->not->toHaveKey('wordpress_unresolved_references')
        ->and($saves)->toBe(0);
})->with([
    'no source site' => ['default', 'clinical_expertise', '700', 'post', null],
    'another site\'s link' => ['other', 'clinical_expertise', '700', 'post', 'https://uamshealth.com'],
    'a collection no WordPress type maps to' => ['default', 'organizations', '700', 'post', 'https://uamshealth.com'],
    'no post to wait for' => ['default', 'clinical_expertise', '700', 'entry', 'https://uamshealth.com'],
    'no entry for the post' => ['default', 'clinical_expertise', '999', 'post', 'https://uamshealth.com'],
]);

it('fills in a provider\'s link from the site of the run that imported it (#955)', function (): void {
    carriedEntry('people', 'dr-smith-55', ['wordpress_source' => carriedSource(55)]);
    ProcessingContext::setSourceSite('https://uamshealth.com');

    CarriedReferences::keep([
        ['source' => 'people', 'site' => 'other', 'post_id' => '55', 'collection' => 'clinical_locations', 'field' => 'clinical_locations', 'slots' => [['post' => '8']]],
    ], 'other');

    expect(array_column(UnresolvedReferenceMarkers::records(carriedData('dr-smith-55')['wordpress_unresolved_references'] ?? null), 'statamic_site'))->toBe(['other']);

    carriedEntry('clinical_locations', 'default-8', ['wordpress_source' => carriedSource(8)]);
    carriedEntry('clinical_locations', 'other-8', ['wordpress_source' => carriedSource(8)], 'other');

    CarriedReferences::resolve('other', new BufferedOutput);

    expect(carriedData('dr-smith-55')['clinical_locations'])->toBe(['other-8'])
        ->and(carriedData('dr-smith-55'))->not->toHaveKey('wordpress_unresolved_references');
});

it('tethers a Provider Spotlight to the featured provider filled in later (#955)', function (): void {
    carriedEntry('pages', 'spotlight', ['wordpress_unresolved_references' => [
        ['set' => null, 'field' => ClinicalResourceFieldMapper::FEATURED_PROVIDER, 'wordpress_type' => 'provider', 'order' => [['source' => carriedSource(55)]]],
    ]]);
    carriedEntry('people', 'dr-smith-55', ['wordpress_source' => carriedSource(55)]);

    CarriedReferences::resolve('default', new BufferedOutput);

    expect(carriedData('spotlight')[ClinicalResourceFieldMapper::PUBLISH_DEPENDENCY] ?? null)->toBe(['dr-smith-55']);
});

it('keeps a later link after ones it cannot keep (#955)', function (): void {
    carriedEntry('pages', 'holder', ['wordpress_source' => carriedSource(700)]);
    ProcessingContext::setSourceSite('https://uamshealth.com');
    $link = ['source' => 'pages', 'site' => 'default', 'post_id' => '700', 'collection' => 'clinical_expertise', 'field' => 'clinical_expertise', 'slots' => [['post' => '518']]];

    CarriedReferences::keep([
        [...$link, 'site' => 'other'],
        [...$link, 'slots' => [['entry' => 'found']]],
        $link,
    ], 'default');

    expect(array_column(UnresolvedReferenceMarkers::records(carriedData('holder')['wordpress_unresolved_references'] ?? null), 'field'))->toBe(['clinical_expertise'])
        ->and(ImportWarningManager::getWarnings('content', 'overwrite_refused'))->toBe([]);
});

it('reports an entry whose references the site refuses to have kept (#955)', function (): void {
    carriedEntry('pages', 'holder', ['wordpress_source' => carriedSource(700)]);
    ProcessingContext::setSourceSite('https://uamshealth.com');
    Event::listen(EntrySaving::class, static fn (): bool => false);

    CarriedReferences::keep([
        ['source' => 'pages', 'site' => 'default', 'post_id' => '700', 'collection' => 'clinical_expertise', 'field' => 'clinical_expertise', 'slots' => [['post' => '518']]],
    ], 'default');

    expect(array_column(ImportWarningManager::getWarnings('content', 'overwrite_refused'), 'entry_id'))->toBe(['holder'])
        ->and(carriedData('holder'))->not->toHaveKey('wordpress_unresolved_references');
});

it('takes up a default-site entry once for another site, resolving each record on its own site (#955)', function (): void {
    $record = static fn (string $field, int $id, array $site = []): array => ['set' => null, 'field' => $field, 'wordpress_type' => 'location', 'order' => [['source' => carriedSource($id)]], ...$site];
    carriedEntry('people', 'dr-smith-55', ['wordpress_unresolved_references' => [
        $record('first', 8, ['statamic_site' => 'other']),
        $record('second', 9, ['statamic_site' => 'other']),
        $record('own', 8),
    ]]);
    carriedEntry('clinical_locations', 'default-8', ['wordpress_source' => carriedSource(8)]);
    carriedEntry('clinical_locations', 'other-8', ['wordpress_source' => carriedSource(8)], 'other');

    expect(UnresolvedReferenceMarkers::carriedBy('other'))->toHaveCount(1);

    CarriedReferences::resolve('other', new BufferedOutput);

    expect(carriedData('dr-smith-55')['first'])->toBe(['other-8'])
        ->and(carriedData('dr-smith-55')['own'])->toBe(['default-8']);
});

it('leaves the publish tether alone until the featured provider is filled in (#955)', function (): void {
    carriedEntry('pages', 'spotlight', [
        ClinicalResourceFieldMapper::FEATURED_PROVIDER => ['typed-by-an-editor'],
        'wordpress_unresolved_references' => [
            ['set' => null, 'field' => ClinicalResourceFieldMapper::FEATURED_PROVIDER, 'wordpress_type' => 'provider', 'order' => [['source' => carriedSource(55)]]],
            ['set' => null, 'field' => 'clinical_locations', 'wordpress_type' => 'location', 'order' => [['source' => carriedSource(8)]]],
        ],
    ]);
    carriedEntry('clinical_locations', 'loc-8', ['wordpress_source' => carriedSource(8)]);

    CarriedReferences::resolve('default', new BufferedOutput);

    expect(carriedData('spotlight')['clinical_locations'])->toBe(['loc-8'])
        ->and(carriedData('spotlight'))->not->toHaveKey(ClinicalResourceFieldMapper::PUBLISH_DEPENDENCY);
});

it('resolves a revision id only for a reference from the site the run reads (#1068)', function (): void {
    carriedEntry('clinical_locations', 'loc-8', ['wordpress_source' => carriedSource(8)]);
    carriedEntry('clinical_locations', 'theirs-8', ['wordpress_source' => carriedSource(8, 'post', 'uamshealth.com/northwest')]);
    carriedEntry('pages', 'two', ['wordpress_unresolved_references' => [
        ['field' => 'clinical_locations', 'wordpress_type' => 'location', 'order' => [['source' => carriedSource(9)], ['source' => carriedSource(9, 'post', 'uamshealth.com/northwest')]]],
    ]]);
    ProcessingContext::setSourceSite('https://uamshealth.com/');
    RevisionParents::set(static fn (int $id): array => ['id' => $id, 'kind' => 'revision', 'post' => ['id' => 8, 'type' => 'location']]);

    CarriedReferences::resolve('default', new BufferedOutput);

    expect(carriedData('two')['clinical_locations'] ?? null)->toBe(['loc-8'])
        ->and(array_column(ImportWarningManager::getWarnings('content', 'find_a_doc_revision_resolved'), 'entry_id'))->toBe(['loc-8'])
        ->and(array_column(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_post'), 'post_id'))->toBe(['9']);
});

it('gives a provider the same links whatever order the entries that wait for it are stored in (#1238)', function (int $first, int $second, int $third): void {
    foreach (['clinical_services', 'clinical_conditions'] as $handle) {
        $collection = CollectionFacade::make($handle);
        $collection->sites(['default', 'other']);
        $collection->save();
    }

    // The entry ids are generated for a run, so they follow the order stored and not the WordPress ids
    foreach ([$first, $second, $third] as $position => $postId) {
        foreach (['clinical_services' => 'service', 'clinical_conditions' => 'condition'] as $handle => $name) {
            carriedEntry($handle, "{$position}-{$name}-{$postId}", [
                'wordpress_source' => carriedSource($postId),
                'wordpress_unresolved_references' => [
                    ['set' => null, 'field' => 'providers', 'wordpress_type' => 'provider', 'order' => [['source' => carriedSource(55)]]],
                ],
            ]);
        }
    }

    // The provider's own links are written by its import, in WordPress order
    carriedEntry('people', 'dr-smith-55', [
        'wordpress_source' => carriedSource(55),
        'treatments' => ['own-service-900', 'own-service-3'],
        'conditions' => ['own-condition-901', 'own-condition-4'],
    ]);

    // The host keeps the two sides in sync: a saved service or condition is added to the provider it names
    Event::listen(EntrySaved::class, static function (EntrySaved $event): void {
        $entry = $event->entry;

        if (! $entry instanceof Entry || $entry->get('providers') !== ['dr-smith-55']) {
            return;
        }

        $field = $entry->collectionHandle() === 'clinical_services' ? 'treatments' : 'conditions';

        $provider = EntryFacade::find('dr-smith-55');

        if ($provider instanceof Entry) {
            $links = $provider->get($field);
            $provider->set($field, [...(\is_array($links) ? $links : []), $entry->id()]);
            $provider->save();
        }
    });

    CarriedReferences::resolve('default', new BufferedOutput);

    // Leave out the part of each entry id that is generated for the run
    $links = static fn (string $field): array => array_map(
        static fn (mixed $id): string => \is_string($id) ? (string) preg_replace('/^\d+-/', '', $id) : '',
        array_values(Arr::wrap(carriedData('dr-smith-55')[$field] ?? null))
    );

    expect($links('treatments'))->toBe(['own-service-900', 'own-service-3', 'service-80', 'service-700', 'service-1000'])
        ->and($links('conditions'))->toBe(['own-condition-901', 'own-condition-4', 'condition-80', 'condition-700', 'condition-1000']);
})->with([
    'the highest post id first' => [1000, 700, 80],
    'the lowest post id first' => [80, 700, 1000],
    'neither' => [700, 1000, 80],
]);

it('orders the entries that wait by post id, source site, collection and slug, with unstamped ones last (#1238)', function (bool $reversed): void {
    $entries = [
        ['people', 'z-low-id', carriedSource(80, 'post', 'uamshealth.com/z'), 'default'],
        ['people', 'y-first-site', carriedSource(700, 'post', 'uamshealth.com/a'), 'default'],
        ['clinical_locations', 'x-first-collection', carriedSource(700, 'post', 'uamshealth.com/b'), 'other'],
        ['pages', 'v-first-slug', carriedSource(700, 'post', 'uamshealth.com/b'), 'default'],
        ['pages', 'w-second-slug', carriedSource(700, 'post', 'uamshealth.com/b'), 'other'],
        ['clinical_expertise', 'a-unstamped', null, 'other'],
    ];

    foreach ($reversed ? array_reverse($entries) : $entries as [$collection, $id, $source, $site]) {
        carriedEntry($collection, $id, [
            ...($source === null ? [] : ['wordpress_source' => $source]),
            'wordpress_unresolved_references' => [
                ['set' => null, 'field' => 'clinical_locations', 'wordpress_type' => 'location', 'order' => [['source' => carriedSource(8)]], 'statamic_site' => 'other'],
            ],
        ], $site);
    }

    $ids = array_map(static fn (Entry $entry): mixed => $entry->id(), UnresolvedReferenceMarkers::carriedBy('other'));

    expect($ids)->toBe(array_column($entries, 1));
})->with([
    'stored in that order' => [false],
    'stored in the reverse order' => [true],
]);

/**
 * The id of the entry the imported post 700 became.
 *
 * @param  string  $collection  The collection it was imported into
 */
function carriedHolder(string $collection): string
{
    $found = ProviderRelationshipMapper::hostEntries($collection, 'default', '700');

    if (\count($found) !== 1) {
        throw new RuntimeException("Post 700 is on no one entry of '{$collection}'.");
    }

    return $found[0];
}

/**
 * Import one post of a type and run the final pass, as one invocation of the command does.
 *
 * @param  string  $type  `provider` or `clinical-resource`
 * @param  array<string, string>  $meta  The post's meta
 */
function carriedImport(string $type, array $meta): void
{
    [$creator, $collection, $blueprint, $required] = $type === 'provider'
        ? [new ProviderEntryCreator, 'people', 'person', []]
        : [new ClinicalResourceEntryCreator, 'clinical_resources', 'article', ['clinical_resource_type' => 'text']];

    $made = BlueprintFacade::make($blueprint);
    $made->setNamespace("collections.{$collection}");
    $made->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]);
    $made->save();

    try {
        $creator->createEntries(
            'default',
            $collection,
            carriedExport($type, ['id' => 700, 'slug' => 'holder', 'title' => 'Holder', 'meta' => [...$required, ...$meta]]),
            carriedImporter(),
            new BufferedOutput,
            new MetadataMapper,
            new ContentProcessor
        );
        (new DeferredProcessingCoordinator)->processFinal('default', new BufferedOutput);
    } finally {
        $made->delete();
    }
}

/**
 * Answer the ids 20 and 21 as revisions of post 8, 30 as a deleted post, and any other as a post.
 *
 * @param  string  $type  The parent's post type
 * @param  list<int>  $read  Each id asked about, added to
 */
function carriedRevisions(string $type, array &$read): void
{
    RevisionParents::set(
        function (int $id) use ($type, &$read): array {
            $read[] = $id;

            return match ($id) {
                20, 21 => ['id' => $id, 'kind' => 'revision', 'post' => ['id' => 8, 'type' => $type]],
                30 => ['id' => $id, 'kind' => 'missing', 'post' => null],
                default => ['id' => $id, 'kind' => 'post', 'post' => ['id' => $id, 'type' => $type]],
            };
        },
        static fn (string $counted, array $ids): int => count(array_diff($ids, [20, 21, 30]))
    );
}

dataset('relationship holders', [
    'a provider' => ['provider', 'people', 'physician_locations', 'clinical_locations', 'location'],
    'a clinical resource' => ['clinical-resource', 'clinical_resources', 'clinical_resource_providers', 'clinical_providers', 'provider'],
]);

it('links a relationship that names only a revision in the import that writes the entry (#1247)', function (string $type, string $collection, string $key, string $field, string $target): void {
    $read = [];
    carriedRevisions($target, $read);
    carriedEntry($target === 'location' ? 'clinical_locations' : 'people', 'target-8', ['wordpress_source' => carriedSource(8)]);

    carriedImport($type, [$key => 'a:1:{i:0;i:20;}']);
    $data = carriedData(carriedHolder($collection));
    $resolved = ImportWarningManager::getWarnings('content', 'find_a_doc_revision_resolved');

    expect($data[$field] ?? null)->toBe(['target-8'])
        ->and($data)->not->toHaveKey('wordpress_unresolved_references')
        ->and($read)->toBe([20])
        ->and($resolved)->toHaveCount(1)
        ->and(\is_array($resolved[0] ?? null) ? $resolved[0]['page_url'] ?? null : null)->toBe($data['original_wordpress_url'] ?? 'no address')
        ->and(array_column(ImportWarningManager::getWarnings('content', str_replace('-', '_', $type).'_values_not_imported'), 'post_ids'))->toBe([]);
})->with('relationship holders');

it('links a post once when a relationship names it and one of its revisions (#1247)', function (string $type, string $collection, string $key, string $field, string $target): void {
    $read = [];
    carriedRevisions($target, $read);

    foreach ([7, 8, 9] as $id) {
        carriedEntry($target === 'location' ? 'clinical_locations' : 'people', "target-{$id}", ['wordpress_source' => carriedSource($id)]);
    }

    carriedImport($type, [$key => 'a:4:{i:0;i:7;i:1;i:8;i:2;i:20;i:3;i:9;}']);
    $data = carriedData(carriedHolder($collection));

    expect($data[$field] ?? null)->toBe(['target-7', 'target-8', 'target-9'])
        ->and($data)->not->toHaveKey('wordpress_unresolved_references');
})->with('relationship holders');

it('keeps and reports once what a relationship still waits for beside a revision, asking about each id once (#1247)', function (string $type, string $collection, string $key, string $field, string $target): void {
    $read = [];
    carriedRevisions($target, $read);
    $targets = $target === 'location' ? 'clinical_locations' : 'people';
    carriedEntry($targets, 'target-8', ['wordpress_source' => carriedSource(8)]);

    // A post not imported yet, a revision, and a deleted post
    carriedImport($type, [$key => 'a:3:{i:0;i:5;i:1;i:20;i:2;i:30;}']);
    $holder = carriedHolder($collection);
    $asked = $read;
    $left = ImportWarningManager::getWarnings('content', str_replace('-', '_', $type).'_values_not_imported');

    expect(carriedData($holder)[$field] ?? null)->toBe(['target-8'])
        ->and(carriedData($holder)['wordpress_unresolved_references'] ?? null)->toEqual([
            ['set' => null, 'field' => $field, 'wordpress_type' => $target, 'order' => [['source' => carriedSource(5)], ['value' => 'target-8'], ['source' => carriedSource(30)]]],
        ])
        ->and(array_column($left, 'post_ids'))->toBe([['5', '30']])
        ->and(array_column($left, 'links'))->toBe([2])
        ->and(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_post'))->toBe([])
        ->and($asked)->toBe(array_values(array_unique($asked)));

    carriedEndProcess();
    ProcessingContext::setSourceSite('https://uamshealth.com');
    carriedEntry($targets, 'target-5', ['wordpress_source' => carriedSource(5)]);
    (new DeferredProcessingCoordinator)->processFinal('default', new BufferedOutput);

    expect(carriedData($holder)[$field] ?? null)->toBe(['target-5', 'target-8']);
})->with('relationship holders');

/**
 * A provider's link to some posts, as the final pass receives it.
 *
 * @param  list<string>  $posts  The post ids
 * @param  string  $site  The Statamic site of the run
 * @return array{source: string, site: string, post_id: string, collection: string, field: string, slots: list<array{post: string}>} The link
 */
function carriedLink(array $posts, string $site = 'default'): array
{
    return ['source' => 'people', 'site' => $site, 'post_id' => '700', 'collection' => 'clinical_locations', 'field' => 'clinical_locations', 'slots' => array_map(static fn (string $post): array => ['post' => $post], $posts)];
}

it('says which posts it linked, on the site of the run, and leaves the page a report names as it was (#1247)', function (): void {
    ProcessingContext::setSourceSite('https://uamshealth.com');
    ProcessingContext::setWordPressPageLink('https://uamshealth.com/last-page/');
    $read = [];
    carriedRevisions('location', $read);
    carriedEntry('people', 'holder', ['wordpress_source' => carriedSource(700), 'original_wordpress_url' => 'https://uamshealth.com/provider/holder/']);
    carriedEntry('clinical_locations', 'default-8', ['wordpress_source' => carriedSource(8)]);
    carriedEntry('clinical_locations', 'other-8', ['wordpress_source' => carriedSource(8)], 'other');

    $linked = CarriedReferences::keep([carriedLink(['5', '20'], 'other')], 'other');
    $resolved = ImportWarningManager::getWarnings('content', 'find_a_doc_revision_resolved');

    expect($linked)->toBe([['source' => 'people', 'post_id' => '700', 'field' => 'clinical_locations', 'posts' => ['20']]])
        ->and(carriedData('holder')['clinical_locations'] ?? null)->toBe(['other-8'])
        ->and(carriedData('holder')['wordpress_unresolved_references'] ?? null)->toEqual([
            ['set' => null, 'field' => 'clinical_locations', 'wordpress_type' => 'location', 'order' => [['source' => carriedSource(5)], ['value' => 'other-8']], 'statamic_site' => 'other'],
        ])
        ->and(array_column($resolved, 'page_url'))->toBe(['https://uamshealth.com/provider/holder/'])
        ->and(ProcessingContext::getWordPressPageLink())->toBe('https://uamshealth.com/last-page/');
});

it('links nothing on an entry the site refuses to have saved (#1247)', function (): void {
    ProcessingContext::setSourceSite('https://uamshealth.com');
    $read = [];
    carriedRevisions('location', $read);
    carriedEntry('people', 'holder', ['wordpress_source' => carriedSource(700)]);
    carriedEntry('clinical_locations', 'target-8', ['wordpress_source' => carriedSource(8)]);
    Event::listen(EntrySaving::class, static fn (): bool => false);

    expect(CarriedReferences::keep([carriedLink(['20'])], 'default'))->toBe([])
        ->and(carriedData('holder'))->not->toHaveKey('clinical_locations')
        ->and(ImportWarningManager::getWarnings('content', 'overwrite_refused'))->toHaveCount(1);
});

it('checks the ids this run left open many at a time (#1247)', function (): void {
    ProcessingContext::setSourceSite('https://uamshealth.com');
    $read = [];
    $counted = [];
    RevisionParents::set(
        function (int $id) use (&$read): array {
            $read[] = $id;

            return ['id' => $id, 'kind' => 'post', 'post' => ['id' => $id, 'type' => 'location']];
        },
        function (string $type, array $ids) use (&$counted): int {
            $counted[] = [$type, $ids];

            return count($ids);
        }
    );
    carriedEntry('people', 'holder', ['wordpress_source' => carriedSource(700)]);
    $expertise = [...carriedLink(['5', '9']), 'collection' => 'clinical_expertise', 'field' => 'expertise'];

    CarriedReferences::keep([carriedLink(['5', '6', '7', '6']), $expertise], 'default');

    expect($read)->toBe([5])
        ->and($counted)->toBe([['location', [6, 7]], ['expertise', [9]]]);
});

it('moves a spotlight\'s publish tether with a featured provider named by a revision (#1247)', function (): void {
    ProcessingContext::setSourceSite('https://uamshealth.com');
    $read = [];
    carriedRevisions('provider', $read);
    carriedEntry('clinical_resources', 'holder', ['wordpress_source' => carriedSource(700)]);
    carriedEntry('people', 'dr-smith', ['wordpress_source' => carriedSource(8)]);

    CarriedReferences::keep([[...carriedLink(['20']), 'source' => 'clinical_resources', 'collection' => 'people', 'field' => ClinicalResourceFieldMapper::FEATURED_PROVIDER]], 'default');

    expect(carriedData('holder')[ClinicalResourceFieldMapper::FEATURED_PROVIDER] ?? null)->toBe(['dr-smith'])
        ->and(carriedData('holder')[ClinicalResourceFieldMapper::PUBLISH_DEPENDENCY] ?? null)->toBe(['dr-smith']);
});

it('goes on past an item that did not import to the ones that did (#1247)', function (): void {
    ProcessingContext::setSourceSite('https://uamshealth.com');
    $read = [];
    carriedRevisions('location', $read);
    carriedEntry('people', 'holder', ['wordpress_source' => carriedSource(700)]);
    carriedEntry('clinical_locations', 'target-8', ['wordpress_source' => carriedSource(8)]);

    $linked = CarriedReferences::keep([[...carriedLink(['20']), 'post_id' => '699'], carriedLink(['20'])], 'default');

    expect(array_column($linked, 'post_id'))->toBe(['700'])
        ->and(carriedData('holder')['clinical_locations'] ?? null)->toBe(['target-8']);
});

it('stores the records still open as a list when an earlier one is filled in (#1247)', function (): void {
    carriedEntry('clinical_locations', 'loc-8', ['wordpress_source' => carriedSource(8)]);
    $open = ['set' => null, 'field' => 'expertise', 'wordpress_type' => 'expertise', 'order' => [['source' => carriedSource(9)]]];
    carriedEntry('pages', 'holder', ['wordpress_unresolved_references' => [
        ['set' => null, 'field' => 'clinical_locations', 'wordpress_type' => 'location', 'order' => [['source' => carriedSource(8)]]],
        $open,
    ]]);

    CarriedReferences::resolve('default', new BufferedOutput);

    expect(carriedData('holder')['wordpress_unresolved_references'] ?? null)->toBe([$open]);
});
