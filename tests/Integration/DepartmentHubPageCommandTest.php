<?php

declare(strict_types=1);

/**
 * The import command's news page designation from the WordPress posts page (#68).
 *
 * The command reads the posts page through the migration API client a run is given, and says
 * what it did. These tests give it a client that answers `/options` from a fixture, so the
 * read, the designation and the report run as a real run runs them.
 *
 * @command  php vendor/bin/pest tests/Integration/DepartmentHubPageCommandTest.php
 */

use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Log;
use Statamic\Entries\Entry as ConcreteEntry;
use Statamic\Facades\Blink;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint;
use Statamic\Globals\GlobalSet as ConcreteGlobalSet;
use Statamic\Globals\Variables as StatamicVariables;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\ImportWordPress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\DepartmentHubPageDesignator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\DepartmentOrganizationDesignator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MigrationApiException;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * A migration API client whose `/options` answers from a fixture, or fails.
 */
final class HubPageOptionsClient extends Client
{
    /**
     * The sites each `get()` was asked for.
     *
     * @var list<int|null>
     */
    public array $sites = [];

    /**
     * @param  array<mixed>|null  $payload  The payload to serve, or null to fail the read
     */
    public function __construct(
        private readonly ?array $payload
    ) {
        parent::__construct('https://example.test', 'shhh');
    }

    /**
     * {@inheritDoc}
     */
    public function get(string $path, ?int $site = null, array $query = []): array
    {
        $this->sites[] = $site;

        if ($path !== 'options') {
            throw new LogicException("Only /options is served here, not /{$path}.");
        }

        if ($this->payload === null) {
            throw new MigrationApiException('The options endpoint answered 503.');
        }

        return $this->payload;
    }
}

/**
 * The command, built without its constructor, with an output, and the buffer behind it.
 *
 * @param  HubPageOptionsClient|null  $client  The migration API client, or null for a file-sourced run
 * @return array{ImportWordPress, BufferedOutput}
 */
function hubPageCommand(?HubPageOptionsClient $client): array
{
    $command = new ReflectionClass(ImportWordPress::class)->newInstanceWithoutConstructor();
    new ReflectionMethod(ImportWordPress::class, 'setPostsPageSource')->invoke($command, $client, 50);
    $input = new ArrayInput([]);
    $buffer = new BufferedOutput;
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $buffer));

    return [$command, $buffer];
}

/**
 * Run the designation for the default site, and answer what it printed on one line.
 */
function hubPageDesignate(ImportWordPress $command, BufferedOutput $buffer): string
{
    new ReflectionMethod(ImportWordPress::class, 'designateDepartmentHubPage')->invoke($command, 'default');

    return (string) preg_replace('/\s+/', ' ', $buffer->fetch());
}

/**
 * The default site's `department_hub_page`.
 */
function hubPageDesignation(): mixed
{
    $localized = GlobalSet::findByHandle(DepartmentOrganizationDesignator::GLOBAL_HANDLE)?->in('default');

    return $localized instanceof StatamicVariables
        ? $localized->get(DepartmentHubPageDesignator::FIELD_HANDLE)
        : throw new RuntimeException('The multisite settings global has no default localization.');
}

beforeEach(function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
    ]);

    $collection = CollectionFacade::make('pages');
    $collection->sites(['default']);
    $collection->save();

    foreach (['page', DepartmentHubPageDesignator::HUB_BLUEPRINT] as $handle) {
        $blueprint = BlueprintFacade::make($handle);
        $blueprint->setNamespace('collections.pages');
        $blueprint->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]);
        $blueprint->save();
    }

    $global = new ConcreteGlobalSet;
    $global->handle(DepartmentOrganizationDesignator::GLOBAL_HANDLE);
    $global->sites(['default']);
    $global->save();

    // The page the fixture's `page_for_posts` names
    $entry = EntryFacade::make();

    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->id('news-9101-abc123');
    $entry->collection('pages');
    $entry->locale('default');
    $entry->slug('news');
    $entry->blueprint('page');
    $entry->data(['title' => 'News', 'blueprint' => 'page']);
    $entry->save();

    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();

    // Blueprints are not Stache items, so they are removed by hand
    foreach ([
        'collections.pages.page',
        'collections.pages.'.DepartmentHubPageDesignator::HUB_BLUEPRINT,
        'collections.pages.basic_page',
    ] as $handle) {
        $blueprint = BlueprintFacade::find($handle);

        if ($blueprint instanceof Blueprint) {
            $blueprint->delete();
        }
    }
});

