<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MigrationApiException;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\BaseFormPluginSelector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\BaseFormPluginValidator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders\MigrationApiFormLoader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

/**
 * `BaseFormPluginSelector`, through a minimal plugin: the migration API read, its
 * validation, and the run with no API source, which imports no forms and says so (#77).
 */
uses(StatamicTestCase::class);

/**
 * A validator that accepts a form carrying a title.
 */
final class BaseFormPluginSelectorTestValidator extends BaseFormPluginValidator
{
    /**
     * A form is one with a title.
     */
    protected function validateFormStructure(mixed $form): bool
    {
        return is_array($form) && isset($form['title']);
    }
}

/**
 * A migration API client serving the forms it is given, and counting its reads.
 *
 * The real loader reads through it, so the test does not override the loader's `load()`, whose
 * signature this change moved.
 */
final class BaseFormPluginSelectorTestClient extends Client
{
    public int $reads = 0;

    /**
     * @param  array<int, mixed>|null  $forms  What a read serves, or null to fail it
     */
    public function __construct(private readonly ?array $forms)
    {
        parent::__construct('https://example.test', 'shhh');
    }

    /**
     * {@inheritDoc}
     */
    public function paginate(string $path, ?int $site = null, array $query = []): array
    {
        $this->reads++;

        return $this->forms ?? throw new MigrationApiException('The forms endpoint answered 503.');
    }
}

/**
 * The plugin's migration API loader, reading through the given client, or with no source.
 */
function baseFormPluginSelectorLoader(?BaseFormPluginSelectorTestClient $client): MigrationApiFormLoader
{
    $loader = new MigrationApiFormLoader('TestForms', 'test');

    if ($client instanceof BaseFormPluginSelectorTestClient) {
        $loader->setMigrationApiSource($client);
    }

    return $loader;
}

/**
 * The selector under test.
 */
final class BaseFormPluginSelectorTestSelector extends BaseFormPluginSelector
{
    public function __construct(MigrationApiFormLoader $loader)
    {
        parent::__construct(new BaseFormPluginSelectorTestValidator('TestForms'), 'TestForms', $loader);
    }

    /**
     * The slug `origin/main`'s selector still declares abstract, so this file loads when the
     * changed-tests job runs it against base. This branch's selector no longer calls it.
     *
     * @return string The plugin slug
     */
    protected function getPluginSlug(): string
    {
        return 'testforms';
    }
}

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
});

/**
 * Two forms the validator accepts.
 *
 * @return list<array<string, string>>
 */
function baseFormPluginSelectorForms(): array
{
    return [['title' => 'Contact'], ['title' => 'Apply']];
}

/**
 * Run a body inside a real Command::run(), which routes prompts to the input's stream.
 *
 * @param  Closure(InputInterface, OutputInterface, Command): (array<int|string, mixed>|null)  $body  What to run
 * @param  ?string  $answers  The scripted answers, or null for a run that is not interactive
 * @return array{array<int|string, mixed>|null, string} What the body returned, and the run's output
 */
function baseFormPluginSelectorRun(Closure $body, ?string $answers = null): array
{
    $input = new ArrayInput([]);

    if ($answers === null) {
        $input->setInteractive(false);
    } else {
        $stream = fopen('php://memory', 'r+');
        assert(is_resource($stream));
        fwrite($stream, $answers);
        rewind($stream);
        $input->setStream($stream);
    }

    $command = new class($body) extends Command
    {
        protected $signature = 'test:base-form-plugin-selector';

        /** @var array<int|string, mixed>|null */
        public ?array $forms = null;

        /**
         * @param  Closure(InputInterface, OutputInterface, Command): (array<int|string, mixed>|null)  $body
         */
        public function __construct(private readonly Closure $body)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $this->forms = ($this->body)($this->input, $this->output, $this);

            return self::SUCCESS;
        }
    };

    $buffer = new BufferedOutput;
    $command->setLaravel(app());
    $command->run($input, $buffer);

    return [$command->forms, $buffer->fetch()];
}

it('reads from the migration API only when its loader has an API source', function (): void {
    expect((new BaseFormPluginSelectorTestSelector(baseFormPluginSelectorLoader(null)))->hasMigrationApiSource())->toBeFalse()
        ->and((new BaseFormPluginSelectorTestSelector(baseFormPluginSelectorLoader(new BaseFormPluginSelectorTestClient([]))))->hasMigrationApiSource())->toBeTrue();
});

