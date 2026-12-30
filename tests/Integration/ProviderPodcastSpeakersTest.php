<?php

declare(strict_types=1);

use App\Services\BardContentSanitizer;
use Illuminate\Support\Facades\Event;
use Statamic\Entries\Entry;
use Statamic\Events\GlobalVariablesSaved;
use Statamic\Events\GlobalVariablesSaving;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint;
use Statamic\Globals\GlobalSet as ConcreteGlobalSet;
use Statamic\Globals\Variables;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\UnresolvedFindADocLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ProviderEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People\WorkdayIds;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderPodcastSpeakers;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\TemporaryFileRegistry;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

// The sanitizer is the host app's; standalone, the package's stub stands in for it
if (! class_exists(BardContentSanitizer::class)) {
    require_once __DIR__.'/../Support/IdeStubs/App/Services/BardContentSanitizer.php';
}

/**
 * Adds podcast speaker mapping rows for imported providers, through the production creator (#1265).
 *
 * `uams-web/aether-media-embeds` is not installed here: its two configuration keys are set by
 * hand, under a handle and a site that are not its defaults, so a hard-coded one fails.
 *
 * @command  php vendor/bin/pest tests/Integration/ProviderPodcastSpeakersTest.php
 */
beforeEach(function (): void {
    config([
        'statamic.search.indexes' => [],
        'statamic.system.multisite' => true,
        'uams_health_talk.speaker_mappings' => ['global' => 'speakers_here', 'site' => 'health'],
    ]);

    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'health' => ['name' => 'Health', 'locale' => 'en_US', 'url' => '/health'],
    ]);

    $collection = CollectionFacade::make('people');
    $collection->sites(['default']);
    $collection->save();

    $blueprint = BlueprintFacade::make('person');
    $blueprint->setNamespace('collections.people');
    $blueprint->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]);
    $blueprint->save();

    $global = new ConcreteGlobalSet;
    $global->handle('speakers_here');
    $global->sites(['default', 'health']);
    $global->save();

    WorkdayIds::clear();
    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    UnresolvedFindADocLinks::clear();
    LinkProcessor::clearDeferredData();
    BaseEntryCreator::clearTaxonomyCaches();
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearXmlPath();
    ProcessingContext::clearWordPressPageLink();

    $blueprint = BlueprintFacade::find('collections.people.person');

    if ($blueprint instanceof Blueprint) {
        $blueprint->delete();
    }

    TemporaryFileRegistry::sweep();
});

/**
 * Import providers and return the console output.
 *
 * @param  array<int, array{0: string, 1?: string}>  $providers  Each guest name and WordPress status (`publish` when left out), by post id
 * @param  string  $behavior  What to do with a provider already imported
 * @return string The console output
 */
function speakerImport(array $providers, string $behavior = 'Overwrite matching files'): string
{
    $items = '';

    foreach ($providers as $postId => $provider) {
        $status = $provider[1] ?? 'publish';
        $items .= "<item><title>Provider {$postId}</title><link>https://example.test/provider/p{$postId}/</link>"
            ."<wp:post_id>{$postId}</wp:post_id><wp:post_name>p{$postId}</wp:post_name><wp:status>{$status}</wp:status><wp:post_type>provider</wp:post_type>"
            ."<wp:postmeta><wp:meta_key>physician_podcast_name</wp:meta_key><wp:meta_value><![CDATA[{$provider[0]}]]></wp:meta_value></wp:postmeta></item>\n";
    }

    $path = TemporaryFileRegistry::create('provider-speakers');
    file_put_contents($path, '<?xml version="1.0" encoding="UTF-8"?>'
        .'<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/"><channel><title>Site</title><link>https://example.test</link>'
        ."<wp:base_blog_url>https://example.test</wp:base_blog_url>\n{$items}</channel></rss>");

    $parser = new XmlParser;
    $parser->parse($path);

    $output = new BufferedOutput;
    $creator = new ProviderEntryCreator;
    $creator->setEntryOverwriteBehavior($behavior);
    $creator->createEntries('default', 'people', $parser, new AssetImporter, $output, new MetadataMapper, app(ContentProcessor::class));

    return $output->fetch();
}