it('designates the posts page the migration API names, for the site the run reads', function (): void {
    $client = new HubPageOptionsClient(MigrationApiFixtures::options('posts-page'));
    [$command, $buffer] = hubPageCommand($client);

    expect(hubPageDesignate($command, $buffer))
        ->toContain("Designated WordPress page '9101' as site 'default''s news page (department_hub_page).")
        ->and(hubPageDesignation())->toBe('news-9101-abc123')
        ->and($client->sites)->toBe([50])
        ->and(ImportWarningManager::hasWarnings())->toBeFalse();
});

it('says so on a re-run, and writes nothing', function (): void {
    [$command, $buffer] = hubPageCommand(new HubPageOptionsClient(MigrationApiFixtures::options('posts-page')));
    hubPageDesignate($command, $buffer);

    expect(hubPageDesignate($command, $buffer))
        ->toContain("WordPress page '9101' is already site 'default''s news page (department_hub_page).")
        ->and(hubPageDesignation())->toBe('news-9101-abc123');
});

it('leaves a site with no posts page undesignated', function (): void {
    [$command, $buffer] = hubPageCommand(new HubPageOptionsClient(MigrationApiFixtures::options('no-knowledge-base')));

    expect(hubPageDesignate($command, $buffer))
        ->toContain("WordPress shows no posts page for site 'default' - department_hub_page left as it is.")
        ->and(hubPageDesignation())->toBeNull()
        ->and(ImportWarningManager::hasWarnings())->toBeFalse();
});

it('reports a posts page that did not import, on screen and in the warning summary', function (): void {
    $payload = MigrationApiFixtures::options('posts-page');
    $payload['options'] = ['show_on_front' => 'page', 'page_for_posts' => '4242'];
    [$command, $buffer] = hubPageCommand(new HubPageOptionsClient($payload));

    expect(hubPageDesignate($command, $buffer))
        ->toContain("WordPress names page '4242' as site 'default''s posts page, but no pages entry was found for it - department_hub_page not set.")
        ->and(hubPageDesignation())->toBeNull()
        ->and(ImportWarningManager::getWarnings('content', 'department_hub_page_not_set'))
        ->toBe([['site' => 'default', 'wordpress_page_id' => '4242', 'reason' => 'dangling_reference']]);
});

/**
 * Save a `pages` entry on the default site.
 *
 * @param  string  $id  The entry id
 * @param  string  $blueprint  The blueprint it is on
 */
function hubPageEntry(string $id, string $blueprint): void
{
    $entry = EntryFacade::make();

    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->id($id);
    $entry->collection('pages');
    $entry->locale('default');
    $entry->slug($id);
    $entry->blueprint($blueprint);
    $entry->data(['title' => 'Earlier', 'blueprint' => $blueprint]);
    $entry->save();
}

/**
 * Name an entry as the default site's news page, as an earlier run left it.
 *
 * @param  string  $id  The entry id
 */
function hubPageDesignateBefore(string $id): void
{
    $localized = GlobalSet::findByHandle(DepartmentOrganizationDesignator::GLOBAL_HANDLE)?->in('default');

    if (! $localized instanceof StatamicVariables) {
        throw new RuntimeException('The multisite settings global has no default localization.');
    }

    $localized->set(DepartmentHubPageDesignator::FIELD_HANDLE, $id);
    $localized->save();
}

