<?php

declare(strict_types=1);

/**
 * Tests that `BardParser` starts a new line where a `<div>` starts or ends beside
 * text, and nowhere else (#1393), and that it keeps a line break in a list item
 * inside the item's paragraph (#1394).
 *
 * @command  php vendor/bin/pest tests/Unit/BardParserDivisionTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Tiptap\Editor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Tiptap\Nodes\Division;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Tiptap\SetMarkupNonce;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\BardParser;

covers(BardParser::class, Division::class, Editor::class);

/**
 * Writes parsed nodes as short text: a text node as its text in quotes, a line
 * break as `/`, and any other node as its type with its content in brackets.
 *
 * @param  array<int|string, mixed>  $nodes  The parsed nodes
 * @return string The nodes in order
 */
function divisionTestOutline(array $nodes): string
{
    $parts = [];

    foreach ($nodes as $node) {
        // Anything else in a document is not a node, and would hide a fault
        if (! \is_array($node) || ! \is_string($node['type'] ?? null)) {
            throw new RuntimeException('The parsed content holds something that is not a node.');
        }

        $type = $node['type'];
        $text = $node['text'] ?? '';
        $content = $node['content'] ?? null;

        $parts[] = match (true) {
            $type === 'text' => '"'.(\is_string($text) ? $text : '').'"',
            $type === 'hardBreak' => '/',
            default => $type.(\is_array($content) ? '['.divisionTestOutline($content).']' : ''),
        };
    }

    return \implode(' ', $parts);
}

it('starts a new line where a div meets text', function (string $html, string $outline): void {
    expect(divisionTestOutline(new BardParser()->parse($html)))->toBe($outline);
})->with([
    'two divs' => ['<div>Hooper</div><div>Drive</div>', 'paragraph["Hooper" / "Drive"]'],
    'divs on their own lines' => ["<div>Hooper</div>\r\n<div>Drive</div>", 'paragraph["Hooper" / "Drive"]'],
    'text before and after a div' => ['one<div>two</div>three', 'paragraph["one" / "two" / "three"]'],
    'divs in a div' => ['<div><div>one</div><div>two</div></div><div>three</div>', 'paragraph["one" / "two" / "three"]'],
    'a div with bold text' => ['<div><strong>one</strong></div><div>two</div>', 'paragraph["one" / "two"]'],
    'divs in bold text' => ['<strong><div>one</div><div>two</div></strong>', 'paragraph["one" / "two"]'],
    'divs in a list item' => ['<ul><li><div>one</div><div>two</div></li></ul>', 'bulletList[listItem[paragraph["one" / "two"]]]'],
    'divs in a heading' => ['<h2><div>one</div><div>two</div></h2>', 'heading["one" / "two"]'],
    'a div with only a break is an empty line' => ['<div>one</div><div><br></div><div>two</div>', 'paragraph["one" / / "two"]'],
    'a div with only a no-break space is an empty line' => ['<div>one</div><div>&nbsp;</div><div>two</div>', "paragraph[\"one\" / \"\u{A0}\" / \"two\"]"],
]);

it('adds no line break where a browser starts no new line', function (string $html, string $outline): void {
    expect(divisionTestOutline(new BardParser()->parse($html)))->toBe($outline);
})->with([
    'one div' => ['<div>one</div>', 'paragraph["one"]'],
    'an empty div' => ['<div>one</div><div></div><div>two</div>', 'paragraph["one" / "two"]'],
    'a div with only a space' => ['<div>one</div><div><span> </span></div><div>two</div>', 'paragraph["one" / "two"]'],
    'a div that ends with a break' => ['<div>one<br></div><div>two</div>', 'paragraph["one" / "two"]'],
    'divs that hold paragraphs' => ['<div><p>one</p></div><div><p>two</p></div>', 'paragraph["one"] paragraph["two"]'],
    'a div beside a paragraph' => ['<div>one</div><p>two</p><div>three</div>', 'paragraph["one"] paragraph["two"] paragraph["three"]'],
    'a div in code' => ['<pre>one <div>two</div>three</pre>', 'codeBlock["one twothree"]'],
]);

it('keeps a space that is not beside a div', function (string $html, string $outline): void {
    expect(divisionTestOutline(new BardParser()->parse($html)))->toBe($outline);
})->with([
    'between two formatted words' => ['<p><strong>one</strong> <em>two</em></p>', 'paragraph["one" " " "two"]'],
    'at the start of a paragraph' => ['<p><strong> </strong>one</p>', 'paragraph[" " "one"]'],
    'between formatted words in a div' => ['<div><strong>one</strong> <em>two</em></div>', 'paragraph["one" " " "two"]'],
]);

it('still reads a set from its own div', function (): void {
    $set = '<div data-set-type="pull_quote"'.SetMarkupNonce::attribute().' data-set-attr-quote="q"></div>';

    expect(divisionTestOutline(new BardParser()->parse("<div>one</div>{$set}<div>two</div>")))
        ->toBe('paragraph["one"] set paragraph["two"]');
});

it('keeps a line break in a list item inside its paragraph', function (string $html, string $outline): void {
    expect(divisionTestOutline(new BardParser()->parse($html)))->toBe($outline);
})->with([
    'a break between text' => ['<ul><li>one<br>two</li></ul>', 'bulletList[listItem[paragraph["one" / "two"]]]'],
    'a nested list after a break' => [
        '<ul><li>one<br>two<ul><li>three</li></ul></li></ul>',
        'bulletList[listItem[paragraph["one" / "two"] bulletList[listItem[paragraph["three"]]]]]',
    ],
]);
