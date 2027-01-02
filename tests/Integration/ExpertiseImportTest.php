<?php

declare(strict_types=1);

use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Event;
use Statamic\Contracts\Entries\Collection;
use Statamic\Entries\Collection as EntryCollection;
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
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\CollectionTree;
use Statamic\Structures\Page;
use Statamic\Taxonomies\Taxonomy;
use Statamic\Taxonomies\Term;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\DeferredProcessingCoordinator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\UnresolvedFindADocLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ExpertiseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\PageContentImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Structures\TreeBuilder;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressTime;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\SlugsByPostId;

/**
 * Imports Find-a-Doc areas of expertise into `clinical_expertise` through the production creator (wordpress-importer#6).
 *
 * The posts start from the captured migration API fixture (`posts/expertise.json`) and
 * go through the WXR materializer, as an API-sourced run does.
 *
 * Base class: `StatamicTestCase` (`tests/Integration`). A real collection and
 * blueprints are reachable under Testbench, so this runs in the standalone gate.
 *
 * @command  php vendor/bin/pest tests/Integration/ExpertiseImportTest.php
 */
uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * The blueprints the test collection carries; `another` sorts first, so an entry saved
 * without naming its blueprint lands on it.
 *
 * @var list<string>
 */
const EXPERTISE_BLUEPRINTS = ['another', 'clinical_expertise'];

beforeEach(function (): void {
    UnresolvedFindADocLinks::clear();
    config(['statamic.search.indexes' => []]);

    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
    ]);

    $collection = CollectionFacade::make('clinical_expertise');
    $collection->sites(['default']);
    $collection->save();

    foreach (EXPERTISE_BLUEPRINTS as $handle) {
        $blueprint = BlueprintFacade::make($handle);
        $blueprint->setNamespace('collections.clinical_expertise');
        $blueprint->setContents(['fields' => [
            ['handle' => 'title', 'field' => ['type' => 'text']],
            ['handle' => 'content', 'field' => ['type' => 'bard']],
        ]]);
        $blueprint->save();
    }

    // Image uploads are off, so an image resolves to its attachment URL without a download
    config(['wordpress-import.upload_images' => false, 'wordpress-import.upload_files' => false]);

    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    UnresolvedFindADocLinks::clear();
    LinkProcessor::clearDeferredData();
    BaseEntryCreator::clearTaxonomyCaches();
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearSourceSite();
    ProcessingContext::clearXmlPath();
    ProcessingContext::clearWordPressPageLink();
    ProcessingContext::clearStatamicEntryId();
    ProcessingContext::clearCollectionHandle();

    foreach (EXPERTISE_BLUEPRINTS as $handle) {
        $blueprint = BlueprintFacade::find('collections.clinical_expertise.'.$handle);

        if ($blueprint instanceof Blueprint) {
            $blueprint->delete();
        }
    }
});

it('gives a slug-less draft a slug a published expertise of the same title does not hold (#894)', function (): void {
    // The draft comes first, so only the slugs read from the export can move it
    $posts = [
        MigrationApiFixtures::post('expertise', ['id' => 9001, 'slug' => '', 'title' => 'Shoulder Arthritis', 'status' => 'draft', 'content' => '', 'excerpt' => '', 'meta' => [], 'parent' => 0]),
        MigrationApiFixtures::post('expertise', ['id' => 9002, 'slug' => 'shoulder-arthritis', 'title' => 'Shoulder Arthritis', 'status' => 'publish', 'content' => '', 'excerpt' => '', 'meta' => [], 'parent' => 0]),
    ];

    expertiseImportRun($posts);

    expect(SlugsByPostId::in('clinical_expertise'))->toBe([9001 => 'shoulder-arthritis-9001', 9002 => 'shoulder-arthritis']);
});

/**
 * Run the expertise creator over a materialized export.
 *
 * @param  list<array<string, mixed>>  $posts  The area records
 * @param  string  $behavior  The entry overwrite behavior
 * @param  list<array<string, mixed>>  $attachments  The attachment records
 * @param  array<string, list<array<string, mixed>>>  $terms  The term records, by taxonomy
 * @return array{output: string, pages: array<int|string, mixed>} The console output and the page data the tree is built from
 */
function expertiseImportRun(array $posts, string $behavior = 'Overwrite matching files', array $attachments = [], array $terms = []): array
{
    $parser = new XmlParser;
    $parser->parse(MigrationApiFixtures::wxr(['expertise' => $posts, 'attachment' => $attachments], $terms));

    $output = new BufferedOutput;
    $creator = new ExpertiseEntryCreator;
    $creator->setEntryOverwriteBehavior($behavior);

    $pages = $creator->createEntries('default', 'clinical_expertise', $parser, new AssetImporter, $output, new MetadataMapper, new ContentProcessor);

    return ['output' => $output->fetch(), 'pages' => $pages];
}

/**
 * An area of expertise record with the given meta, one value per key.
 *
 * @param  int  $id  The WordPress post id
 * @param  string  $slug  The slug
 * @param  array<string, string>  $meta  The meta
 * @param  array<string, mixed>  $overrides  Other members to replace
 * @return array<string, mixed> The record
 */
function expertisePost(int $id, string $slug, array $meta = [], array $overrides = []): array
{
    return MigrationApiFixtures::post('expertise', [
        'id' => $id,
        'slug' => $slug,
        'title' => ucwords(str_replace('-', ' ', $slug)),
        'content' => '',
        'excerpt' => 'About it.',
        'parent' => 0,
        'meta' => array_map(static fn (string $value): array => [$value], $meta),
        ...$overrides,
    ]);
}

/**
 * The one `clinical_expertise` entry whose slug starts with the given slug.
 *
 * @param  string  $slug  The slug
 * @return Entry The entry
 */
function expertiseEntry(string $slug): Entry
{
    $matches = [];

    foreach (EntryFacade::all() as $entry) {
        if ($entry instanceof Entry && $entry->collectionHandle() === 'clinical_expertise' && is_string($entry->slug()) && str_starts_with($entry->slug(), $slug)) {
            $matches[] = $entry;
        }
    }

    expect($matches)->toHaveCount(1);

    $entry = $matches[0] ?? null;

    if (! $entry instanceof Entry) {
        throw new RuntimeException("No clinical_expertise entry for '{$slug}'.");
    }

    return $entry;
}

