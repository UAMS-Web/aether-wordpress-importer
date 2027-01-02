<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\UnresolvedFindADocLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ConditionEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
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
 * Imports Find-a-Doc conditions into `clinical_conditions` through the production creator (wordpress-importer#3).
 *
 * The posts start from the captured migration API fixture (`posts/condition.json`)
 * and go through the WXR materializer, as an API-sourced run does.
 *
 * Base class: `StatamicTestCase` (`tests/Integration`). A real collection and
 * blueprint are reachable under Testbench, so this runs in the standalone gate.
 *
 * @command  php vendor/bin/pest tests/Integration/ConditionImportTest.php
 */
uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    UnresolvedFindADocLinks::clear();
    config(['statamic.search.indexes' => []]);

    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
    ]);

    $collection = CollectionFacade::make('clinical_conditions');
    $collection->sites(['default']);
    $collection->save();

    // `another` sorts first, so an entry saved without naming `clinical_condition` lands on it
    foreach (['another', 'clinical_condition'] as $handle) {
        $blueprint = BlueprintFacade::make($handle);
        $blueprint->setNamespace('collections.clinical_conditions');
        $blueprint->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]);
        $blueprint->save();
    }

    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    UnresolvedFindADocLinks::clear();
    LinkProcessor::clearDeferredData();
    BaseEntryCreator::clearTaxonomyCaches();
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearXmlPath();
    ProcessingContext::clearWordPressPageLink();

    foreach (['collections.clinical_conditions.another', 'collections.clinical_conditions.clinical_condition'] as $handle) {
        $blueprint = BlueprintFacade::find($handle);

        if ($blueprint instanceof Blueprint) {
            $blueprint->delete();
        }
    }
});

it('gives a slug-less draft a slug a published condition of the same title does not hold (#894)', function (): void {
    // The draft comes first, so only the slugs read from the export can move it
    $posts = [
        MigrationApiFixtures::post('condition', ['id' => 9001, 'slug' => '', 'title' => 'Shoulder Arthritis', 'status' => 'draft', 'content' => '', 'excerpt' => '', 'meta' => []]),
        MigrationApiFixtures::post('condition', ['id' => 9002, 'slug' => 'shoulder-arthritis', 'title' => 'Shoulder Arthritis', 'status' => 'publish', 'content' => '', 'excerpt' => '', 'meta' => []]),
    ];

    conditionImportRun($posts);

    expect(SlugsByPostId::in('clinical_conditions'))->toBe([9001 => 'shoulder-arthritis-9001', 9002 => 'shoulder-arthritis']);
});

/**
 * Run the condition creator over a materialized export.
 *
 * @param  list<array<string, mixed>>  $posts  The condition records
 * @param  string  $behavior  The entry overwrite behavior
 * @return string The console output
 */
function conditionImportRun(array $posts, string $behavior = 'Overwrite matching files'): string
{
    return conditionImportPages($posts, $behavior)['output'];
}

/**
 * Run the condition creator over a materialized export, keeping the page data it returns.
 *
 * @param  list<array<string, mixed>>  $posts  The condition records
 * @param  string  $behavior  The entry overwrite behavior
 * @return array{output: string, pageData: array<int|string, mixed>} The console output and the page data
 */
function conditionImportPages(array $posts, string $behavior = 'Overwrite matching files'): array
{
    $parser = new XmlParser;
    $parser->parse(MigrationApiFixtures::wxr(['condition' => $posts]));

    $output = new BufferedOutput;
    $creator = new ConditionEntryCreator;
    $creator->setEntryOverwriteBehavior($behavior);

    $pageData = $creator->createEntries('default', 'clinical_conditions', $parser, new AssetImporter, $output, new MetadataMapper, new ContentProcessor);

    return ['output' => $output->fetch(), 'pageData' => $pageData];
}

/**
 * The title of each page in the creator's page data, by post id.
 *
 * @param  array<int|string, mixed>  $pageData  The page data
 * @return array<int|string, mixed> The titles
 */
