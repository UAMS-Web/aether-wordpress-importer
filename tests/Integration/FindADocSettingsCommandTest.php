<?php

declare(strict_types=1);

/**
 * Tests the import command's Find-a-Doc removal rules step (#71): a file-sourced run reads
 * nothing, a failed read is reported and the run goes on, and each WordPress term with no host
 * counterpart is reported on screen and in the run's warning summary.
 *
 * @command  php vendor/bin/pest tests/Integration/FindADocSettingsCommandTest.php
 */

use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Statamic\Events\GlobalVariablesSaving;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy as TaxonomyFacade;
use Statamic\Facades\Term as TermFacade;
use Statamic\Globals\GlobalSet as ConcreteGlobalSet;
use Statamic\Globals\Variables as StatamicVariables;
use Statamic\Taxonomies\Taxonomy as ConcreteTaxonomy;
use Statamic\Taxonomies\Term as ConcreteTerm;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\ImportWordPress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators\FindADocSettingsGlobalCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\FindADocSettingsOutcome;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\FindADocSettingsResult;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\FindADocSettingsTabsResult;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MigrationApiException;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * The import command with the migration API read stood in for.
 */
final class FindADocSettingsCommand extends ImportWordPress
{
    /**
     * Whether the read was asked for.
     */
    public bool $read = false;

    /**
     * What the read answers, or null to fail it.
     *
     * @var array{rules: list<array{service_lines: list<string>, regions: list<string>}>|null, service_lines: array<int|string, string>, regions: array<int|string, string>, pages?: array<string, array<string, mixed>>, brand_terms?: array<string, string>}|null
     */
    public ?array $served = null;

    /**
     * Whether the run reads the migration API.
     */
    public bool $sourced = true;

    /**
     * What a failed read throws, or null for a migration API failure.
     */
    public ?Exception $failure = null;

    /**
     * The image importer the settings step is handed, or null for a run without one.
     *
     * @var (Closure(string): ?string)|null
     */
    public ?Closure $images = null;

    /**
     * Build the command without its constructor, which builds the whole import.
     *
     * @param  array{rules: list<array{service_lines: list<string>, regions: list<string>}>|null, service_lines: array<int|string, string>, regions: array<int|string, string>, pages?: array<string, array<string, mixed>>, brand_terms?: array<string, string>}|null  $served  What the read answers, or null to fail it
     * @param  bool  $sourced  Whether the run reads the migration API
     */
    public static function serving(?array $served, bool $sourced = true): self
    {
        $command = new ReflectionClass(self::class)->newInstanceWithoutConstructor();
        $command->served = $served;
        $command->sourced = $sourced;

        return $command;
    }

    /**
     * {@inheritDoc}
     */
    protected function hasFindADocSettingsSource(): bool
    {
        return $this->sourced;
    }

    /**
     * {@inheritDoc}
     */
    protected function readFindADocSettings(): array
    {
        $this->read = true;

        $served = $this->served ?? throw $this->failure ?? new MigrationApiException('The options endpoint answered 503.');

        // A test about the removal rules serves no settings pages
        return [...$served, 'pages' => $served['pages'] ?? [], 'brand_terms' => $served['brand_terms'] ?? []];
    }

    /**
     * {@inheritDoc}
     */
    protected function findADocSettingsImages(string $site): ?Closure
    {
        return $this->images;
    }
}

/**
 * Run the step for the default site, and answer what it printed on one line.
 */
function fadCommandRun(FindADocSettingsCommand $command): string
{
    $input = new ArrayInput([]);
    $buffer = new BufferedOutput;
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $buffer));

    new ReflectionMethod(ImportWordPress::class, 'importFindADocSettings')->invoke($command, 'default');

    return (string) preg_replace('/\s+/', ' ', $buffer->fetch());
}

beforeEach(function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
    ]);

    $collection = CollectionFacade::make('organizations');
    $collection->sites(['default']);
    $collection->save();

    $taxonomy = TaxonomyFacade::make('regions');

    if (! $taxonomy instanceof ConcreteTaxonomy) {
        throw new RuntimeException('Taxonomy::make() did not return a concrete taxonomy.');
    }

    $taxonomy->sites(['default']);
    $taxonomy->save();

    $global = new ConcreteGlobalSet;
    $global->handle(FindADocSettingsGlobalCreator::GLOBAL_HANDLE);
    $global->sites(['default']);
    $global->save();

    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
});