/**
 * The global set's values on one site.
 *
 * @param  string  $site  The site
 */
function speakerVariables(string $site = 'health'): Variables
{
    $variables = GlobalSet::findByHandle('speakers_here')?->in($site);

    if (! $variables instanceof Variables) {
        throw new RuntimeException("No speaker mappings on '{$site}'.");
    }

    return $variables;
}

/**
 * Store rows as an editor or the sync would have.
 *
 * @param  list<mixed>  $rows  The rows
 */
function speakerSeed(array $rows): void
{
    $variables = speakerVariables();
    $variables->set('mappings', $rows);
    $variables->save();
}

/**
 * Each stored row's speaker, disposition and person, in order.
 *
 * @return list<array{mixed, mixed, mixed}>
 */
function speakerRows(): array
{
    $rows = [];

    foreach ((array) speakerVariables()->get('mappings') as $row) {
        $row = (array) $row;
        $rows[] = [$row['speaker'] ?? null, $row['disposition'] ?? null, $row['person'] ?? null];
    }

    return $rows;
}

/**
 * The `people` entry imported from a provider.
 *
 * @param  int  $postId  The provider's WordPress post id
 */
function speakerEntry(int $postId): Entry
{
    foreach (EntryFacade::all() as $entry) {
        if ($entry instanceof Entry && $entry->get('title') === "Provider {$postId}") {
            return $entry;
        }
    }

    throw new RuntimeException("No entry for provider {$postId}.");
}

/**
 * The id of the `people` entry imported from a provider.
 *
 * @param  int  $postId  The provider's WordPress post id
 */
function speakerPerson(int $postId): string
{
    $id = speakerEntry($postId)->id();

    return is_string($id) ? $id : throw new RuntimeException("Provider {$postId} has no entry id.");
}

it('adds one row for a provider with a guest name and none for one without', function (): void {
    $output = speakerImport([1 => ['Barnes, C. Lowry'], 2 => ['']]);
    $rows = (array) speakerVariables()->get('mappings');
    $row = (array) ($rows[0] ?? null);

    expect($rows)->toHaveCount(1)
        ->and($row['id'] ?? null)->toBeString()->toHaveLength(8)
        ->and(array_diff_key($row, ['id' => true]))->toBe([
            'type' => 'speaker_mapping',
            'enabled' => true,
            'speaker' => 'Barnes, C. Lowry',
            'disposition' => 'person',
            'person' => speakerPerson(1),
        ])
        ->and(speakerVariables('default')->get('mappings'))->toBeNull()
        ->and($output)->toContain('Podcast speaker mappings: 1 added, 0 unmapped row(s) set to the imported person.');
});

it('adds a row for each name between semicolons, once each', function (): void {
    speakerImport([1 => ['Eads, Lou Ann; Eads, L. A. ;; Eads, Lou Ann']]);

    expect(speakerRows())->toBe([
        ['Eads, Lou Ann', 'person', speakerPerson(1)],
        ['Eads, L. A.', 'person', speakerPerson(1)],
    ])->and(ImportWarningManager::getWarnings('content', 'provider_values_to_check'))->toBe([]);
});