function conditionPageTitles(array $pageData): array
{
    return array_map(static fn (mixed $page): mixed => \is_array($page) ? $page['title'] ?? null : null, $pageData);
}

/**
 * The one `clinical_conditions` entry whose slug starts with the given slug.
 *
 * @param  string  $slug  The slug
 * @return Entry The entry
 */
function conditionEntry(string $slug): Entry
{
    $matches = [];

    foreach (EntryFacade::all() as $entry) {
        if ($entry instanceof Entry && $entry->collectionHandle() === 'clinical_conditions' && is_string($entry->slug()) && str_starts_with($entry->slug(), $slug)) {
            $matches[] = $entry;
        }
    }

    expect($matches)->toHaveCount(1);

    $entry = $matches[0] ?? null;

    if (! $entry instanceof Entry) {
        throw new RuntimeException("No clinical_conditions entry for '{$slug}'.");
    }

    return $entry;
}

/**
 * The data of the one `clinical_conditions` entry whose slug starts with the given slug.
 *
 * @param  string  $slug  The slug
 * @return array<array-key, mixed> The entry data, null values included
 */
function conditionData(string $slug): array
{
    $data = conditionEntry($slug)->data();
    \assert($data instanceof Collection);

    return $data->all();
}

it('writes every field it owns as null for a condition with no values, so an overwrite clears them (#1186)', function (): void {
    conditionImportRun([MigrationApiFixtures::post('condition', ['id' => 340, 'slug' => 'empty-condition', 'title' => 'Empty Condition', 'author' => null, 'content' => '', 'meta' => []])]);

    $data = conditionData('empty-condition');

    // Each key present and null, not left out, or an overwrite would keep a stale value
    foreach ([
        'alternate_name', 'same_as', 'schema_additional_type', 'schema_code', 'excerpt', 'schema_infectious_agent', 'schema_infectious_agent_class', 'searchable',
        'clinical_services', 'clinical_expertise', 'clinical_locations', 'clinical_providers', 'clinical_resources',
        'schema_primary_prevention', 'schema_secondary_prevention', 'schema_possible_treatment', 'schema_typical_test',
        'page_builder', 'wordpress_author_login',
    ] as $field) {
        expect($data)->toHaveKey($field)->and($data[$field])->toBeNull();
    }

    // The schema type always has a value, so it is never written empty
    expect($data['schema_type'] ?? null)->toBe(['selections' => ['MedicalCondition'], 'value' => 'MedicalCondition']);
});

it('imports each condition on the clinical_condition blueprint, publishing only the published one', function (): void {
    conditionImportRun([
        MigrationApiFixtures::post('condition', ['id' => 301, 'slug' => 'heart-attack', 'title' => 'Heart Attack', 'meta' => []]),
        MigrationApiFixtures::post('condition', ['id' => 302, 'slug' => 'old-condition', 'title' => 'Old Condition', 'status' => 'draft', 'meta' => []]),
    ]);

    $entry = conditionEntry('heart-attack');
    $blueprint = $entry->blueprint();

    expect($blueprint instanceof Blueprint ? $blueprint->handle() : null)->toBe('clinical_condition')
        ->and($entry->get('title'))->toBe('Heart Attack')
        ->and($entry->published())->toBeTrue()
        ->and($entry->id())->toBeString()->toContain('-301-')
        ->and($entry->get('schema_type'))->toBe(['selections' => ['MedicalCondition'], 'value' => 'MedicalCondition'])
        ->and(conditionEntry('old-condition')->published())->toBeFalse();
});

