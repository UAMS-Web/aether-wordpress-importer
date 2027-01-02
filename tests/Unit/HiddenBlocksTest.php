<?php

declare(strict_types=1);

/**
 * Tests which blocks of a post's content count as hidden in WordPress, and what is left
 * of the content without them (#1432).
 *
 * @command  php vendor/bin/pest tests/Unit/HiddenBlocksTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HiddenBlocks;

covers(HiddenBlocks::class);

const HIDDEN_BLOCKS_BEFORE = "<!-- wp:heading -->\n<h2>Before</h2>\n<!-- /wp:heading -->\n\n";
const HIDDEN_BLOCKS_AFTER = "<!-- wp:paragraph -->\n<p>After</p>\n<!-- /wp:paragraph -->";

it('leaves out a hidden block and keeps the blocks around it as they are', function (string $block, string $name, string $text): void {
    expect(HiddenBlocks::split(HIDDEN_BLOCKS_BEFORE.$block."\n\n".HIDDEN_BLOCKS_AFTER))->toBe([
        'content' => HIDDEN_BLOCKS_BEFORE.HIDDEN_BLOCKS_AFTER,
        'hidden' => [['block' => $name, 'text' => $text, 'hidden_on' => 'mobile, tablet, desktop']],
        'partly_hidden' => [],
    ]);
})->with([
    'hidden everywhere' => [
        "<!-- wp:paragraph {\"metadata\":{\"blockVisibility\":false}} -->\n<p>Secret &amp; <em>old</em>\n &quot;text&quot;</p>\n<!-- /wp:paragraph -->",
        'paragraph',
        'Secret & old "text"',
    ],
    'hidden on all three sizes' => [
        '<!-- wp:paragraph {"metadata":{"blockVisibility":{"viewport":{"desktop":false,"tablet":false,"mobile":false}}}} --><p>Secret</p><!-- /wp:paragraph -->',
        'paragraph',
        'Secret',
    ],
    'without content' => [
        '<!-- wp:gravityforms/form {"formId":"4","metadata":{"blockVisibility":false}} /-->',
        'gravityforms/form',
        '',
    ],
    'an ACF block, named by the phrases in its fields' => [
        '<!-- wp:acf/cta {"name":"acf/cta","data":{"heading":"Our \u003cb\u003eReunion\u003c/b\u003e 2026","_heading":"field_1","size":"large","open":1,"body":"Register today"},"metadata":{"blockVisibility":false}} /-->',
        'acf/cta',
        'Our Reunion 2026 Register today',
    ],
    'an ACF block whose data is not a list of fields' => [
        '<!-- wp:acf/cta {"data":"Some text","metadata":{"blockVisibility":false}} /-->',
        'acf/cta',
        '',
    ],
    'a container with everything inside it' => [
        '<!-- wp:group {"metadata":{"name":"Old","blockVisibility":false}} --><div><!-- wp:group --><div><!-- wp:spacer /--><!-- wp:paragraph {"metadata":{"blockVisibility":false}} --><p>One</p><!-- /wp:paragraph --></div><!-- /wp:group --><!-- wp:paragraph --><p>Two</p><!-- /wp:paragraph --></div><!-- /wp:group -->',
        'group',
        'OneTwo',
    ],
]);

it('quotes no more than the first 100 characters of a block', function (): void {
    $text = str_repeat('é', 101);

    expect(data_get(HiddenBlocks::split('<!-- wp:paragraph {"metadata":{"blockVisibility":false}} --><p>'.$text.'</p><!-- /wp:paragraph -->'), 'hidden.0.text'))
        ->toBe(str_repeat('é', 100));
});

it('quotes nothing from a text that is not UTF-8', function (): void {
    expect(HiddenBlocks::split("<!-- wp:paragraph {\"metadata\":{\"blockVisibility\":false}} --><p>caf\xE9</p><!-- /wp:paragraph -->")['hidden'])
        ->toBe([['block' => 'paragraph', 'text' => '', 'hidden_on' => 'mobile, tablet, desktop']]);
});

it('leaves out nothing for a closing comment that says hidden', function (): void {
    $content = '<!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph {"metadata":{"blockVisibility":false}} --><p>After</p>';

    expect(HiddenBlocks::split($content))->toBe(['content' => $content, 'hidden' => [], 'partly_hidden' => []]);
});

it('leaves out only the hidden blocks inside a visible container', function (): void {
    $hidden = '<!-- wp:paragraph {"metadata":{"blockVisibility":false}} --><p>Gone</p><!-- /wp:paragraph -->';
    $shown = '<!-- wp:paragraph --><p>Kept</p><!-- /wp:paragraph -->';
    $split = HiddenBlocks::split('<!-- wp:group --><div>'.$hidden.$shown.$hidden.'</div><!-- /wp:group -->'.$hidden);

    expect($split['content'])->toBe('<!-- wp:group --><div>'.$shown.'</div><!-- /wp:group -->')
        ->and($split['hidden'])->toHaveCount(3);
});

it('leaves out the rest of the content after a hidden block that is never closed, as WordPress does', function (): void {
    expect(HiddenBlocks::split('<p>Kept</p><!-- wp:group {"metadata":{"blockVisibility":false}} --><p>Gone</p><!-- wp:spacer /-->')['content'])
        ->toBe('<p>Kept</p>');
});

it('keeps a block visitors see', function (string $attributes): void {
    $content = '<!-- wp:paragraph '.$attributes.'--><p>Text</p><!-- /wp:paragraph -->';

    expect(HiddenBlocks::split($content))->toBe(['content' => $content, 'hidden' => [], 'partly_hidden' => []]);
})->with([
    'no attributes' => [''],
    'visible' => ['{"metadata":{"blockVisibility":true}} '],
    'no value' => ['{"metadata":{"blockVisibility":null}} '],
    'a zero, which WordPress does not read as hidden' => ['{"metadata":{"blockVisibility":0}} '],
    'visible on each size' => ['{"metadata":{"blockVisibility":{"viewport":{"desktop":true,"tablet":true,"mobile":true}}}} '],
    'an unknown size' => ['{"metadata":{"blockVisibility":{"viewport":{"watch":false}}}} '],
    'the setting outside the metadata' => ['{"blockVisibility":false} '],
    'attributes that are not JSON' => ['{"metadata":{"blockVisibility":false} '],
]);

it('keeps a block hidden on some sizes, names it, and still leaves out a hidden block inside it', function (string $sizes, string $named): void {
    $open = '<!-- wp:group {"metadata":{"blockVisibility":{"viewport":'.$sizes.'}}} --><div><p>Shown</p>';
    $split = HiddenBlocks::split($open.'<!-- wp:spacer {"metadata":{"blockVisibility":false}} /--></div><!-- /wp:group -->');

    expect($split['content'])->toBe($open.'</div><!-- /wp:group -->')
        ->and($split['hidden'])->toBe([['block' => 'spacer', 'text' => '', 'hidden_on' => 'mobile, tablet, desktop']])
        ->and($split['partly_hidden'])->toBe([['block' => 'group', 'text' => 'Shown', 'hidden_on' => $named]]);
})->with([
    'one' => ['{"mobile":false}', 'mobile'],
    'two' => ['{"desktop":false,"tablet":false,"mobile":true}', 'tablet, desktop'],
]);
