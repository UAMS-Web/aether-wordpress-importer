<?php

declare(strict_types=1);

/**
 * Tests that looks typed in the Classic editor import as their blocks do: a
 * `<blockquote>` as a quote (#1410), the theme's striped table class (#1411), and a
 * transparent `<hr>`, which shows nothing, as nothing (#1412).
 *
 * @command  php vendor/bin/pest tests/Integration/ClassicLooksImportTest.php
 */

use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Output\NullOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\BardParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ClassicQuotes;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\QuoteProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\TableProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\TextProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\VideoIframes;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\FakeAssetImporter;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

uses(StatamicTestCase::class);

covers(BardParser::class, ClassicQuotes::class, ContentProcessor::class, QuoteProcessor::class, TableProcessor::class, TextProcessor::class, VideoIframes::class);

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearEntryData();
    ProcessingContext::clearWordPressPageLink();
});

/**
 * Describes each node: its type, then its text, a quote's author after a bar.
 *
 * @param  mixed  $nodes  Bard nodes
 * @return list<string> One line for each node
 */
function classicLooksLines(mixed $nodes): array
{
    $lines = [];

    foreach (is_array($nodes) ? $nodes : [] as $node) {
        $values = data_get($node, 'attrs.values');
        $type = data_get($values, 'type') ?? data_get($node, 'type');
        $parts = [];

        foreach (is_array($paragraphs = data_get($values, 'quote')) ? $paragraphs : [$node] as $holder) {
            $text = '';
            $held = [data_get($holder, 'content')];

            array_walk_recursive($held, static function (mixed $value, int|string $key) use (&$text): void {
                $text .= $key === 'text' && is_string($value) ? $value : '';
            });

            $parts[] = trim($text);
        }

        $author = data_get($values, 'author');
        $lines[] = rtrim((is_string($type) ? $type : '?').' '.implode('/', $parts).(is_string($author) ? '|'.$author : ''));
    }

    return $lines;
}

/**
 * Imports the content of a post.
 *
 * @param  string  $html  The content
 * @return array<int|string, mixed> Its Bard nodes
 */
function classicLooksPost(string $html): array
{
    return TextProcessor::processForBard(
        $html,
        'default',
        new FakeAssetImporter(imported: 'health/pic.png', baseBlogUrl: 'https://example.test'),
        new NullOutput,
        true
    );
}

/**
 * Imports a page whose content ends with a section, and gives the text ahead of it.
 *
 * @param  string  $html  The content ahead of the section
 * @param  string  $inside  The content of the section
 * @return list<mixed> The Bard nodes of every set, the section's after the others
 */
function classicLooksPage(string $html, string $inside = ''): array
{
    $xml = new XmlParser;
    $xml->parse(MigrationApiFixtures::wxr([]));
    Http::fake(['*' => Http::response('', 404)]);

    $sets = (new ContentProcessor)->process(
        $html.'<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"End"}} -->'.$inside.'<!-- wp:paragraph --><p>End</p><!-- /wp:paragraph --><!-- /wp:acf/uams-section -->',
        'default',
        new FakeAssetImporter(imported: 'health/pic.png', baseBlogUrl: 'https://example.test'),
        new NullOutput,
        $xml,
        'Our Page',
        '7',
        'https://example.test/our-page/',
        collectionHandle: 'pages',
        pageSlug: 'our-page'
    )['page_builder'];

    $nodes = [];

    foreach ($sets as $set) {
        $body = data_get($set, 'body');
        $nodes = [...$nodes, ...array_values(is_array($body) ? $body : [])];
    }

    return $nodes;
}