it('maps the condition values from their postmeta keys', function (): void {
    conditionImportRun([MigrationApiFixtures::post('condition', [
        'id' => 303,
        'slug' => 'covid-19',
        'title' => 'COVID-19',
        'content' => '',
        'meta' => [
            'condition_alternate' => ['1'],
            'condition_alternate_0_text' => ['Coronavirus disease 2019'],
            'condition_short_desc' => ['A respiratory illness.'],
            'condition_searchable' => ['1'],
            'schema_medicalcondition_subtype' => ['InfectiousDisease'],
            'schema_infectiousagent' => ['SARS-CoV-2'],
            'condition_schema_infectiousagentclass_schema_infectiousagentclass' => ['Virus'],
            'schema_medicalcode' => ['1'],
            'schema_medicalcode_0_schema_medicalcode_codingsystem' => ['ICD-10-CM'],
            'schema_medicalcode_0_schema_medicalcode_codevalue' => ['U07.1'],
            'schema_medicalcode_0_schema_medicalcode_name' => ['COVID-19, virus identified'],
        ],
    ])]);

    $entry = conditionEntry('covid-19');
    $alternate = $entry->get('alternate_name');
    $codes = $entry->get('schema_code');

    expect(is_array($alternate) ? array_column($alternate, 'text') : null)->toBe(['Coronavirus disease 2019'])
        ->and($entry->get('excerpt'))->toBe('A respiratory illness.')
        ->and($entry->get('searchable'))->toBeTrue()
        ->and($entry->get('schema_type'))->toBe(['selections' => ['MedicalCondition', 'InfectiousDisease'], 'value' => 'InfectiousDisease'])
        ->and($entry->get('schema_infectious_agent'))->toBe('SARS-CoV-2')
        ->and($entry->get('schema_infectious_agent_class'))->toBe('Virus')
        ->and(is_array($codes) ? array_column($codes, 'codingsystem') : null)->toBe(['ICD-10-CM-code'])
        ->and(ImportWarningManager::getWarnings('content', 'condition_values_not_imported'))->toBe([]);
});

it('puts a block or classic body in one page builder row headed by the title, hidden (#1035)', function (string $content): void {
    conditionImportRun([MigrationApiFixtures::post('condition', ['id' => 330, 'slug' => 'described', 'title' => 'Described', 'content' => $content, 'meta' => []])]);

    $rows = conditionEntry('described')->get('page_builder');
    $row = \is_array($rows) ? $rows[0] ?? null : null;

    expect($rows)->toHaveCount(1)
        ->and(\is_array($row) ? [$row['type'] ?? null, $row['block_heading'] ?? null, $row['hide_block_heading'] ?? null] : null)->toBe(['uamsweb_block_content', 'Described', true])
        ->and(json_encode(\is_array($row) ? $row['body'] ?? null : null))->toContain('About this condition.')
        ->and(json_encode($rows))->not->toContain('Placeholder');
})->with([
    'block markup' => ["<!-- wp:paragraph -->\n<p>About this condition.</p>\n<!-- /wp:paragraph -->"],
    'classic HTML' => ['<h2>Overview</h2><p>About this condition.</p>'],
]);

it('adds no row for an empty body (#1035)', function (string $content): void {
    conditionImportRun([MigrationApiFixtures::post('condition', ['id' => 330, 'slug' => 'blank', 'title' => 'Blank', 'content' => $content, 'meta' => []])]);

    expect(conditionData('blank'))->toHaveKey('page_builder')->and(conditionData('blank')['page_builder'])->toBeNull();
})->with(['', '<p> </p>', "<!-- wp:paragraph -->\n<p></p>\n<!-- /wp:paragraph -->"]);

