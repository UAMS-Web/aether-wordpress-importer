<?php

declare(strict_types=1);

use Statamic\Entries\Entry;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ClinicalResourceEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

/**
 * Imports Find-a-Doc clinical resources into `clinical_resources` through the production creator (wordpress-importer#5).
 *
 * The posts start from the captured migration API fixture (`posts/clinical-resource.json`)
 * and go through the WXR materializer, as an API-sourced run does. Bard conversion is
 * stubbed by `ResourceBodyConverter`, since `ContentProcessor` needs the host app.
 *
 * Base class: `StatamicTestCase` (`tests/Integration`). A real collection and
 * blueprints are reachable under Testbench, so this runs in the standalone gate.
 *
 * @command  php vendor/bin/pest tests/Integration/ClinicalResourceImportTest.php
 */
uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * The blueprints the test collection carries; `another` sorts first, so an entry saved
 * without naming its blueprint lands on it.
 *
 * @var list<string>
 */
const RESOURCE_BLUEPRINTS = ['another', 'article', 'document', 'infographic', 'video'];

beforeEach(function (): void {
    config(['statamic.search.indexes' => []]);

    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
    ]);

    $collection = CollectionFacade::make('clinical_resources');
    $collection->sites(['default']);
    $collection->save();

    foreach (RESOURCE_BLUEPRINTS as $handle) {
        $blueprint = BlueprintFacade::make($handle);
        $blueprint->setNamespace('collections.clinical_resources');
        $blueprint->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]);
        $blueprint->save();
    }

    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    LinkProcessor::clearDeferredData();
    BaseEntryCreator::clearTaxonomyCaches();
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearXmlPath();
    ProcessingContext::clearWordPressPageLink();

    foreach (RESOURCE_BLUEPRINTS as $handle) {
        $blueprint = BlueprintFacade::find('collections.clinical_resources.'.$handle);

        if ($blueprint instanceof Blueprint) {
            $blueprint->delete();
        }
    }
});

/**
 * Run the clinical resource creator over a materialized export.
 *
 * @param  list<array<string, mixed>>  $posts  The resource records
 * @param  string  $behavior  The entry overwrite behavior
 * @return array{output: string, converted: list<string>} The console output and the HTML handed to the converter
 */
function resourceImportRun(array $posts, string $behavior = 'Overwrite matching files'): array
{
    $parser = new XmlParser;
    $parser->parse(MigrationApiFixtures::wxr(['clinical-resource' => $posts]));

    $converter = ResourceBodyConverter::make();
    $output = new BufferedOutput;
    $creator = new ClinicalResourceEntryCreator;
    $creator->setEntryOverwriteBehavior($behavior);
    $creator->createEntries('default', 'clinical_resources', $parser, new AssetImporter, $output, new MetadataMapper, $converter);

    return ['output' => $output->fetch(), 'converted' => $converter->converted];
}

/**
 * A clinical resource record with the given meta, one value per key.
 *
 * @param  int  $id  The WordPress post id
 * @param  string  $slug  The slug
 * @param  array<string, string>  $meta  The meta
 * @param  array<string, mixed>  $overrides  Other members to replace
 * @return array<string, mixed> The record
 */
function resourcePost(int $id, string $slug, array $meta, array $overrides = []): array
{
    return MigrationApiFixtures::post('clinical-resource', [
        'id' => $id,
        'slug' => $slug,
        'title' => ucwords(str_replace('-', ' ', $slug)),
        'content' => '',
        'excerpt' => '',
        'meta' => array_map(static fn (string $value): array => [$value], $meta),
        ...$overrides,
    ]);
}

/**
 * The `clinical_resources` entries whose slug starts with the given slug.
 *
 * @param  string  $slug  The slug
 * @return list<Entry> The entries
 */
function resourceEntries(string $slug): array
{
    $matches = [];

    foreach (EntryFacade::all() as $entry) {
        if ($entry instanceof Entry && $entry->collectionHandle() === 'clinical_resources' && is_string($entry->slug()) && str_starts_with($entry->slug(), $slug)) {
            $matches[] = $entry;
        }
    }

    return $matches;
}

/**
 * The one `clinical_resources` entry whose slug starts with the given slug.
 *
 * @param  string  $slug  The slug
 * @return Entry The entry
 */
