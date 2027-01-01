<?php

declare(strict_types=1);

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaved;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Blink;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\ClinicalResources\ClinicalResourceFieldMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\DeferredClinicalResourceLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\UnresolvedFindADocLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ClinicalResourceEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\VideoIframes;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressTime;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\SlugsByPostId;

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
const RESOURCE_BLUEPRINTS = ['another', 'article', 'document', 'infographic', 'provider_spotlight', 'video'];

beforeEach(function (): void {
    UnresolvedFindADocLinks::clear();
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
    UnresolvedFindADocLinks::clear();
    DeferredClinicalResourceLinks::clear();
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

it('gives a slug-less draft a slug a published clinical-resource of the same title does not hold (#894)', function (): void {
    // The draft comes first, so only the slugs read from the export can move it
    $posts = [
        MigrationApiFixtures::post('clinical-resource', ['id' => 9001, 'slug' => '', 'title' => 'Shoulder Arthritis', 'status' => 'draft', 'content' => '', 'excerpt' => '', 'meta' => ['clinical_resource_type' => ['text']]]),
        MigrationApiFixtures::post('clinical-resource', ['id' => 9002, 'slug' => 'shoulder-arthritis', 'title' => 'Shoulder Arthritis', 'status' => 'publish', 'content' => '', 'excerpt' => '', 'meta' => ['clinical_resource_type' => ['text']]]),
    ];

    resourceImportRun($posts);
    $first = SlugsByPostId::in('clinical_resources');

    // A second run finds both entries again rather than adding copies
    resourceImportRun($posts);

    expect(SlugsByPostId::in('clinical_resources'))->toBe($first)
        ->and($first)->toBe([9001 => 'shoulder-arthritis-9001', 9002 => 'shoulder-arthritis']);
});

it('tells two slug-less drafts of one title apart (#894)', function (): void {
    resourceImportRun([
        resourcePost(9003, '', ['clinical_resource_type' => 'text'], ['title' => 'Stroke and Seniors PSA', 'status' => 'draft']),
        resourcePost(9004, '', ['clinical_resource_type' => 'text'], ['title' => 'Stroke and Seniors PSA', 'status' => 'draft']),
    ]);

    expect(SlugsByPostId::in('clinical_resources'))->toBe([9003 => 'stroke-and-seniors-psa', 9004 => 'stroke-and-seniors-psa-9004']);
});

/**
 * Run the clinical resource creator over a materialized export.
 *
 * @param  list<array<string, mixed>>  $posts  The resource records
 * @param  string  $behavior  The entry overwrite behavior
 * @param  list<array<string, mixed>>  $attachments  The attachment records
 * @return array{output: string, converted: list<string>, pageData: array<int|string, mixed>} The console output, the HTML handed to the converter and the page data
 */
function resourceImportRun(array $posts, string $behavior = 'Overwrite matching files', array $attachments = []): array
{
    $parser = new XmlParser;
    $parser->parse(MigrationApiFixtures::wxr(['clinical-resource' => $posts, 'attachment' => $attachments]));

    $converter = ResourceBodyConverter::make();
    $output = new BufferedOutput;
    $creator = new ClinicalResourceEntryCreator;
    $creator->setEntryOverwriteBehavior($behavior);

    $pageData = $creator->createEntries('default', 'clinical_resources', $parser, new AssetImporter, $output, new MetadataMapper, $converter);

    return ['output' => $output->fetch(), 'converted' => $converter->converted, 'pageData' => $pageData];
}

/**
 * An attachment record whose file is at the given URL.
 *
 * @param  int  $id  The attachment id
 * @param  string  $url  The file's URL
 * @return array<string, mixed> The record
 */
function resourceAttachment(int $id, string $url): array
{
    return MigrationApiFixtures::post('attachment', ['id' => $id, 'slug' => "file-{$id}", 'attachment' => ['url' => $url]]);
}

/**
 * The title of each page in the creator's page data, by post id.
 *
 * @param  array<int|string, mixed>  $pageData  The page data
 * @return array<int|string, mixed> The titles
 */
function resourcePageTitles(array $pageData): array
{
    return array_map(static fn (mixed $page): mixed => \is_array($page) ? $page['title'] ?? null : null, $pageData);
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
 * The data of the one `clinical_resources` entry whose slug starts with the given slug.
 *
 * @param  string  $slug  The slug
 * @return array<array-key, mixed> The entry data, null values included
 */
function resourceData(string $slug): array
{
    $data = resourceEntry($slug)->data();
    \assert($data instanceof Collection);

    return $data->all();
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
        resourcePost(407, 'a-podcast', ['clinical_resource_type' => 'audio']),
        resourcePost(408, 'kept', ['clinical_resource_type' => 'text']),
    ]);

    $warnings = ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported');

    expect(resourceEntries('a-podcast'))->toBe([])
        ->and(resourceEntries('kept'))->toHaveCount(1)
        ->and(array_column($warnings, 'detail'))->toBe(["clinical_resource_type: 'audio' has no field map, so no blueprint applies"])
        ->and(array_column($warnings, 'post_id'))->toBe(['407'])
        ->and(array_column($warnings, 'title'))->toBe(['A Podcast'])
        ->and($run['output'])->toContain("Clinical resource 407 'A Podcast': clinical_resource_type: 'audio' has no field map, so no blueprint applies; the resource is not imported.");
});

it('reports each value left out and each value to check, naming the resource', function (): void {
    $run = resourceImportRun([resourcePost(409, 'a-video-to-check', [
        'clinical_resource_type' => 'video',
        'clinical_resource_video' => 'https://vimeo.com/event/123',
        'clinical_resource_excerpt' => str_repeat('a', 161),
    ])]);

    $missing = ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported');
    $check = ImportWarningManager::getWarnings('content', 'clinical_resource_values_to_check');

    expect(array_column($missing, 'detail'))->toBe(["clinical_resource_video: 'https://vimeo.com/event/123' is not a YouTube, Vimeo or Box video URL a segment accepts"])
        ->and(array_column($missing, 'post_id'))->toBe(['409'])
        ->and(array_column($check, 'detail'))->toBe(['excerpt: longer than 160 characters (161)'])
        ->and($run['output'])->toContain("Clinical resource 409 'A Video To Check': excerpt: longer than 160 characters (161).");
});

it('writes no field for a rich-text value the converter finds empty', function (): void {
    $run = resourceImportRun([resourcePost(410, 'empty-body', [
        'clinical_resource_type' => 'doc',
        'clinical_resource_document_descr' => '<p></p>',
    ])]);

    expect(resourceEntry('empty-body')->get('documents_description'))->toBeNull()
        ->and($run['converted'])->toBe([]);
});

it('leaves a saved resource alone under "Skip matching files", keeping it in the page data', function (): void {
    $link = 'https://example.test/clinical-resource/kept-once/';
    resourceImportRun([resourcePost(411, 'kept-once', ['clinical_resource_type' => 'text', 'clinical_resource_excerpt' => 'First.'], ['link' => $link])]);

    LinkProcessor::clearDeferredData();
    $run = resourceImportRun([resourcePost(411, 'kept-once', ['clinical_resource_type' => 'text', 'clinical_resource_excerpt' => 'Second.'], ['link' => $link])], 'Skip matching files');

    expect(resourceEntry('kept-once')->get('excerpt'))->toBe('First.')
        ->and($run['output'])->toContain('as it already exists')
        ->and($run['output'])->not->toContain("Processing clinical resource 'kept-once")
        ->and(resourcePageTitles($run['pageData']))->toBe([411 => 'Kept Once'])
        ->and(new ReflectionProperty(LinkProcessor::class, 'urlToPostIdMap')->getValue())->toMatchArray([$link => '411']);
});

it('imports a resource under "Skip matching files" when none exists yet', function (): void {
    $run = resourceImportRun([resourcePost(412, 'new-one', ['clinical_resource_type' => 'text', 'clinical_resource_excerpt' => 'New.'])], 'Skip matching files');

    expect(resourceEntry('new-one')->get('excerpt'))->toBe('New.')
        ->and($run['output'])->toContain("Processing clinical resource 'new-one")
        ->and($run['output'])->not->toContain('already exists');
});