it('imports the ACF blocks of a body as rows, and names one with no destination (#1332)', function (): void {
    conditionImportRun([MigrationApiFixtures::post('condition', ['id' => 330, 'slug' => 'blocks', 'title' => 'Blocks', 'content' => "<p>About this condition.</p>\n<!-- wp:acf/cta {\"name\":\"acf/cta\",\"data\":{\"cta_bar_heading\":\"Make a Referral\",\"cta_bar_body\":\"Fax the form.\",\"cta_bar_action_type\":\"url\",\"cta_bar_button_text\":\"Get the form\",\"cta_bar_button_url\":{\"title\":\"\",\"url\":\"https://example.test/form\",\"target\":\"\"}}} /-->\n<!-- wp:acf/unknown {\"name\":\"acf/unknown\"} /-->", 'meta' => []])]);

    $rows = conditionEntry('blocks')->get('page_builder');

    expect(is_array($rows) ? array_column($rows, 'type') : null)->toBe(['uamsweb_block_content', 'uamsweb_block_cta'])
        ->and(array_column(ImportWarningManager::getWarnings('content', 'condition_values_not_imported'), 'detail'))
        ->toContain('content: ACF blocks not imported (acf/unknown)');
});

it('reports each value left out and each value to check, naming the condition', function (): void {
    $output = conditionImportRun([MigrationApiFixtures::post('condition', [
        'id' => 304,
        'slug' => 'with-body',
        'title' => 'With Body',
        'content' => '<p>About this condition.</p>',
        'meta' => ['condition_searchable' => ['maybe'], 'condition_short_desc' => [str_repeat('a', 161)]],
    ])]);

    $missing = ImportWarningManager::getWarnings('content', 'condition_values_not_imported');
    $check = ImportWarningManager::getWarnings('content', 'condition_values_to_check');

    expect(array_column($missing, 'detail'))->toBe(["condition_searchable: 'maybe' is not 0 or 1"])
        ->and(array_column($missing, 'post_id'))->toBe(['304'])
        ->and(array_column($missing, 'title'))->toBe(['With Body'])
        ->and(array_column($check, 'detail'))->toBe(['excerpt: longer than 160 characters (161)'])
        ->and($output)->toContain("Condition 304 'With Body': excerpt: longer than 160 characters (161).");
});

it('leaves out a medical code row the field cannot hold, reporting it with the condition and the value', function (): void {
    conditionImportRun([MigrationApiFixtures::post('condition', [
        'id' => 307,
        'slug' => 'unlisted-code',
        'title' => 'Unlisted code',
        'content' => '',
        'meta' => [
            'schema_medicalcode' => ['2'],
            'schema_medicalcode_0_schema_medicalcode_codingsystem' => ['LOINC'],
            'schema_medicalcode_0_schema_medicalcode_codevalue' => ['1234-5'],
            'schema_medicalcode_0_schema_medicalcode_name' => ['A test'],
            'schema_medicalcode_1_schema_medicalcode_codingsystem' => ['MeSH'],
            'schema_medicalcode_1_schema_medicalcode_codevalue' => ['D009203'],
        ],
    ])]);

    expect(ImportWarningManager::getWarnings('content', 'condition_values_not_imported'))->toBe([
        ['site' => 'default', 'post_id' => '307', 'title' => 'Unlisted code', 'detail' => "schema_medicalcode_0_schema_medicalcode_codingsystem: 'LOINC' is not one of DiseasesDB, ICD-10-CM, ICD-10-PCS, ICD-11, ICHI, ICPC-3, MeSH, SNOMED-CT, RxNorm, so the row is not imported"],
        ['site' => 'default', 'post_id' => '307', 'title' => 'Unlisted code', 'detail' => 'schema_medicalcode_1: not imported without name, which the field requires'],
    ])
        ->and(conditionData('unlisted-code'))->toHaveKey('schema_code')->and(conditionData('unlisted-code')['schema_code'])->toBeNull();
});

