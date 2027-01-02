<?php

declare(strict_types=1);

/**
 * Tests the markup that `ClassicQuotes` writes around a `<blockquote>` (#1410).
 *
 * @command  php vendor/bin/pest tests/Unit/ClassicQuotesTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ClassicQuotes;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\VideoIframes;

covers(ClassicQuotes::class);

/**
 * Marks the quotes in a piece of HTML.
 *
 * @param  string  $html  The HTML
 * @return string The HTML with its quotes marked
 */
function classicQuotesMark(string $html): string
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="utf-8"?><body>'.$html.'</body>', LIBXML_NOERROR);
    $body = $document->getElementsByTagName('body')->item(0) ?? throw new RuntimeException('The HTML has no body.');

    ClassicQuotes::mark($body);

    $marked = '';

    foreach ($body->childNodes as $node) {
        $marked .= $document->saveXML($node);
    }

    return $marked;
}

/**
 * A `<blockquote>` with a Quote block's comments around it.
 *
 * @param  string  $inside  What it holds
 */
function classicQuotesBlock(string $inside): string
{
    return '<!-- wp:quote --><blockquote class="wp-block-quote">'.$inside.'</blockquote><!-- /wp:quote -->';
}

it('marks a bare quote as a Quote block', function (string $inside, string $marked): void {
    expect(classicQuotesMark("<p>Before</p><blockquote>{$inside}</blockquote><p>After</p>"))
        ->toBe('<p>Before</p>'.classicQuotesBlock($marked).'<p>After</p>');
})->with([
    'loose text' => ['One', '<p>One</p>'],
    'paragraphs' => ['<p>One</p><p>Two</p>', '<p>One</p><p>Two</p>'],
    'loose text around a paragraph, with space ahead of it' => ["\n One <b>two</b><p>Three</p>\n<i>four</i> five", "<p>\n One <b>two</b></p><p>Three</p>\n<p><i>four</i> five</p>"],
    'loose text after space in an element' => ['<b> </b>One', '<b> </b><p>One</p>'],
    'an author after the text' => ['One<cite>Jane</cite>', '<p>One</p><cite>Jane</cite>'],
    'an author after line breaks and space' => ["<p>One<br/>\n<br/> <cite> Jane </cite></p>", '<p>One</p><cite> Jane </cite>'],
    'an author with a break after it' => ["<p>One <cite>Jane</cite><br/></p>\n<p>\u{A0}</p>", "<p>One <br/></p>\n<p>\u{A0}</p><cite>Jane</cite>"],
    'a work in the sentence' => ['In <cite>The <i>Book</i></cite> one', '<p>In The <i>Book</i> one</p>'],
    'a work in an element, with the text after that element' => ['In <em><cite>The Book</cite></em> one', '<p>In <em>The Book</em> one</p>'],
    'a work two elements deep, with the text in the next paragraph' => ['<p>In <em><cite>The Book</cite></em></p><p>One</p>', '<p>In <em>The Book</em></p><p>One</p>'],
    'a work in the sentence, and named again at its end' => ['<p><cite>It</cite> is</p><p>It</p>', '<p>It is</p><p>It</p>'],
]);

it('marks a quote with each element that a set keeps', function (string $tag): void {
    $inside = "<p>One <{$tag}>two</{$tag}></p>";

    expect(classicQuotesMark("<blockquote>{$inside}</blockquote>"))->toBe(classicQuotesBlock($inside));
})->with(['a', 'strong', 'b', 'em', 'i', 'u', 's', 'del', 'sub', 'sup', 'small', 'span']);

it('adds its class after the ones a quote has', function (): void {
    expect(classicQuotesMark('<blockquote class="lead">One</blockquote>'))
        ->toBe('<!-- wp:quote --><blockquote class="lead wp-block-quote"><p>One</p></blockquote><!-- /wp:quote -->');
});