it('designates the entry the page pass of the run wrote, not an earlier copy carrying the same WordPress id', function (): void {
    // "Create an additional file" gave the copy an id without the WordPress id (#683)
    hubPageEntry('news_copy-1-0b5f3c1e', 'page');
    [$command, $buffer] = hubPageCommand(new HubPageOptionsClient(MigrationApiFixtures::options('posts-page')));
    new ReflectionMethod(ImportWordPress::class, 'rememberImportedPageEntries')->invoke($command, [
        9101 => ['entry' => 'news_copy-1-0b5f3c1e', 'parent' => '0', 'menu_order' => 0, 'title' => 'News'],
        9200 => ['entry' => '', 'parent' => '0'],
        9300 => 'not page data',
        9400 => ['entry' => 5],
    ]);
    $recorded = new ReflectionProperty(ImportWordPress::class, 'importedPageEntryIds')->getValue($command);

    expect(hubPageDesignate($command, $buffer))
        ->toContain("Designated WordPress page '9101' as site 'default''s news page (department_hub_page).")
        ->and(hubPageDesignation())->toBe('news_copy-1-0b5f3c1e')
        // Only a non-empty string entry id is kept
        ->and($recorded)->toBe([9101 => 'news_copy-1-0b5f3c1e']);
});

it('reports the page designated before once it moves off the hub blueprint', function (): void {
    $blueprint = BlueprintFacade::make('basic_page');
    $blueprint->setNamespace('collections.pages');
    $blueprint->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]);
    $blueprint->save();
    // The collection's blueprints were read in beforeEach and are held for the request
    Blink::flush();
    hubPageEntry('earlier-8000-abc', DepartmentHubPageDesignator::HUB_BLUEPRINT);
    hubPageDesignateBefore('earlier-8000-abc');
    [$command, $buffer] = hubPageCommand(new HubPageOptionsClient(MigrationApiFixtures::options('posts-page')));

    expect(hubPageDesignate($command, $buffer))
        ->toContain("Entry 'earlier-8000-abc' was site 'default''s news page before and has been moved from the 'department_hub' blueprint to 'basic_page'. Check that blueprint in the Control Panel.")
        ->and(hubPageDesignation())->toBe('news-9101-abc123')
        ->and(ImportWarningManager::getWarnings('content', 'department_hub_page_moved_back'))
        ->toBe([['site' => 'default', 'entry_id' => 'earlier-8000-abc', 'blueprint' => 'basic_page']]);
});

it('reports the page designated before when there is no blueprint to move it back to', function (): void {
    hubPageEntry('earlier-8000-abc', DepartmentHubPageDesignator::HUB_BLUEPRINT);
    hubPageDesignateBefore('earlier-8000-abc');
    [$command, $buffer] = hubPageCommand(new HubPageOptionsClient(MigrationApiFixtures::options('posts-page')));

    expect(hubPageDesignate($command, $buffer))
        ->toContain("Entry 'earlier-8000-abc' was site 'default''s news page before and stays on the 'department_hub' blueprint, because the pages collection has no blueprint to move it back to. Choose its blueprint in the Control Panel.")
        ->and(ImportWarningManager::getWarnings('content', 'department_hub_page_moved_back'))
        ->toBe([['site' => 'default', 'entry_id' => 'earlier-8000-abc', 'blueprint' => 'unchanged']]);
});

it('warns and writes nothing when the options endpoint cannot be read', function (): void {
    $log = Log::spy();
    [$command, $buffer] = hubPageCommand(new HubPageOptionsClient(null));

    expect(hubPageDesignate($command, $buffer))
        ->toContain("department_hub_page for site 'default' not set - could not read the posts page from the migration API: The options endpoint answered 503.")
        ->and(hubPageDesignation())->toBeNull()
        ->and(ImportWarningManager::getWarnings('content', 'department_hub_page_not_set'))
        ->toBe([['site' => 'default', 'reason' => 'error', 'error' => 'The options endpoint answered 503.']]);

    // Logged with the site and the error, for whoever reads the log rather than the console
    $log->shouldHaveReceived('warning')->once()->with(
        'ImportWordPress::designateDepartmentHubPage failed',
        ['site' => 'default', 'error' => 'The options endpoint answered 503.']
    );
});

it('reports any other failure and lets the run go on to its summary', function (): void {
    // The page's stored blueprint is not in the collection, so reading it throws
    BlueprintFacade::find('collections.pages.page')?->delete();
    Blink::flush();
    [$command, $buffer] = hubPageCommand(new HubPageOptionsClient(MigrationApiFixtures::options('posts-page')));

    expect(hubPageDesignate($command, $buffer))
        ->toContain("department_hub_page for site 'default' not set - failed: ")
        ->and(hubPageDesignation())->toBeNull()
        ->and(ImportWarningManager::getWarnings('content', 'department_hub_page_not_set'))->toHaveCount(1);
});

