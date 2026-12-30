<?php

declare(strict_types=1);

use App\Services\BardContentSanitizer;
use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint;
use Statamic\Stache\Query\EntryQueryBuilder;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\SharedRelationships;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\DeferredClinicalResourceLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\UnresolvedFindADocLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ClinicalResourceEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ConditionEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ExpertiseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\LocationEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ProviderEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\TreatmentEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

/**
 * Keeps the links only the other entry's post names when an entry is imported again (#1283).
 *
 * The site that keeps both sides in line is not part of this package, so a test that needs its effect writes
 * the other side itself, as the site would.
 *
 * Base class: `StatamicTestCase` (`tests/Integration`). Entries and collections are reachable under Testbench,
 * so this runs in the standalone gate.
 *
 * @command  php vendor/bin/pest tests/Integration/SharedRelationshipsTest.php
 */
uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/** The blueprints the imports here use, each with its collection. */
const SHARED_BLUEPRINTS = [
    'clinical_condition' => 'clinical_conditions',
    'clinical_service' => 'clinical_services',
    'clinical_expertise' => 'clinical_expertise',
    'location' => 'clinical_locations',
    'article' => 'clinical_resources',
    'provider_spotlight' => 'clinical_resources',
    'person' => 'people',
];

// The content processor makes the host app's sanitizer; outside the host app, load the
// pass-through stand-in the package keeps for analysis
if (! class_exists(BardContentSanitizer::class)) {
    require_once __DIR__.'/../Support/IdeStubs/App/Services/BardContentSanitizer.php';
}

beforeEach(function (): void {
    UnresolvedFindADocLinks::clear();
    config(['statamic.search.indexes' => [], 'wordpress-import.upload_images' => false, 'wordpress-import.upload_files' => false]);
    Site::setSites(['default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/']]);

    foreach (SHARED_BLUEPRINTS as $blueprintHandle => $handle) {
        $collection = CollectionFacade::make($handle);
        $collection->sites(['default']);
        $collection->save();

        $blueprint = BlueprintFacade::make($blueprintHandle);
        $blueprint->setNamespace("collections.{$handle}");
        $blueprint->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]);
        $blueprint->save();
    }
});

afterEach(function (): void {
    UnresolvedFindADocLinks::clear();
    DeferredClinicalResourceLinks::clear();
    LinkProcessor::clearDeferredData();
    BaseEntryCreator::clearTaxonomyCaches();
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearXmlPath();
    ProcessingContext::clearWordPressPageLink();

    foreach (SHARED_BLUEPRINTS as $blueprintHandle => $handle) {
        $blueprint = BlueprintFacade::find("collections.{$handle}.{$blueprintHandle}");

        if ($blueprint instanceof Blueprint) {
            $blueprint->delete();
        }
    }
});

/**
 * Save an entry as an earlier import would have left it.
 *
 * @param  string  $collection  The collection
 * @param  string  $id  The entry ID
 * @param  int  $postId  The WordPress post ID
 * @param  array<string, mixed>  $data  More data
 * @param  string  $site  The WordPress site
 * @return Entry The entry
 */
function sharedEntry(string $collection, string $id, int $postId, array $data = [], string $site = 'example.test'): Entry
{
    $entry = EntryFacade::make();
    \assert($entry instanceof Entry);
    $entry->id($id);
    $entry->collection($collection);
    $entry->locale('default');
    $entry->slug($id);
    $entry->data(['title' => $id, 'wordpress_source' => ['site' => $site, 'id' => $postId, 'type' => 'post'], ...$data]);
    $entry->save();

    return $entry;
}

/**
 * Overwrite condition 20, which the saved condition holds links in.
 *
 * @param  list<string>  $saved  The locations the saved condition holds
 * @param  ?list<int|string>  $new  The locations the import writes
 * @param  mixed  $named  The posts the new export names, by field
 * @param  mixed  $before  The posts the last export named, by field
 * @return mixed The locations the overwrite writes
 */
function sharedOverwrite(array $saved, ?array $new, mixed $named, mixed $before = []): mixed
{
    $condition = sharedEntry('clinical_conditions', 'condition', 20, ['clinical_locations' => $saved, 'wordpress_relationships' => $before]);

    return SharedRelationships::keep('clinical_conditions', [
        'clinical_locations' => $new,
        'wordpress_source' => ['site' => 'example.test', 'id' => 20, 'type' => 'post'],
        'wordpress_relationships' => $named,
    ], $condition)['clinical_locations'];
}

/**
 * Import one Find-a-Doc post.
 *
 * @param  BaseEntryCreator  $creator  The creator
 * @param  string  $type  The post type
 * @param  string  $collection  The collection
 * @param  int  $id  The post ID
 * @param  array<string, string>  $meta  The postmeta
 */
function sharedImport(BaseEntryCreator $creator, string $type, string $collection, int $id, array $meta): void
{
    $parser = new XmlParser;
    $parser->parse(MigrationApiFixtures::wxr([$type => [
        MigrationApiFixtures::post($type, ['id' => $id, 'slug' => "{$type}-{$id}", 'title' => "{$type} {$id}", 'status' => 'publish', 'content' => '', 'excerpt' => '', 'meta' => $meta]),
    ]]));
    $creator->setEntryOverwriteBehavior('Overwrite matching files');
    $creator->createEntries('default', $collection, $parser, new AssetImporter, new BufferedOutput, new MetadataMapper, new ContentProcessor);
}