it('reads nothing and says nothing on a file-sourced run', function (): void {
    $command = FindADocSettingsCommand::serving(null, false);

    expect(fadCommandRun($command))->toBe('')
        ->and($command->read)->toBeFalse()
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
});

it('says nothing for a site with no removal options page', function (): void {
    $command = FindADocSettingsCommand::serving(['rules' => null, 'service_lines' => [], 'regions' => []]);

    expect(fadCommandRun($command))->toBe('')
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
});

it('reports a failed read on screen and in the warning summary, and goes on', function (): void {
    $output = fadCommandRun(FindADocSettingsCommand::serving(null));

    expect($output)->toContain("Find-a-Doc ontology removal rules for site 'default' not imported, uams_fad_settings left as it is - could not be read from the migration API: The options endpoint answered 503.")
        ->and(ImportWarningManager::getWarnings('content', 'fad_removal_rules_not_imported'))->toBe([[
            'site' => 'default',
            'reason' => 'error',
            'error' => 'The options endpoint answered 503.',
        ]]);
});

it('reports each term with no host counterpart, naming it', function (): void {
    $output = fadCommandRun(FindADocSettingsCommand::serving([
        'rules' => [
            ['service_lines' => ['5286'], 'regions' => ['5629']],
            ['service_lines' => [], 'regions' => []],
        ],
        'service_lines' => ['5286' => 'Musculoskeletal'],
        'regions' => [],
    ]));

    expect($output)->toContain("uams_fad_settings already holds the 0 Find-a-Doc ontology removal rule(s) from site 'default'.")
        ->and($output)->toContain('Left out 1 Find-a-Doc removal rule(s) naming neither a service line nor a region.')
        ->and($output)->toContain("Find-a-Doc removal rule service_line 'Musculoskeletal' (term '5286') was left out: no service-line organization has that title.")
        ->and($output)->toContain("Find-a-Doc removal rule region value '5629' was left out: WordPress has no region term with that id.")
        ->and(ImportWarningManager::getWarnings('content', 'fad_removal_rule_term_unresolved'))->toBe([
            ['site' => 'default', 'taxonomy' => 'service_line', 'term_id' => '5286', 'name' => 'Musculoskeletal', 'reason' => 'no_match'],
            ['site' => 'default', 'taxonomy' => 'region', 'term_id' => '5629', 'name' => '', 'reason' => 'not_a_term'],
        ]);
});

it('names a title two host records share as the reason a term was left out', function (): void {
    foreach (['twin-arkansas' => 'Twin Arkansas', 'twin-arkansas-2' => 'Twin Arkansas'] as $slug => $title) {
        $term = TermFacade::make();

        if (! $term instanceof ConcreteTerm) {
            throw new RuntimeException('Term::make() did not return a concrete term.');
        }

        $term->taxonomy('regions');
        $term->slug($slug);
        $term->set('title', $title);
        $term->save();
    }

    $output = fadCommandRun(FindADocSettingsCommand::serving([
        'rules' => [['service_lines' => [], 'regions' => ['5629']]],
        'service_lines' => [],
        'regions' => ['5629' => 'Twin Arkansas'],
    ]));

    expect($output)->toContain("Find-a-Doc removal rule region 'Twin Arkansas' (term '5629') was left out: more than one 'regions' term has that title.")
        ->and(ImportWarningManager::getWarnings('content', 'fad_removal_rule_term_unresolved'))->toBe([
            ['site' => 'default', 'taxonomy' => 'region', 'term_id' => '5629', 'name' => 'Twin Arkansas', 'reason' => 'ambiguous'],
        ]);
});

