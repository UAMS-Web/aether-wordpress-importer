<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client;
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
 * A migration API loader whose read returns the forms it is given, and counts its reads.
 */
final class BaseFormPluginSelectorTestApiLoader extends MigrationApiFormLoader
{
    public int $reads = 0;

    /**
     * @param  array<int|string, mixed>|null  $forms  What load() returns
     */
    public function __construct(private readonly ?array $forms)
    {
        parent::__construct('TestForms', 'test');
    }

    /** @return array<int|string, mixed>|null */
    public function load(Command $command): ?array
    {
        $this->reads++;

        return $this->forms;
    }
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
    $api = new BaseFormPluginSelectorTestApiLoader(baseFormPluginSelectorForms());

    expect((new BaseFormPluginSelectorTestSelector($api))->hasMigrationApiSource())->toBeFalse();

    $api->setMigrationApiSource(new Client('https://example.test', 'shhh'));

    expect((new BaseFormPluginSelectorTestSelector($api))->hasMigrationApiSource())->toBeTrue();
});

it('reads the definitions from the migration API without asking anything', function (): void {
    $api = new BaseFormPluginSelectorTestApiLoader(baseFormPluginSelectorForms());
    $api->setMigrationApiSource(new Client('https://example.test', 'shhh'));

    [$forms, $out] = baseFormPluginSelectorRun(
        fn (InputInterface $input, OutputInterface $output, Command $command): ?array => (new BaseFormPluginSelectorTestSelector($api))->select($input, $output, $command),
        "no\n"
    );

    expect($forms)->toBe(baseFormPluginSelectorForms())
        ->and($api->reads)->toBe(1)
        ->and($out)->toBe('')
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
});

it('returns nothing when the migration API read fails, or serves no usable forms', function (?array $served, string $said): void {
    $logged = [];
    Log::shouldReceive('error')->andReturnUsing(function (string $message, array $context = []) use (&$logged): void {
        $logged[] = [$message, $context];
    });

    $api = new BaseFormPluginSelectorTestApiLoader($served);
    $api->setMigrationApiSource(new Client('https://example.test', 'shhh'));

    [$forms, $out] = baseFormPluginSelectorRun(
        fn (InputInterface $input, OutputInterface $output, Command $command): ?array => (new BaseFormPluginSelectorTestSelector($api))->select($input, $output, $command)
    );

    expect($forms)->toBeNull()
        ->and($api->reads)->toBe(1);

    // A failed read was already reported by the loader; only an unusable one is reported here
    if ($said === '') {
        expect($out)->toBe('')
            ->and(ImportWarningManager::getAllWarnings())->toBe([])
            ->and($logged)->toBe([]);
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
    $api = new BaseFormPluginSelectorTestApiLoader(baseFormPluginSelectorForms());

    [$forms, $out] = baseFormPluginSelectorRun(
        fn (InputInterface $input, OutputInterface $output, Command $command): ?array => (new BaseFormPluginSelectorTestSelector($api))->select($input, $output, $command),
        $answers
    );

    // Nothing is read and nothing is asked: the definitions exist only behind the API
    expect($forms)->toBeNull()
        ->and($api->reads)->toBe(0)
        ->and($out)->toContain('TestForms form definitions are read from the migration API, so this run imports none.')
        ->and($out)->toContain('Run the import with --source=api to import them.')
        ->and(ImportWarningManager::getWarnings('forms', 'definitions_not_sourced'))->toBe([['plugin' => 'TestForms']]);
})->with([
    'an interactive run' => ["forms.json\n"],
    'a run that is not interactive' => [null],
]);
