<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\NinjaForms\ContentDetector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\NinjaForms\DataManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\NinjaForms\FormIdExtractor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\NinjaForms\UserInteractionHandler;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders\NinjaFormsLoader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\NinjaForms\Selector as NinjaFormsSelector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\NinjaForms\Validator as NinjaFormsValidator;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

/**
 * Ninja Forms sourced from the migration API (wordpress-importer-archive#810).
 *
 * Content references `[ninja_form id=N]`, and the endpoint serves every form with its own
 * `id`, so each reference is bound to the served form carrying it. A `.nff` export carries
 * no id at all, which is why the file path the API replaced (#77) asked the operator once
 * per referenced form.
 *
 * @command  php vendor/bin/pest tests/Integration/NinjaFormsSourcingTest.php
 */
uses(StatamicTestCase::class);

/**
 * One real-shaped Ninja Forms definition, as the endpoint serves it.
 *
 * @param  int  $id  The form ID the endpoint reports
 * @param  string  $title  The form title
 * @return array<string, mixed>
 */
function ninjaSampleForm(int $id, string $title): array
{
    return MigrationApiFixtures::form('ninja', [
        'id' => $id,
        'title' => $title,
        'settings' => [
            'title' => $title,
            'key' => 'form_'.$id,
            'embed_form' => '',
        ],
        'fields' => [
            [
                'id' => 1,
                'type' => 'textbox',
                'label' => 'Full name',
                'key' => 'full_name_1',
                'required' => 1,
            ],
            [
                'id' => 2,
                'type' => 'email',
                'label' => 'Email',
                'key' => 'email_2',
                'required' => 1,
            ],
        ],
        'actions' => [
            [
                'id' => 9,
                'type' => 'email',
                'label' => 'Admin Email',
                'to' => '{wp:admin_email}',
            ],
        ],
    ]);
}

/**
 * A command with output attached, so writeln()/info() have somewhere to go.
 */
function ninjaSourcingCommand(BufferedOutput $buffer, ?InputInterface $input = null): Command
{
    $command = new class extends Command
    {
        protected $signature = 'test:ninja-sourcing-host';
    };

    // `$command->ask()` and `$command->confirm()` read the input INSIDE this OutputStyle, not
    // the one passed to `select()`. A test that scripts answers must hand the same input to
    // both, or the trait checks one object's interactivity and reads another's stream.
    $command->setOutput(new OutputStyle($input ?? new ArrayInput([]), $buffer));

    return $command;
}

/**
 * Write a `.nff` export: one form per file, no id, optionally advertising one.
 *
 * @param  string  $path  Where to write it
 * @param  int  $id  The form id the CONTENT will reference
 * @param  string  $title  The form title
 * @param  string  $advertises  The id `settings.embed_form` advertises, or '' for none
 */
function ninjaWriteNffExport(string $path, int $id, string $title, string $advertises = ''): void
{
    $form = ninjaSampleForm($id, $title);

    // A `.nff` carries NO id at any level — that absence is the whole premise of this ticket,
    // so the fixture reproduces it rather than trimming a field for convenience.
    unset($form['id']);

    $settings = $form['settings'];

    // Narrowed through a local because the fixture's own type is `array<string, mixed>`, so a
    // nested offset write is a write to `mixed` as far as level max is concerned.
    $form['settings'] = \is_array($settings)
        ? \array_merge($settings, ['embed_form' => $advertises])
        : ['embed_form' => $advertises];

    \file_put_contents($path, (string) \json_encode($form));
}

/**
 * A parser over a one-item WXR whose content references the given form IDs by shortcode.
 *
 * @param  string  $workingDirectory  Scratch directory for the fixture
 * @param  list<int>  $formIds  The form IDs the content references
 */