it('warns when a site saved with no rules clears the rules the global held', function (): void {
    $variables = GlobalSet::findByHandle(FindADocSettingsGlobalCreator::GLOBAL_HANDLE)?->inDefaultSite();

    if (! $variables instanceof StatamicVariables) {
        throw new RuntimeException('The global has no default-site variables.');
    }

    $variables->set(FindADocSettingsGlobalCreator::FIELD_HANDLE, [
        ['id' => 'kept', 'type' => 'new_removal', 'enabled' => true, 'remove_regions' => 'northwest-arkansas'],
    ]);
    $variables->save();

    $output = fadCommandRun(FindADocSettingsCommand::serving(['rules' => [], 'service_lines' => [], 'regions' => []]));

    expect($output)->toContain("Site 'default' saves no Find-a-Doc ontology removal rules, so the 1 row(s) uams_fad_settings held were removed.")
        ->and(ImportWarningManager::getWarnings('content', 'fad_removal_rules_cleared'))->toBe([['site' => 'default', 'rows' => 1]]);
});

it('reports a missing global in the warning summary', function (): void {
    $global = GlobalSet::findByHandle(FindADocSettingsGlobalCreator::GLOBAL_HANDLE);

    if ($global instanceof ConcreteGlobalSet) {
        $global->delete();
    }

    $output = fadCommandRun(FindADocSettingsCommand::serving(['rules' => [], 'service_lines' => [], 'regions' => []]));

    expect($output)->toContain('uams_fad_settings Global not found - skipping the Find-a-Doc ontology removal rules')
        ->and(ImportWarningManager::getWarnings('content', 'fad_removal_rules_not_imported'))->toBe([[
            'site' => 'default',
            'reason' => 'global_missing',
        ]]);
});

it('says so on a re-run, and writes nothing', function (): void {
    $served = ['rules' => [], 'service_lines' => [], 'regions' => []];
    fadCommandRun(FindADocSettingsCommand::serving($served));

    $output = fadCommandRun(FindADocSettingsCommand::serving($served));

    expect($output)->toContain("uams_fad_settings already holds the 0 Find-a-Doc ontology removal rule(s) from site 'default'.");
});

/**
 * A migration API client serving one options payload and the two taxonomies' terms.
 */
final class FindADocSettingsClient extends Client
{
    /**
     * The paths read, in order.
     *
     * @var list<string>
     */
    public array $paths = [];

    /**
     * @param  array<int|string, mixed>  $options  The options payload to serve
     */
    public function __construct(
        private readonly array $options
    ) {
        parent::__construct('https://example.test', 'shhh');
    }

    /**
     * {@inheritDoc}
     */
    public function get(string $path, ?int $site = null, array $query = []): array
    {
        $this->paths[] = "{$path}@{$site}";

        return $this->options;
    }

    /**
     * {@inheritDoc}
     */
    public function paginate(string $path, ?int $site = null, array $query = []): array
    {
        $this->paths[] = "{$path}@{$site}";

        return match ($path) {
            'terms/region' => [['id' => 5629, 'name' => 'Northwest Arkansas']],
            'terms/brand_organization_uams' => [['id' => 7, 'slug' => 'uams', 'name' => 'University of Arkansas for Medical Sciences']],
            default => [['id' => 5286, 'name' => 'Musculoskeletal']],
        };
    }
}

/**
 * What the command's own read answers for this client.
 *
 * @return array<mixed>
 */
function fadCommandRead(?Client $client): array
{
    $command = new ReflectionClass(ImportWordPress::class)->newInstanceWithoutConstructor();
    new ReflectionMethod(ImportWordPress::class, 'setFindADocSettingsSource')->invoke($command, $client, 50);
    $read = new ReflectionMethod(ImportWordPress::class, 'readFindADocSettings')->invoke($command);

    return is_array($read) ? $read : throw new RuntimeException('The read did not answer an array.');
}

it('reads the rules and both taxonomies for the site the run reads', function (): void {
    $client = new FindADocSettingsClient(['options' => ['options_remove_ontology_criteria' => '1'], 'acf' => ['uamswp-fad-remove-ontology' => ['names' => [
        'remove_ontology_criteria' => [['remove_service_lines' => ['5286'], 'remove_regions' => ['5629']]],
    ]]]]);

    expect(fadCommandRead($client))->toBe([
        'rules' => [['service_lines' => ['5286'], 'regions' => ['5629']]],
        'service_lines' => [5286 => 'Musculoskeletal'],
        'regions' => [5629 => 'Northwest Arkansas'],
        'pages' => [],
        'brand_terms' => [],
    ])->and($client->paths)->toBe(['options@50', 'terms/service_line@50', 'terms/region@50']);
});

