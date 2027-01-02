<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Tests\Integration;

use DOMDocument;
use DOMElement;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\BardContentAccumulator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\BardParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearWordPressPageLink();
    BardContentAccumulator::swapSplitIdParts('');
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    BardContentAccumulator::swapSplitIdParts('');
});

/**
 * A parser that keeps each piece of HTML it is given, so a test can see where the content was split.
 */
class AccumulatedHtmlParser extends BardParser
{
    /**
     * Keep the HTML as the only node.
     *
     * @param  string  $html  The HTML
     * @return array<int|string, mixed> The node
     */
    public function parse(string $html): array
    {
        return [['html' => $html]];
    }
}

/**
 * The `<div>` around some HTML, in a document of its own.
 *
 * @param  string  $html  The HTML
 */
function accumulatorRoot(string $html): DOMElement
{
    $document = new DOMDocument;
    $outer = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8"><div>'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($outer);

    $root = $document->getElementsByTagName('div')->item(0);
    assert($root instanceof DOMElement);

    return $root;
}

/**
 * The pieces some HTML is split into, in order: `TABLE` for a table set, `IMAGE` for an
 * imported image, and the HTML of anything else.
 *
 * @param  string  $html  The HTML
 * @param  bool  $importsImages  Whether an image imports
 * @return list<string> The pieces
 */
function accumulatedPieces(string $html, bool $importsImages = true): array
{
    $root = accumulatorRoot($html);
    $document = $root->ownerDocument;
    assert($document instanceof DOMDocument);

    $parser = new AccumulatedHtmlParser;
    $current = '';
    $content = [];

    foreach ($root->childNodes as $node) {
        BardContentAccumulator::accumulateContent($node, $document, null, $current, $content, $parser, static fn (string $image): ?array => $importsImages ? ['html' => 'IMAGE'] : null);
    }

    BardContentAccumulator::flushContent($current, $content, $parser);

    $pieces = [];

    foreach ($content as $piece) {
        $piece = data_get($piece, 'html');
        $pieces[] = is_string($piece) ? (string) preg_replace('~^<div data-set-type="table".*$~s', 'TABLE', $piece) : '';
    }

    return $pieces;
}

/**
 * The images the run's summary names.
 *
 * @return list<mixed> The warnings
 */
function accumulatorWarnings(): array
{
    return array_values(ImportWarningManager::getWarnings('content', 'images_not_imported'));
}

it('lifts a table of data out of the element around it', function (string $tag): void {
    expect(accumulatedPieces("<{$tag}><i>A</i><table><tr><td>1</td></tr></table><i>B</i></{$tag}>"))
        ->toBe(['<i>A</i>', 'TABLE', '<i>B</i>']);
})->with(['article', 'aside', 'center', 'details', 'div', 'figure', 'font', 'main', 'section', 'span']);

it('reads through each part of a table that holds no data', function (string $part): void {
    $inner = '<table><tr><td>1</td></tr></table>';

    expect(accumulatedPieces("<table><{$part}><tr><td>A</td></tr></{$part}><tr><td>{$inner}</td></tr></table>"))
        ->toBe(['A', 'TABLE']);
})->with(['thead', 'tbody', 'tfoot']);

it('reads through the caption of a table that holds no data', function (): void {
    expect(accumulatedPieces('<table><caption>A</caption><tr><td><table><tr><td>1</td></tr></table></td></tr></table>'))
        ->toBe(['A', 'TABLE']);
});

it('lifts a table out of a figure whose markup has line breaks', function (): void {
    expect(accumulatedPieces("<figure>\n<table><tr><td>1</td></tr></table>\n<figcaption>A</figcaption></figure>"))->toBe(['TABLE']);
});

it('lifts a table out of a figure whose caption is ahead of it', function (): void {
    expect(accumulatedPieces('<figure><figcaption>A</figcaption><table><tr><td>1</td></tr></table></figure>'))->toBe(['TABLE']);
});

it('keeps content of only whitespace to join what follows', function (): void {
    $current = " \n";
    $content = [];
    BardContentAccumulator::flushContent($current, $content, new AccumulatedHtmlParser);

    expect($content)->toBe([])
        ->and($current)->toBe(" \n");
});

it('keeps the caption of a photo in a table, when the photo does not import', function (): void {
    expect(accumulatedPieces('<table><tr><td><img src="/a.jpg">A "B" &amp; \'C\'</td><td><img src="/b.jpg"></td></tr></table>', false))
        ->toBe(['<p>A &quot;B&quot; &amp; &apos;C&apos;</p>']);
});