it('reads nothing on a file-sourced run, and says the designation is left as it is', function (): void {
    [$command, $buffer] = hubPageCommand(null);

    expect(hubPageDesignate($command, $buffer))
        ->toContain("The posts page is read from the migration API, so this run leaves site 'default''s department_hub_page as it is.")
        ->and(hubPageDesignation())->toBeNull();
});

it('says when the page keeps its own blueprint for want of the hub blueprint', function (): void {
    BlueprintFacade::find('collections.pages.'.DepartmentHubPageDesignator::HUB_BLUEPRINT)?->delete();

    // Saving the page above cached the collection's blueprints for the request
    Blink::flush();
    [$command, $buffer] = hubPageCommand(new HubPageOptionsClient(MigrationApiFixtures::options('posts-page')));

    expect(hubPageDesignate($command, $buffer))
        ->toContain("The pages collection has no 'department_hub' blueprint, so WordPress page '9101' keeps its own blueprint.")
        ->and(hubPageDesignation())->toBe('news-9101-abc123')
        ->and(ImportWarningManager::getWarnings('content', 'department_hub_page_not_set'))
        ->toBe([['site' => 'default', 'wordpress_page_id' => '9101', 'reason' => 'hub_blueprint_missing']]);
});

it('reports a missing global set', function (): void {
    $global = GlobalSet::findByHandle(DepartmentOrganizationDesignator::GLOBAL_HANDLE);

    if (! $global instanceof ConcreteGlobalSet) {
        throw new RuntimeException('The multisite settings global was not created.');
    }

    $global->delete();
    [$command, $buffer] = hubPageCommand(new HubPageOptionsClient(MigrationApiFixtures::options('posts-page')));

    expect(hubPageDesignate($command, $buffer))
        ->toContain('uams_multisite_settings Global not found - skipping department_hub_page designation')
        ->and(ImportWarningManager::getWarnings('content', 'department_hub_page_not_set'))
        ->toBe([['site' => 'default', 'wordpress_page_id' => '9101', 'reason' => 'global_missing']]);
});

it('designates only after a run that imported pages', function (array $types, bool $designated): void {
    $client = new HubPageOptionsClient(MigrationApiFixtures::options('posts-page'));
    [$command, $buffer] = hubPageCommand($client);

    new ReflectionMethod(ImportWordPress::class, 'designateDepartmentHubPageAfter')->invoke($command, 'default', $types);

    expect(hubPageDesignation())->toBe($designated ? 'news-9101-abc123' : null)
        ->and($client->sites)->toBe($designated ? [50] : [])
        ->and($buffer->fetch() === '')->toBe(! $designated);
})->with([
    'pages' => [['page'], true],
    'pages among others' => [['post', 'page'], true],
    'posts only' => [['post'], false],
    'a type named like a page' => [['pages'], false],
    'nothing' => [[], false],
]);

it('reports a global set not localized for the site', function (): void {
    $global = GlobalSet::findByHandle(DepartmentOrganizationDesignator::GLOBAL_HANDLE);

    if (! $global instanceof ConcreteGlobalSet) {
        throw new RuntimeException('The multisite settings global was not created.');
    }

    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'other' => ['name' => 'Other', 'locale' => 'en_US', 'url' => '/other/'],
    ]);
    $global->sites(['other']);
    $global->save();
    [$command, $buffer] = hubPageCommand(new HubPageOptionsClient(MigrationApiFixtures::options('posts-page')));

    expect(hubPageDesignate($command, $buffer))
        ->toContain("uams_multisite_settings Global not available for site 'default' - skipping department_hub_page designation")
        // The report ends there, rather than running on into another outcome's
        ->not->toContain('keeps its own blueprint')
        ->and(ImportWarningManager::getWarnings('content', 'department_hub_page_not_set'))
        ->toBe([['site' => 'default', 'wordpress_page_id' => '9101', 'reason' => 'site_unavailable']]);
});