it('reads no terms when no rule names one', function (array $options): void {
    $client = new FindADocSettingsClient($options);

    expect(fadCommandRead($client)['service_lines'])->toBe([])
        ->and($client->paths)->toBe(['options@50']);
})->with([
    'no removal options page' => [['acf' => []]],
    'a page never saved' => [['acf' => ['uamswp-fad-remove-ontology' => ['names' => ['remove_ontology_criteria' => null]]]]],
    'only a rule naming nothing' => [['options' => ['options_remove_ontology_criteria' => '1'], 'acf' => ['uamswp-fad-remove-ontology' => ['names' => [
        'remove_ontology_criteria' => [['remove_service_lines' => '', 'remove_regions' => '']],
    ]]]]],
]);

it('reads nothing on a file-sourced run', function (): void {
    expect(fadCommandRead(null))->toBe(['rules' => null, 'service_lines' => [], 'regions' => [], 'pages' => [], 'brand_terms' => []]);
});

it('has a source only when the run reads the migration API', function (?Client $client, bool $sourced): void {
    $command = new ReflectionClass(ImportWordPress::class)->newInstanceWithoutConstructor();
    new ReflectionMethod(ImportWordPress::class, 'setFindADocSettingsSource')->invoke($command, $client, 50);

    expect(new ReflectionMethod(ImportWordPress::class, 'hasFindADocSettingsSource')->invoke($command))->toBe($sourced);
})->with([
    'an API-sourced run' => [new Client('https://example.test', 'shhh'), true],
    'a file-sourced run' => [null, false],
]);

it('reads the terms when a rule names only one side', function (array $rule): void {
    $client = new FindADocSettingsClient(['options' => ['options_remove_ontology_criteria' => '1'], 'acf' => ['uamswp-fad-remove-ontology' => ['names' => [
        'remove_ontology_criteria' => [$rule],
    ]]]]);

    fadCommandRead($client);

    expect($client->paths)->toBe(['options@50', 'terms/service_line@50', 'terms/region@50']);
})->with([
    'a service line only' => [['remove_service_lines' => ['5286'], 'remove_regions' => '']],
    'a region only' => [['remove_service_lines' => '', 'remove_regions' => ['5629']]],
]);

it('reports a failed write as a write, and logs every failure', function (): void {
    $log = Log::spy();
    $command = FindADocSettingsCommand::serving(null);
    $command->failure = new RuntimeException('The disk is full.');

    $output = fadCommandRun($command);

    expect($output)->toContain("Find-a-Doc ontology removal rules for site 'default' not imported, uams_fad_settings left as it is - could not be written: The disk is full.");
    $log->shouldHaveReceived('warning', ['ImportWordPress::importFindADocSettings failed', ['site' => 'default', 'error' => 'The disk is full.']])->once();
});

it('says nothing about left-out rules when none named nothing', function (): void {
    $output = fadCommandRun(FindADocSettingsCommand::serving(['rules' => [], 'service_lines' => [], 'regions' => []]));

    expect($output)->not->toContain('Left out');
});

it('warns of cleared rules only when a write removed rows the global held', function (FindADocSettingsOutcome $outcome, int $rows, int $previousRows): void {
    $input = new ArrayInput([]);
    $buffer = new BufferedOutput;
    $command = FindADocSettingsCommand::serving(null);
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $buffer));

    new ReflectionMethod(ImportWordPress::class, 'reportFindADocSettings')
        ->invoke($command, 'default', new FindADocSettingsResult($outcome, $rows, [], 0, $previousRows));

    expect($buffer->fetch())->not->toContain('saves no Find-a-Doc ontology removal rules')
        ->and(ImportWarningManager::getWarnings('content', 'fad_removal_rules_cleared'))->toBe([]);
})->with([
    // Each outcome is a closure, which Pest calls when the test runs, so the file still loads
    // against a source that has no such enum (the changed-tests-against-base job)
    'a write to a global that held nothing' => [fn (): FindADocSettingsOutcome => FindADocSettingsOutcome::Written, 0, 0],
    'a write that keeps rows' => [fn (): FindADocSettingsOutcome => FindADocSettingsOutcome::Written, 1, 2],
    'a global already holding no rows' => [fn (): FindADocSettingsOutcome => FindADocSettingsOutcome::Unchanged, 0, 1],
]);