function resourceEntry(string $slug): Entry
{
    $matches = resourceEntries($slug);

    expect($matches)->toHaveCount(1);

    $entry = $matches[0] ?? null;

    if (! $entry instanceof Entry) {
        throw new RuntimeException("No clinical_resources entry for '{$slug}'.");
    }

    return $entry;
}

/**
 * The handle of an entry's blueprint.
 *
 * @param  Entry  $entry  The entry
 * @return ?string The handle
 */
function resourceBlueprint(Entry $entry): ?string
{
    $blueprint = $entry->blueprint();

    return $blueprint instanceof Blueprint ? $blueprint->handle() : null;
}

it('imports each resource on the blueprint its type names, publishing only the published one', function (): void {
    resourceImportRun([
        resourcePost(401, 'an-article', ['clinical_resource_type' => 'text']),
        resourcePost(402, 'an-infographic', ['clinical_resource_type' => 'infographic']),
        resourcePost(403, 'a-video', ['clinical_resource_type' => 'video']),
        resourcePost(404, 'a-document', ['clinical_resource_type' => 'doc'], ['status' => 'draft']),
    ]);

    expect(resourceBlueprint(resourceEntry('an-article')))->toBe('article')
        ->and(resourceBlueprint(resourceEntry('an-infographic')))->toBe('infographic')
        ->and(resourceBlueprint(resourceEntry('a-video')))->toBe('video')
        ->and(resourceBlueprint(resourceEntry('a-document')))->toBe('document')
        ->and(resourceEntry('an-article')->published())->toBeTrue()
        ->and(resourceEntry('an-article')->id())->toBeString()->toContain('-401-')
        ->and(resourceEntry('a-document')->published())->toBeFalse();
});

