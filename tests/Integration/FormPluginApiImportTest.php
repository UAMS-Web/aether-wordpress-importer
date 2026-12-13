<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Http;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Fields\Blueprint;
use Statamic\Forms\Form;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\FormidableForms\FormidableFormsCoordinator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\GravityForms\GravityFormsCoordinator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\NinjaForms\NinjaFormsCoordinator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders\FormidableFormsLoader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders\GravityFormsLoader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders\MigrationApiFormLoader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders\NinjaFormsLoader;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

/**
 * A form import for each plugin, from migration API data alone (#690).
 *
 * #77 made the migration API the only source of form definitions and removed the host-bound
 * cases that imported a form from an export file. This file is their replacement, and runs in
 * the gate: post content references a form, detection finds it, the plugin's loader reads
 * `/forms/<plugin>` from a faked endpoint, and the coordinator creates the Statamic form and
 * its blueprint. No export file exists anywhere in the run; the only definitions are the
 * committed endpoint fixtures in `tests/Fixtures/migration-api/forms/`.
 *
 * The coordinators, loaders and data managers are the container's own, as the command
 * resolves them, so a broken binding between them fails here rather than in a host run.
 *
 * @command  php vendor/bin/pest tests/Integration/FormPluginApiImportTest.php
 */
uses(StatamicTestCase::class);

/**
 * The parts of the import chain one plugin's case drives.
 *
 * @param  string  $plugin  `gravity`, `formidable` or `ninja`
 * @return array{loader: class-string<MigrationApiFormLoader>, detect: Closure(XmlParser, ArrayInput, BufferedOutput, Command): bool, create: Closure(int, AssetImporter): ?Form, plugin: string}
 */
function formPluginApiImportChain(string $plugin): array
{
    return match ($plugin) {
        'gravity' => [
            'loader' => GravityFormsLoader::class,
            'detect' => static fn (XmlParser $p, ArrayInput $i, BufferedOutput $o, Command $c): bool => app(GravityFormsCoordinator::class)->handleGravityFormsDetection($p, $i, $o, $c),
            'create' => static fn (int $id, AssetImporter $a): ?Form => app(GravityFormsCoordinator::class)->createGravityFormsFormIfNeeded($id, 'Default', 'default', $a),
            'plugin' => 'gravity-forms',
        ],
        'formidable' => [
            'loader' => FormidableFormsLoader::class,
            'detect' => static fn (XmlParser $p, ArrayInput $i, BufferedOutput $o, Command $c): bool => app(FormidableFormsCoordinator::class)->handleFormidableFormsDetection($p, $i, $o, $c),
            'create' => static fn (int $id, AssetImporter $a): ?Form => app(FormidableFormsCoordinator::class)->createFormidableFormsFormIfNeeded($id, 'Default', 'default', $a),
            'plugin' => 'formidable-forms',
        ],
        default => [
            'loader' => NinjaFormsLoader::class,
            'detect' => static fn (XmlParser $p, ArrayInput $i, BufferedOutput $o, Command $c): bool => app(NinjaFormsCoordinator::class)->handleNinjaFormsDetection($p, $i, $o, $c),
            'create' => static fn (int $id, AssetImporter $a): ?Form => app(NinjaFormsCoordinator::class)->createNinjaFormsFormIfNeeded($id, 'Default', 'default', $a),
            'plugin' => 'ninja-forms',
        ],
    };
}

/**
 * Parse a one-page WXR whose content references form 1001 from every plugin.
 *
 * @return XmlParser The parser, holding the page
 */