it('imports a saved resource again under "Overwrite matching files"', function (): void {
    resourceImportRun([resourcePost(413, 'again', ['clinical_resource_type' => 'text', 'clinical_resource_excerpt' => 'First.'])]);

    $run = resourceImportRun([resourcePost(413, 'again', ['clinical_resource_type' => 'text', 'clinical_resource_excerpt' => 'Second.'])]);

    // Only the skip path leaves out the processing line, so its presence shows the second run was not skipped
    expect($run['output'])->toContain("Processing clinical resource 'again")
        ->and($run['output'])->not->toContain('already exists');
});

it('registers each resource URL and page link, records its page data and redirect values, and titles an untitled one', function (): void {
    $titled = resourcePost(414, 'sleep-guide', ['clinical_resource_type' => 'text'], ['title' => 'Sleep Guide', 'link' => 'https://example.test/clinical-resource/sleep-guide/', 'date_modified' => '2025-06-07 08:09:10', 'date_modified_gmt' => '2025-06-07 08:09:10']);
    $untitled = resourcePost(415, 'untitled-one', ['clinical_resource_type' => 'text'], ['title' => '', 'link' => 'https://example.test/clinical-resource/untitled-one/']);

    $run = resourceImportRun([$titled, $untitled]);
    $guide = resourceEntry('sleep-guide');

    expect(resourcePageTitles($run['pageData']))->toBe([414 => 'Sleep Guide', 415 => 'Untitled Clinical resource'])
        ->and(new ReflectionProperty(LinkProcessor::class, 'urlToPostIdMap')->getValue())->toMatchArray([
            'https://example.test/clinical-resource/sleep-guide/' => '414',
            'https://example.test/clinical-resource/untitled-one/' => '415',
        ])
        ->and(ProcessingContext::getWordPressPageLink())->toBe('https://example.test/clinical-resource/untitled-one/')
        ->and($guide->get('title'))->toBe('Sleep Guide')
        ->and($guide->get('original_wordpress_url'))->toBe('https://example.test/clinical-resource/sleep-guide/')
        ->and($guide->get('wordpress_post_id'))->toBeNull()
        ->and($guide->get('wordpress_author_login'))->toBe('example-author-1')
        ->and($guide->get('wordpress_source'))->toBe(['site' => 'example.test', 'id' => 414, 'type' => 'post'])
        ->and($guide->get('updated_at'))->toBe(WordPressTime::fromLocal('2025-06-07 08:09:10')->getTimestamp());
});

it('carries no ShowPeople shortcodes, categories or tags', function (): void {
    $creator = new ClinicalResourceEntryCreator;

    expect($creator->hasShowPeople())->toBeFalse()
        ->and($creator->getPostCategories())->toBe([])
        ->and($creator->getPostTags())->toBe([]);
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
     * The set the converter makes of an image.
     *
     * @var list<array<string, mixed>>
     */
    public const array IMAGE = [['type' => 'set', 'attrs' => ['id' => 'x', 'values' => ['type' => 'image', 'image' => 'photo.jpg', 'align' => 'aligncenter']]]];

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

        // As the real converter names an iframe that gave no set
        VideoIframes::report($content, []);

        // An image becomes a set, as the real converter makes it
        $image = str_contains($content, '<img') ? self::IMAGE : [];

        return ['content' => [...$image, ...self::bard($content)], 'page_builder' => []];
    }
}

it('keeps in an article the sets its field declares, and names each one it leaves out (#1342)', function (?array $sets, bool $image, bool $table): void {
    $blueprint = BlueprintFacade::find('collections.clinical_resources.article');

    if (! $blueprint instanceof Blueprint) {
        throw new RuntimeException('The article blueprint is missing.');
    }

    $blueprint->setContents(['fields' => [['handle' => 'article', 'field' => ['type' => 'bard', ...($sets === null ? [] : ['sets' => $sets])]]]]);
    $blueprint->save();

    $html = '<img src="photo.jpg"><table><tr><td>Cell</td></tr></table>';
    $run = resourceImportRun([resourcePost(640, 'illustrated', ['clinical_resource_type' => 'text', 'clinical_resource_text' => $html])]);
    $details = static fn (string $type): array => array_column(ImportWarningManager::getWarnings('content', "clinical_resource_values_{$type}"), 'detail');
    $converted = $table ? $html : "<img src=\"photo.jpg\">\n\n<p>Cell</p>\n\n";

    expect($run['converted'])->toBe([$converted])
        ->and(resourceEntry('illustrated')->get('article'))->toBe([...($image ? ResourceBodyConverter::IMAGE : []), ...ResourceBodyConverter::bard($converted)])
        ->and($details('not_imported'))->toBe($image ? [] : ["article: the image 'photo.jpg', which the field cannot hold (page: https://example.test/example-clinical-resource-1/)"])
        ->and($details('to_check'))->toBe($table ? [] : ['article: a table is kept as text, one paragraph per cell (page: https://example.test/example-clinical-resource-1/)']);
})->with([
    'no sets' => [null, false, false],
    'an image set' => [['media' => ['sets' => ['image' => ['fields' => []]]]], true, false],
    'an image and a table set' => [['media' => ['sets' => ['image' => ['fields' => []], 'table' => ['fields' => []]]]], true, true],
]);

it('converts an article for a field that takes a video, or for one that takes none (#1371)', function (array $sets, string $reason): void {
    $blueprint = BlueprintFacade::find('collections.clinical_resources.article');

    if (! $blueprint instanceof Blueprint) {
        throw new RuntimeException('The article blueprint is missing.');
    }

    $blueprint->setContents(['fields' => [['handle' => 'article', 'field' => ['type' => 'bard', 'sets' => ['media' => ['sets' => $sets]]]]]]);
    $blueprint->save();

    resourceImportRun([resourcePost(641, 'filmed', ['clinical_resource_type' => 'text', 'clinical_resource_text' => '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>'])]);

    expect(array_column(ImportWarningManager::getWarnings('content', VideoIframes::WARNING_TYPE), 'reason'))->toBe([$reason]);
})->with([
    'no video set' => [['image' => ['fields' => []]], 'The field takes no video.'],
    'a YouTube set' => [['youtube' => ['fields' => []]], 'The video is in markup that takes no video.'],
    'a Vimeo set' => [['vimeo' => ['fields' => []]], 'The video is in markup that takes no video.'],
]);

it('links each related post to the entry it was imported as, and reports a post with no entry', function (): void {
    // One imported target per relationship's collection, carrying its WordPress post id
    $targets = ['people' => 4101, 'clinical_locations' => 4102, 'clinical_expertise' => 4103, 'clinical_conditions' => 4104, 'clinical_services' => 4105, 'clinical_resources' => 4106];

    foreach ($targets as $handle => $postId) {
        if ($handle !== 'clinical_resources') {
            $collection = CollectionFacade::make($handle);
            $collection->sites(['default']);
            $collection->save();
        }

        $entry = EntryFacade::make();

        if (! $entry instanceof Entry) {
            throw new RuntimeException('Entry::make() did not return a concrete entry.');
        }

        $entry->id("{$handle}-target");
        $entry->collection($handle);
        $entry->locale('default');
        $entry->slug("{$handle}-target");
        $entry->data(['title' => $handle, 'wordpress_source' => ['site' => 'uamshealth.com', 'id' => $postId, 'type' => 'post']]);
        $entry->save();
    }

    resourceImportRun([resourcePost(420, 'asthma-guide', [
        'clinical_resource_type' => 'text',
        'clinical_resource_providers' => serialize(['4101', '4999']),
        'clinical_resource_locations' => serialize([4102]),
        'clinical_resource_aoe' => '4103',
        'clinical_resource_conditions' => serialize(['4104']),
        'clinical_resource_treatments' => serialize(['4105', '4105']),
        'clinical_resource_related' => serialize(['4106']),
    ])]);

    // The post with no entry is reported by the final pass, not when the resource is saved
    $before = ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported');
    DeferredClinicalResourceLinks::resolve('default', new BufferedOutput);
    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);

    $entry = resourceEntry('asthma-guide');
    $missing = ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported');

    expect($entry->get('clinical_providers'))->toBe(['people-target'])
        ->and($entry->has('publish_depends_on'))->toBeFalse()
        ->and($entry->get('clinical_locations'))->toBe(['clinical_locations-target'])
        ->and($entry->get('clinical_expertise'))->toBe(['clinical_expertise-target'])
        ->and($entry->get('clinical_conditions'))->toBe(['clinical_conditions-target'])
        ->and($entry->get('clinical_services'))->toBe(['clinical_services-target'])
        ->and($entry->get('clinical_resources'))->toBe(['clinical_resources-target'])
        ->and(array_column($missing, 'detail'))->toBe(['clinical_resource_providers: 1 link to posts that are not people posts in this run'])
        ->and(array_column($missing, 'post_ids'))->toBe([['4999']])
        ->and($before)->toBe([]);
});

