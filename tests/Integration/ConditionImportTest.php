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
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ConditionEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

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

/**
 * Run the condition creator over a materialized export.
 *
 * @param  list<array<string, mixed>>  $posts  The condition records
 * @param  string  $behavior  The entry overwrite behavior
 * @return string The console output
 */
function conditionImportRun(array $posts, string $behavior = 'Overwrite matching files'): string
{
    $parser = new XmlParser;
    $parser->parse(MigrationApiFixtures::wxr(['condition' => $posts]));

    // The creator converts no rich text, so the processor is never called and needs no dependencies
    $output = new BufferedOutput;
    $creator = new ConditionEntryCreator;
    $creator->setEntryOverwriteBehavior($behavior);
    $creator->createEntries('default', 'clinical_conditions', $parser, new AssetImporter, $output, new MetadataMapper, new ReflectionClass(ContentProcessor::class)->newInstanceWithoutConstructor());

    return $output->fetch();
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

    expect(array_column($missing, 'detail'))->toBe(["condition_searchable: 'maybe' is not 0 or 1", 'post body: the clinical_condition blueprint has no body field'])
        ->and(array_column($missing, 'post_id'))->toBe(['304', '304'])
        ->and(array_column($missing, 'title'))->toBe(['With Body', 'With Body'])
        ->and(array_column($check, 'detail'))->toBe(['excerpt: longer than 160 characters (161)'])
        ->and($output)->toContain("Condition 304 'With Body': post body: the clinical_condition blueprint has no body field; not imported.");
});

it('leaves a saved condition alone under "Skip matching files", keeping it in the page data', function (): void {
    $post = MigrationApiFixtures::post('condition', ['id' => 305, 'slug' => 'kept', 'title' => 'Kept', 'meta' => ['condition_short_desc' => ['First.']]]);

    conditionImportRun([$post]);

    $changed = MigrationApiFixtures::post('condition', ['id' => 305, 'slug' => 'kept', 'title' => 'Kept', 'meta' => ['condition_short_desc' => ['Second.']]]);
    $output = conditionImportRun([$changed], 'Skip matching files');

    expect(conditionEntry('kept')->get('excerpt'))->toBe('First.')
        ->and($output)->toContain('as it already exists');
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
        $entry->data(['title' => $handle, 'wordpress_post_id' => $postId]);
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
        ->and(array_column($missing, 'detail'))->toBe(['condition_treatments: post 4999 has no clinical_services entry'])
        ->and(array_column($missing, 'post_id'))->toBe(['310']);
});
