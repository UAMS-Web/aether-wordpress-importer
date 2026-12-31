<?php

declare(strict_types=1);

/**
 * Tests that `RichTextFieldSets` keeps a Bard field to the sets it declares: the sets
 * read from the entry blueprint, a table written as paragraphs and lists in reading
 * order by the real converter, and each other set left out and named (#1342).
 *
 * @command  php vendor/bin/pest tests/Integration/RichTextFieldSetsTest.php
 */

use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Fields\Blueprint;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\RichTextFieldSets;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\TextProcessor;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

afterEach(function (): void {
    $blueprint = BlueprintFacade::find('collections.rich_text_sets.page');

    if ($blueprint instanceof Blueprint) {
        $blueprint->delete();
    }

    CollectionFacade::findByHandle('rich_text_sets')?->delete();
});

/**
 * A node's text with its marks named after it, a paragraph and a list item each
 * ending with a character, so two never read as one.
 *
 * @param  mixed  $node  The Bard node
 * @return string The text
 */
function richTextFieldSetsText(mixed $node): string
{
    if (! is_array($node)) {
        return '';
    }

    $children = is_array($node['content'] ?? null) ? $node['content'] : [];
    $marks = array_column(is_array($node['marks'] ?? null) ? $node['marks'] : [], 'type');
    $text = is_string($node['text'] ?? null) ? $node['text'] : '';

    foreach ($children as $child) {
        $text .= richTextFieldSetsText($child);
    }

    foreach ($marks as $mark) {
        $text .= is_string($mark) ? "{{$mark}}" : '{?}';
    }

    return $text.match ($node['type'] ?? null) {
        'paragraph' => '/',
        'listItem' => ';',
        default => '',
    };
}

/**
 * The content the real converter makes of HTML, one line of text per block.
 *
 * @param  string  $html  The HTML
 * @return list<string> Each block's type and text
 */
function richTextFieldSetsBlocks(string $html): array
{
    $blocks = [];

    foreach (TextProcessor::processForBard($html, 'default', new AssetImporter, new BufferedOutput, true) as $node) {
        $type = is_array($node) && is_string($node['type'] ?? null) ? $node['type'] : '?';
        $blocks[] = $type.': '.rtrim(trim(richTextFieldSetsText($node)), '/');
    }

    return $blocks;
}

it('reads the sets a field of the entry blueprint declares', function (): void {
    CollectionFacade::make('rich_text_sets')->save();

    $blueprint = BlueprintFacade::make('page');
    $blueprint->setNamespace('collections.rich_text_sets');
    $blueprint->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'plain', 'field' => ['type' => 'bard']],
        ['handle' => 'body', 'field' => ['type' => 'bard', 'sets' => [
            'media' => ['sets' => ['image' => ['fields' => []], 'gallery' => ['fields' => []]]],
            'data' => ['sets' => ['table' => ['fields' => []]]],
        ]]],
        ['handle' => 'rows', 'field' => ['type' => 'replicator', 'sets' => ['main' => ['sets' => ['image' => ['fields' => []]]]]]],
    ]]);
    $blueprint->save();

    $declared = static fn (string $field, string $blueprint = 'page', string $collection = 'rich_text_sets'): array => RichTextFieldSets::declaredBy($collection, $blueprint, $field);

    expect($declared('body'))->toBe(['image', 'gallery', 'table'])
        ->and($declared('plain'))->toBe([])
        ->and($declared('title'))->toBe([])
        ->and($declared('rows'))->toBe([])
        ->and($declared('absent'))->toBe([])
        ->and($declared('body', 'absent'))->toBe([])
        ->and($declared('body', 'page', 'absent'))->toBe([]);
});

it('counts the tables in HTML', function (string $html, int $count): void {
    expect(RichTextFieldSets::countTables($html))->toBe($count);
})->with([
    'none' => ['<p>A table of contents</p>', 0],
    'one' => ['<table><tr><td>A</td></tr></table>', 1],
    'with attributes, in capitals' => ['<TABLE class="a"><tr><td>A</td></tr></TABLE>', 1],
    'one inside another' => ['<table><tr><td><table><tr><td>A</td></tr></table></td></tr></table>', 2],
    'another element' => ['<table-view></table-view>', 0],
]);

it('leaves HTML with no table as it is', function (): void {
    $html = '<p>One</p><!-- wp:list --><ul><li>Two</li></ul><!-- /wp:list --> <caption>x</caption>';

    expect(RichTextFieldSets::withoutTables($html))->toBe($html);
});