/**
 * The parent post id the page data records for a post.
 *
 * @param  array<int|string, mixed>  $pages  The page data
 * @param  string  $postId  The WordPress post id
 * @return mixed The recorded parent
 */
function expertiseParent(array $pages, string $postId): mixed
{
    $page = $pages[$postId] ?? null;

    return is_array($page) ? ($page['parent'] ?? null) : null;
}

it('imports each area on the clinical_expertise blueprint, publishing only the published one', function (): void {
    expertiseImportRun([
        expertisePost(501, 'cardiology'),
        expertisePost(502, 'heart-failure', [], ['status' => 'draft']),
    ]);

    $blueprint = expertiseEntry('cardiology')->blueprint();

    expect($blueprint instanceof Blueprint ? $blueprint->handle() : null)->toBe('clinical_expertise')
        ->and(expertiseEntry('cardiology')->published())->toBeTrue()
        ->and(expertiseEntry('cardiology')->id())->toBeString()->toContain('-501-')
        ->and(expertiseEntry('heart-failure')->published())->toBeFalse();
});

it('records each area under its WordPress parent for the tree', function (): void {
    $run = expertiseImportRun([
        expertisePost(503, 'cardiology'),
        expertisePost(504, 'heart-failure', [], ['parent' => 503]),
    ]);

    expect(expertiseParent($run['pages'], '503'))->toBe('0')
        ->and(expertiseParent($run['pages'], '504'))->toBe('503');
});

it('maps the values and reports nothing for an area this version fully imports', function (): void {
    expertiseImportRun([expertisePost(505, 'oncology', [
        'expertise_alternate_names' => '1',
        'expertise_alternate_names_0_text' => 'Cancer care',
        'expertise_podcast_name' => 'Cancer',
        'expertise_providers_fpage_intro' => 'Meet them.',
        'expertise_providers_fpage_short_desc_query' => '1',
    ])]);

    $entry = expertiseEntry('oncology');
    $names = $entry->get('alternate_name');

    expect($entry->get('excerpt'))->toBe('About it.')
        ->and(is_array($names) ? array_column($names, 'text') : null)->toBe(['Cancer care'])
        ->and($entry->get('podcast_topic_name_uams_health_talk'))->toBe('Cancer')
        ->and($entry->get('clinical_providers_fpage_intro'))->toBe('Meet them.')
        ->and($entry->get('clinical_providers_fpage_excerpt_query'))->toBeTrue()
        ->and(ImportWarningManager::getWarnings('content', 'expertise_values_not_imported'))->toBe([])
        ->and(ImportWarningManager::getWarnings('content', 'expertise_values_to_check'))->toBe([]);
});

it('reports each value left out, and each value to check, naming the area', function (): void {
    $run = expertiseImportRun([expertisePost(506, 'neurology', [
        'schema_medicalcode' => '1',
        'schema_sameas' => '1',
        'schema_sameas_0_schema_sameas_url' => 'https://example.org/neurology',
        'expertise_selected_post_excerpt' => 'Cached.',
    ], ['content' => '<p>Body.</p>', 'excerpt' => ''])]);

    $missing = ImportWarningManager::getWarnings('content', 'expertise_values_not_imported');
    $check = ImportWarningManager::getWarnings('content', 'expertise_values_to_check');

    expect(array_column($missing, 'detail'))->toBe([
        'schema_medicalcode: the medical codes are not imported, as no area of expertise is expected to carry one',
    ])
        ->and(array_column($missing, 'post_id'))->toBe(['506'])
        ->and(array_column($missing, 'title'))->toBe(['Neurology'])
        ->and(array_column($check, 'detail'))->toBe(['excerpt: the post excerpt is blank, so expertise_selected_post_excerpt is used'])
        ->and(expertiseEntry('neurology')->get('excerpt'))->toBe('Cached.')
        ->and(array_column(expertiseSameAs(expertiseEntry('neurology')), 'url'))->toBe(['https://example.org/neurology'])
        ->and($run['output'])->toContain("Area of expertise 506 'Neurology': schema_medicalcode: the medical codes are not imported, as no area of expertise is expected to carry one; not imported.")
        ->and($run['output'])->toContain("Area of expertise 506 'Neurology': excerpt: the post excerpt is blank, so expertise_selected_post_excerpt is used.".PHP_EOL);
});

it('does not report page content that is only markup', function (): void {
    expertiseImportRun([expertisePost(507, 'markup-only', [], ['content' => '<p> </p>'])]);

    expect(ImportWarningManager::getWarnings('content', 'expertise_values_not_imported'))->toBe([]);
});

it('leaves a saved area alone under "Skip matching files", keeping its place in the tree', function (): void {
    expertiseImportRun([expertisePost(508, 'kept-once', [], ['excerpt' => 'First.', 'parent' => 503])]);

    $run = expertiseImportRun([expertisePost(508, 'kept-once', [], ['excerpt' => 'Second.', 'parent' => 503])], 'Skip matching files');

    expect(expertiseEntry('kept-once')->get('excerpt'))->toBe('First.')
        ->and(expertiseEntry('kept-once')->get('wordpress_parent'))->toBe(503)
        ->and(expertiseParent($run['pages'], '508'))->toBe('503')
        ->and($run['output'])->toContain('as it already exists');
});

it('builds each CTA bar as a row of the cta replicator, and notes more than the field allows', function (): void {
    $bars = ['expertise_cta' => '3'];

    foreach ([0, 1, 2] as $row) {
        $bars["expertise_cta_{$row}_cta_bar_heading"] = "Bar {$row}";
        $bars["expertise_cta_{$row}_cta_bar_action_type"] = 'phone';
        $bars["expertise_cta_{$row}_cta_bar_phone"] = "501-686-800{$row}";
    }

    expertiseImportRun([expertisePost(509, 'with-bars', $bars)]);

    $cta = expertiseEntry('with-bars')->get('cta');
    $check = ImportWarningManager::getWarnings('content', 'expertise_values_to_check');

    expect(is_array($cta) ? array_column($cta, 'type') : null)->toBe(['new_set', 'new_set', 'new_set'])
        ->and(is_array($cta) ? array_column($cta, 'block_heading') : null)->toBe(['Bar 0', 'Bar 1', 'Bar 2'])
        ->and(is_array($cta) ? array_column($cta, 'phone') : null)->toBe(['501-686-8000', '501-686-8001', '501-686-8002'])
        ->and(is_array($cta) ? array_column($cta, 'action_type') : null)->toBe(['phone', 'phone', 'phone'])
        ->and(array_column($check, 'detail'))->toBe(['cta: 3 CTA bars, more than the field allows (2)']);
});