it('reports a repeater count that is not digits, naming the condition, the key and the count', function (): void {
    $output = conditionImportRun([MigrationApiFixtures::post('condition', [
        'id' => 306,
        'slug' => 'uncounted',
        'title' => 'Uncounted',
        'content' => '',
        'meta' => [
            'condition_alternate' => ['two'],
            'condition_alternate_0_text' => ['Unread'],
            'schema_medicalcode' => ['x'],
            'schema_medicalcode_0_schema_medicalcode_name' => ['Unread'],
        ],
    ])]);

    expect(ImportWarningManager::getWarnings('content', 'condition_values_not_imported'))->toBe([
        ['site' => 'default', 'post_id' => '306', 'title' => 'Uncounted', 'detail' => "condition_alternate: row count 'two' is not digits"],
        ['site' => 'default', 'post_id' => '306', 'title' => 'Uncounted', 'detail' => "schema_medicalcode: row count 'x' is not digits"],
    ])
        ->and($output)->toContain("Condition 306 'Uncounted': condition_alternate: row count 'two' is not digits; not imported.")
        ->and(conditionData('uncounted'))->toHaveKey('alternate_name')->and(conditionData('uncounted')['alternate_name'])->toBeNull()
        ->and(conditionData('uncounted'))->toHaveKey('schema_code')->and(conditionData('uncounted')['schema_code'])->toBeNull();
});

it('leaves a saved condition alone under "Skip matching files", keeping it in the page data', function (): void {
    $link = 'https://example.test/condition/kept/';
    $post = MigrationApiFixtures::post('condition', ['id' => 305, 'slug' => 'kept', 'title' => 'Kept', 'link' => $link, 'meta' => ['condition_short_desc' => ['First.']]]);

    conditionImportRun([$post]);

    $changed = MigrationApiFixtures::post('condition', ['id' => 305, 'slug' => 'kept', 'title' => 'Kept', 'link' => $link, 'meta' => ['condition_short_desc' => ['Second.']]]);
    LinkProcessor::clearDeferredData();
    $run = conditionImportPages([$changed], 'Skip matching files');

    expect(conditionEntry('kept')->get('excerpt'))->toBe('First.')
        ->and($run['output'])->toContain('as it already exists')
        ->and($run['output'])->not->toContain("Processing condition 'kept")
        ->and(conditionPageTitles($run['pageData']))->toBe([305 => 'Kept'])
        // Conditions have no WordPress parent, so the tree builder is not asked to compare one (#1023)
        ->and($run['pageData']['305'] ?? null)->toBeArray()->not->toHaveKey('skip_existing')
        ->and(new ReflectionProperty(LinkProcessor::class, 'urlToPostIdMap')->getValue())->toMatchArray([$link => '305']);
});

it('imports a condition under "Skip matching files" when none exists yet', function (): void {
    $output = conditionImportRun([MigrationApiFixtures::post('condition', ['id' => 309, 'slug' => 'new-one', 'title' => 'New One', 'meta' => ['condition_short_desc' => ['New.']]])], 'Skip matching files');

    expect(conditionEntry('new-one')->get('excerpt'))->toBe('New.')
        ->and($output)->toContain("Processing condition 'new-one")
        ->and($output)->not->toContain('already exists');
});

it('imports a saved condition again under "Overwrite matching files"', function (): void {
    conditionImportRun([MigrationApiFixtures::post('condition', ['id' => 306, 'slug' => 'again', 'title' => 'Again', 'meta' => ['condition_short_desc' => ['First.']]])]);

    $output = conditionImportRun([MigrationApiFixtures::post('condition', ['id' => 306, 'slug' => 'again', 'title' => 'Again', 'meta' => ['condition_short_desc' => ['Second.']]])]);

    // Only the skip path leaves out the processing line, so its presence shows the second run was not skipped
    expect($output)->toContain("Processing condition 'again")
        ->and($output)->not->toContain('already exists');
});