it('keeps mapped rows, other rows and their order, and sets an unmapped row to the person', function (): void {
    speakerSeed([
        ['id' => 'aaa', 'type' => 'speaker_mapping', 'enabled' => true, 'speaker' => 'Zed, Other', 'disposition' => 'unmapped', 'person' => null],
        ['id' => 'bbb', 'type' => 'speaker_mapping', 'enabled' => true, 'speaker' => ' Eads, Lou Ann ', 'disposition' => 'unmapped', 'person' => null, 'extra' => 'kept'],
        ['id' => 'ccc', 'type' => 'speaker_mapping', 'enabled' => true, 'speaker' => 'None, Expected', 'disposition' => 'none', 'person' => null],
        ['id' => 'ddd', 'type' => 'speaker_mapping', 'enabled' => true, 'speaker' => 'Chosen, By Editor', 'disposition' => 'person', 'person' => ['someone']],
    ]);

    $output = speakerImport([1 => ['Eads, Lou Ann'], 2 => ['None, Expected'], 3 => ['Chosen, By Editor'], 4 => ['New, Name']]);
    $rows = (array) speakerVariables()->get('mappings');

    expect(array_slice($rows, 0, 4))->toBe([
        ['id' => 'aaa', 'type' => 'speaker_mapping', 'enabled' => true, 'speaker' => 'Zed, Other', 'disposition' => 'unmapped', 'person' => null],
        ['id' => 'bbb', 'type' => 'speaker_mapping', 'enabled' => true, 'speaker' => ' Eads, Lou Ann ', 'disposition' => 'person', 'person' => speakerPerson(1), 'extra' => 'kept'],
        ['id' => 'ccc', 'type' => 'speaker_mapping', 'enabled' => true, 'speaker' => 'None, Expected', 'disposition' => 'none', 'person' => null],
        ['id' => 'ddd', 'type' => 'speaker_mapping', 'enabled' => true, 'speaker' => 'Chosen, By Editor', 'disposition' => 'person', 'person' => ['someone']],
    ])
        ->and(array_slice(speakerRows(), 4))->toBe([['New, Name', 'person', speakerPerson(4)]])
        ->and($output)->toContain('Podcast speaker mappings: 1 added, 1 unmapped row(s) set')
        ->and(array_column(ImportWarningManager::getWarnings('content', 'provider_values_to_check'), 'detail'))->toBe([
            "physician_podcast_name: 'Chosen, By Editor' already has a podcast speaker mapping, to people entry someone, which was kept",
        ]);
});

it('compares the last of two rows holding one name, the one the sync reads', function (): void {
    speakerSeed([
        ['speaker' => 'Twice, Held', 'disposition' => 'person', 'person' => 'someone'],
        'not a row',
        ['speaker' => 'Twice, Held', 'disposition' => 'unmapped'],
    ]);

    speakerImport([1 => ['Twice, Held']]);

    expect(speakerRows()[0])->toBe(['Twice, Held', 'person', 'someone'])
        ->and(speakerRows()[2])->toBe(['Twice, Held', 'person', speakerPerson(1)]);
});

it('leaves the same rows when a provider is imported again, and saves nothing', function (): void {
    speakerImport([1 => ['Barnes, C. Lowry; Barnes, Lowry']]);
    $before = speakerVariables()->get('mappings');
    $saves = 0;
    Event::listen(GlobalVariablesSaved::class, function () use (&$saves): void {
        $saves++;
    });

    $output = speakerImport([1 => ['Barnes, C. Lowry; Barnes, Lowry']]);

    expect($before)->toHaveCount(2)
        ->and(speakerVariables()->get('mappings'))->toBe($before)
        ->and($saves)->toBe(0)
        ->and($output)->not->toContain('Podcast speaker mappings:')
        ->and(ImportWarningManager::getWarnings('content', 'provider_values_to_check'))->toBe([]);
});

it('keeps the first of two providers with one guest name, and reports the second', function (): void {
    $output = speakerImport([1 => ['Smith, Jan'], 2 => ['Smith, Jan']]);
    $detail = "physician_podcast_name: 'Smith, Jan' already has a podcast speaker mapping, to people entry ".speakerPerson(1).', which was kept';

    expect(speakerRows())->toBe([['Smith, Jan', 'person', speakerPerson(1)]])
        ->and(ImportWarningManager::getWarnings('content', 'provider_values_to_check'))->toBe([
            ['site' => 'default', 'post_id' => '2', 'title' => 'Provider 2', 'detail' => $detail],
        ])
        ->and($output)->toContain("Provider 2 'Provider 2': {$detail}.");
});

it('writes the rows of every provider in one save, after the last of them', function (): void {
    $peopleAtSave = [];
    Event::listen(GlobalVariablesSaved::class, function () use (&$peopleAtSave): void {
        $peopleAtSave[] = EntryFacade::all()->count();
    });

    speakerImport([1 => ['One, A'], 2 => ['Two, B'], 3 => ['Three, C']]);

    expect($peopleAtSave)->toBe([3])->and(speakerRows())->toHaveCount(3);
});

