<?php

declare(strict_types=1);

/**
 * Tests that a table whose cells WordPress centers imports with the set's
 * `center_cells` switch on (#1426), and that one it centers in part is reported.
 *
 * @command  php vendor/bin/pest tests/Integration/TableCenteringTest.php
 */

use Statamic\Facades\Fieldset;
use Statamic\Fields\Fieldset as FieldsetContents;
use Symfony\Component\Console\Output\NullOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\TableCentering;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\TableProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\TextProcessor;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\FakeAssetImporter;

uses(StatamicTestCase::class);

covers(TableCentering::class, TableProcessor::class);

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::setWordPressPageLink('https://example.test/our-table/');
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearWordPressPageLink();
});

/**
 * Give the site's table set one field.
 *
 * @param  string  $field  The field's handle
 */
function tableCenteringSite(string $field): void
{
    $fieldset = new FieldsetContents;
    $fieldset->setHandle('aether-tables::uamsweb_set_table');
    $fieldset->setContents(['fields' => [['handle' => $field, 'field' => ['type' => 'toggle']]]]);

    Fieldset::shouldReceive('exists')->andReturnUsing(static fn (string $handle): bool => $handle === 'aether-tables::uamsweb_set_table');
    Fieldset::shouldReceive('findOrFail')->with('aether-tables::uamsweb_set_table')->andReturn($fieldset);
}

/**
 * Import a text that holds a table block.
 *
 * @param  string  $table  The table element
 * @return mixed The values of the table set
 */
function tableCenteringValues(string $table): mixed
{
    $nodes = TextProcessor::processForBard(
        "<!-- wp:table --><figure class=\"wp-block-table\">{$table}</figure><!-- /wp:table -->",
        'default',
        new FakeAssetImporter(imported: 'health/pic.png', baseBlogUrl: 'https://example.test'),
        new NullOutput,
        true
    );

    return data_get($nodes, '0.attrs.values');
}

it('switches the centering on for a table whose text is centered', function (string $table): void {
    tableCenteringSite('center_cells');

    // Read with an identity check: the text `true` would also pass in `toHaveKey()`
    expect(data_get(tableCenteringValues($table), 'center_cells'))->toBeTrue()
        ->and(ImportWarningManager::getWarnings('content', 'table_partly_centered'))->toBe([]);
})->with([
    "WordPress's class" => ['<table><tbody><tr><td class="has-text-align-center" data-align="center">One</td><td class="a has-text-align-center">Two</td></tr></tbody></table>'],
    "the theme's class on a row" => ['<table><tbody><tr class="text-center"><td>One</td></tr></tbody></table>'],
    'an attribute on a section' => ['<table><tbody align=" CENTER "><tr><td>One</td></tr></tbody></table>'],
    'a style on the table' => ['<table style="color:red; TEXT-ALIGN : Center"><tbody><tr><td>One</td></tr></tbody></table>'],
    'a style after another alignment' => ['<table><tbody><tr><td style="text-align:left;text-align:center">One</td></tr></tbody></table>'],
    'a style over a class' => ['<table><tbody><tr><td class="text-left" style="text-align:center">One</td></tr></tbody></table>'],
    'a class over an attribute' => ['<table><tbody><tr><td class="text-center" align="left">One</td></tr></tbody></table>'],
    'a cell over its row' => ['<table><tbody><tr class="text-left"><td class="text-center">One</td></tr></tbody></table>'],
    'a row over its section' => ['<table><tbody align="right"><tr align="center"><td>One</td></tr></tbody></table>'],
    'a section over the table' => ['<table class="text-right"><tbody class="text-center"><tr><td>One</td></tr></tbody></table>'],
    'cells without text beside it' => ['<table><tbody><tr><td align="center">One</td><td> </td><td>&nbsp;</td></tr></tbody></table>'],
    'a header in a thead that is not centered' => ['<table><thead><tr><td>Head</td></tr></thead><tbody><tr><td align="center">One</td></tr></tbody></table>'],
    'a header row without a thead that is not centered' => ['<table><tbody><tr><th>Head</th></tr><tr><td align="center">One</td></tr></tbody></table>'],
    'a footer that is centered too' => ['<table><tbody><tr><td align="center">One</td></tr></tbody><tfoot><tr><td align="center">Two</td></tr></tfoot></table>'],
]);