it('imports a quote typed in the Classic editor as a quote', function (string $quote, string $line): void {
    $html = "<p>Before</p>\n{$quote}\n<p>After</p>";

    expect(classicLooksLines(classicLooksPost($html)))->toBe(['paragraph Before', $line, 'paragraph After'])
        ->and(classicLooksLines(classicLooksPage($html)))->toBe(['paragraph Before', $line, 'paragraph After', 'paragraph End']);
})->with([
    'text' => ['<blockquote>One <em>two</em> three</blockquote>', 'pull_quote One two three'],
    'paragraphs' => ['<blockquote><p>One</p><p>Two</p></blockquote>', 'pull_quote One/Two'],
    'text beside a paragraph' => ['<blockquote>One <b>two</b><p>Three</p>four</blockquote>', 'pull_quote One two/Three/four'],
    'an author after the text' => ['<blockquote>One<cite>Jane Doe</cite></blockquote>', 'pull_quote One|Jane Doe'],
    'an author on a line of the text' => ['<blockquote><p>One<br><cite>Jane Doe<br>Patient</cite></p></blockquote>', 'pull_quote One|Jane Doe Patient'],
    'a work named in the sentence' => ['<blockquote>In <cite>The Book</cite> they say one</blockquote>', 'pull_quote In The Book they say one'],
    'a work named in the sentence, and at its end' => ['<blockquote><cite>The Book</cite> is The Book</blockquote>', 'pull_quote The Book is The Book'],
]);

it('leaves a quote that the set cannot hold as it was', function (string $quote, array $lines): void {
    expect(classicLooksLines(classicLooksPost($quote)))->toBe($lines);
})->with([
    'a heading' => ['<blockquote><h3>Title</h3><p>One</p></blockquote>', ['heading Title', 'paragraph One']],
    'a list' => ['<blockquote><ul><li>One</li></ul></blockquote>', ['bulletList One']],
    'two authors' => ['<blockquote><p>One<cite>Jane</cite></p><p>Two<cite>Joe</cite></p></blockquote>', ['paragraph OneJane', 'paragraph TwoJoe']],
    'only an author' => ['<blockquote><cite>Jane</cite></blockquote>', ['paragraph Jane']],
]);

it('stores nothing for an empty quote', function (): void {
    expect(classicLooksLines(classicLooksPost('<p>Before</p><blockquote>&nbsp;</blockquote><p>After</p>')))
        ->not->toContain('pull_quote')
        ->toContain('paragraph Before', 'paragraph After');
});

it('imports a Quote block once, as before', function (): void {
    $block = '<!-- wp:quote --><blockquote class="wp-block-quote"><!-- wp:paragraph --><p>One</p><!-- /wp:paragraph --><cite>Jane<br>Patient</cite></blockquote><!-- /wp:quote -->';

    expect(classicLooksLines(classicLooksPost($block.'<blockquote>Two</blockquote>')))->toBe(['pull_quote One|Jane Patient', 'pull_quote Two'])
        ->and(classicLooksLines(classicLooksPage($block)))->toBe(['pull_quote One|Jane Patient', 'paragraph End']);
});

it('imports a Quote block as WordPress saves it once, in a section and outside one', function (string $end): void {
    $block = "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\"><!-- wp:paragraph -->\n<p>One</p>\n<!-- /wp:paragraph --><cite>Jane</cite></blockquote>\n{$end}\n\n<!-- wp:paragraph -->\n<p>After</p>\n<!-- /wp:paragraph -->\n";

    expect(classicLooksLines(classicLooksPage('', $block)))->toBe(['pull_quote One|Jane', 'paragraph After', 'paragraph End'])
        ->and(classicLooksLines(classicLooksPage($block)))->toBe(['pull_quote One|Jane', 'paragraph After', 'paragraph End'])
        ->and(classicLooksLines(classicLooksPost($block)))->toBe(['pull_quote One|Jane', 'paragraph After']);
})->with([
    'closed' => ['<!-- /wp:quote -->'],
    'never closed' => [''],
]);