it('registers each condition URL and page link, records its page data and redirect values, and titles an untitled one', function (): void {
    $titled = MigrationApiFixtures::post('condition', ['id' => 307, 'slug' => 'asthma', 'title' => 'Asthma', 'link' => 'https://example.test/condition/asthma/', 'date_modified' => '2025-06-07 08:09:10', 'date_modified_gmt' => '2025-06-07 08:09:10']);
    $untitled = MigrationApiFixtures::post('condition', ['id' => 308, 'slug' => 'untitled-one', 'title' => '', 'content' => '', 'link' => 'https://example.test/condition/untitled-one/']);

    $run = conditionImportPages([$titled, $untitled]);
    $asthma = conditionEntry('asthma');

    expect(conditionPageTitles($run['pageData']))->toBe([307 => 'Asthma', 308 => 'Untitled Condition'])
        ->and(new ReflectionProperty(LinkProcessor::class, 'urlToPostIdMap')->getValue())->toMatchArray([
            'https://example.test/condition/asthma/' => '307',
            'https://example.test/condition/untitled-one/' => '308',
        ])
        ->and(ProcessingContext::getWordPressPageLink())->toBe('https://example.test/condition/untitled-one/')
        ->and($run['output'])->toContain("Processing condition 'asthma")
        ->and($asthma->get('original_wordpress_url'))->toBe('https://example.test/condition/asthma/')
        ->and($asthma->get('wordpress_post_id'))->toBeNull()
        ->and($asthma->get('wordpress_author_login'))->toBe('example-author-1')
        ->and($asthma->get('wordpress_source'))->toBe(['site' => 'example.test', 'id' => 307, 'type' => 'post'])
        ->and($asthma->get('updated_at'))->toBe(WordPressTime::fromLocal('2025-06-07 08:09:10')->getTimestamp());
});

it('carries no ShowPeople shortcodes, categories or tags', function (): void {
    $creator = new ConditionEntryCreator;

    expect($creator->hasShowPeople())->toBeFalse()
        ->and($creator->getPostCategories())->toBe([])
        ->and($creator->getPostTags())->toBe([]);
});

it('links each related post to the entry it was imported as, and reports a post with no entry', function (): void {
    // One imported target per relationship's collection, carrying its WordPress post id
    $targets = ['clinical_services' => 4001, 'clinical_expertise' => 4002, 'clinical_locations' => 4003, 'people' => 4004, 'clinical_resources' => 4005];

    foreach ($targets as $handle => $postId) {
        $collection = CollectionFacade::make($handle);
        $collection->sites(['default']);
        $collection->save();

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

    conditionImportRun([MigrationApiFixtures::post('condition', [
        'id' => 310,
        'slug' => 'asthma',
        'title' => 'Asthma',
        'content' => '',
        'meta' => [
            'condition_treatments' => [serialize(['4001', '4999'])],
            'condition_expertise' => [serialize([4002])],
            'condition_locations' => ['4003'],
            'condition_physicians' => [serialize(['4004'])],
            'condition_clinical_resources' => [serialize(['4005', '4005'])],
            'condition_schema_primaryprevention' => [serialize(['4001'])],
            'condition_schema_secondaryprevention' => ['4001'],
            'condition_schema_possibletreatment' => [serialize([4001])],
            'condition_schema_typicaltest' => [serialize(['4001'])],
        ],
    ])]);

    // The final pass reports the link to a post the run never read (#816)
    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);
    $entry = conditionEntry('asthma');
    $missing = ImportWarningManager::getWarnings('content', 'condition_values_not_imported');

    expect($entry->get('clinical_services'))->toBe(['clinical_services-target'])
        ->and($entry->get('clinical_expertise'))->toBe(['clinical_expertise-target'])
        ->and($entry->get('clinical_locations'))->toBe(['clinical_locations-target'])
        ->and($entry->get('clinical_providers'))->toBe(['people-target'])
        ->and($entry->get('clinical_resources'))->toBe(['clinical_resources-target'])
        ->and($entry->get('schema_primary_prevention'))->toBe(['clinical_services-target'])
        ->and($entry->get('schema_secondary_prevention'))->toBe(['clinical_services-target'])
        ->and($entry->get('schema_possible_treatment'))->toBe(['clinical_services-target'])
        ->and($entry->get('schema_typical_test'))->toBe(['clinical_services-target'])
        ->and(array_column($missing, 'detail'))->toBe(['condition_treatments: 1 link to posts that are not clinical_services posts in this run'])
        ->and(array_column($missing, 'collection'))->toBe(['clinical_conditions'])
        ->and(array_column($missing, 'post_ids'))->toBe([['4999']]);
});