/**
 * Save the global's blueprint with one text field and one toggle, on two tabs.
 */
function fadCommandBlueprint(): void
{
    $blueprint = BlueprintFacade::make(FindADocSettingsGlobalCreator::GLOBAL_HANDLE);
    $blueprint->setNamespace('globals');
    $blueprint->setContents(['tabs' => [
        'clinical_providers' => ['sections' => [['fields' => [
            ['handle' => 'provider_single_name', 'field' => ['type' => 'text']],
            ['handle' => 'provider_archive_featured_image', 'field' => ['type' => 'assets', 'container' => 'images', 'max_files' => 1]],
        ]]]],
        'mychart_open_scheduling' => ['sections' => [['fields' => [['handle' => 'mychart_scheduling_query', 'field' => ['type' => 'toggle']]]]]],
    ]]);
    $blueprint->save();
}

/**
 * A read serving no removal rules and the given settings pages.
 *
 * @param  array<string, array<string, mixed>>  $pages  The settings pages
 */
function fadCommandPages(array $pages): FindADocSettingsCommand
{
    return FindADocSettingsCommand::serving(['rules' => null, 'service_lines' => [], 'regions' => [], 'pages' => $pages]);
}

it('reads the settings pages from the same options response as the rules', function (): void {
    $client = new FindADocSettingsClient(['options' => [], 'acf' => ['uamswp-fad-providers' => ['names' => ['provider_single_name' => 'Example Clinician']]]]);

    expect(fadCommandRead($client)['pages'])->toBe(['uamswp-fad-providers' => ['provider_single_name' => 'Example Clinician']])
        ->and($client->paths)->toBe(['options@50']);
});

it('says how many settings it wrote, and on which tabs', function (): void {
    fadCommandBlueprint();

    $output = fadCommandRun(fadCommandPages([
        'uamswp-fad-providers' => ['provider_single_name' => 'Example Clinician'],
        'uamswp-fad-mychart' => ['mychart_scheduling_query_system' => '1'],
    ]));

    expect($output)->toContain("Wrote 2 Find-a-Doc setting(s) from site 'default' to uams_fad_settings (clinical_providers, mychart_open_scheduling); 0 already matched.")
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
});

it('says the global already holds the settings on a re-run', function (): void {
    fadCommandBlueprint();
    $pages = ['uamswp-fad-providers' => ['provider_single_name' => 'Example Clinician']];
    fadCommandRun(fadCommandPages($pages));

    $output = fadCommandRun(fadCommandPages($pages));

    expect($output)->toContain("uams_fad_settings already holds the 1 Find-a-Doc setting(s) from site 'default' (clinical_providers).")
        ->and($output)->not->toContain('Wrote');
});

it('reports a value the host field cannot hold on screen and in the warning summary', function (): void {
    fadCommandBlueprint();

    $output = fadCommandRun(fadCommandPages(['uamswp-fad-mychart' => ['mychart_scheduling_query_system' => 'maybe']]));

    expect($output)->toContain("Find-a-Doc setting 'mychart_scheduling_query' on tab 'mychart_open_scheduling' was left out: its WordPress value is not one a toggle field holds.")
        ->and(ImportWarningManager::getWarnings('content', 'fad_setting_unwritable'))->toBe([[
            'site' => 'default',
            'tab' => 'mychart_open_scheduling',
            'field' => 'mychart_scheduling_query',
            'type' => 'toggle',
        ]]);
});