/**
 * The one entry of a collection.
 *
 * @param  string  $collection  The collection
 * @return Entry The entry
 */
function sharedOnly(string $collection): Entry
{
    $query = EntryFacade::query();
    \assert($query instanceof EntryQueryBuilder);
    // where() narrows the builder in place
    $query->where('collection', $collection);

    $entries = $query->get();
    \assert($entries instanceof Collection);
    expect($entries)->toHaveCount(1);
    $entry = $entries->first();
    \assert($entry instanceof Entry);

    return $entry;
}

it('keeps the links of the other type when conditions are imported again on their own', function (): void {
    // Only the location's post names the pair, and it is imported after the condition
    sharedImport(new ConditionEntryCreator, 'condition', 'clinical_conditions', 20, []);
    sharedImport(new LocationEntryCreator, 'location', 'clinical_locations', 10, ['location_conditions_cpt' => serialize(['20'])]);

    $condition = sharedOnly('clinical_conditions');
    $location = sharedOnly('clinical_locations');
    expect($location->get('conditions'))->toBe([$condition->id()])
        ->and($location->get('wordpress_relationships'))->toBe(['conditions' => [20]])
        ->and($condition->get('wordpress_relationships'))->toBe([]);

    // The site fills in the condition's side
    $condition->set('clinical_locations', [$location->id()]);
    $condition->save();

    sharedImport(new ConditionEntryCreator, 'condition', 'clinical_conditions', 20, []);

    expect(sharedOnly('clinical_conditions')->get('clinical_locations'))->toBe([$location->id()]);

    // The location's post drops the pair, and then nothing names it
    sharedImport(new LocationEntryCreator, 'location', 'clinical_locations', 10, []);
    sharedImport(new ConditionEntryCreator, 'condition', 'clinical_conditions', 20, []);

    expect(sharedOnly('clinical_locations')->get('conditions'))->toBeNull()
        ->and(sharedOnly('clinical_conditions')->get('clinical_locations'))->toBeNull();
});

it('stores the posts that the post of each other type names', function (BaseEntryCreator $creator, string $type, string $collection, array $meta, array $named): void {
    $values = [];

    foreach ($meta as $key => $value) {
        if (\is_string($key) && \is_string($value)) {
            $values[$key] = $value;
        }
    }

    sharedImport($creator, $type, $collection, 30, $values);

    expect(sharedOnly($collection)->get('wordpress_relationships'))->toBe($named);
})->with([
    'a treatment' => [fn () => new TreatmentEntryCreator, 'treatment', 'clinical_services', ['treatment_conditions' => serialize(['20'])], ['clinical_conditions' => [20]]],
    'an area of expertise' => [fn () => new ExpertiseEntryCreator, 'expertise', 'clinical_expertise', ['expertise_conditions_cpt' => serialize(['20'])], ['clinical_conditions' => [20]]],
    'a provider' => [fn () => new ProviderEntryCreator, 'provider', 'people', ['physician_conditions_cpt' => serialize(['20'])], ['conditions' => [20]]],
    // Each kind of resource names a provider in a field of its own, and only that one counts
    'a clinical resource' => [fn () => new ClinicalResourceEntryCreator, 'clinical-resource', 'clinical_resources', ['clinical_resource_type' => 'text', 'clinical_resource_providers' => serialize(['40']), 'clinical_resource_spotlight_provider' => '41'], ['clinical_providers' => [40]]],
    'a provider spotlight' => [fn () => new ClinicalResourceEntryCreator, 'clinical-resource', 'clinical_resources', ['clinical_resource_type' => 'provider_spotlight', 'clinical_resource_providers' => serialize(['40']), 'clinical_resource_spotlight_provider' => '41'], ['featured_provider' => [41]]],
]);

it('keeps a saved link that the other entry\'s post names, after its own links', function (): void {
    // A link both sides name is written once
    sharedEntry('clinical_locations', 'own', 9, ['wordpress_relationships' => ['conditions' => [20]]]);
    sharedEntry('clinical_locations', 'names-it', 10, ['wordpress_relationships' => ['conditions' => [19, 20]]]);
    sharedEntry('clinical_locations', 'names-another', 11, ['wordpress_relationships' => ['conditions' => [21], 'treatments' => [20]]]);
    sharedEntry('clinical_locations', 'names-none', 12, ['wordpress_relationships' => []]);
    sharedEntry('clinical_locations', 'names-no-id', 14, ['wordpress_relationships' => ['conditions' => [true]]]);
    sharedEntry('clinical_locations', 'other-site', 13, ['wordpress_relationships' => ['conditions' => [20]]], 'elsewhere.test');

    expect(sharedOverwrite(['names-it', 'names-another', 'names-none', 'names-no-id', 'other-site', 'gone', 'own'], ['own'], ['clinical_locations' => [9]]))
        ->toBe(['own', 'names-it']);
});

