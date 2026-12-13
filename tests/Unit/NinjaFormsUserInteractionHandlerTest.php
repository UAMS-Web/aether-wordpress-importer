<?php

declare(strict_types=1);

/**
 * The Ninja Forms handler's binding of referenced forms from the migration API (#98, #77).
 *
 * `NinjaFormsSourcingTest` drives the handler through real selectors and loaders. This file
 * replaces the detector, the ID extractor and the selector with test doubles, so each decision can
 * be pinned on its own: what is written to the console, and which served forms are bound. The data
 * manager is the real class. The per-form prompt for a `.nff` export was removed with the file
 * path (#77).
 *
 * @command  php vendor/bin/pest tests/Unit/NinjaFormsUserInteractionHandlerTest.php
 */

use Illuminate\Console\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\NinjaForms\ContentDetector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\NinjaForms\DataManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\NinjaForms\FormIdExtractor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\NinjaForms\UserInteractionHandler;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\NinjaForms\Selector;

beforeEach(function (): void {
    $this->detector = $this::createStub(ContentDetector::class);
    $this->extractor = $this::createStub(FormIdExtractor::class);
    $this->selector = $this::createStub(Selector::class);
    $this->store = new DataManager;
    $this->parser = $this::createStub(XmlParser::class);
    $this->input = new ArrayInput([]);
    $this->output = new BufferedOutput;
    $this->command = $this::createStub(Command::class);

    $this->handler = new UserInteractionHandler($this->detector, $this->store, $this->selector, $this->extractor);
});

/**
 * The text a handler printed, with "\n" line endings.
 *
 * BufferedOutput ends each line with PHP_EOL, which is "\r\n" on Windows, so the text is
 * normalized and the expectations below hold on every platform (#114).
 *
 * @param  BufferedOutput  $output  The output the handler wrote to
 * @return string The printed text
 */
function ninjaHandlerText(BufferedOutput $output): string
{
    return \str_replace(\PHP_EOL, "\n", $output->fetch());
}

it('does nothing when the content holds no Ninja Forms reference', function (): void {
    $extractor = $this->createMock(FormIdExtractor::class);
    $this->handler = new UserInteractionHandler($this->detector, $this->store, $this->selector, $extractor);

    $this->detector->method('hasFormPluginContent')->willReturn(false);
    $extractor->expects($this->never())->method('getFormIdsUsedWithPageSlugs');

    expect($this->handler->handleFormPluginDetection($this->parser, $this->input, $this->output, $this->command))->toBeFalse()
        ->and(ninjaHandlerText($this->output))->toBe('');
});

it('skips with a note when no form ID can be read from the references', function (): void {
    $selector = $this->createMock(Selector::class);
    $this->handler = new UserInteractionHandler($this->detector, $this->store, $selector, $this->extractor);

    $this->detector->method('hasFormPluginContent')->willReturn(true);
    // A non-numeric key is not a form ID, so nothing remains to prompt for.
    $this->extractor->method('getFormIdsUsedWithPageSlugs')->willReturn(['abc' => ['contact']]);
    // With an API source configured, carrying on past the skip would read the source.
    $selector->method('hasMigrationApiSource')->willReturn(true);
    $selector->expects($this->never())->method('select');

    expect($this->handler->handleFormPluginDetection($this->parser, $this->input, $this->output, $this->command))->toBeFalse()
        ->and(ninjaHandlerText($this->output))->toBe(
            "Ninja Forms blocks or shortcodes detected in the XML.\n"
            ."No Ninja Forms form ID could be read from the detected references; skipping.\n"
        );
});

it('binds served forms from the migration API without a per-form prompt', function (): void {
    $selector = $this->createMock(Selector::class);
    $this->handler = new UserInteractionHandler($this->detector, $this->store, $selector, $this->extractor);

    $this->detector->method('hasFormPluginContent')->willReturn(true);
    $this->extractor->method('getFormIdsUsedWithPageSlugs')->willReturn([7 => ['a'], 12 => ['b'], 30 => ['c'], 40 => ['d']]);
    $selector->method('hasMigrationApiSource')->willReturn(true);
    // One read for the whole site. A digit-string id is accepted, including one with a leading
    // zero, which is a string key unless cast; a non-numeric one is filed nowhere.
    $selector->expects($this->once())->method('select')->willReturn([
        // The real loader drops entries that are not forms; the contract still allows one,
        // and it is first so the forms after it are still read.
        'not a form',
        ['id' => 7, 'title' => 'Contact'],
        ['id' => '12', 'title' => 'Apply'],
        ['id' => '040', 'title' => 'Register'],
        ['id' => 'x', 'title' => 'Unattributable'],
    ]);

    expect($this->handler->handleFormPluginDetection($this->parser, $this->input, $this->output, $this->command))->toBeTrue()
        ->and(\array_keys($this->store->getNinjaFormsData() ?? []))->toBe([7, 12, 40])
        ->and($this->store->getNinjaForm(12)['title'] ?? null)->toBe('Apply')
        ->and(ninjaHandlerText($this->output))->toBe(
            "Ninja Forms blocks or shortcodes detected in the XML.\n"
            ."Ninja Forms form ID 30 is referenced by the content but the migration API does not serve it; it will not be imported.\n"
        );
});

it('reports nothing loaded when the migration API serves none of the referenced forms', function (?array $served): void {
    $this->detector->method('hasFormPluginContent')->willReturn(true);
    $this->extractor->method('getFormIdsUsedWithPageSlugs')->willReturn([7 => ['a']]);
    $this->selector->method('hasMigrationApiSource')->willReturn(true);
    $this->selector->method('select')->willReturn($served);

    expect($this->handler->handleFormPluginDetection($this->parser, $this->input, $this->output, $this->command))->toBeFalse()
        ->and($this->store->getNinjaFormsData())->toBeNull()
        // A failed read reports nothing per form; only an unserved form is named.
        ->and(\str_contains(ninjaHandlerText($this->output), 'does not serve it'))->toBe($served !== null);
})->with([
    'nothing read' => [null],
    'other forms only' => [[['id' => 3, 'title' => 'Other']]],
]);

it('names a referenced form once, whether its id is an integer key or a digit string with a leading zero', function (): void {
    $this->detector->method('hasFormPluginContent')->willReturn(true);
    // An array key "05" stays a string, so it reaches the cast and then repeats the integer 5
    $this->extractor->method('getFormIdsUsedWithPageSlugs')->willReturn([5 => ['a'], '05' => ['b']]);
    $this->selector->method('hasMigrationApiSource')->willReturn(true);
    $this->selector->method('select')->willReturn([['id' => 3, 'title' => 'Other']]);

    $this->handler->handleFormPluginDetection($this->parser, $this->input, $this->output, $this->command);

    expect(ninjaHandlerText($this->output))->toBe(
        'Ninja Forms blocks or shortcodes detected in the XML.
'
        .'Ninja Forms form ID 5 is referenced by the content but the migration API does not serve it; it will not be imported.
'
    );
});