function ninjaSourcingParser(string $workingDirectory, array $formIds): XmlParser
{
    $shortcodes = '';

    foreach ($formIds as $formId) {
        $shortcodes .= "[ninja_form id={$formId}]";
    }

    $document = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
        .'<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" '
        .'xmlns:wp="http://wordpress.org/export/1.2/">'."\n"
        .'<channel>'."\n"
        .'<wp:base_blog_url>https://uams-forms.test</wp:base_blog_url>'."\n"
        .'<item><title>Contact</title><link>https://uams-forms.test/contact</link>'
        .'<wp:post_id>101</wp:post_id><wp:post_name>contact</wp:post_name>'
        .'<wp:post_type>page</wp:post_type><wp:status>publish</wp:status>'
        .'<content:encoded><![CDATA['.$shortcodes.']]></content:encoded></item>'."\n"
        .'</channel>'."\n".'</rss>';

    $path = $workingDirectory.\DIRECTORY_SEPARATOR.'ninja-references.xml';
    \file_put_contents($path, $document);

    $parser = new XmlParser;
    $parser->parse($path);

    return $parser;
}

/**
 * A handler wired to a loader whose source is the caller's to configure.
 *
 * @return array{0: UserInteractionHandler, 1: DataManager, 2: NinjaFormsLoader}
 */
function ninjaSourcingHandler(): array
{
    $loader = new NinjaFormsLoader;
    $dataManager = new DataManager;

    $handler = new UserInteractionHandler(
        new ContentDetector,
        $dataManager,
        new NinjaFormsSelector(new NinjaFormsValidator, $loader),
        new FormIdExtractor
    );

    return [$handler, $dataManager, $loader];
}

beforeEach(function (): void {
    $this->workingDirectory = \sys_get_temp_dir()
        .\DIRECTORY_SEPARATOR
        .\uniqid('nf_sourcing_', true);

    \mkdir($this->workingDirectory);
});

afterEach(function (): void {
    foreach ((array) \glob($this->workingDirectory.\DIRECTORY_SEPARATOR.'*') as $file) {
        if (\is_string($file)) {
            \unlink($file);
        }
    }

    \rmdir($this->workingDirectory);
});

it('binds every referenced form from the endpoint without prompting for one', function (): void {
    // Both referenced ids are resolved from ids the endpoint itself reports, and the run is
    // non-interactive end to end.
    Http::fake([
        '*/forms/ninja*' => Http::response(
            [ninjaSampleForm(3, 'Contact Us'), ninjaSampleForm(7, 'Refer a Patient')],
            200,
            ['X-WP-Total' => '2']
        ),
    ]);

    [$handler, $dataManager, $loader] = ninjaSourcingHandler();
    $loader->setMigrationApiSource(new Client('https://example.test', 'shhh'));

    $buffer = new BufferedOutput;
    $command = ninjaSourcingCommand($buffer);

    // Non-interactive deliberately, so a question would decline rather than block the run
    $input = new ArrayInput([]);
    $input->setInteractive(false);

    $loaded = $handler->handleFormPluginDetection(
        ninjaSourcingParser($this->workingDirectory, [3, 7]),
        $input,
        $buffer,
        $command
    );

    expect($loaded)->toBeTrue();

    // Nothing is asked: both ids come from what the endpoint reports
    expect($buffer->fetch())->not->toContain('?');

    // Each form is keyed by the ID the CONTENT referenced, which is what the downstream
    // availability filter intersects against.
    $three = $dataManager->getNinjaForm(3);
    $seven = $dataManager->getNinjaForm(7);

    // Matched rather than indexed, so the assertion needs no narrowing of a `?array` and the
    // `id` it checks is the one the ENDPOINT reported, not the key it was filed under.
    expect($three)->not->toBeNull()
        ->and($seven)->not->toBeNull()
        ->and($three)->toMatchArray(['id' => 3, 'title' => 'Contact Us'])
        ->and($seven)->toMatchArray(['id' => 7, 'title' => 'Refer a Patient']);

});

it('binds nothing when no API source is configured, and says why', function (): void {
    // A `--source=wxr` run: the content references the forms, and with the file path gone
    // (#77) there is nowhere to read their definitions from
    Http::fake([
        '*' => Http::response('should not be called', 500),
    ]);

    [$handler, $dataManager] = ninjaSourcingHandler();

    $buffer = new BufferedOutput;

    $input = new ArrayInput([]);
    $input->setInteractive(false);

    $loaded = $handler->handleFormPluginDetection(
        ninjaSourcingParser($this->workingDirectory, [3, 7]),
        $input,
        $buffer,
        ninjaSourcingCommand($buffer)
    );

    expect($loaded)->toBeFalse()
        ->and($buffer->fetch())->toContain('NinjaForms form definitions are read from the migration API, so this run imports none.')
        ->and($dataManager->getNinjaForm(3))->toBeNull()
        ->and($dataManager->getNinjaForm(7))->toBeNull();

    Http::assertNothingSent();
});