it('adds a row for a provider that is not published', function (string $status): void {
    speakerImport([1 => ['Barnes, C. Lowry', $status]]);

    expect(speakerEntry(1)->published())->toBeFalse()
        ->and(speakerRows())->toBe([['Barnes, C. Lowry', 'person', speakerPerson(1)]]);
})->with(['draft', 'private', 'inactive']);

it('adds no row for a provider the run skips', function (): void {
    speakerImport([1 => ['']]);
    speakerImport([1 => ['Barnes, C. Lowry']], 'Skip matching files');

    expect(speakerRows())->toBe([]);
});

it('imports the provider and reports the rows it could not write', function (?array $settings, string $reason): void {
    config(['uams_health_talk.speaker_mappings' => $settings]);

    $output = speakerImport([1 => ['Barnes, C. Lowry; Barnes, Lowry']]);
    $detail = "2 podcast guest name(s) not written as speaker mappings: {$reason}";

    expect(speakerEntry(1)->published())->toBeTrue()
        ->and(speakerRows())->toBe([])
        ->and(ImportWarningManager::getWarnings('content', 'podcast_speaker_mappings_not_written'))->toBe([['site' => 'default', 'detail' => $detail]])
        ->and($output)->toContain("{$detail}.");
})->with([
    'no add-on' => [null, 'uams-web/aether-media-embeds is not installed, or its speaker mapping settings are empty'],
    'an empty handle' => [['global' => '', 'site' => 'health'], 'uams-web/aether-media-embeds is not installed, or its speaker mapping settings are empty'],
    'an empty site' => [['global' => 'speakers_here', 'site' => ''], 'uams-web/aether-media-embeds is not installed, or its speaker mapping settings are empty'],
    'no global set' => [['global' => 'missing', 'site' => 'health'], "the 'missing' global set does not exist"],
    'a site without the set' => [['global' => 'speakers_here', 'site' => 'other'], "the 'speakers_here' global set is not on the 'other' site"],
]);

it('says nothing about a missing add-on when no provider has a guest name', function (): void {
    config(['uams_health_talk.speaker_mappings' => null]);

    speakerImport([1 => ['']]);

    expect(ImportWarningManager::getWarnings('content', 'podcast_speaker_mappings_not_written'))->toBe([]);
});

it('reports the rows when the site refuses to save the global set', function (): void {
    Event::listen(GlobalVariablesSaving::class, static fn (): bool => false);

    $output = speakerImport([1 => ['Barnes, C. Lowry']]);

    expect(array_column(ImportWarningManager::getWarnings('content', 'podcast_speaker_mappings_not_written'), 'detail'))->toBe([
        '1 podcast guest name(s) not written as speaker mappings: the site refused to save the global set',
    ])->and($output)->not->toContain('Podcast speaker mappings:');
});

it('counts no row when the site refuses to save the global set', function (): void {
    speakerSeed([['speaker' => 'Held, Unmapped', 'disposition' => 'unmapped']]);
    Event::listen(GlobalVariablesSaving::class, static fn (): bool => false);

    $speakers = new ProviderPodcastSpeakers;
    $speakers->collect('Held, Unmapped; New, Name', 'person-1', '1', 'Provider 1');

    expect($speakers->write())->toBe([
        'added' => 0,
        'mapped' => 0,
        'conflicts' => [],
        'problem' => '2 podcast guest name(s) not written as speaker mappings: the site refused to save the global set',
    ]);
});

it('finds a name it just added when the stored rows are keyed with a gap', function (): void {
    $variables = speakerVariables();
    $variables->set('mappings', [3 => ['speaker' => 'Zed, Other', 'disposition' => 'none']]);
    $variables->save();

    speakerImport([1 => ['New, Name'], 2 => ['New, Name']]);

    expect(array_keys((array) speakerVariables()->get('mappings')))->toBe([0, 1])
        ->and(speakerRows())->toBe([
            ['Zed, Other', 'none', null],
            ['New, Name', 'person', speakerPerson(1)],
        ])
        ->and(ImportWarningManager::getWarnings('content', 'provider_values_to_check'))->toHaveCount(1);
});