it('writes a list when it keeps a link beside a value that is no entry ID', function (): void {
    sharedEntry('clinical_locations', 'names-it', 10, ['wordpress_relationships' => ['conditions' => [20]]]);

    expect(sharedOverwrite(['names-it'], [5, 'own'], ['clinical_locations' => [9]]))->toBe(['own', 'names-it']);
});

it('tells what an entry with no stored list names from the post being imported', function (): void {
    sharedEntry('clinical_locations', 'unlisted', 10);

    // Nothing in the field, now or before: the link came from the other side
    expect(sharedOverwrite(['unlisted'], null, []))->toBe(['unlisted'])
        ->and(sharedOverwrite(['unlisted'], null, [], null))->toBe(['unlisted'])
        ->and(sharedOverwrite(['unlisted'], null, [], ['clinical_locations' => [true]]))->toBe(['unlisted'])
        // The post names others now, so its list replaces the field
        ->and(sharedOverwrite(['unlisted'], ['own'], ['clinical_locations' => [9]]))->toBe(['own'])
        // The post named it last time, so WordPress removed it
        ->and(sharedOverwrite(['unlisted'], null, [], ['clinical_locations' => [10]]))->toBeNull();
});

it('leaves the data as it is where nothing says what the post names', function (): void {
    sharedEntry('clinical_locations', 'names-it', 10, ['wordpress_relationships' => ['conditions' => [20]]]);
    $condition = sharedEntry('clinical_conditions', 'condition', 20, ['clinical_locations' => ['names-it']]);
    $source = ['site' => 'example.test', 'id' => 20, 'type' => 'post'];

    foreach ([['wordpress_source' => $source], ['wordpress_relationships' => []]] as $data) {
        expect(SharedRelationships::keep('clinical_conditions', $data, $condition))->toBe($data);
    }

    // A collection with no shared field is left alone
    $data = ['wordpress_source' => $source, 'wordpress_relationships' => []];
    expect(SharedRelationships::keep('pages', $data, $condition))->toBe($data);
});

it('stores each post ID a post names once, by field', function (): void {
    $relationships = [
        'bare' => ['field' => 'one', 'collection' => 'people'],
        'list' => ['field' => 'two', 'collection' => 'people'],
        'empty' => ['field' => 'three', 'collection' => 'people'],
        'unreadable' => ['field' => 'four', 'collection' => 'people'],
        'absent' => ['field' => 'five', 'collection' => 'people'],
    ];
    $meta = ['bare' => ' 7 ', 'list' => serialize(['8', 9, '8', 'x', null, ['10']]), 'empty' => '', 'unreadable' => 'none'];

    expect(SharedRelationships::stamp($meta, $relationships))->toBe(['wordpress_relationships' => ['one' => [7], 'two' => [8, 9]]])
        ->and(SharedRelationships::stamp([], $relationships))->toBe(['wordpress_relationships' => []]);
});

it('keeps a link in every field the site keeps in line, and names only fields the imports write', function (): void {
    $written = [];
    $fields = [];

    foreach ([
        'people' => ProviderRelationshipMapper::RELATIONSHIPS,
        'clinical_conditions' => ConditionEntryCreator::RELATIONSHIPS,
        'clinical_services' => TreatmentEntryCreator::RELATIONSHIPS,
        'clinical_expertise' => ExpertiseEntryCreator::RELATIONSHIPS,
        'clinical_locations' => LocationEntryCreator::RELATIONSHIPS,
        'clinical_resources' => ClinicalResourceEntryCreator::RELATIONSHIPS,
    ] as $collection => $relationships) {
        foreach (array_column($relationships, 'field') as $field) {
            $written[] = "{$collection}.{$field}";
            $fields[$collection][$field] = 'linked';
        }
    }

    // The linked entry's post names the post being imported in every field there is
    $everywhere = array_fill_keys(array_merge(...array_map(array_keys(...), array_values($fields))), [20]);
    sharedEntry('people', 'linked', 10, ['wordpress_relationships' => $everywhere]);
    $kept = [];

    // Every field of the saved entry holds that link, as the bare ID of a field that takes one entry
    foreach ($fields as $collection => $links) {
        $data = SharedRelationships::keep($collection, [
            'wordpress_source' => ['site' => 'example.test', 'id' => 20, 'type' => 'post'],
            'wordpress_relationships' => [],
        ], sharedEntry($collection, "saved-{$collection}", 20, $links));

        foreach (array_keys($links) as $field) {
            if (($data[$field] ?? null) === ['linked']) {
                $kept[] = "{$collection}.{$field}";
            }
        }
    }

    expect(array_values(array_diff(array_merge(...SharedRelationships::PAIRS), $written)))->toBe([])
        // The site does not keep these in line with a field an import writes, so no import clears them
        ->and(array_values(array_diff($written, $kept)))->toBe([
            'clinical_conditions.clinical_services',
            'clinical_services.clinical_conditions',
            'clinical_services.schema_sign_detected_physical_exam',
            'clinical_services.schema_sign_detected_medical_test',
            'clinical_services.schema_subtest',
        ]);
});