it('notes each condition it reads, so a link to one is reported against the item that holds it (#816)', function (): void {
    conditionImportRun([MigrationApiFixtures::post('condition', ['id' => 321, 'slug' => 'noted', 'title' => 'Noted', 'status' => 'draft', 'meta' => []])]);
    UnresolvedFindADocLinks::add('treatment_values_not_imported', 'clinical_services', 'Treatment', 'default', '9', 'Treatment 9', [
        ['key' => 'treatment_link', 'collection' => 'clinical_conditions', 'posts' => ['321']],
    ]);

    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);

    expect(array_column(ImportWarningManager::getWarnings('content', 'treatment_values_not_imported'), 'detail'))
        ->toBe(['treatment_link: post 321 has no clinical_conditions entry']);
});

it('reports a link value that is not a list of post ids, naming the condition (#816)', function (): void {
    conditionImportRun([MigrationApiFixtures::post('condition', ['id' => 322, 'slug' => 'gout', 'title' => 'Gout', 'meta' => ['condition_treatments' => 'not-a-list']])]);

    expect(ImportWarningManager::getWarnings('content', 'condition_values_not_imported'))->toBe([
        ['site' => 'default', 'post_id' => '322', 'title' => 'Gout', 'detail' => "condition_treatments: 'not-a-list' is not a list of post ids"],
    ]);
});

it('leaves a condition the site refused to save out of the page data, reporting it (#837)', function (): void {
    Event::listen(EntrySaving::class, static fn (): bool => false);

    $run = conditionImportPages([MigrationApiFixtures::post('condition', ['id' => 310, 'slug' => 'refused', 'title' => 'Refused'])]);

    expect($run['pageData'])->toBe([])
        ->and(ImportWarningManager::getWarnings('content', 'save_refused'))->toHaveCount(1)
        ->and($run['output'])->not->toContain("Created entry 'refused'");
});

it("imports the fields behind the page's other sections, and reports what it left out (#1427)", function (): void {
    $blueprint = BlueprintFacade::find('collections.clinical_conditions.clinical_condition');
    \assert($blueprint instanceof Blueprint);
    $blueprint->setContents(['fields' => array_map(
        static fn (string $handle): array => ['handle' => $handle, 'field' => ['type' => 'text']],
        ['title', 'video_url', 'clinical_trials', 'cta']
    )]);
    $blueprint->save();

    conditionImportRun([MigrationApiFixtures::post('condition', ['id' => 345, 'slug' => 'example-condition', 'title' => 'Example', 'content' => '', 'meta' => ['condition_podcast_name' => 'Example topic', 'condition_youtube_link' => 'https://youtu.be/abcdefghijk', 'condition_clinical_trials' => 'yes', 'condition_cta' => '3', 'condition_cta_0_cta_bar_heading' => 'One', 'condition_cta_1_cta_bar_heading' => 'Two', 'condition_cta_2_cta_bar_heading' => 'Three']])]);

    $data = conditionData('example-condition');
    $reports = json_encode(ImportWarningManager::getWarningsByCategory('content'));

    expect($data)->toHaveKey('video_url', 'https://youtu.be/abcdefghijk')
        ->toHaveKey('clinical_trials', null)
        ->not->toHaveKey('podcast_topic_name_uams_health_talk')
        ->and($data['cta'] ?? null)->toHaveCount(3)
        ->and($reports)->toContain("condition_clinical_trials: 'yes' is not 0 or 1")
        ->toContain('podcast_topic_name_uams_health_talk: the clinical_condition blueprint has no such field')
        ->toContain('condition_values_to_check')
        ->toContain('cta: 3 CTA bars, more than the field allows (2)');
});