it('splits a list around a table of data', function (string $html, array $pieces): void {
    expect(accumulatedPieces(str_replace('DATA', '<table><tr><td>1</td></tr></table>', $html)))->toBe($pieces);
})->with([
    'with content ahead of it and after it' => [
        'Lead<ul><li>A<b>B</b>DATA</li><li>C</li></ul>After',
        ['Lead<ul><li>A<b>B</b></li></ul>', 'TABLE', '<ul><li>C</li></ul>', 'After'],
    ],
    'with an item and a line that hold no text' => [
        '<ul><li><br></li><li><br>DATA</li></ul>',
        ['<ul><li><br></li><li><br></li></ul>', 'TABLE'],
    ],
    'with the table in an element it cannot leave' => [
        'Lead<ol><li><blockquote>A DATA</blockquote>B</li></ol>',
        ['Lead<blockquote>A <table><tr><td>1</td></tr></table></blockquote>', '<ol><li>B</li></ol>'],
    ],
    'but not around a table that holds no data' => [
        '<ul><li>A<table><tr><td></td></tr></table></li><li>DATA</li></ul>',
        ['<ul><li>A<table><tr><td></td></tr></table></li></ul>', 'TABLE'],
    ],
]);

it('moves each video set out of a list, past the closing comment of its block', function (): void {
    $set = static fn (string $type): string => '<div data-set-type="'.$type.'"></div>';
    $root = accumulatorRoot("<ul><li>A{$set('youtube')}</li></ul>\n<!-- /wp:list -->{$set('vimeo')}<div>B</div>");

    BardContentAccumulator::liftVideoSets($root);

    expect($root->ownerDocument?->saveHTML($root))
        ->toBe("<div><ul><li>A</li></ul>\n<!-- /wp:list -->{$set('youtube')}{$set('vimeo')}<div>B</div></div>");
});

it('leaves no empty part beside an image, and keeps the first part of each element with an id', function (): void {
    expect(accumulatedPieces('<p> <img src="/a.jpg"> </p><p id="one">A<img src="/a.jpg">B</p><p id="two"><img src="/a.jpg">C</p>'))
        ->toBe(['IMAGE', '<p id="one">A</p>', 'IMAGE', '<p id="one">B</p>', 'IMAGE', '<p id="two">C</p>'])
        ->and(BardContentAccumulator::splitIdParts())->toBe('<p id="one">A</p><p id="two">C</p>');
});

it('keeps the caption of a figure whose image does not import', function (string $caption, array $pieces): void {
    expect(accumulatedPieces('<figure><img src="/a.jpg">'.$caption.'</figure>', false))->toBe($pieces);
})->with([
    'a caption' => ['<figcaption> A "B" &amp; \'C\' </figcaption>', ['<p>A &quot;B&quot; &amp; &apos;C&apos;</p>']],
    'no caption' => ['', []],
]);

it('names an image that did not import by the first 100 characters of its HTML', function (int $length, string $snippet): void {
    $content = [];
    BardContentAccumulator::addFailedImage(accumulatorRoot(''), substr(str_repeat('0123456789', 11), 0, $length), $content, new AccumulatedHtmlParser);

    expect(accumulatorWarnings())->toBe([[
        'page_link' => '',
        'content_snippet' => $snippet,
        'reason' => 'An image in the content did not import.',
    ]]);
})->with([
    'all of it' => [100, str_repeat('0123456789', 10)],
    'more than that' => [101, str_repeat('0123456789', 10).'...'],
]);

it('names each image left in text by its whole address, without one in a comment', function (): void {
    $address = 'https://example.test/'.str_repeat('long-folder-name/', 8);
    $near = '<img src="/near.png" alt="'.str_repeat('0123456789', 11).'">';

    BardContentAccumulator::reportDroppedImages("<!-- <img src=\"/old.png\"> --><p title=\"a\">A<img title=\"a > b\" src=\"{$address}one.png\" alt=\"\"></p>{$near}");

    expect(array_column(accumulatorWarnings(), 'content_snippet'))->toBe([
        "<img title=\"a > b\" src=\"{$address}one.png\"...",
        substr($near, 0, 100).'...',
    ]);
});

it('names every image of a gallery that did not import', function (): void {
    $content = [];
    BardContentAccumulator::addFailedImage(accumulatorRoot(''), '<figure><img src="/one.png"><img src="/two.png"><img src="/three.png"></figure>', $content, new AccumulatedHtmlParser);

    expect(array_column(accumulatorWarnings(), 'content_snippet'))->toBe([
        '<figure><img src="/one.png"><img src="/two.png"><img src="/three.png"></figure>',
        '<img src="/two.png">',
        '<img src="/three.png">',
    ]);
});