it('says nothing about the tabs when the site serves none of their pages, or never saved them', function (bool $served): void {
    fadCommandBlueprint();

    $output = fadCommandRun(fadCommandPages($served ? ['uamswp-fad-providers' => ['provider_single_name' => null]] : []));

    expect($output)->toBe('')
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
})->with([
    'no page' => [false],
    'a page never saved' => [true],
]);

it('reports a missing global for the tabs in the warning summary', function (): void {
    $global = GlobalSet::findByHandle(FindADocSettingsGlobalCreator::GLOBAL_HANDLE);

    if ($global instanceof ConcreteGlobalSet) {
        $global->delete();
    }

    $output = fadCommandRun(fadCommandPages(['uamswp-fad-providers' => ['provider_single_name' => 'Example Clinician']]));

    expect($output)->toContain('uams_fad_settings Global or its blueprint not found - skipping the Find-a-Doc settings tabs')
        ->and(ImportWarningManager::getWarnings('content', 'fad_settings_not_imported'))->toBe([[
            'site' => 'default',
            'reason' => 'global_missing',
        ]]);
});

it('reports a failed tabs write and goes on', function (): void {
    fadCommandBlueprint();
    Event::listen(GlobalVariablesSaving::class, static function (): never {
        throw new RuntimeException('The disk is full.');
    });

    $output = fadCommandRun(fadCommandPages(['uamswp-fad-providers' => ['provider_single_name' => 'Example Clinician']]));

    expect($output)->toContain("Find-a-Doc settings for site 'default' not imported, uams_fad_settings left as it is - could not be written: The disk is full.")
        ->and(ImportWarningManager::getWarnings('content', 'fad_settings_not_imported'))->toBe([[
            'site' => 'default',
            'reason' => 'error',
            'error' => 'The disk is full.',
        ]]);
});

it('reads the brand organization terms only when a default brand organization is saved', function (mixed $saved, array $paths, array $terms): void {
    $client = new FindADocSettingsClient(['options' => [], 'acf' => ['fad-settings' => ['names' => ['fad_default_brandorg_affiliation' => $saved]]]]);

    $read = fadCommandRead($client);

    expect($client->paths)->toBe($paths)
        ->and($read['brand_terms'])->toBe($terms);
})->with([
    'a saved slug' => [['uams'], ['options@50', 'terms/brand_organization_uams@50'], ['uams' => 'University of Arkansas for Medical Sciences']],
    'a saved radio slug' => ['uams', ['options@50', 'terms/brand_organization_uams@50'], ['uams' => 'University of Arkansas for Medical Sciences']],
    'an empty checkbox' => [[], ['options@50'], []],
    'a blank radio' => ['', ['options@50'], []],
    'a value saved as the number zero' => [0, ['options@50', 'terms/brand_organization_uams@50'], ['uams' => 'University of Arkansas for Medical Sciences']],
    'never saved' => [null, ['options@50'], []],
]);

it('reports a brand organization with no match on screen and in the warning summary', function (): void {
    $blueprint = BlueprintFacade::make(FindADocSettingsGlobalCreator::GLOBAL_HANDLE);
    $blueprint->setNamespace('globals');
    $blueprint->setContents(['tabs' => ['main' => ['sections' => [['fields' => [
        ['handle' => 'fad_default_brand_organization_affiliation', 'field' => ['type' => 'entries', 'collections' => ['organizations']]],
    ]]]]]]);
    $blueprint->save();

    $output = fadCommandRun(FindADocSettingsCommand::serving([
        'rules' => null,
        'service_lines' => [],
        'regions' => [],
        'pages' => ['fad-settings' => ['fad_default_brandorg_affiliation' => ['example-brand']]],
        'brand_terms' => ['example-brand' => 'Example Brand'],
    ]));

    expect($output)->toContain("Find-a-Doc setting 'fad_default_brand_organization_affiliation' on tab 'main' left out brand organization 'example-brand' (Example Brand): no UAMS brand organization has its slug or its name.")
        ->and(ImportWarningManager::getWarnings('content', 'fad_setting_unmatched'))->toBe([[
            'site' => 'default',
            'tab' => 'main',
            'field' => 'fad_default_brand_organization_affiliation',
            'slug' => 'example-brand',
            'name' => 'Example Brand',
            'reason' => 'no_match',
        ]]);
});