it('notes nothing for an area with as many bars as the field allows, and writes no cta field for one with none', function (): void {
    expertiseImportRun([expertisePost(510, 'two-bars', [
        'expertise_cta' => '2',
        'expertise_cta_0_cta_bar_heading' => 'Bar',
        'expertise_cta_0_cta_bar_action_type' => 'none',
        'expertise_cta_1_cta_bar_heading' => 'Other bar',
        'expertise_cta_1_cta_bar_action_type' => 'none',
    ]), expertisePost(511, 'no-bars')]);

    $cta = expertiseEntry('two-bars')->get('cta');

    expect(is_array($cta) ? count($cta) : null)->toBe(2)
        ->and(expertiseEntry('no-bars')->get('cta'))->toBeNull()
        ->and(ImportWarningManager::getWarnings('content', 'expertise_values_to_check'))->toBe([]);
});

it('carries a CTA bar button link stored as an ACF link through to the bar', function (): void {
    expertiseImportRun([expertisePost(512, 'url-bar', [
        'expertise_cta' => '1',
        'expertise_cta_0_cta_bar_heading' => 'Book',
        'expertise_cta_0_cta_bar_action_type' => 'url',
        'expertise_cta_0_cta_bar_button_text' => 'Book now',
        'expertise_cta_0_cta_bar_button_url' => serialize(['title' => 'Book', 'url' => 'https://example.org/book', 'target' => '_blank']),
    ])]);

    $cta = expertiseEntry('url-bar')->get('cta');
    $bar = is_array($cta) && is_array($cta[0] ?? null) ? $cta[0] : [];

    expect($bar['button_url'] ?? null)->toBe('https://example.org/book')
        ->and($bar['button_target'] ?? null)->toBeTrue()
        ->and($bar['button_text'] ?? null)->toBe('Book now')
        ->and(ImportWarningManager::getWarnings('content', 'expertise_values_not_imported'))->toBe([]);
});

it("imports the featured image and a section's feature-page image, and reports one whose attachment is not in the export", function (): void {
    $attachment = static fn (int $id, string $url): array => MigrationApiFixtures::post('attachment', [
        'id' => $id,
        'slug' => "image-{$id}",
        'attachment' => ['url' => $url],
    ]);

    expertiseImportRun([expertisePost(513, 'pictured', [
        '_thumbnail_id' => '9001',
        'expertise_locations_fpage_featured_image' => '9002',
        'expertise_providers_fpage_featured_image' => '9003',
    ])], 'Overwrite matching files', [
        $attachment(9001, 'https://example.test/wp-content/uploads/expertise-9001.jpg'),
        $attachment(9002, 'https://example.test/wp-content/uploads/expertise-9002.jpg'),
    ]);

    $entry = expertiseEntry('pictured');
    $missing = ImportWarningManager::getWarnings('content', 'expertise_values_not_imported');

    // Image uploads are disabled, so each image resolves to its attachment URL
    expect($entry->get('featured_image_16_9'))->toBe('https://example.test/wp-content/uploads/expertise-9001.jpg')
        ->and($entry->get('clinical_locations_fpage_featured_image'))->toBe('https://example.test/wp-content/uploads/expertise-9002.jpg')
        ->and(expertiseData('pictured'))->toHaveKey('clinical_providers_fpage_featured_image')->and(expertiseData('pictured')['clinical_providers_fpage_featured_image'])->toBeNull()
        ->and(array_column($missing, 'detail'))->toBe(['clinical_providers_fpage_featured_image: attachment 9003 was not imported']);
});

it('matches the region to the host term with its title, and reports one the host lacks without creating it', function (): void {
    // The host's region term, whose slug differs from WordPress's while the title agrees
    $taxonomy = TaxonomyFacade::make('regions');

    if (! $taxonomy instanceof Taxonomy) {
        throw new RuntimeException('Could not make the regions taxonomy.');
    }

    $taxonomy->sites(['default']);
    $taxonomy->save();

    $term = TermFacade::make();

    if (! $term instanceof Term) {
        throw new RuntimeException('Could not make a term.');
    }

    $term->taxonomy('regions');
    $term->slug('central-arkansas');
    $term->set('title', 'Central Arkansas');
    $term->save();

    $region = static fn (int $id, string $slug, string $name): array => ['term_id' => $id, 'name' => $name, 'slug' => $slug, 'parent' => 0, 'description' => ''];

    expertiseImportRun([
        expertisePost(514, 'cardiology', [], ['terms' => ['region' => [$region(7, 'central', 'Central Arkansas')]]]),
        expertisePost(515, 'dermatology', [], ['terms' => ['region' => [$region(8, 'delta', 'Delta')]]]),
    ]);

    $missing = ImportWarningManager::getWarnings('content', 'expertise_values_not_imported');

    expect(expertiseEntry('cardiology')->get('regions'))->toBe('central-arkansas')
        ->and(expertiseData('dermatology'))->toHaveKey('regions')->and(expertiseData('dermatology')['regions'])->toBeNull()
        ->and(array_column($missing, 'detail'))->toBe(["region 'delta' (Delta) has no matching term in regions"])
        ->and(array_column($missing, 'post_id'))->toBe(['515'])
        ->and(TermFacade::whereTaxonomy('regions')->count())->toBe(1);
});

/**
 * A call to action block in an area's text.
 *
 * @return string The block
 */
function expertiseCtaBlock(): string
{
    return '<!-- wp:acf/cta {"name":"acf/cta","data":{"cta_bar_heading":"Make a Referral","cta_bar_body":"Fax the form.","cta_bar_action_type":"url","cta_bar_button_text":"Get the form","cta_bar_button_url":{"title":"","url":"https://example.test/form","target":""}}} /-->';
}