it('reports a referenced form the endpoint does not serve rather than dropping it', function (): void {
    // A referenced ID with no definition behind it is the shape the availability filter
    // silently swallows — it intersects to an empty set and imports nothing without an
    // error. Saying so is the difference between a skipped form and an invisible one.
    Http::fake([
        '*/forms/ninja*' => Http::response(
            [ninjaSampleForm(3, 'Contact Us')],
            200,
            ['X-WP-Total' => '1']
        ),
    ]);

    [$handler, $dataManager, $loader] = ninjaSourcingHandler();
    $loader->setMigrationApiSource(new Client('https://example.test', 'shhh'));

    $buffer = new BufferedOutput;

    $loaded = $handler->handleFormPluginDetection(
        ninjaSourcingParser($this->workingDirectory, [3, 41]),
        new ArrayInput([]),
        $buffer,
        ninjaSourcingCommand($buffer)
    );

    // One of the two bound, so the run is not a failure — it is a partial with a named gap.
    expect($loaded)->toBeTrue()
        ->and($dataManager->getNinjaForm(3))->not->toBeNull()
        ->and($dataManager->getNinjaForm(41))->toBeNull()
        ->and($buffer->fetch())->toContain('form ID 41');
});

it('sends the site id the run was scoped to, so definitions come from that site', function (): void {
    // The hole wordpress-importer-archive#1100 found under Gravity: the site was stored and never sent, and no test
    // could catch it because every fake matched with or without the parameter. This asserts
    // the wire.
    Http::fake([
        '*/forms/ninja*' => Http::response([ninjaSampleForm(3, 'Contact Us')], 200, ['X-WP-Total' => '1']),
    ]);

    [$handler, , $loader] = ninjaSourcingHandler();
    $loader->setMigrationApiSource(new Client('https://example.test', 'shhh'), 7);

    $buffer = new BufferedOutput;

    $handler->handleFormPluginDetection(
        ninjaSourcingParser($this->workingDirectory, [3]),
        new ArrayInput([]),
        $buffer,
        ninjaSourcingCommand($buffer)
    );

    $urls = [];

    Http::assertSent(function (Request $request) use (&$urls): bool {
        $urls[] = $request->url();

        return true;
    });

    expect($urls)->not->toBeEmpty()
        ->and($urls[0])->toContain('site=7');
});

it('sends no site parameter when the run was not scoped to one', function (): void {
    // The control in the other direction: a hardcoded site would satisfy the arm above and
    // break every unscoped run.
    Http::fake([
        '*/forms/ninja*' => Http::response([ninjaSampleForm(3, 'Contact Us')], 200, ['X-WP-Total' => '1']),
    ]);

    [$handler, , $loader] = ninjaSourcingHandler();
    $loader->setMigrationApiSource(new Client('https://example.test', 'shhh'));

    $buffer = new BufferedOutput;

    $handler->handleFormPluginDetection(
        ninjaSourcingParser($this->workingDirectory, [3]),
        new ArrayInput([]),
        $buffer,
        ninjaSourcingCommand($buffer)
    );

    $urls = [];

    Http::assertSent(function (Request $request) use (&$urls): bool {
        $urls[] = $request->url();

        return true;
    });

    expect($urls)->not->toBeEmpty()
        ->and($urls[0])->not->toContain('site=');
});