/**
 * Save an entry carrying a WordPress post id, as another post type's import would.
 *
 * @param  string  $collection  The collection, made when it does not exist
 * @param  int  $postId  The WordPress post id
 * @param  string  $id  The entry id
 */
function resourceTarget(string $collection, int $postId, string $id): void
{
    if (CollectionFacade::find($collection) === null) {
        $made = CollectionFacade::make($collection);
        $made->sites(['default']);
        $made->save();
    }

    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->id($id);
    $entry->collection($collection);
    $entry->locale('default');
    $entry->slug($id);
    $entry->data(['title' => $id, 'wordpress_source' => ['site' => 'uamshealth.com', 'id' => $postId, 'type' => 'post']]);
    $entry->save();
}

it('links a resource to a related resource imported after it in the same run, reporting nothing (#795)', function (): void {
    resourceImportRun([
        resourcePost(430, 'first-guide', ['clinical_resource_type' => 'text', 'clinical_resource_related' => serialize(['431'])]),
        resourcePost(431, 'second-guide', ['clinical_resource_type' => 'text']),
    ]);

    $before = resourceEntry('first-guide')->get('clinical_resources');
    // Another site's resource waits for its own pass, so it is not part of this one's total
    $waiting = DeferredClinicalResourceLinks::all()[0];
    DeferredClinicalResourceLinks::defer($waiting['collection'], $waiting['entry_id'], 'other', '999', 'Elsewhere', $waiting['label'], $waiting['pending'], $waiting['mapper']);
    $output = new BufferedOutput;
    $saved = resourceSavesDuring(static fn () => DeferredClinicalResourceLinks::resolve('default', $output));
    $second = resourceEntry('second-guide')->id();
    $printed = $output->fetch();

    expect($before)->toBeNull()
        ->and($saved)->toBe([[resourceEntry('first-guide')->id(), [$second]]])
        ->and(resourceEntry('first-guide')->get('clinical_resources'))->toBe([$second])
        ->and(ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported'))->toBe([])
        ->and($printed)->toContain('Deferred clinical resource links: 1 of 1 entries done.')
        ->and($printed)->toContain("Linked Clinical resource 430 'First Guide' to entries imported after it.")
        ->and(array_column(DeferredClinicalResourceLinks::all(), 'site'))->toBe(['other']);
});

it('reports a link to a post the run read but never imported once, at the end, naming the resource and the post (#795, #816)', function (): void {
    resourceImportRun([resourcePost(432, 'lonely-guide', ['clinical_resource_type' => 'text', 'clinical_resource_locations' => serialize(['4777'])])]);

    // The run read location 4777, and it did not import
    UnresolvedFindADocLinks::recordPost('clinical_locations', 'default', '4777');
    $output = new BufferedOutput;
    DeferredClinicalResourceLinks::resolve('default', $output);
    UnresolvedFindADocLinks::resolve('default', $output);

    expect(ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported'))->toBe([[
        'site' => 'default',
        'post_id' => '432',
        'title' => 'Lonely Guide',
        'detail' => 'clinical_resource_locations: post 4777 has no clinical_locations entry',
    ]])
        ->and($output->fetch())->toContain("Clinical resource 432 'Lonely Guide': clinical_resource_locations: post 4777 has no clinical_locations entry; not imported.")
        ->and(resourceData('lonely-guide'))->toHaveKey('clinical_locations')->and(resourceData('lonely-guide')['clinical_locations'])->toBeNull();
});