/**
 * Save page builder rows on an area imported before, as an earlier import or an editor did.
 *
 * @param  string  $slug  The area's slug
 * @param  list<array<array-key, mixed>>  $rows  The rows
 */
function expertiseSaveRows(string $slug, array $rows): void
{
    $entry = expertiseEntry($slug);
    $entry->set('page_builder', $rows);
    $entry->save();
}

/**
 * The details of the content warnings of a type.
 *
 * @param  string  $type  The warning type
 * @return list<mixed> The details
 */
function expertiseDetails(string $type): array
{
    return array_column(ImportWarningManager::getWarnings('content', $type), 'detail');
}

it('imports the page content into the content field at its own heading levels, with no page builder rows (#1366)', function (): void {
    expertiseImportRun([
        expertisePost(516, 'oncology', [], ['content' => "<!-- wp:heading -->\n<h2>About us</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>We treat cancer.</p>\n<!-- /wp:paragraph -->"]),
        expertisePost(517, 'blank', [], ['content' => "<p> </p>\n<!-- wp:spacer /-->"]),
    ]);

    $content = expertiseData('oncology')['content'] ?? null;

    expect(is_array($content) ? array_column($content, 'type') : null)->toBe(['heading', 'paragraph'])
        ->and(json_encode($content))->toContain('"level":2')->toContain('About us')->toContain('We treat cancer.')
        ->and(expertiseData('oncology'))->toHaveKey('page_builder')->and(expertiseData('oncology')['page_builder'])->toBeNull()
        ->and(expertiseData('blank'))->toHaveKey('content')->and(expertiseData('blank')['content'])->toBeNull()
        ->and(expertiseDetails('expertise_values_not_imported'))->toBe([])
        ->and(expertiseDetails('expertise_values_to_check'))->toBe([]);
});

it('keeps the image, table and video of the page content (#1366)', function (): void {
    expertiseImportRun([expertisePost(523, 'neurofibromatosis', [], ['content' => '<p>Intro.</p><figure class="wp-block-image"><img src="https://example.test/wp-content/uploads/clinic.jpg" class="wp-image-9010" alt="The clinic"/></figure><table><tr><td>Monday</td></tr></table><!-- wp:embed {"url":"https://www.youtube.com/watch?v=dQw4w9WgXcQ","type":"video","providerNameSlug":"youtube"} --><figure class="wp-block-embed"><div class="wp-block-embed__wrapper">https://www.youtube.com/watch?v=dQw4w9WgXcQ</div></figure><!-- /wp:embed -->'])], attachments: [expertiseImage(9010, 'https://example.test/wp-content/uploads/clinic.jpg')]);

    expect(json_encode(expertiseData('neurofibromatosis')['content'] ?? null, JSON_UNESCAPED_SLASHES))
        ->toContain('clinic.jpg')->toContain('"type":"table"')->toContain('Monday')->toContain('"type":"youtube"');
});

it('names each page builder block in the page content with the address of the page, and keeps the text (#1366)', function (): void {
    expertiseImportRun([
        expertisePost(518, 'urology', [], ['content' => '<p>Before.</p>'.expertiseCtaBlock().'<!-- wp:rss {"feedURL":"https://example.test/feed"} /-->'.expertiseCtaBlock().'<div class="lwcw" data-options="id=106&format=html"></div><!-- wp:acf/uams-section {"name":"acf/uams-section"} --><p>Inside.</p><!-- /wp:acf/uams-section -->', 'link' => 'https://example.test/expertise/urology/']),
        expertisePost(519, 'surgery', [], ['content' => expertiseCtaBlock(), 'link' => 'https://example.test/expertise/surgery/']),
    ]);

    expect(expertiseDetails('expertise_values_not_imported'))->toBe([
        'content: page builder blocks not imported (acf/cta, rss, acf/uams-section, LiveWhale widget), on https://example.test/expertise/urology/',
        'content: page builder blocks not imported (acf/cta), on https://example.test/expertise/surgery/',
    ])
        ->and(json_encode(expertiseData('urology')['content'] ?? null))->toContain('Before.')->toContain('Inside.')
        ->and(expertiseData('urology')['page_builder'])->toBeNull()
        ->and(expertiseData('surgery')['content'])->toBeNull()
        ->and(expertiseData('surgery')['page_builder'])->toBeNull();
});

it('moves an area imported the old way to the content field, and keeps the rows an editor added in order (#1366)', function (): void {
    $post = expertisePost(521, 'allergy', ['expertise_cta' => ''], ['content' => '<h2>Visit</h2>'.expertiseCtaBlock().'<p>Come in.</p>']);
    expertiseImportRun([$post]);

    $loose = ['type' => 'uamsweb_block_content', 'block_heading' => 'Allergy', 'hide_block_heading' => true, 'body' => [['type' => 'paragraph']]];
    $added = ['id' => 'one', 'type' => 'uamsweb_block_cta', 'block_heading' => 'Give Today', 'hide_block_heading' => false];
    $shown = ['id' => 'two', 'type' => 'uamsweb_block_content', 'block_heading' => 'Allergy', 'hide_block_heading' => false];
    expertiseSaveRows('allergy', [
        ['id' => 'a', ...$loose],
        $added,
        ['id' => 'b', 'type' => 'uamsweb_block_cta', 'block_heading' => 'Make a Referral', 'hide_block_heading' => false],
        ['id' => 'c', ...$loose, 'block_heading' => 'allergy'],
        $shown,
    ]);
    ImportWarningManager::clearWarnings();
    expertiseImportRun([$post]);

    expect(expertiseData('allergy')['page_builder'])->toBe([$added, $shown])
        ->and(json_encode(expertiseData('allergy')['content'] ?? null))->toContain('Visit')->toContain('"level":2')->toContain('Come in.')
        ->and(expertiseDetails('expertise_values_to_check'))->toBe(['page_builder: kept what this import did not write: uamsweb_block_cta "Give Today", uamsweb_block_content "Allergy"']);
});