function formPluginApiImportParser(): XmlParser
{
    $path = \sys_get_temp_dir().'/form-api-import-'.\bin2hex(\random_bytes(6)).'.xml';

    \file_put_contents($path, '<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wp="http://wordpress.org/export/1.2/"><channel>
<item><title>Contact</title><wp:post_id>5</wp:post_id><wp:post_type>page</wp:post_type><wp:status>publish</wp:status>
<content:encoded><![CDATA[[gravityform id="1001"] [formidable id=1001] [ninja_form id=1001]]]></content:encoded></item>
</channel></rss>');

    $parser = new XmlParser;
    $parser->parse($path);

    return $parser;
}

/**
 * A command whose output a test can read, for the prompts and loaders to write to.
 *
 * @param  BufferedOutput  $output  Where the command writes
 * @return Command The command
 */
function formPluginApiImportCommand(BufferedOutput $output): Command
{
    $command = new class extends Command
    {
        /**
         * The signature of this throwaway command.
         *
         * @var string
         */
        protected $signature = 'test:form-plugin-api-import';
    };

    $command->setOutput(new OutputStyle(new ArrayInput([]), $output));

    return $command;
}

/**
 * Delete a created form and its blueprint, so a later run cannot assert against them.
 *
 * @param  ?Form  $form  The created form, if any
 */
function forgetFormPluginApiImport(?Form $form): void
{
    if (! $form instanceof Form) {
        return;
    }

    $handle = $form->handle();
    $blueprint = BlueprintFacade::find('forms.'.(\is_string($handle) ? $handle : ''));

    if ($blueprint instanceof Blueprint) {
        $blueprint->delete();
    }

    $form->delete();
}

dataset('form plugins', ['gravity', 'formidable', 'ninja']);

it('imports a referenced form from the migration API with no export file', function (string $plugin): void {
    $chain = formPluginApiImportChain($plugin);
    $served = MigrationApiFixtures::form($plugin);

    // The endpoint is the only source of the definition
    Http::fake([
        "https://form-api-import.test/*/forms/{$plugin}*" => Http::response([$served], 200, ['X-WP-Total' => '1']),
    ]);
    app($chain['loader'])->setMigrationApiSource(new Client('https://form-api-import.test', 'form-api-import'));

    $output = new BufferedOutput;
    $command = formPluginApiImportCommand($output);

    expect($chain['detect'](formPluginApiImportParser(), new ArrayInput([]), $output, $command))
        ->toBeTrue("detection loaded no {$plugin} definitions: ".$output->fetch());

    $form = $chain['create'](1001, $this::createStub(AssetImporter::class));

    try {
        expect($form)->toBeInstanceOf(Form::class);
        \assert($form instanceof Form);

        $handle = $form->handle();

        // The handle carries the plugin and the served id, so the form is the one referenced
        expect($handle)->toBeString()->toContain("_{$chain['plugin']}_1001_");

        $blueprint = BlueprintFacade::find('forms.'.(\is_string($handle) ? $handle : ''));

        expect($blueprint)->toBeInstanceOf(Blueprint::class);
        \assert($blueprint instanceof Blueprint);

        // The served fields became blueprint fields
        expect($blueprint->fields()->all()->count())->toBeGreaterThan(0);
    } finally {
        forgetFormPluginApiImport($form);
    }
})->with('form plugins');

it('creates no form for a referenced id the migration API does not serve', function (string $plugin): void {
    // The negative control for the import above: the same chain, with the endpoint serving a
    // different id, must create nothing, so the import above proves the served data was used
    $chain = formPluginApiImportChain($plugin);

    Http::fake([
        "https://form-api-import.test/*/forms/{$plugin}*" => Http::response([MigrationApiFixtures::form($plugin, ['id' => 2002])], 200, ['X-WP-Total' => '1']),
    ]);
    app($chain['loader'])->setMigrationApiSource(new Client('https://form-api-import.test', 'form-api-import'));

    $output = new BufferedOutput;
    $chain['detect'](formPluginApiImportParser(), new ArrayInput([]), $output, formPluginApiImportCommand($output));

    $form = $chain['create'](1001, $this::createStub(AssetImporter::class));

    try {
        expect($form)->toBeNull();
    } finally {
        forgetFormPluginApiImport($form);
    }
})->with('form plugins');