it('leaves a quote as it is', function (string $html): void {
    expect(classicQuotesMark($html))->toBe($html);
})->with([
    'with an element a set cannot hold' => ['<blockquote><p>One</p><hr/></blockquote>'],
    'with two authors' => ['<blockquote>One<cite>Jane</cite><cite>Joe</cite></blockquote>'],
    'with only an author' => ["<blockquote>\n<cite> Jane </cite>\u{A0}</blockquote>"],
    'without text' => ["<blockquote>\u{A0} </blockquote>"],
    'inside another element' => ['<div><blockquote>One</blockquote></div>'],
]);

it('marks a quote only where no block is open', function (string $before, bool $marked): void {
    expect(classicQuotesMark($before.'<blockquote>One</blockquote>'))
        ->toBe($before.($marked ? classicQuotesBlock('<p>One</p>') : '<blockquote>One</blockquote>'));
})->with([
    'an open block' => ['<!-- wp:pullquote {"align":"left"} -->', false],
    'an open block, without space in its comment' => ['<!--wp:uams/quote-->', false],
    'an open block, with an element after it' => ['<!-- wp:group --><p>Two</p>', false],
    'an open block whose name starts with html' => ['<!-- wp:html-box -->', false],
    'an open HTML block' => ['<!-- wp:html -->', true],
    'an open block around one that ended' => ['<!-- wp:group --><!-- wp:paragraph --><p>Two</p><!-- /wp:paragraph -->', false],
    'an open block after one that ended' => ['<!-- wp:paragraph --><p>Two</p><!-- /wp:paragraph --><!-- wp:group -->', false],
    'an open block, around one that closes itself' => ['<!-- wp:group --><!-- wp:spacer {"height":"9px"} /-->', false],
    'a block that ended' => ['<!-- wp:paragraph --><p>Two</p><!-- /wp:paragraph -->', true],
    'blocks inside each other that ended' => ['<!-- wp:group --><!-- wp:paragraph --><p>Two</p><!-- /wp:paragraph --><!-- /wp:group -->', true],
    'a block that closes itself' => ['<!-- wp:spacer /-->', true],
    'another comment' => ['<!-- a note on wp:group -->', true],
]);

it('takes the comments off a Quote block that holds what a set leaves out', function (string $tag): void {
    $quote = "<blockquote class=\"wp-block-quote\"><p>One</p><{$tag}/></blockquote>";

    expect(classicQuotesMark("<!-- wp:quote {\"align\":\"left\"} -->\n{$quote}\n<!-- /wp:quote --><p>After</p>"))->toBe("\n{$quote}\n<p>After</p>");
})->with(['ul', 'ol', 'dl', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'img', 'table', 'pre']);

it('takes only the comments of that Quote block', function (string $before, string $after, string $expectedBefore): void {
    $quote = '<blockquote class="wp-block-quote"><img/></blockquote>';

    expect(classicQuotesMark($before.$quote.$after))->toBe($expectedBefore.$quote.$after);
})->with([
    'never closed, at the end' => ['<!-- wp:quote -->', '', ''],
    'never closed, with another block after it' => ['<!-- wp:quote -->', '<!-- /wp:quote-more -->', ''],
    'never closed, with text after it' => ['<!-- wp:quote -->', '/wp:quote', ''],
    'another block' => ['<!-- wp:quote-box -->', '<!-- /wp:quote -->', '<!-- wp:quote-box -->'],
    'no block' => ['', '<!-- /wp:quote -->', ''],
]);

it('takes the comments off a Quote block at any depth, after one that stays', function (): void {
    $kept = classicQuotesBlock('<p>One</p>');
    $inside = '<blockquote class="wp-block-quote"><ul><li>Two</li></ul></blockquote>';

    expect(classicQuotesMark($kept.'<div><!-- wp:quote -->'.$inside.'<!-- /wp:quote --></div>'))->toBe($kept.'<div>'.$inside.'</div>');
});

it('marks no quote for a field without quote sets', function (): void {
    $html = '<blockquote>One</blockquote>';
    $mark = static fn (): string => classicQuotesMark($html);

    expect(ClassicQuotes::withoutSets(static fn (): string => ClassicQuotes::withoutSets($mark).$mark()))->toBe($html.$html)
        ->and(VideoIframes::withoutSets($mark))->toBe($html)
        ->and($mark())->toBe(classicQuotesBlock('<p>One</p>'));
});