it('takes out every row of an area only an earlier import wrote, also under the title it had then (#1366)', function (): void {
    expertiseImportRun([expertisePost(522, 'genetics', [], ['title' => 'Genes', 'content' => '<p>Text.</p>'])]);
    expertiseSaveRows('genetics', [['id' => 'a', 'type' => 'uamsweb_block_content', 'block_heading' => 'Genes', 'hide_block_heading' => true]]);
    expertiseImportRun([expertisePost(522, 'genetics', [], ['title' => 'Genetics', 'content' => '<p>Text.</p>'])]);

    expect(expertiseData('genetics')['page_builder'])->toBeNull()
        ->and(expertiseDetails('expertise_values_to_check'))->toBe([]);
});

it('takes out the rows under the title, the former title and the slug of an area, and no other (#1366)', function (): void {
    expertiseImportRun([expertisePost(526, 'genes', [], ['title' => 'Genes Clinic', 'content' => '<p>Text.</p>'])]);
    expertiseSaveRows('genes', array_map(
        static fn (string $heading): array => ['type' => 'uamsweb_block_content', 'block_heading' => $heading, 'hide_block_heading' => true],
        ['Genes Clinic', 'genes', 'Genetics', 'Other']
    ));
    expertiseImportRun([expertisePost(526, 'genes', [], ['title' => 'Genetics', 'content' => '<p>Text.</p>'])]);

    expect(array_column((array) expertiseData('genes')['page_builder'], 'block_heading'))->toBe(['Other']);
});

it("takes out the rows an earlier import built, also for a bar that has moved to the area's own bars (#1366)", function (): void {
    $parser = new XmlParser;
    $parser->parse(MigrationApiFixtures::wxr(['expertise' => [], 'attachment' => []], []));
    $former = (new PageContentImporter)->import('<p>Before.</p>'.expertiseCtaBlock().'<p>After.</p>', new ContentProcessor, 'default', new AssetImporter, new BufferedOutput, $parser, 'Surgery', '530', '', [], 'clinical_expertise', 'surgery', 'id')['data']['page_builder'] ?? [];

    expect(array_column($former, 'type'))->toBe(['uamsweb_block_content', 'uamsweb_block_cta', 'uamsweb_block_content']);

    $post = expertisePost(530, 'surgery', [
        'expertise_cta' => '1',
        'expertise_cta_0_cta_bar_heading' => 'Make a Referral',
        'expertise_cta_0_cta_bar_action_type' => 'phone',
        'expertise_cta_0_cta_bar_phone' => '501-686-8000',
    ], ['content' => '<p>Before.</p><p>After.</p>']);
    expertiseImportRun([$post]);
    expertiseSaveRows('surgery', $former);
    expertiseImportRun([$post]);

    expect(expertiseData('surgery')['page_builder'])->toBeNull()
        ->and(expertiseEntry('surgery')->get('cta'))->toHaveCount(1)
        ->and(expertiseDetails('expertise_values_to_check'))->toBe([]);
});

it('notes text that the blueprint has no field for (#1366)', function (): void {
    $blueprint = BlueprintFacade::find('collections.clinical_expertise.clinical_expertise');
    \assert($blueprint instanceof Blueprint);
    $blueprint->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]);
    $blueprint->save();

    expertiseImportRun([expertisePost(525, 'neurology', [], ['content' => '<p>Text.</p>']), expertisePost(531, 'neurosurgery', [], ['content' => '<p>Text.</p>']), expertisePost(529, 'bare')]);

    expect(expertiseDetails('expertise_values_to_check'))
        ->toBe(array_fill(0, 2, 'content: the clinical_expertise blueprint has no content field, so the text does not show'));
});

it('links each related post to the entry it was imported as, and reports a post with no entry', function (): void {
    // One imported target per relationship's collection, carrying its WordPress post id
    $targets = ['people' => 6001, 'clinical_locations' => 6002, 'clinical_expertise' => 6003, 'clinical_resources' => 6004, 'clinical_conditions' => 6005, 'clinical_services' => 6006];

    foreach ($targets as $handle => $postId) {
        if (! CollectionFacade::find($handle) instanceof Collection) {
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
        $entry->slug("target-{$handle}");
        $entry->data(['title' => $handle, 'wordpress_source' => ['site' => 'uamshealth.com', 'id' => $postId, 'type' => 'post']]);
        $entry->save();
    }

    expertiseImportRun([expertisePost(519, 'cardiology', [
        'physician_expertise' => serialize(['6001', '6999']),
        'location_expertise' => serialize([6002]),
        'expertise_associated' => serialize(['6003']),
        'expertise_clinical_resources' => '6004',
        'expertise_conditions_cpt' => serialize(['6005', '6005']),
        'expertise_treatments_cpt' => serialize(['6006']),
    ])]);

    // The final pass reports the link to a provider the run never read (#816)
    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);
    $entry = expertiseEntry('cardiology');
    $missing = ImportWarningManager::getWarnings('content', 'expertise_values_not_imported');

    expect($entry->get('clinical_providers'))->toBe(['people-target'])
        ->and($entry->get('clinical_locations'))->toBe(['clinical_locations-target'])
        ->and($entry->get('clinical_expertise_related'))->toBe(['clinical_expertise-target'])
        ->and($entry->get('clinical_resources'))->toBe(['clinical_resources-target'])
        ->and($entry->get('clinical_conditions'))->toBe(['clinical_conditions-target'])
        ->and($entry->get('clinical_services'))->toBe(['clinical_services-target'])
        ->and(array_column($missing, 'detail'))->toBe(['physician_expertise: 1 link to posts that are not people posts in this run'])
        ->and(array_column($missing, 'collection'))->toBe(['clinical_expertise'])
        ->and(array_column($missing, 'post_ids'))->toBe([['6999']]);
});