it('says a title two organizations share when it reports an unmatched brand organization', function (): void {
    $input = new ArrayInput([]);
    $buffer = new BufferedOutput;
    $command = FindADocSettingsCommand::serving(null);
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $buffer));

    new ReflectionMethod(ImportWordPress::class, 'reportFindADocSettingsTabs')
        ->invoke($command, 'default', new FindADocSettingsTabsResult(FindADocSettingsOutcome::Unchanged, ['main'], 0, 0, [], [
            ['tab' => 'main', 'field' => 'fad_default_brand_organization_clinical', 'slug' => 'uams', 'name' => null, 'reason' => 'ambiguous'],
        ]));

    expect($buffer->fetch())->toContain("left out brand organization 'uams': more than one organization is titled with its name.");
});

it('writes an image and reports one that could not be imported on screen and in the warning summary', function (): void {
    fadCommandBlueprint();
    $command = fadCommandPages(['uamswp-fad-providers' => ['provider_archive_featured_image' => '77', 'provider_single_name' => 'Example Clinician']]);
    $command->images = static fn (string $id): ?string => null;

    $output = fadCommandRun($command);

    expect($output)->toContain("Find-a-Doc setting 'provider_archive_featured_image' on tab 'clinical_providers' was left out: its image, WordPress attachment 77, could not be imported. Upload it in the Control Panel if it is still wanted.")
        ->and($output)->toContain("Wrote 1 Find-a-Doc setting(s) from site 'default' to uams_fad_settings (clinical_providers)")
        ->and(ImportWarningManager::getWarnings('content', 'fad_setting_image_not_imported'))->toBe([[
            'site' => 'default',
            'tab' => 'clinical_providers',
            'field' => 'provider_archive_featured_image',
            'attachment' => '77',
        ]]);
});

it('fills an image field through the importer the step is handed', function (): void {
    fadCommandBlueprint();
    $command = fadCommandPages(['uamswp-fad-providers' => ['provider_archive_featured_image' => '4521']]);
    $command->images = static fn (string $id): ?string => $id === '4521' ? 'fad/provider-archive.jpg' : null;

    fadCommandRun($command);

    $variables = GlobalSet::findByHandle(FindADocSettingsGlobalCreator::GLOBAL_HANDLE)?->in('default');

    if (! $variables instanceof StatamicVariables) {
        throw new RuntimeException('uams_fad_settings has no default localization.');
    }

    expect($variables->get('provider_archive_featured_image'))->toBe('fad/provider-archive.jpg')
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
});

it('hands the step no image importer on a run that does not read the migration API', function (): void {
    $command = new ReflectionClass(ImportWordPress::class)->newInstanceWithoutConstructor();

    expect(new ReflectionMethod(ImportWordPress::class, 'findADocSettingsImages')->invoke($command, 'default'))->toBeNull();
});

it('hands the step an importer that reads the attachment on the run site and imports it', function (): void {
    $client = new FindADocSettingsClient([]);
    $assets = Mockery::mock(AssetImporter::class);
    $assets->shouldReceive('importImage')
        ->once()
        ->withArgs(static fn (string $id, string $site): bool => $id === '4521' && $site === 'default')
        ->andReturn('fad/provider-archive.jpg');

    $command = new ReflectionClass(ImportWordPress::class)->newInstanceWithoutConstructor();
    new ReflectionMethod(ImportWordPress::class, 'setFindADocSettingsSource')->invoke($command, $client, 50);
    new ReflectionProperty(ImportWordPress::class, 'assetImporter')->setValue($command, $assets);
    $command->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput));

    $images = new ReflectionMethod(ImportWordPress::class, 'findADocSettingsImages')->invoke($command, 'default');

    expect($images)->toBeInstanceOf(Closure::class);

    /** @var Closure(string): ?string $images */
    expect($images('4521'))->toBe('fad/provider-archive.jpg')
        ->and($client->paths)->toBe(['posts/attachment@50']);
});