it('removes every tag of a table, its attributes and its block comments included', function (): void {
    $html = '<!-- wp:table {"a":1} --><table class="a>b" width=\'3>2\'><colgroup><col span="2"/></colgroup><tbody style="x"><tr id="r">'
        .'<td colspan="2" title="c>d">One</td><th scope="col">Two</th></tr></tbody></table><!-- /wp:table -->';

    expect(RichTextFieldSets::withoutTables($html))->toBe("\n\n<p>One</p>\n\n\n\n<p>Two</p>\n\n");
});

it('keeps the text of a table, its paragraphs, lists, links and bold text, in reading order', function (string $html, array $blocks): void {
    expect(richTextFieldSetsBlocks(RichTextFieldSets::withoutTables($html)))->toBe($blocks);
})->with([
    'a one-cell layout table' => [
        '<p>Before</p><table><tbody><tr><td>Sees <strong>adults</strong> at <a href="https://example.org/a">the clinic</a>.</td></tr></tbody></table><p>After</p>',
        ['paragraph: Before', 'paragraph: Sees adults{bold} at the clinic{link}.', 'paragraph: After'],
    ],
    'paragraphs and a list in a cell' => [
        '<table><tr><td><p>First.</p><p>Second.</p><ul><li>One</li><li>Two</li></ul>tail</td></tr></table>',
        ['paragraph: First.', 'paragraph: Second.', 'bulletList: One/;Two/;', 'paragraph: tail'],
    ],
    'several rows and columns, with a heading row' => [
        "Loose text\n\n<table class=\"a>b\" width='3'><thead><tr><th scope=\"col\">Degree</th><th>School</th></tr></thead><tbody><tr><td>MD</td><td>UAMS</td></tr></tbody></table>\n\nMore",
        ['paragraph: Loose text', 'paragraph: Degree', 'paragraph: School', 'paragraph: MD', 'paragraph: UAMS', 'paragraph: More'],
    ],
    'blank cells' => [
        '<table><tr><td>A</td><td></td><td>&nbsp;</td><td>B</td></tr></table>',
        ['paragraph: A', 'paragraph: B'],
    ],
    'a table block with a caption' => [
        '<!-- wp:table {"hasFixedLayout":true} --><figure class="wp-block-table"><table><tbody><tr><td>A</td><td>B</td></tr></tbody></table><figcaption>Cap</figcaption></figure><!-- /wp:table -->',
        ['paragraph: A', 'paragraph: B', 'paragraph: Cap'],
    ],
    'a table in a list item' => [
        '<ul><li>Item<table><tr><td>A</td><td>B</td></tr></table></li><li>Next</li></ul>',
        ['bulletList: Item/A/B/;Next/;'],
    ],
    'a table in a table' => [
        '<table><tr><td>Outer<table><tr><td>One</td><td>Two</td></tr></table></td></tr></table>',
        ['paragraph: Outer', 'paragraph: One', 'paragraph: Two'],
    ],
]);

it('leaves out each set the field does not declare, and says what it was', function (): void {
    $set = static fn (mixed $values): array => ['type' => 'set', 'attrs' => ['id' => 'x', 'values' => $values]];
    $paragraph = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Kept']]];
    $image = $set(['type' => 'image', 'image' => 'photos/a.jpg']);

    expect(RichTextFieldSets::withoutOtherSets(
        [
            $image,
            $paragraph,
            $set(['type' => 'image', 'image' => ' b.jpg ', 'caption' => '<p> The <em>clinic</em> </p>']),
            $set(['type' => 'image', 'image' => null]),
            $set(['type' => 'youtube']),
            $set('broken'),
            ['type' => 'set'],
            ['type' => 'set', 'attrs' => 'broken'],
            'text',
        ],
        []
    ))->toBe([
        'content' => [$paragraph, 'text'],
        'removed' => [
            "the image 'photos/a.jpg'",
            "the image 'b.jpg' with the caption 'The clinic'",
            'an image with no file',
            "a 'youtube' set",
            'a set with no type',
            'a set with no type',
            'a set with no type',
        ],
    ])->and(RichTextFieldSets::withoutOtherSets([$image, $paragraph, $set(['type' => 'youtube']), $set(['type' => true])], ['image']))->toBe([
        'content' => [$image, $paragraph],
        'removed' => ["a 'youtube' set", 'a set with no type'],
    ]);
});