it('links two areas that name each other in the import that writes them, never saving one without its link once both exist (#1259)', function (): void {
    // Each save, with the related areas it stores: a host that keeps both sides alike removes what a save leaves out
    $saves = new ArrayObject;
    Event::listen(EntrySaved::class, static function (EntrySaved $event) use ($saves): void {
        $entry = $event->entry;

        if ($entry instanceof Entry && $entry->collectionHandle() === 'clinical_expertise') {
            $saves->append([$entry->id(), $entry->get('clinical_expertise_related')]);
        }
    });

    // The command names the source site from the export; the final pass keeps nothing without it
    ProcessingContext::setSourceSite('https://example.test');
    expertiseImportRun([
        expertisePost(10861, 'breast-care', ['expertise_associated' => serialize(['58391'])]),
        expertisePost(58391, 'gynecology', ['expertise_associated' => serialize(['10861'])]),
    ]);
    (new DeferredProcessingCoordinator)->processFinal('default', new BufferedOutput);

    $first = expertiseEntry('breast-care');
    $second = expertiseEntry('gynecology');

    expect($saves->getArrayCopy())->toBe([
        // The area it names does not exist yet
        [$first->id(), null],
        [$second->id(), [$first->id()]],
        [$first->id(), [$second->id()]],
    ])
        ->and($first->get('clinical_expertise_related'))->toBe([$second->id()])
        ->and($second->get('clinical_expertise_related'))->toBe([$first->id()])
        ->and($first->get('wordpress_unresolved_references'))->toBeNull()
        ->and($second->get('wordpress_unresolved_references'))->toBeNull()
        ->and(ImportWarningManager::getWarnings('content', 'expertise_values_not_imported'))->toBe([]);
});

it('resolves the clinical titles to the specializations carrying their NUCC codes, and reports a code no entry carries', function (): void {
    $collection = CollectionFacade::make('clinical_specializations');
    $collection->sites(['default']);
    $collection->save();

    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->id('cs-cardiology');
    $entry->collection('clinical_specializations');
    $entry->locale('default');
    $entry->slug('cardiovascular-disease');
    $entry->data(['title' => 'Cardiovascular Disease', 'code' => '207RC0000X']);
    $entry->save();

    $titles = [
        MigrationApiFixtures::record('terms/clinical_title', ['id' => 71, 'term_taxonomy_id' => 71, 'slug' => 'cardiologist', 'name' => 'Cardiologist', 'meta' => ['clinical_specialization_code' => ['207RC0000X']]]),
        MigrationApiFixtures::record('terms/clinical_title', ['id' => 72, 'term_taxonomy_id' => 72, 'slug' => 'hepatologist', 'name' => 'Hepatologist', 'meta' => ['clinical_specialization_code' => ['207RI0008X']]]),
    ];

    expertiseImportRun([expertisePost(520, 'heart', ['schema_nucc_multiple' => serialize(['71', '72'])])], terms: ['clinical_title' => $titles]);

    $missing = ImportWarningManager::getWarnings('content', 'expertise_values_not_imported');

    expect(expertiseEntry('heart')->get('clinical_specializations'))->toBe(['cs-cardiology'])
        ->and(array_column($missing, 'detail'))->toBe(["schema_nucc_multiple: clinical title 'hepatologist' (Hepatologist) has the taxonomy code 207RI0008X, which no clinical_specializations entry carries"]);
});

it('leaves a saved area unprocessed under "Skip matching files", still registering its URL', function (): void {
    $link = 'https://example.test/expertise/kept/';
    expertiseImportRun([expertisePost(519, 'kept', [], ['link' => $link, 'excerpt' => 'First.'])]);
    LinkProcessor::clearDeferredData();

    $run = expertiseImportRun([expertisePost(519, 'kept', [], ['link' => $link, 'excerpt' => 'Second.'])], 'Skip matching files');

    expect(expertiseEntry('kept')->get('excerpt'))->toBe('First.')
        ->and($run['output'])->toContain('as it already exists')
        ->and($run['output'])->not->toContain("Processing area of expertise 'kept")
        ->and(new ReflectionProperty(LinkProcessor::class, 'urlToPostIdMap')->getValue())->toMatchArray([$link => '519']);
});

it('imports an area under "Skip matching files" when none exists yet', function (): void {
    $run = expertiseImportRun([expertisePost(520, 'new-one', [], ['excerpt' => 'New.'])], 'Skip matching files');

    expect(expertiseEntry('new-one')->get('excerpt'))->toBe('New.')
        ->and($run['output'])->toContain("Processing area of expertise 'new-one")
        ->and($run['output'])->not->toContain('already exists');
});

it('imports a saved area again under "Overwrite matching files"', function (): void {
    expertiseImportRun([expertisePost(521, 'again', [], ['excerpt' => 'First.'])]);

    $run = expertiseImportRun([expertisePost(521, 'again', [], ['excerpt' => 'Second.'])]);

    // Only the skip path leaves out the processing line, so its presence shows the second run was not skipped
    expect($run['output'])->toContain("Processing area of expertise 'again")
        ->and($run['output'])->not->toContain('already exists');
});

it('registers each area URL and page link, records its id, redirect values and update time, and titles an untitled one', function (): void {
    $run = expertiseImportRun([
        expertisePost(522, 'allergy', [], ['link' => 'https://example.test/expertise/allergy/', 'date_modified' => '2025-06-07 08:09:10', 'date_modified_gmt' => '2025-06-07 08:09:10']),
        expertisePost(523, 'untitled-one', [], ['title' => '', 'link' => 'https://example.test/expertise/untitled-one/']),
    ]);
    $allergy = expertiseEntry('allergy');
    $page = $run['pages']['523'] ?? null;

    expect(is_array($page) ? ($page['title'] ?? null) : null)->toBe('Untitled Area of expertise')
        ->and(new ReflectionProperty(LinkProcessor::class, 'urlToPostIdMap')->getValue())->toMatchArray([
            'https://example.test/expertise/allergy/' => '522',
            'https://example.test/expertise/untitled-one/' => '523',
        ])
        ->and(ProcessingContext::getWordPressPageLink())->toBe('https://example.test/expertise/untitled-one/')
        ->and($run['output'])->toContain("Processing area of expertise 'allergy")
        ->and($allergy->id())->not->toBe($allergy->slug())
        ->and($allergy->get('title'))->toBe('Allergy')
        ->and($allergy->get('original_wordpress_url'))->toBe('https://example.test/expertise/allergy/')
        ->and($allergy->get('wordpress_post_id'))->toBeNull()
        ->and($allergy->get('wordpress_author_login'))->toBe('example-author-1')
        ->and($allergy->get('wordpress_source'))->toBe(['site' => 'example.test', 'id' => 522, 'type' => 'post'])
        ->and($allergy->get('updated_at'))->toBe(WordPressTime::fromLocal('2025-06-07 08:09:10')->getTimestamp());
});