it('yields the same bound form from the endpoint as from the .nff for that form', function (): void {
    // AC 1, asserted where the claim is actually decidable. What every downstream blueprint,
    // notification and action mapper reads is what the DataManager HOLDS after binding — not
    // the payload, which differs by construction: the file carries no `id` and the endpoint
    // does, so asserting the raw payloads matched would assert the opposite of the thing that
    // makes this slice worth building.
    //
    // The `.nff` arm is the export decoded as the deleted file path decoded it (#77): it is
    // the shape the Ninja mapping was written against, so the bound form must not differ.
    $exportPath = $this->workingDirectory.\DIRECTORY_SEPARATOR.'contact.nff';
    ninjaWriteNffExport($exportPath, 3, 'Contact Us');

    Http::fake([
        '*/forms/ninja*' => Http::response([ninjaSampleForm(3, 'Contact Us')], 200, ['X-WP-Total' => '1']),
    ]);

    $command = ninjaSourcingCommand(new BufferedOutput);

    $fromFile = \json_decode((string) \file_get_contents($exportPath), true);

    $apiLoader = new NinjaFormsLoader;
    $apiLoader->setMigrationApiSource(new Client('https://example.test', 'shhh'));
    $fromApi = $apiLoader->load($command);

    expect($fromFile)->not->toBeNull()
        ->and($fromApi)->not->toBeNull();

    // Bind each through its own manager and hold both. Two managers are two stores (wordpress-importer-archive#1103),
    // so the arms can be compared side by side — the comparison this test always meant to
    // make. Under the static store this had to bind, read, clear and bind again, and the API
    // arm read its binding back from a manager that had never written it, which only worked
    // because every manager was one slot. Equal values cannot expose a shared store from
    // here; the independence test in tests/Unit/BaseDataManagerTest.php is what does.
    $fileManager = new DataManager;

    $fileManager->addNinjaForm(3, (array) $fromFile);
    $boundFromFile = $fileManager->getNinjaForm(3);

    // The API arm returns a LIST of the site's forms; the handler picks the one whose served
    // `id` matches the reference, which is the step the file path has no counterpart for.
    $served = ((array) $fromApi)[0] ?? null;

    expect($served)->toBeArray();

    $apiManager = new DataManager;

    $apiManager->addNinjaForm(3, (array) $served);
    $boundFromApi = $apiManager->getNinjaForm(3);

    expect($boundFromFile)->not->toBeNull()
        ->and($boundFromApi)->not->toBeNull();

    $boundFromFile = (array) $boundFromFile;
    $boundFromApi = (array) $boundFromApi;

    // Key ORDER differs between the two, and nothing reads these by position. `addNinjaForm()`
    // lifts the settings envelope with `array_merge()` and then assigns `id`: the file payload
    // has no `id` to overwrite so it is appended last, while the endpoint's already has one and
    // is updated in place. Sorting both is narrower than dropping to a loose comparison, which
    // would also stop `'3'` and `3` being told apart — and the id's TYPE is the thing this
    // slice is about.
    \ksort($boundFromFile);
    \ksort($boundFromApi);

    expect($boundFromApi)->toBe($boundFromFile);
});

it('accepts a numeric-string id and files a non-numeric one nowhere', function (): void {
    // Both halves matter and they fail in opposite directions. A served id can genuinely be a
    // string — the Gravity payload's is `'12'` — so rejecting strings would drop real forms.
    // But casting ANY string files a non-numeric id under key `0`, where it matches no
    // reference and would shadow a real form `0`. The digit test is what separates them, and
    // without this arm it is a branch no input exercises.
    $stringId = ninjaSampleForm(3, 'Contact Us');
    $stringId['id'] = '3';

    $junkId = ninjaSampleForm(0, 'Not A Form');
    $junkId['id'] = 'not-a-number';

    Http::fake([
        '*/forms/ninja*' => Http::response([$stringId, $junkId], 200, ['X-WP-Total' => '2']),
    ]);

    [$handler, $dataManager, $loader] = ninjaSourcingHandler();
    $loader->setMigrationApiSource(new Client('https://example.test', 'shhh'));

    $buffer = new BufferedOutput;

    $input = new ArrayInput([]);
    $input->setInteractive(false);

    $loaded = $handler->handleFormPluginDetection(
        // Form 0 is referenced deliberately: it is the key a bare `(int)` cast would have
        // filed the junk id under, so this reference is what would pick the wrong form up.
        ninjaSourcingParser($this->workingDirectory, [0, 3]),
        $input,
        $buffer,
        ninjaSourcingCommand($buffer)
    );

    $bound = $dataManager->getNinjaForm(3);

    expect($loaded)->toBeTrue()
        ->and($bound)->not->toBeNull()
        ->and($bound)->toMatchArray(['id' => 3, 'title' => 'Contact Us'])
        ->and($dataManager->getNinjaForm(0))->toBeNull();
});