it('reads the definitions from the migration API without asking anything', function (): void {
    $client = new BaseFormPluginSelectorTestClient(baseFormPluginSelectorForms());
    $api = baseFormPluginSelectorLoader($client);

    [$forms, $out] = baseFormPluginSelectorRun(
        fn (InputInterface $input, OutputInterface $output, Command $command): ?array => (new BaseFormPluginSelectorTestSelector($api))->select($input, $output, $command),
        "no\n"
    );

    expect($forms)->toBe(baseFormPluginSelectorForms())
        ->and($client->reads)->toBe(1)
        // The loader says how many it read; nothing is asked
        ->and(trim($out))->toBe('Read 2 TestForms form definition(s) from the migration API.')
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
});

it('returns nothing when the migration API read fails, or serves no usable forms', function (?array $served, string $said): void {
    $logged = [];
    Log::shouldReceive('error')->andReturnUsing(function (string $message, array $context = []) use (&$logged): void {
        $logged[] = [$message, $context];
    });

    $client = new BaseFormPluginSelectorTestClient($served === null ? null : array_values($served));
    $api = baseFormPluginSelectorLoader($client);

    [$forms, $out] = baseFormPluginSelectorRun(
        fn (InputInterface $input, OutputInterface $output, Command $command): ?array => (new BaseFormPluginSelectorTestSelector($api))->select($input, $output, $command)
    );

    expect($forms)->toBeNull()
        ->and($client->reads)->toBe(1);

    // A failed read is reported by the loader alone; the selector adds nothing to it
    if ($said === '') {
        expect(trim($out))->toBe('Could not read TestForms definitions from the migration API: The forms endpoint answered 503.')
            ->and(ImportWarningManager::getAllWarnings())->toBe([])
            ->and($logged)->toBe([[
                'MigrationApiFormLoader::loadFromApi: TestForms read failed',
                ['endpoint' => 'forms/test', 'site' => null, 'message' => 'The forms endpoint answered 503.'],
            ]]);
    } else {
        expect($out)->toContain($said)
            ->and(ImportWarningManager::getWarnings('forms', 'definitions_unusable'))->toBe([['plugin' => 'TestForms', 'definitions' => 1]]);

        expect($logged)->toBe([[
            'TestForms\\Selector::select: The migration API returned no usable TestForms form definitions',
            ['plugin' => 'TestForms', 'definitions' => 1],
        ]]);
    }
})->with([
    'the read failed' => [null, ''],
    'no form has a title' => [[['name' => 'untitled']], 'The migration API returned no usable TestForms form definitions.'],
]);

it('imports no forms on a run with no API source, and says so on screen and in the summary', function (?string $answers): void {
    $api = baseFormPluginSelectorLoader(null);

    [$forms, $out] = baseFormPluginSelectorRun(
        fn (InputInterface $input, OutputInterface $output, Command $command): ?array => (new BaseFormPluginSelectorTestSelector($api))->select($input, $output, $command),
        $answers
    );

    // Nothing is read and nothing is asked: the definitions exist only behind the API
    expect($forms)->toBeNull()
        ->and($out)->toContain('TestForms form definitions are read from the migration API, so this run imports none. Run the import with --source=api to import them.')
        ->and(ImportWarningManager::getWarnings('forms', 'definitions_not_sourced'))->toBe([['plugin' => 'TestForms']]);
})->with([
    'an interactive run' => ["forms.json\n"],
    'a run that is not interactive' => [null],
]);

it('reads nothing on a run with no API source, even through a loader that would serve forms', function (): void {
    // A loader whose own check says it has no source, but which would serve forms if asked
    $client = new BaseFormPluginSelectorTestClient(baseFormPluginSelectorForms());
    $loader = new class($client) extends MigrationApiFormLoader
    {
        public function __construct(private readonly BaseFormPluginSelectorTestClient $served)
        {
            parent::__construct('TestForms', 'test');
            $this->setMigrationApiSource($served);
        }

        public function hasMigrationApiSource(): bool
        {
            return false;
        }
    };

    [$forms] = baseFormPluginSelectorRun(
        fn (InputInterface $input, OutputInterface $output, Command $command): ?array => (new BaseFormPluginSelectorTestSelector($loader))->select($input, $output, $command)
    );

    expect($forms)->toBeNull()
        ->and($client->reads)->toBe(0);
});