it('resolves the page content and CTA bars against the entry being imported', function (): void {
    expertiseImportRun([expertisePost(524, 'dermatology')]);

    expect(ProcessingContext::getStatamicEntryId())->toBe(expertiseEntry('dermatology')->id())
        ->and(ProcessingContext::getCollectionHandle())->toBe('clinical_expertise');
});

it('reports page content that converts to nothing, and writes none', function (): void {
    expertiseImportRun([expertisePost(526, 'scripted', [], ['content' => '<script>alert(1)</script>'])]);

    expect(array_column(ImportWarningManager::getWarnings('content', 'expertise_values_not_imported'), 'detail'))
        ->toBe(['content: the page content converted to nothing'])
        ->and(expertiseData('scripted'))->toHaveKey('content')->and(expertiseData('scripted')['content'])->toBeNull();
});

it('carries no ShowPeople shortcodes, categories or tags', function (): void {
    $creator = new ExpertiseEntryCreator;

    expect($creator->hasShowPeople())->toBeFalse()
        ->and($creator->getPostCategories())->toBe([])
        ->and($creator->getPostTags())->toBe([]);
});

/**
 * An entry's same-as rows.
 *
 * @param  Entry  $entry  The entry
 * @return list<array<mixed, mixed>> The rows
 */
function expertiseSameAs(Entry $entry): array
{
    $rows = $entry->get('same_as');

    return is_array($rows) ? array_values(array_filter($rows, is_array(...))) : [];
}

/**
 * Give the `clinical_expertise` test blueprint the featured image credit toggle.
 */
function expertiseCreditToggle(): void
{
    $blueprint = BlueprintFacade::find('collections.clinical_expertise.clinical_expertise');
    expect($blueprint)->toBeInstanceOf(Blueprint::class);

    if ($blueprint instanceof Blueprint) {
        $blueprint->setContents(['fields' => [
            ['handle' => 'title', 'field' => ['type' => 'text']],
            ['handle' => 'content', 'field' => ['type' => 'bard']],
            ['handle' => 'featured_image_credit_query', 'field' => ['type' => 'toggle']],
        ]]);
        $blueprint->save();
    }
}

/**
 * An attachment record whose file is at the given URL, with an optional photo credit.
 *
 * @param  int  $id  The attachment id
 * @param  string  $url  The file's URL, empty for one that does not import
 * @param  ?string  $credit  The `_media_credit` value, or null for none
 * @return array<string, mixed> The record
 */
function expertiseImage(int $id, string $url, ?string $credit = null): array
{
    return MigrationApiFixtures::post('attachment', [
        'id' => $id,
        'slug' => "image-{$id}",
        'attachment' => ['url' => $url],
        // With no file URL the import falls back to the link, so both are empty for one that does not import
        ...($url === '' ? ['link' => ''] : []),
        ...($credit === null ? [] : ['meta' => ['_media_credit' => [$credit]]]),
    ]);
}

it('sets the credit toggle on an area of expertise whose featured image carries a credit, where the blueprint carries it (#789)', function (): void {
    expertiseCreditToggle();

    expertiseImportRun([expertisePost(531, 'credited', ['_thumbnail_id' => '9401'])], 'Overwrite matching files', [
        expertiseImage(9401, 'https://example.test/wp-content/uploads/credited.jpg', 'A. Photographer'),
    ]);

    $entry = expertiseEntry('credited');

    expect($entry->get('featured_image_16_9'))->toBe('https://example.test/wp-content/uploads/credited.jpg')
        ->and($entry->get('featured_image_credit_query'))->toBeTrue();
});

it(
    'leaves the credit toggle off an area of expertise whose featured image has no credit, or did not import (#789)',
    function (array $meta, array $attachments): void {
        /** @var array<string, string> $meta */
        /** @var list<array<string, mixed>> $attachments */
        expertiseCreditToggle();

        expertiseImportRun([expertisePost(532, 'uncredited', $meta)], 'Overwrite matching files', $attachments);

        expect(expertiseData('uncredited'))->toHaveKey('featured_image_credit_query')->and(expertiseData('uncredited')['featured_image_credit_query'])->toBeNull();
    }
)->with([
    'no credit' => [['_thumbnail_id' => '9402'], [expertiseImage(9402, 'https://example.test/wp-content/uploads/plain.jpg')]],
    'no featured image' => [[], []],
    'a credited image that does not import' => [['_thumbnail_id' => '9402'], [expertiseImage(9402, '', 'A. Photographer')]],
    'only a section image credited' => [
        ['_thumbnail_id' => '9402', 'expertise_locations_fpage_featured_image' => '9403'],
        [
            expertiseImage(9402, 'https://example.test/wp-content/uploads/plain.jpg'),
            expertiseImage(9403, 'https://example.test/wp-content/uploads/section.jpg', 'A. Photographer'),
        ],
    ],
]);

it('leaves the credit toggle off an area of expertise whose blueprint does not carry it, as the host blueprint does not (#789)', function (): void {
    expertiseImportRun([expertisePost(533, 'bare', ['_thumbnail_id' => '9404'])], 'Overwrite matching files', [
        expertiseImage(9404, 'https://example.test/wp-content/uploads/credited.jpg', 'A. Photographer'),
    ]);

    $entry = expertiseEntry('bare');

    expect($entry->get('featured_image_16_9'))->toBe('https://example.test/wp-content/uploads/credited.jpg')
        ->and($entry->has('featured_image_credit_query'))->toBeFalse();
});

it('notes each area of expertise it reads, so a link to one is reported against the item that holds it (#816)', function (): void {
    expertiseImportRun([expertisePost(521, 'noted-area', [], ['status' => 'draft'])]);
    UnresolvedFindADocLinks::add('treatment_values_not_imported', 'clinical_services', 'Treatment', 'default', '9', 'Treatment 9', [
        ['key' => 'treatment_link', 'collection' => 'clinical_expertise', 'posts' => ['521']],
    ]);

    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);

    expect(array_column(ImportWarningManager::getWarnings('content', 'treatment_values_not_imported'), 'detail'))
        ->toBe(['treatment_link: post 521 has no clinical_expertise entry']);
});