it('maps the values and converts each rich-text value to Bard', function (): void {
    $embed = '<div class="nci"><script src="https://www.cancer.gov/x.js"></script></div>';

    $run = resourceImportRun([
        resourcePost(405, 'syndicated', [
            'clinical_resource_type' => 'text',
            'clinical_resource_excerpt' => 'About it.',
            'clinical_resource_syndicated' => '1',
            'clinical_resource_text_nci_query' => '1',
            'clinical_resource_nci_embed' => $embed,
            'clinical_resource_syndication_url' => 'https://www.cancer.gov/a',
            'clinical_resource_text' => '<p>Body.</p>',
        ]),
        resourcePost(406, 'described', [
            'clinical_resource_type' => 'infographic',
            'clinical_resource_infographic_descr' => '<p>Describes.</p>',
            'clinical_resource_infographic_transcript' => '<p>Transcript.</p>',
        ]),
    ]);

    $article = resourceEntry('syndicated');
    $infographic = resourceEntry('described');

    expect($article->get('excerpt'))->toBe('About it.')
        ->and($article->get('syndication_query'))->toBeTrue()
        ->and($article->get('syndication_source'))->toBe('nci')
        ->and($article->get('nci_embed'))->toBe($embed)
        ->and($article->get('syndication_url'))->toBe('https://www.cancer.gov/a')
        ->and($article->get('article'))->toBe(ResourceBodyConverter::bard('<p>Body.</p>'))
        ->and($infographic->get('infographic_description'))->toBe(ResourceBodyConverter::bard('<p>Describes.</p>'))
        ->and($infographic->get('infographic_transcript'))->toBe(ResourceBodyConverter::bard('<p>Transcript.</p>'))
        ->and($run['converted'])->toBe(['<p>Body.</p>', '<p>Describes.</p>', '<p>Transcript.</p>'])
        ->and(ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported'))->toBe([]);
});

it('leaves out a resource whose type has no blueprint, and reports it by name', function (): void {
    $run = resourceImportRun([
        resourcePost(407, 'spotlight', ['clinical_resource_type' => 'provider_spotlight']),
        resourcePost(408, 'kept', ['clinical_resource_type' => 'text']),
    ]);

    $warnings = ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported');

    expect(resourceEntries('spotlight'))->toBe([])
        ->and(resourceEntries('kept'))->toHaveCount(1)
        ->and(array_column($warnings, 'detail'))->toBe(["clinical_resource_type: 'provider_spotlight' has no field map, so no blueprint applies"])
        ->and(array_column($warnings, 'post_id'))->toBe(['407'])
        ->and(array_column($warnings, 'title'))->toBe(['Spotlight'])
        ->and($run['output'])->toContain("Clinical resource 407 'Spotlight': clinical_resource_type: 'provider_spotlight' has no field map, so no blueprint applies; the resource is not imported.");
});

it('reports each value left out and each value to check, naming the resource', function (): void {
    resourceImportRun([resourcePost(409, 'a-video-to-check', [
        'clinical_resource_type' => 'video',
        'clinical_resource_video' => 'https://youtu.be/abc',
        'clinical_resource_excerpt' => str_repeat('a', 161),
    ])]);

    $missing = ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported');
    $check = ImportWarningManager::getWarnings('content', 'clinical_resource_values_to_check');

    expect(array_column($missing, 'detail'))->toBe(['clinical_resource_video: no importer for the video URL yet'])
        ->and(array_column($missing, 'post_id'))->toBe(['409'])
        ->and(array_column($check, 'detail'))->toBe(['excerpt: longer than 160 characters (161)']);
});

it('writes no field for a rich-text value the converter finds empty', function (): void {
    $run = resourceImportRun([resourcePost(410, 'empty-body', [
        'clinical_resource_type' => 'doc',
        'clinical_resource_document_descr' => '<p></p>',
    ])]);

    expect(resourceEntry('empty-body')->get('documents_description'))->toBeNull()
        ->and($run['converted'])->toBe([]);
});

it('leaves a saved resource alone under "Skip matching files"', function (): void {
    resourceImportRun([resourcePost(411, 'kept-once', ['clinical_resource_type' => 'text', 'clinical_resource_excerpt' => 'First.'])]);

    $run = resourceImportRun([resourcePost(411, 'kept-once', ['clinical_resource_type' => 'text', 'clinical_resource_excerpt' => 'Second.'])], 'Skip matching files');

    expect(resourceEntry('kept-once')->get('excerpt'))->toBe('First.')
        ->and($run['output'])->toContain('as it already exists');
});

/**
 * A converter that records each HTML value it is given and returns a Bard body naming it.
 */
final class ResourceBodyConverter extends ContentProcessor
{
    /**
     * The HTML each call was made with, in order.
     *
     * @var list<string>
     */
    public array $converted = [];

    /**
     * Build the converter without `ContentProcessor`'s constructor, which needs the host app.
     *
     * @return self The converter
     */
    public static function make(): self
    {
        return new ReflectionClass(self::class)->newInstanceWithoutConstructor();
    }

    /**
     * The Bard body the converter returns for the given HTML.
     *
     * @param  string  $html  The HTML
     * @return list<array<string, mixed>> The body
     */
    public static function bard(string $html): array
    {
        return [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $html]]]];
    }

    /**
     * Record the HTML and return a body naming it.
     *
     * @param  string  $content  The HTML
     * @param  string  $site  The site handle
     * @param  AssetImporter  $assetImporter  The asset importer
     * @param  OutputInterface  $output  Console output
     * @param  XmlParser  $xmlParser  The parser
     * @param  string  $pageTitle  The resource title
     * @param  string  $pageId  The WordPress post id
     * @param  string  $pageLink  The resource URL
     * @param  array<int|string, mixed>  $attachments  Attachment elements
     * @param  array<int|string, mixed>  $terms  Term elements
     * @param  array<int|string, mixed>  $items  Items
     * @param  array<int|string, mixed>  $data  The entry data so far
     * @param  string  $collectionHandle  The collection handle
     * @param  ?string  $pageSlug  The entry slug
     * @param  ?string  $statamicEntryId  The entry id
     * @return array{content: mixed, page_builder: array<int|string, mixed>} The body
     */
    public function process(
        string $content,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output,
        XmlParser $xmlParser,
        string $pageTitle = '',
        string $pageId = '',
        string $pageLink = '',
        array $attachments = [],
        array $terms = [],
        array $items = [],
        array $data = [],
        string $collectionHandle = '',
        ?string $pageSlug = null,
        ?string $statamicEntryId = null
    ): array {
        $this->converted[] = $content;

        return ['content' => self::bard($content), 'page_builder' => []];
    }
}