it('finishes a mixed field in WordPress order, each entry once, reporting only the post that never imports (#795)', function (): void {
    resourceTarget('people', 4101, 'early-person');

    resourceImportRun([resourcePost(433, 'mixed-guide', [
        'clinical_resource_type' => 'text',
        'clinical_resource_providers' => serialize(['4888', '4101', '4999', '4101', '4888']),
    ])]);

    $before = resourceEntry('mixed-guide')->get('clinical_providers');

    // The provider imports after the resource
    resourceTarget('people', 4888, 'late-person');
    DeferredClinicalResourceLinks::resolve('default', new BufferedOutput);
    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);

    expect($before)->toBe(['early-person'])
        ->and(resourceEntry('mixed-guide')->get('clinical_providers'))->toBe(['late-person', 'early-person'])
        ->and(array_column(ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported'), 'detail'))->toBe(['clinical_resource_providers: 1 link to posts that are not people posts in this run']);
});

it('defers nothing for a field it resolved in full, and leaves the entry unsaved by the pass (#795)', function (): void {
    resourceTarget('people', 4101, 'early-person');

    resourceImportRun([resourcePost(434, 'whole-guide', ['clinical_resource_type' => 'text', 'clinical_resource_providers' => serialize(['4101'])])]);

    expect(DeferredClinicalResourceLinks::all())->toBe([]);
});

it('finishes the links of a resource saved under each mode that writes it (#795)', function (string $behavior): void {
    // An earlier run saved the resource; its own pending links are not this run's
    $post = resourcePost(435, 'mode-guide', ['clinical_resource_type' => 'text', 'clinical_resource_providers' => serialize(['4889'])]);
    resourceImportRun([$post]);
    DeferredClinicalResourceLinks::clear();
    resourceImportRun([$post], $behavior);

    resourceTarget('people', 4889, 'later-person');
    DeferredClinicalResourceLinks::resolve('default', new BufferedOutput);

    // The pass writes onto the entry this run saved, which an additional file makes new
    $saved = array_values(array_filter(resourceEntries('mode-guide'), static fn (Entry $entry): bool => $entry->get('clinical_providers') !== null));

    expect($saved)->toHaveCount(1)
        ->and($saved[0]->get('clinical_providers'))->toBe(['later-person'])
        ->and(resourceEntries('mode-guide'))->toHaveCount($behavior === 'Create an additional file' ? 2 : 1);
})->with(['Overwrite matching files', 'Create an additional file']);

it('writes nothing to a resource skipped under "Skip matching files" (#795)', function (): void {
    // An earlier run saved the resource; its own pending links are not this run's
    $post = resourcePost(436, 'skipped-guide', ['clinical_resource_type' => 'text', 'clinical_resource_providers' => serialize(['4890'])]);
    resourceImportRun([$post]);
    DeferredClinicalResourceLinks::clear();
    ImportWarningManager::clearWarnings();
    resourceImportRun([$post], 'Skip matching files');

    resourceTarget('people', 4890, 'skipped-person');
    DeferredClinicalResourceLinks::resolve('default', new BufferedOutput);

    expect(DeferredClinicalResourceLinks::all())->toBe([])
        ->and(resourceEntry('skipped-guide')->get('clinical_providers'))->toBeNull()
        ->and(ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported'))->toBe([]);
});

it("keeps another site's resources for its own pass (#795)", function (): void {
    resourceImportRun([resourcePost(437, 'other-guide', ['clinical_resource_type' => 'text', 'clinical_resource_providers' => serialize(['4891'])])]);

    DeferredClinicalResourceLinks::resolve('elsewhere', new BufferedOutput);

    expect(DeferredClinicalResourceLinks::all())->toHaveCount(1)
        ->and(ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported'))->toBe([]);
});

it('reports the links it resolved but could not write when the saved entry is gone (#795)', function (): void {
    resourceImportRun([resourcePost(438, 'gone-guide', ['clinical_resource_type' => 'text', 'clinical_resource_providers' => serialize(['4892'])])]);

    $id = resourceEntry('gone-guide')->id();
    expect($id)->toBeString();
    assert(is_string($id));
    resourceEntry('gone-guide')->delete();
    resourceTarget('people', 4892, 'orphan-person');
    $logged = new ArrayObject;
    Event::listen(MessageLogged::class, static function (MessageLogged $message) use ($logged): void {
        if ($message->level === 'warning') {
            $logged->append($message->message);
        }
    });
    $output = new BufferedOutput;
    DeferredClinicalResourceLinks::resolve('default', $output);
    $detail = "its entry '{$id}' was not found, so the links resolved after it was saved (clinical_providers) are not written";

    expect(ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported'))
        ->toBe([['site' => 'default', 'post_id' => '438', 'title' => 'Gone Guide', 'detail' => $detail]])
        ->and($output->fetch())->toContain("Clinical resource 438 'Gone Guide': {$detail}.")
        ->and($logged->getArrayCopy())->toBe(["DeferredClinicalResourceLinks::resolve: Clinical resource 438 in 'clinical_resources' for site default: {$detail}"]);
});

it('writes a video as one segment and converts its transcript to Bard inside it', function (): void {
    $run = resourceImportRun([resourcePost(430, 'clinic-tour', [
        'clinical_resource_type' => 'video',
        'clinical_resource_video' => 'https://youtu.be/dQw4w9WgXcQ?si=abc',
        'clinical_resource_video_descr' => '<p>Intro.</p>',
        'clinical_resource_video_transcript' => '<p>Words.</p>',
    ])]);

    $entry = resourceEntry('clinic-tour');
    $segments = $entry->get('segments');
    $segment = is_array($segments) && is_array($segments[0] ?? null) ? $segments[0] : [];

    expect(is_array($segments) ? count($segments) : null)->toBe(1)
        ->and($segment['type'] ?? null)->toBe('youtube')
        ->and($segment['url'] ?? null)->toBe('https://www.youtube.com/watch?v=dQw4w9WgXcQ')
        ->and($segment['aspect_ratio'] ?? null)->toBe('16by9')
        ->and($segment['enabled'] ?? null)->toBeTrue()
        ->and($segment['transcript'] ?? null)->toBe(ResourceBodyConverter::bard('<p>Words.</p>'))
        ->and($entry->get('intro'))->toBe(ResourceBodyConverter::bard('<p>Intro.</p>'))
        ->and($run['converted'])->toBe(['<p>Intro.</p>', '<p>Words.</p>'])
        ->and(ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported'))->toBe([])
        ->and(array_column(ImportWarningManager::getWarnings('content', 'clinical_resource_values_to_check'), 'detail'))
        ->toBe(['segments: the video segment is imported without title, about, language, geographic_location, geographic_location_content, which the set requires']);
});

it('imports the featured images and the infographic image, and reports one whose attachment is not in the export', function (): void {
    // Uploads are off, so each image resolves to its attachment URL without a download
    config(['wordpress-import.upload_images' => false, 'wordpress-import.upload_files' => false]);

    resourceImportRun([resourcePost(611, 'pictured', [
        'clinical_resource_type' => 'infographic',
        '_thumbnail_id' => '9101',
        'clinical_resource_image_square' => '9102',
        'clinical_resource_infographic' => '9103',
    ])], 'Overwrite matching files', [
        resourceAttachment(9101, 'https://example.test/wp-content/uploads/wide.jpg'),
        resourceAttachment(9103, 'https://example.test/wp-content/uploads/infographic.png'),
    ]);

    $entry = resourceEntry('pictured');

    expect($entry->get('featured_image_16_9'))->toBe('https://example.test/wp-content/uploads/wide.jpg')
        ->and(resourceData('pictured'))->toHaveKey('featured_image_1_1')->and(resourceData('pictured')['featured_image_1_1'])->toBeNull()
        ->and($entry->get('infographic'))->toBe('https://example.test/wp-content/uploads/infographic.png')
        ->and(array_column(ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported'), 'detail'))
        ->toBe(['featured_image_1_1: attachment 9102 was not imported']);
});

it('writes each document row with its PDF, and leaves out a row whose file is not in the export, naming the resource and going on to the next', function (): void {
    // Uploads are off, so each file resolves to its attachment URL without a download
    config(['wordpress-import.upload_images' => false, 'wordpress-import.upload_files' => false]);

    resourceImportRun([resourcePost(612, 'guides', [
        'clinical_resource_type' => 'doc',
        'clinical_resource_document' => '2',
        'clinical_resource_document_0_document_title' => 'Missing guide',
        'clinical_resource_document_0_document_file' => '9202',
        'clinical_resource_document_1_document_title' => 'Patient guide',
        'clinical_resource_document_1_document_file' => '9201',
    ])], 'Overwrite matching files', [
        resourceAttachment(9201, 'https://example.test/wp-content/uploads/patient-guide.pdf'),
    ]);

    $documents = resourceEntry('guides')->get('documents');
    $row = \is_array($documents) && \is_array($documents[0] ?? null) ? $documents[0] : null;

    expect(\is_array($documents) ? $documents : null)->toHaveCount(1)
        ->and($row === null ? null : array_diff_key($row, ['id' => true]))
        ->toBe(['type' => 'pdf', 'enabled' => true, 'title' => 'Patient guide', 'file' => 'https://example.test/wp-content/uploads/patient-guide.pdf'])
        ->and(ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported'))->toBe([
            ['site' => 'default', 'post_id' => '612', 'title' => 'Guides', 'detail' => 'clinical_resource_document_0: attachment 9202 was not imported, so the row is not imported'],
        ]);
});

it('writes no documents field when every row is left out', function (): void {
    config(['wordpress-import.upload_images' => false, 'wordpress-import.upload_files' => false]);

    resourceImportRun([resourcePost(613, 'no-guides', [
        'clinical_resource_type' => 'doc',
        'clinical_resource_document' => '1',
        'clinical_resource_document_0_document_title' => 'Missing guide',
        'clinical_resource_document_0_document_file' => '9301',
    ])]);

    expect(resourceData('no-guides'))->toHaveKey('documents')->and(resourceData('no-guides')['documents'])->toBeNull();
});

it('saves the short title on the entry', function (): void {
    resourceImportRun([resourcePost(614, 'sleep-apnea', [
        'clinical_resource_type' => 'text',
        'clinical_resource_title_short' => 'Sleep apnea basics',
    ])]);

    expect(resourceEntry('sleep-apnea')->get('title_short'))->toBe('Sleep apnea basics');
});

it('writes no clinical_expertise to a resource with no area of expertise, missing or blank (#62)', function (?string $expertise): void {
    // An area of expertise is on hand, so a resource that named none could only gain it by mistake
    resourceTarget('clinical_expertise', 4103, 'cardiology');

    $meta = ['clinical_resource_type' => 'text'];

    if ($expertise !== null) {
        $meta['clinical_resource_aoe'] = $expertise;
    }

    resourceImportRun([resourcePost(615, 'no-expertise-guide', $meta)]);
    DeferredClinicalResourceLinks::resolve('default', new BufferedOutput);

    expect(resourceData('no-expertise-guide'))->toHaveKey('clinical_expertise')->and(resourceData('no-expertise-guide')['clinical_expertise'])->toBeNull()
        ->and(ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported'))->toBe([]);
})->with([
    'missing' => [null],
    'blank' => [''],
]);

it('reports an area of expertise that never imports, naming the resource and the post (#62)', function (): void {
    resourceImportRun([resourcePost(616, 'unlinked-expertise-guide', ['clinical_resource_type' => 'text', 'clinical_resource_aoe' => '4778'])]);

    // The run read area of expertise 4778, and it did not import (#816)
    UnresolvedFindADocLinks::recordPost('clinical_expertise', 'default', '4778');
    DeferredClinicalResourceLinks::resolve('default', new BufferedOutput);
    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);

    // One warning, on the area of expertise field, for this resource
    $warnings = ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported');

    expect(array_column($warnings, 'post_id'))->toBe(['616'])
        ->and(array_column($warnings, 'site'))->toBe(['default'])
        ->and(array_column($warnings, 'detail'))->toBe(['clinical_resource_aoe: post 4778 has no clinical_expertise entry'])
        ->and(resourceData('unlinked-expertise-guide'))->toHaveKey('clinical_expertise')->and(resourceData('unlinked-expertise-guide')['clinical_expertise'])->toBeNull();
});

/**
 * Run a callback and record each clinical resource it saves, with the related
 * resources the save carried.
 *
 * @param  callable(): mixed  $callback  The callback to run
 * @return list<array{0: mixed, 1: mixed}> Each saved entry's id and `clinical_resources` value
 */
function resourceSavesDuring(callable $callback): array
{
    $saved = new ArrayObject;
    Event::listen(EntrySaved::class, static function (EntrySaved $event) use ($saved): void {
        $entry = $event->entry;

        if ($entry instanceof Entry) {
            $saved->append([$entry->id(), $entry->get('clinical_resources')]);
        }
    });

    $callback();

    return array_values($saved->getArrayCopy());
}

it('saves nothing and prints no link line for a resource whose finished links already match (#795)', function (): void {
    resourceImportRun([resourcePost(439, 'matched-guide', ['clinical_resource_type' => 'text', 'clinical_resource_providers' => serialize(['4893'])])]);

    // An editor's save set the provider before the pass ran
    resourceTarget('people', 4893, 'matched-person');
    $entry = resourceEntry('matched-guide');
    $entry->set('clinical_providers', ['matched-person']);
    $entry->save();

    $output = new BufferedOutput;
    $saved = resourceSavesDuring(static fn () => DeferredClinicalResourceLinks::resolve('default', $output));

    expect($saved)->toBe([])
        ->and($output->fetch())->toBe('  - Deferred clinical resource links: 1 of 1 entries done.'.PHP_EOL)
        ->and(resourceEntry('matched-guide')->get('clinical_providers'))->toBe(['matched-person']);
});

it('reports a link value that is not a post id with the resource when it is saved (#795)', function (): void {
    resourceImportRun([resourcePost(440, 'odd-guide', ['clinical_resource_type' => 'text', 'clinical_resource_providers' => serialize(['abc'])])]);

    expect(ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported'))->toBe([[
        'site' => 'default',
        'post_id' => '440',
        'title' => 'Odd Guide',
        'detail' => "clinical_resource_providers: 'abc' is not a post id",
    ]]);
});

/**
 * Give a test blueprint the featured image credit toggle, as every host
 * `clinical_resources` blueprint carries it through `uamsweb_post_cover_image`.
 *
 * @param  string  $handle  The blueprint handle
 */
function resourceCreditToggle(string $handle): void
{
    $blueprint = BlueprintFacade::find('collections.clinical_resources.'.$handle);
    expect($blueprint)->toBeInstanceOf(Blueprint::class);

    if ($blueprint instanceof Blueprint) {
        $blueprint->setContents(['fields' => [
            ['handle' => 'title', 'field' => ['type' => 'text']],
            ['handle' => 'featured_image_credit_query', 'field' => ['type' => 'toggle']],
        ]]);
        $blueprint->save();
    }
}

/**
 * An attachment record whose file is at the given URL, with a photo credit.
 *
 * @param  int  $id  The attachment id
 * @param  string  $url  The file's URL, empty for one that does not import
 * @param  string  $credit  The `_media_credit` value
 * @return array<string, mixed> The record
 */
function resourceCreditedAttachment(int $id, string $url, string $credit): array
{
    return MigrationApiFixtures::post('attachment', [
        'id' => $id,
        'slug' => "file-{$id}",
        'attachment' => ['url' => $url],
        // With no file URL the import falls back to the link, so both are empty for one that does not import
        ...($url === '' ? ['link' => ''] : []),
        'meta' => ['_media_credit' => [$credit]],
    ]);
}

it('sets the credit toggle on a clinical resource whose featured image carries a credit (#789)', function (): void {
    config(['wordpress-import.upload_images' => false, 'wordpress-import.upload_files' => false]);
    resourceCreditToggle('article');

    resourceImportRun([resourcePost(621, 'credited', ['clinical_resource_type' => 'text', '_thumbnail_id' => '9301'])], 'Overwrite matching files', [
        resourceCreditedAttachment(9301, 'https://example.test/wp-content/uploads/credited.jpg', 'A. Photographer'),
    ]);

    $entry = resourceEntry('credited');

    expect($entry->get('featured_image_16_9'))->toBe('https://example.test/wp-content/uploads/credited.jpg')
        ->and($entry->get('featured_image_credit_query'))->toBeTrue();
});

it(
    'leaves the credit toggle off a clinical resource whose featured image has no credit, or did not import (#789)',
    function (array $meta, array $attachments): void {
        /** @var array<string, string> $meta */
        /** @var list<array<string, mixed>> $attachments */
        config(['wordpress-import.upload_images' => false, 'wordpress-import.upload_files' => false]);
        resourceCreditToggle('article');

        resourceImportRun([resourcePost(622, 'uncredited', ['clinical_resource_type' => 'text', ...$meta])], 'Overwrite matching files', $attachments);

        expect(resourceData('uncredited'))->toHaveKey('featured_image_credit_query')->and(resourceData('uncredited')['featured_image_credit_query'])->toBeNull();
    }
)->with([
    'no credit' => [['_thumbnail_id' => '9302'], [resourceAttachment(9302, 'https://example.test/wp-content/uploads/plain.jpg')]],
    'a blank credit' => [['_thumbnail_id' => '9302'], [resourceCreditedAttachment(9302, 'https://example.test/wp-content/uploads/plain.jpg', '  ')]],
    'no featured image' => [[], []],
    'a credited image that does not import' => [['_thumbnail_id' => '9302'], [resourceCreditedAttachment(9302, '', 'A. Photographer')]],
    'only the square image credited' => [
        ['_thumbnail_id' => '9302', 'clinical_resource_image_square' => '9303'],
        [
            resourceAttachment(9302, 'https://example.test/wp-content/uploads/plain.jpg'),
            resourceCreditedAttachment(9303, 'https://example.test/wp-content/uploads/square.jpg', 'A. Photographer'),
        ],
    ],
]);

it('leaves the credit toggle off a clinical resource whose blueprint does not carry it (#789)', function (): void {
    config(['wordpress-import.upload_images' => false, 'wordpress-import.upload_files' => false]);

    // The other type's blueprint carries the toggle; this resource's does not
    resourceCreditToggle('article');

    resourceImportRun([resourcePost(623, 'bare', ['clinical_resource_type' => 'video', '_thumbnail_id' => '9304'])], 'Overwrite matching files', [
        resourceCreditedAttachment(9304, 'https://example.test/wp-content/uploads/credited.jpg', 'A. Photographer'),
    ]);

    $entry = resourceEntry('bare');

    expect(resourceBlueprint($entry))->toBe('video')
        ->and($entry->get('featured_image_16_9'))->toBe('https://example.test/wp-content/uploads/credited.jpg')
        ->and($entry->has('featured_image_credit_query'))->toBeFalse();
});

it('imports a Provider Spotlight on its blueprint with its featured provider, questions, phone and image, and none of the derived values (#58)', function (): void {
    // Uploads are off, so the image resolves to its attachment URL without a download
    config(['wordpress-import.upload_images' => false, 'wordpress-import.upload_files' => false]);

    resourceTarget('people', 4101, 'dr-smith');
    resourceTarget('people', 4102, 'dr-jones');
    resourceTarget('clinical_locations', 4103, 'a-clinic');
    resourceTarget('clinical_resources', 4104, 'a-related-guide');

    $run = resourceImportRun([resourcePost(440, 'meet-dr-smith', [
        'clinical_resource_type' => 'provider_spotlight',
        'clinical_resource_spotlight_provider' => '4101',
        'clinical_resource_spotlight_qa' => '2',
        'clinical_resource_spotlight_qa_0_spotlight_qa_question' => 'Why medicine?',
        'clinical_resource_spotlight_qa_0_spotlight_qa_answer' => '<p>Family.</p>',
        'clinical_resource_spotlight_qa_1_spotlight_qa_question' => 'What do you enjoy?',
        'clinical_resource_spotlight_qa_1_spotlight_qa_answer' => '<p>Hiking.</p>',
        'clinical_resource_spotlight_phone' => '501-686-8000',
        'clinical_resource_spotlight_image_wide' => '9301',
        'clinical_resource_title_short' => 'Dr. Smith',
        'clinical_resource_excerpt' => 'Meet Dr. Smith.',
        'clinical_resource_providers' => serialize(['4101', '4102']),
        'clinical_resource_locations' => serialize(['4103']),
        'clinical_resource_related' => serialize(['4104']),
    ])], 'Overwrite matching files', [resourceAttachment(9301, 'https://example.test/wp-content/uploads/smith-wide.jpg')]);

    $entry = resourceEntry('meet-dr-smith');
    $qa = $entry->get('spotlight_qa');

    expect(resourceBlueprint($entry))->toBe('provider_spotlight')
        ->and($entry->get('title'))->toBe('Meet Dr Smith')
        ->and($entry->get('featured_provider'))->toBe(['dr-smith'])
        ->and($entry->get('publish_depends_on'))->toBe(['dr-smith'])
        ->and($entry->get('clinical_resources'))->toBe(['a-related-guide'])
        ->and(is_array($qa) ? array_column($qa, 'spotlight_qa_question') : $qa)->toBe(['Why medicine?', 'What do you enjoy?'])
        ->and(is_array($qa) ? array_column($qa, 'spotlight_qa_answer') : $qa)->toBe([ResourceBodyConverter::bard('<p>Family.</p>'), ResourceBodyConverter::bard('<p>Hiking.</p>')])
        ->and(is_array($qa) ? array_column($qa, 'type') : $qa)->toBe(['qa', 'qa'])
        ->and($entry->get('spotlight_phone'))->toBe('501-686-8000')
        ->and($entry->get('spotlight_image_wide'))->toBe('https://example.test/wp-content/uploads/smith-wide.jpg')
        ->and($entry->has('title_short'))->toBeFalse()
        ->and($entry->has('excerpt'))->toBeFalse()
        ->and($entry->has('intro'))->toBeFalse()
        ->and($entry->has('clinical_providers'))->toBeFalse()
        ->and($entry->has('clinical_locations'))->toBeFalse()
        ->and($run['converted'])->toBe(['<p>Family.</p>', '<p>Hiking.</p>'])
        ->and(ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported'))->toBe([])
        ->and(ImportWarningManager::getWarnings('content', 'clinical_resource_values_to_check'))->toBe([])
        ->and(DeferredClinicalResourceLinks::all())->toBe([]);
});

it('links a spotlight to its featured provider imported after it in the same run (#58)', function (): void {
    resourceImportRun([resourcePost(441, 'meet-dr-later', [
        'clinical_resource_type' => 'provider_spotlight',
        'clinical_resource_spotlight_provider' => '4201',
        'clinical_resource_spotlight_qa' => '1',
        'clinical_resource_spotlight_qa_0_spotlight_qa_question' => 'Why?',
        'clinical_resource_spotlight_qa_0_spotlight_qa_answer' => '<p>Because.</p>',
    ])]);

    $before = resourceEntry('meet-dr-later')->get('featured_provider');
    $tetherBefore = resourceEntry('meet-dr-later')->get('publish_depends_on');

    // The provider's own import runs after the resources
    resourceTarget('people', 4201, 'dr-later');
    $output = new BufferedOutput;
    DeferredClinicalResourceLinks::resolve('default', $output);

    expect($before)->toBeNull()
        ->and($tetherBefore)->toBeNull()
        ->and(resourceEntry('meet-dr-later')->get('featured_provider'))->toBe(['dr-later'])
        ->and(resourceEntry('meet-dr-later')->get('publish_depends_on'))->toBe(['dr-later'])
        ->and(ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported'))->toBe([])
        ->and($output->fetch())->toContain("Linked Clinical resource 441 'Meet Dr Later' to entries imported after it.");
});

it("keeps a spotlight's WordPress title and slug, not the form the host app derives from its provider (#66)", function (): void {
    // The host app derives "Get to Know {provider}" on save, and passes the import over,
    // so the importer is the only writer of an imported spotlight's title and slug
    resourceTarget('people', 4401, 'dr-jane-smith');

    resourceImportRun([resourcePost(443, 'our-heart-expert', [
        'clinical_resource_type' => 'provider_spotlight',
        'clinical_resource_spotlight_provider' => '4401',
    ], ['title' => 'Our Heart Expert'])]);

    $entries = resourceEntries('our-heart-expert');
    $entry = $entries[0] ?? null;

    expect($entries)->toHaveCount(1)
        ->and($entry instanceof Entry ? resourceBlueprint($entry) : null)->toBe('provider_spotlight')
        ->and($entry?->slug())->toBe('our-heart-expert')
        ->and($entry?->get('title'))->toBe('Our Heart Expert')
        ->and($entry?->get('featured_provider'))->toBe(['dr-jane-smith'])
        ->and(resourceEntries('get-to-know'))->toBe([]);
});

it('reports a spotlight whose featured provider never imports, naming the post (#58)', function (): void {
    resourceImportRun([resourcePost(442, 'meet-nobody', [
        'clinical_resource_type' => 'provider_spotlight',
        'clinical_resource_spotlight_provider' => '4299',
        'clinical_resource_spotlight_qa' => '1',
        'clinical_resource_spotlight_qa_0_spotlight_qa_question' => 'Who?',
        'clinical_resource_spotlight_qa_0_spotlight_qa_answer' => '<p>Nobody.</p>',
    ])]);

    DeferredClinicalResourceLinks::resolve('default', new BufferedOutput);
    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);
    $missing = ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported');

    expect(resourceData('meet-nobody'))->toHaveKey('featured_provider')->and(resourceData('meet-nobody')['featured_provider'])->toBeNull()
        ->and(resourceData('meet-nobody'))->toHaveKey('publish_depends_on')->and(resourceData('meet-nobody')['publish_depends_on'])->toBeNull()
        ->and(array_column($missing, 'detail'))->toBe(['clinical_resource_spotlight_provider: 1 link to posts that are not people posts in this run'])
        ->and(array_column($missing, 'post_ids'))->toBe([['4299']]);
});

it('still imports the providers and ontology links of a resource that is not a spotlight (#58)', function (): void {
    resourceTarget('people', 4301, 'dr-article');

    resourceImportRun([resourcePost(443, 'an-article-with-a-provider', [
        'clinical_resource_type' => 'text',
        'clinical_resource_providers' => serialize(['4301']),
        'clinical_resource_spotlight_provider' => '4301',
    ])]);

    $entry = resourceEntry('an-article-with-a-provider');

    expect($entry->get('clinical_providers'))->toBe(['dr-article'])
        ->and($entry->has('featured_provider'))->toBeFalse();
});

it('notes each resource it reads, so a link to one is reported against the item that holds it (#816)', function (): void {
    resourceImportRun([resourcePost(437, 'noted-guide', ['clinical_resource_type' => 'text'], ['status' => 'draft'])]);
    UnresolvedFindADocLinks::add('treatment_values_not_imported', 'clinical_services', 'Treatment', 'default', '9', 'Treatment 9', [
        ['key' => 'treatment_link', 'collection' => 'clinical_resources', 'posts' => ['437']],
    ]);

    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);

    expect(array_column(ImportWarningManager::getWarnings('content', 'treatment_values_not_imported'), 'detail'))
        ->toBe(['treatment_link: post 437 has no clinical_resources entry']);
});

it('reports a post two entries carry when the final pass finishes the field, naming the resource (#816)', function (): void {
    resourceImportRun([resourcePost(436, 'twin-guide', ['clinical_resource_type' => 'text', 'clinical_resource_providers' => serialize(['4890'])])]);

    // Two providers carrying post 4890 import after the resource
    resourceTarget('people', 4890, 'twin-one');
    resourceTarget('people', 4890, 'twin-two');
    $output = new BufferedOutput;
    DeferredClinicalResourceLinks::resolve('default', $output);
    $warnings = ImportWarningManager::getWarnings('content', 'clinical_resource_values_not_imported');
    $first = $warnings[0] ?? [];

    expect($warnings)->toHaveCount(1)
        ->and(\is_array($first) ? array_diff_key($first, ['detail' => true]) : [])->toBe(['site' => 'default', 'post_id' => '436', 'title' => 'Twin Guide'])
        ->and(\is_array($first) ? $first['detail'] ?? '' : '')->toStartWith('clinical_resource_providers: post 4890 is carried by more than one people entry (')
        ->and($output->fetch())->toContain("Clinical resource 436 'Twin Guide': clinical_resource_providers: post 4890 is carried by more than one people entry (");
});

it('leaves a resource the site refused to save out of the page data, reporting it (#837)', function (): void {
    Event::listen(EntrySaving::class, static fn (): bool => false);

    $run = resourceImportRun([resourcePost(409, 'refused', ['clinical_resource_type' => 'text'])]);

    expect($run['pageData'])->toBe([])
        ->and(ImportWarningManager::getWarnings('content', 'save_refused'))->toHaveCount(1)
        ->and($run['output'])->not->toContain("Created entry 'refused'");
});

/**
 * Run an import and collect the warnings it logged.
 *
 * @param  list<array<string, mixed>>  $posts  The resource records
 * @param  string  $behavior  The entry overwrite behavior
 * @return array{output: string, logged: list<array{string, array<int|string, mixed>}>} The console output and each warning's message and context
 */
function resourceImportLogged(array $posts, string $behavior = 'Overwrite matching files'): array
{
    $logged = new ArrayObject;
    Event::listen(MessageLogged::class, static function (MessageLogged $message) use ($logged): void {
        if ($message->level === 'warning') {
            $logged->append([$message->message, $message->context]);
        }
    });

    $run = resourceImportRun($posts, $behavior);

    return ['output' => $run['output'], 'logged' => array_values($logged->getArrayCopy())];
}

it('accounts in the log and the console for each resource it counts and does not import (#926)', function (): void {
    $run = resourceImportLogged([
        resourcePost(901, 'kept-one', ['clinical_resource_type' => 'text']),
        resourcePost(902, 'no-type-draft', ['clinical_resource_type' => ''], ['status' => 'draft']),
        resourcePost(903, 'a-podcast', ['clinical_resource_type' => 'audio']),
        resourcePost(904, 'kept-two', ['clinical_resource_type' => 'text']),
    ]);

    $messages = array_column($run['logged'], 0);
    $noBlueprint = array_values(array_filter($messages, static fn (string $message): bool => str_contains($message, 'is not imported')));

    expect($noBlueprint)->toHaveCount(2)
        ->and($noBlueprint[0])->toContain("Clinical resource 902 'No Type Draft' is not imported: clinical_resource_type is empty, so no blueprint applies")
        ->and($noBlueprint[1])->toContain("Clinical resource 903 'A Podcast' is not imported: clinical_resource_type: 'audio' has no field map, so no blueprint applies")
        ->and($messages)->toContain('ClinicalResourceEntryCreator::createEntries: Clinical resources: 4 read, 2 imported, 2 not imported (2 with no blueprint for their type).')
        ->and($run['output'])->toContain('Clinical resources: 4 read, 2 imported, 2 not imported (2 with no blueprint for their type).');
});

it('names the status and context of each resource it leaves out of the log (#926)', function (): void {
    $link = 'https://example.test/clinical-resource/old-draft/';
    $run = resourceImportLogged([resourcePost(905, 'old-draft', ['clinical_resource_type' => ''], ['status' => 'draft', 'link' => $link])]);

    expect($run['logged'][0][1] ?? [])->toBe(['site' => 'default', 'post_id' => '905', 'title' => 'Old Draft', 'status' => 'draft', 'entry_url' => $link]);
});

it('counts a resource left alone under "Skip matching files" as not imported (#926)', function (): void {
    $posts = [
        resourcePost(906, 'there-already', ['clinical_resource_type' => 'text']),
        resourcePost(907, 'brand-new', ['clinical_resource_type' => 'text']),
    ];
    resourceImportRun($posts);
    resourceEntry('brand-new')->delete();
    LinkProcessor::clearDeferredData();

    $run = resourceImportLogged($posts, 'Skip matching files');

    expect($run['output'])->toContain('Clinical resources: 2 read, 1 imported, 1 not imported (1 already existing).')
        ->and($run['logged'])->toBe([[
            'ClinicalResourceEntryCreator::createEntries: Clinical resources: 2 read, 1 imported, 1 not imported (1 already existing).',
            ['site' => 'default', 'read' => 2, 'imported' => 1, 'outcomes' => ['already existing' => 1]],
        ]]);
});

it('counts a resource whose entry did not save as not imported (#926)', function (): void {
    Event::listen(EntrySaving::class, static fn (): bool => false);

    $link = 'https://example.test/clinical-resource/refused-again/';
    $run = resourceImportLogged([resourcePost(908, 'refused-again', ['clinical_resource_type' => 'text'], ['link' => $link])]);
    $messages = array_column($run['logged'], 0);

    $context = array_values(array_filter($run['logged'], static fn (array $line): bool => str_contains($line[0], 'did not save')))[0][1] ?? [];

    expect($context)->toBe(['site' => 'default', 'post_id' => '908', 'title' => 'Refused Again', 'status' => 'publish', 'entry_url' => $link])
        ->and($messages)->toContain("ClinicalResourceEntryCreator::importResource: Clinical resource 908 'Refused Again' did not save as an entry")
        ->and($run['output'])->toContain('Clinical resources: 1 read, 0 imported, 1 not imported (1 whose entry was not saved).');
});

it('adds no account line when every resource it counts imports (#926)', function (): void {
    $run = resourceImportLogged([
        resourcePost(909, 'fine-one', ['clinical_resource_type' => 'text']),
        resourcePost(910, 'fine-two', ['clinical_resource_type' => 'text']),
    ]);

    expect($run['output'])->not->toContain('Clinical resources:')
        ->and($run['logged'])->toBe([]);
});

it('writes every field it owns as null for a resource with no values, so an overwrite clears them (#1185)', function (string $type, array $fields): void {
    resourceImportRun([resourcePost(640, "empty-{$type}-resource", ['clinical_resource_type' => $type], ['author' => null])]);

    $data = resourceData("empty-{$type}-resource");
    $links = $type === 'provider_spotlight'
        ? ['featured_provider', 'clinical_resources']
        : ['clinical_providers', 'clinical_locations', 'clinical_expertise', 'clinical_conditions', 'clinical_services', 'clinical_resources'];

    // Each key present and null, not left out, or an overwrite would keep a stale value
    foreach ([...$fields, ...$links, 'wordpress_author_login'] as $field) {
        \assert(\is_string($field));
        expect($data)->toHaveKey($field)->and($data[$field])->toBeNull();
    }
})->with([
    'article' => ['text', ['title_short', 'excerpt', 'syndication_query', 'syndication_url', 'syndication_source', 'nci_embed', 'article', 'featured_image_16_9', 'featured_image_1_1']],
    'infographic' => ['infographic', ['title_short', 'excerpt', 'syndication_query', 'syndication_url', 'infographic_description', 'infographic_transcript', 'featured_image_16_9', 'featured_image_1_1', 'infographic']],
    'video' => ['video', ['title_short', 'excerpt', 'syndication_query', 'syndication_url', 'segments', 'intro', 'featured_image_16_9', 'featured_image_1_1']],
    'document' => ['doc', ['title_short', 'syndication_query', 'syndication_url', 'documents', 'documents_description', 'featured_image_16_9', 'featured_image_1_1']],
    'provider spotlight' => ['provider_spotlight', ['spotlight_qa', 'spotlight_phone', 'spotlight_image_wide', 'publish_depends_on']],
]);

it('keeps a value the import wrote over an empty one, and writes no excerpt key on a document (#1185)', function (): void {
    resourceImportRun([
        resourcePost(641, 'filled-article-resource', ['clinical_resource_type' => 'text', 'clinical_resource_title_short' => 'Short', 'clinical_resource_syndicated' => '0']),
        resourcePost(642, 'empty-doc-only-resource', ['clinical_resource_type' => 'doc']),
    ]);

    $article = resourceData('filled-article-resource');

    expect($article['title_short'] ?? null)->toBe('Short')
        ->and($article['syndication_query'] ?? null)->toBeFalse()
        ->and(resourceData('empty-doc-only-resource'))->not->toHaveKey('excerpt');
});

/**
 * Save values onto a clinical resource as an editor, or the site, would between two imports.
 *
 * @param  string  $slug  The resource's slug
 * @param  array<string, mixed>  $values  The values, by field
 */
function resourceStore(string $slug, array $values): void
{
    $entry = resourceEntry($slug);

    foreach ($values as $field => $value) {
        $entry->set($field, $value);
    }

    $entry->save();
}

it('clears the fields only the previous type owns when an overwrite changes the type, and keeps the rest (#1252)', function (string $from, string $to, array $cleared): void {
    resourceImportRun([resourcePost(650, 'changes-type', ['clinical_resource_type' => $from])]);
    resourceStore('changes-type', [...array_fill_keys(array_filter($cleared, is_string(...)), ['stale']), 'title_short' => 'Stale', 'editor_note' => 'Kept']);

    resourceImportRun([resourcePost(650, 'changes-type', ['clinical_resource_type' => $to, 'clinical_resource_title_short' => 'New'])]);

    $entry = resourceEntry('changes-type');

    expect(resourceBlueprint($entry))->toBe(ClinicalResourceFieldMapper::BLUEPRINTS[$to])
        ->and($entry->get('editor_note'))->toBe('Kept')
        ->and($entry->get('title_short'))->toBe($to === 'provider_spotlight' ? null : 'New')
        ->and(array_filter(resourceData('changes-type'), static fn (mixed $value): bool => $value === ['stale']))->toBe([]);
})->with([
    'document to article' => ['doc', 'text', ['documents', 'documents_description']],
    'article to document' => ['text', 'doc', ['article', 'excerpt', 'syndication_source', 'nci_embed']],
    'video to infographic' => ['video', 'infographic', ['segments', 'intro']],
    'infographic to video' => ['infographic', 'video', ['infographic', 'infographic_description', 'infographic_transcript']],
    'article to spotlight' => ['text', 'provider_spotlight', ['article', 'featured_image_16_9', 'clinical_providers', 'clinical_locations', 'clinical_expertise', 'clinical_conditions', 'clinical_services']],
    'spotlight to article' => ['provider_spotlight', 'text', ['spotlight_qa', 'spotlight_phone', 'spotlight_image_wide', 'featured_provider', 'publish_depends_on']],
]);

it("clears the new type's own fields WordPress has no value for when an overwrite changes the type (#1252)", function (): void {
    resourceImportRun([resourcePost(656, 'new-type-empty', ['clinical_resource_type' => 'text'])]);
    resourceStore('new-type-empty', ['segments' => ['stale'], 'intro' => ['stale']]);

    resourceImportRun([resourcePost(656, 'new-type-empty', ['clinical_resource_type' => 'video'])]);

    expect(resourceEntry('new-type-empty')->get('segments'))->toBeNull()
        ->and(resourceEntry('new-type-empty')->get('intro'))->toBeNull();
});

it('clears the credit toggle when an overwrite changes the type to one without the field (#1252)', function (): void {
    resourceCreditToggle('article');
    resourceImportRun([resourcePost(651, 'loses-toggle', ['clinical_resource_type' => 'text'])]);
    resourceStore('loses-toggle', ['featured_image_credit_query' => true]);

    resourceImportRun([resourcePost(651, 'loses-toggle', ['clinical_resource_type' => 'provider_spotlight'])]);

    expect(resourceEntry('loses-toggle')->get('featured_image_credit_query'))->toBeNull();
});

it('keeps the links the site derives for a spotlight when an overwrite does not change its type (#1252)', function (): void {
    $post = resourcePost(652, 'stays-spotlight', ['clinical_resource_type' => 'provider_spotlight']);
    resourceImportRun([$post]);
    resourceStore('stays-spotlight', ['clinical_providers' => ['dr-smith'], 'clinical_locations' => ['a-clinic'], 'documents' => ['stray']]);

    resourceImportRun([$post]);

    $entry = resourceEntry('stays-spotlight');

    expect($entry->get('clinical_providers'))->toBe(['dr-smith'])
        ->and($entry->get('clinical_locations'))->toBe(['a-clinic'])
        ->and($entry->get('documents'))->toBe(['stray']);
});

it('keeps a tether an editor set when an overwrite changes the type between two that leave it alone (#1252)', function (): void {
    resourceImportRun([resourcePost(653, 'keeps-tether', ['clinical_resource_type' => 'text'])]);
    resourceStore('keeps-tether', ['publish_depends_on' => ['dr-smith']]);

    resourceImportRun([resourcePost(653, 'keeps-tether', ['clinical_resource_type' => 'video'])]);

    expect(resourceEntry('keeps-tether')->get('publish_depends_on'))->toBe(['dr-smith']);
});

it('clears nothing for a stored entry on a blueprint no import writes, or one that is gone (#1252)', function (bool $gone): void {
    resourceImportRun([resourcePost(654, 'other-blueprint', ['clinical_resource_type' => 'text'])]);
    $entry = resourceEntry('other-blueprint');
    $entry->blueprint('another');
    $entry->set('blueprint', 'another');
    $entry->set('excerpt', 'Written by hand');
    $entry->save();

    if ($gone) {
        BlueprintFacade::find('collections.clinical_resources.another')?->delete();
        Blink::flush();
    }

    resourceImportRun([resourcePost(654, 'other-blueprint', ['clinical_resource_type' => 'doc'])]);

    expect(resourceBlueprint(resourceEntry('other-blueprint')))->toBe('document')
        ->and(resourceEntry('other-blueprint')->get('excerpt'))->toBe('Written by hand');
})->with(['no import writes' => [false], 'gone' => [true]]);

it('writes no field of the previous type to an additional file, and leaves the entry it copies alone (#1252)', function (): void {
    resourceImportRun([resourcePost(655, 'gets-a-copy', ['clinical_resource_type' => 'doc'])]);
    resourceStore('gets-a-copy', ['documents' => ['stored']]);

    resourceImportRun([resourcePost(655, 'gets-a-copy', ['clinical_resource_type' => 'text'])], 'Create an additional file');

    $byBlueprint = [];

    foreach (resourceEntries('gets-a-copy') as $entry) {
        $byBlueprint[resourceBlueprint($entry) ?? ''] = $entry;
    }

    expect(array_keys($byBlueprint))->toEqualCanonicalizing(['article', 'document'])
        ->and(($byBlueprint['document'] ?? null)?->get('documents'))->toBe(['stored'])
        ->and(($byBlueprint['article'] ?? null)?->has('documents'))->toBeFalse();
});