it('reports a link value that is not a list of post ids, naming the area (#816)', function (): void {
    expertiseImportRun([expertisePost(522, 'gout-care', ['expertise_associated' => 'not-a-list'])]);

    expect(array_column(ImportWarningManager::getWarnings('content', 'expertise_values_not_imported'), 'detail'))
        ->toBe(["expertise_associated: 'not-a-list' is not a list of post ids"])
        ->and(array_column(ImportWarningManager::getWarnings('content', 'expertise_values_not_imported'), 'post_id'))->toBe(['522']);
});

it('leaves an area the site refused to save out of the tree, reporting it (#837)', function (): void {
    Event::listen(EntrySaving::class, static fn (): bool => false);

    $run = expertiseImportRun([expertisePost(509, 'refused')]);

    expect($run['pages'])->toBe([])
        ->and(ImportWarningManager::getWarnings('content', 'save_refused'))->toHaveCount(1)
        ->and($run['output'])->not->toContain("Created entry 'refused'");
});

/**
 * The saved tree of `clinical_expertise`, giving the collection a structure first when it has none.
 */
function expertiseTree(): CollectionTree
{
    $collection = CollectionFacade::findByHandle('clinical_expertise');

    if (! $collection instanceof EntryCollection) {
        throw new RuntimeException('The test collection was not created.');
    }

    if ($collection->hasStructure() !== true) {
        $collection->structureContents(['root' => false]);
        $collection->save();
    }

    $structure = $collection->structure();
    $tree = $structure instanceof CollectionStructure ? ($structure->in('default') ?? $structure->makeTree('default', [])) : null;

    if (! $tree instanceof CollectionTree) {
        throw new RuntimeException('The test collection has no tree.');
    }

    return $tree;
}

/**
 * Import areas and build the tree, as a fresh run does.
 *
 * @param  list<array<string, mixed>>  $posts  The area records
 * @param  string  $behavior  The entry overwrite behavior
 */
function expertiseImportTree(array $posts, string $behavior = 'Overwrite matching files'): void
{
    expertiseTree();

    $run = expertiseImportRun($posts, $behavior);
    TreeBuilder::resetProcessedCollections();
    app(TreeBuilder::class)->buildAndSaveTree('default', 'expertise', 'clinical_expertise', $run['pages'], new BufferedOutput, 'https://example.test');
    TreeBuilder::resetProcessedCollections();
}

/**
 * The entry ID of an area's parent in the tree.
 *
 * @param  string  $slug  The area's slug
 */
function expertiseTreeParent(string $slug): ?string
{
    $parent = expertiseEntry($slug)->parent();
    $reference = $parent instanceof Page ? $parent->reference() : null;

    return is_string($reference) ? $reference : null;
}

it('keeps an area moved in Statamic in place, and moves one that moved in WordPress (#1023)', function (string $behavior, bool $partial, string $excerpt): void {
    $heart = static fn (int $parent, string $excerpt): array => expertisePost(603, 'heart-failure', [], ['parent' => $parent, 'excerpt' => $excerpt]);
    $others = [expertisePost(601, 'cardiology'), expertisePost(602, 'surgery')];
    expertiseImportTree([...$others, $heart(601, 'First.')]);
    $surgery = expertiseEntry('surgery')->id();
    expect(expertiseTreeParent('heart-failure'))->toBe(expertiseEntry('cardiology')->id());

    $tree = expertiseTree();
    $tree->tree([
        ['entry' => expertiseEntry('cardiology')->id()],
        ['entry' => $surgery, 'children' => [['entry' => expertiseEntry('heart-failure')->id()]]],
    ]);
    $tree->save();

    expertiseImportTree([...($partial ? [] : $others), $heart(601, 'Second.')], $behavior);

    expect(expertiseTreeParent('heart-failure'))->toBe($surgery)
        ->and(expertiseEntry('heart-failure')->get('excerpt'))->toBe($excerpt);

    expertiseImportTree([...($partial ? [] : $others), $heart(0, 'Second.')], $behavior);

    expect(expertiseTreeParent('heart-failure'))->toBeNull()
        ->and(expertiseEntry('heart-failure')->get('excerpt'))->toBe($excerpt)
        ->and(expertiseEntry('heart-failure')->get('wordpress_parent'))->toBe(0);
})->with([
    'skipping, every area' => ['Skip matching files', false, 'First.'],
    'skipping, that area alone' => ['Skip matching files', true, 'First.'],
    'overwriting, that area alone' => ['Overwrite matching files', true, 'Second.'],
]);

/**
 * The data of the one `clinical_expertise` entry whose slug starts with the given slug.
 *
 * @param  string  $slug  The slug
 * @return array<array-key, mixed> The entry data, null values included
 */
function expertiseData(string $slug): array
{
    $data = expertiseEntry($slug)->data();
    \assert($data instanceof SupportCollection);

    return $data->all();
}

it('writes every field it owns as null for an area with no values, so an overwrite clears them (#1187)', function (): void {
    expertiseImportRun([expertisePost(540, 'empty-area', [], ['content' => '', 'excerpt' => '', 'author' => null])]);

    $data = expertiseData('empty-area');
    $sections = ['clinical_providers', 'clinical_locations', 'clinical_expertise_descendant', 'clinical_expertise_related', 'clinical_resources'];
    $fields = [
        'featured_image_16_9', 'excerpt', 'alternate_name', 'same_as', 'video_url', 'podcast_topic_name_uams_health_talk',
        'clinical_conditions_services_fpage_intro', 'clinical_conditions_fpage_intro', 'clinical_services_fpage_intro',
        'schema_medical_specialty', 'schema_medicine_system', 'regions',
        'clinical_providers', 'clinical_locations', 'clinical_expertise_related', 'clinical_resources', 'clinical_conditions', 'clinical_services',
        'clinical_specializations', 'content', 'page_builder', 'cta', 'wordpress_author_login',
    ];

    foreach ($sections as $section) {
        $fields = [...$fields, "{$section}_fpage_intro", "{$section}_fpage_excerpt", "{$section}_fpage_excerpt_query", "{$section}_fpage_featured_image"];
    }

    // Each key present and null, not left out, or an overwrite would keep a stale value
    foreach ($fields as $field) {
        expect($data)->toHaveKey($field)->and($data[$field])->toBeNull();
    }
});