it('keeps everything in a Quote block that holds more than a quote set does', function (string $inside, string $line): void {
    $block = "<!-- wp:quote {\"align\":\"left\"} -->\n<blockquote class=\"wp-block-quote\"><!-- wp:paragraph -->\n<p>One</p>\n<!-- /wp:paragraph -->{$inside}</blockquote>\n<!-- /wp:quote -->\n<!-- wp:paragraph -->\n<p>After</p>\n<!-- /wp:paragraph -->";

    expect(classicLooksLines(classicLooksPost($block)))->toBe(['paragraph One', $line, 'paragraph After'])
        ->and(classicLooksLines(classicLooksPage($block)))->toBe(['paragraph One', $line, 'paragraph After', 'paragraph End'])
        ->and(classicLooksLines(classicLooksPage('', $block)))->toBe(['paragraph One', $line, 'paragraph After', 'paragraph End']);
})->with([
    'a list' => ["<!-- wp:list -->\n<ul><!-- wp:list-item -->\n<li>Two</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->", 'bulletList Two'],
    'a heading' => ["<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">Two</h3>\n<!-- /wp:heading -->", 'heading Two'],
]);

it('imports a quote inside an HTML block and inside a section', function (): void {
    expect(classicLooksLines(classicLooksPost('<!-- wp:html --><blockquote>One</blockquote><!-- /wp:html -->')))->toBe(['pull_quote One'])
        ->and(classicLooksLines(classicLooksPage('', '<blockquote>One</blockquote>')))->toBe(['pull_quote One', 'paragraph End']);
});

it('imports a quote typed inside a Group block as a quote', function (): void {
    $group = '<!-- wp:group --><div class="wp-block-group"><p>Before</p><blockquote>One</blockquote></div><!-- /wp:group -->';

    expect(classicLooksLines(classicLooksPage($group)))->toBe(['paragraph Before', 'pull_quote One', 'paragraph End']);
});

it('keeps the text of a quote after blocks that close themselves or end', function (): void {
    $blocks = '<!-- wp:spacer /--><!-- wp:paragraph --><p>Before</p><!-- /wp:paragraph -->';

    expect(classicLooksLines(classicLooksPost($blocks.'<blockquote>One</blockquote>')))->toBe(['paragraph Before', 'pull_quote One']);
});

it('keeps a link in a quote', function (): void {
    expect(json_encode(classicLooksPost('<blockquote>See <a href="https://example.org/a">this</a></blockquote>'), JSON_UNESCAPED_SLASHES))
        ->toContain('"pull_quote"', 'https://example.org/a');
});

it('keeps a quote as text in a field without sets', function (Closure $without): void {
    $convert = static fn (): array => classicLooksPost('<blockquote>One</blockquote>');

    expect(classicLooksLines($without($convert)))->toBe(['paragraph One'])
        ->and(classicLooksLines($convert()))->toBe(['pull_quote One']);
})->with([
    'without any set' => [fn (Closure $convert): array => VideoIframes::withoutSets(static fn (): array => (array) $convert())],
    'without a quote set' => [fn (Closure $convert): array => ClassicQuotes::withoutSets(static fn (): array => (array) $convert())],
]);

it('reads the stripes of a table from its class', function (string $block, string $figure, string $table, bool $striped): void {
    $html = "<!-- wp:table {$block} --><figure class=\"wp-block-table {$figure}\"><table class=\"{$table}\"><tbody><tr><td>One</td></tr></tbody></table></figure><!-- /wp:table -->";

    expect(data_get(classicLooksPost($html), '0.attrs.values.striped'))->toBe($striped);
})->with([
    "WordPress's own" => ['{"className":"is-style-stripes"}', 'is-style-stripes', '', true],
    "the theme's" => ['{"className":"table-striped"}', 'table-striped', '', true],
    "the theme's, on the table" => ['', '', 'table table-striped', true],
    'a longer name' => ['', 'not-table-striped', 'table-striped-columns', false],
    'none' => ['', '', '', false],
]);

it('leaves out only a rule that shows no line', function (string $rule, bool $kept): void {
    $html = "<p>Before</p>\n{$rule}\n<p>After</p>";
    $lines = $kept ? ['paragraph Before', 'horizontalRule', 'paragraph After'] : ['paragraph Before', 'paragraph After'];

    expect(classicLooksLines(classicLooksPost($html)))->toBe($lines)
        ->and(classicLooksLines(classicLooksPage($html)))->toBe([...$lines, 'paragraph End']);
})->with([
    'transparent' => ['<hr style="clear: both; border-color: transparent;" />', false],
    'transparent, in capitals and single quotes' => ["<HR class='x' STYLE='BORDER-COLOR:TRANSPARENT'>", false],
    'plain' => ['<hr>', true],
    'a line of its own' => ['<hr style="border: none;border-top: 1px solid #ccc;margin: 10px 0">', true],
    'a line set after the color' => ['<hr style="border-color: transparent; border-top: 1px solid #ccc">', true],
    'a background' => ['<hr style="border-color: transparent; background: #ccc; height: 2px">', true],
]);