it('leaves a table without centered text alone', function (string $table): void {
    tableCenteringSite('center_cells');

    expect(tableCenteringValues($table))->toBeArray()->toHaveKey('type', 'table')->not->toHaveKey('center_cells')
        ->and(ImportWarningManager::getWarnings('content', 'table_partly_centered'))->toBe([]);
})->with([
    'no alignment' => ['<table><tbody><tr><td>One</td></tr></tbody></table>'],
    'another alignment' => ['<table><tbody><tr><td align="right">One</td><td class="has-text-align-left">Two</td></tr></tbody></table>'],
    'a centered cell without text' => ['<table><tbody><tr><td align="center"></td><td>One</td></tr></tbody></table>'],
    'a table that is centered on its page' => ['<table align="center"><tbody><tr><td>One</td></tr></tbody></table>'],
    'a longer class name' => ['<table><tbody><tr><td class="text-center-not no-text-center">One</td></tr></tbody></table>'],
    'another property' => ['<table><tbody><tr><td style="x-text-align:center">One</td></tr></tbody></table>'],
]);

it('reports a table that centers only some of its text, once', function (string $table): void {
    tableCenteringSite('center_cells');

    expect(tableCenteringValues($table))->toBeArray()->toHaveKey('type', 'table')->not->toHaveKey('center_cells');

    tableCenteringValues($table);
    ProcessingContext::setWordPressPageLink('https://example.test/another-table/');
    tableCenteringValues($table);

    $reason = 'WordPress centers some cells of a table and not others. The table set '
        .'can only center all of them, so none of its cells is centered.';

    expect(array_values(ImportWarningManager::getWarnings('content', 'table_partly_centered')))->toBe([
        ['page_link' => 'https://example.test/our-table/', 'reason' => $reason],
        ['page_link' => 'https://example.test/another-table/', 'reason' => $reason],
    ]);
})->with([
    'one of two cells' => ['<table><tbody><tr><td align="center">One</td><td>Two</td></tr></tbody></table>'],
    'only the header in a thead' => ['<table><thead><tr><th align="center">Head</th></tr></thead><tbody><tr><td>One</td></tr></tbody></table>'],
    'only the header without a thead' => ['<table><tbody><tr><th align="center">Head</th></tr><tr><td>One</td></tr></tbody></table>'],
    'all but the row headers' => ['<table><tbody><tr><td>Zero</td></tr><tr><th>Row</th><td align="center">One</td></tr></tbody></table>'],
    'a second row of header cells' => ['<table><tbody><tr><td align="center">One</td></tr><tr><th>Two</th></tr></tbody></table>'],
    'a footer that is not centered' => ['<table><tbody><tr><td align="center">One</td></tr></tbody><tfoot><tr><td>Two</td></tr></tfoot></table>'],
]);

it('reads a row that stands in the table without a section', function (): void {
    tableCenteringSite('center_cells');

    $document = new DOMDocument;
    $document->loadXML('<table><tr><td align="center">One</td></tr></table>');
    $table = $document->documentElement;

    expect($table instanceof DOMElement && TableCentering::applies($table))->toBeTrue();
});

it('names no page where the import reads none', function (): void {
    ProcessingContext::clearWordPressPageLink();
    tableCenteringValues('<table><tbody><tr><td align="center">One</td><td>Two</td></tr></tbody></table>');

    expect(data_get(ImportWarningManager::getWarnings('content', 'table_partly_centered'), '0.page_link'))->toBe('');
});

it("writes nothing where the site's table set has no switch", function (?string $field): void {
    if ($field !== null) {
        tableCenteringSite($field);
    }

    expect(tableCenteringValues('<table><tbody><tr><td align="center">One</td></tr></tbody></table>'))
        ->toBeArray()->toHaveKey('type', 'table')->not->toHaveKey('center_cells');
})->with(['another field' => ['striped'], 'no table set' => [null]]);
