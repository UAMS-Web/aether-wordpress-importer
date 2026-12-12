<?php

declare(strict_types=1);

/**
 * Tests that `EmbeddedFormParser` maps the two `uamswp-embedded-forms` blocks onto
 * the page builder's embedded form sets, reports every attribute the destination
 * cannot hold, a description over its limit and a block with no form address, and
 * takes the blocks out of an HTML fragment for the caller to place (#731).
 *
 * @command  php vendor/bin/pest tests/Unit/EmbeddedFormParserTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\EmbeddedFormParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::setWordPressPageLink('https://example.test/forms/');
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearWordPressPageLink();
});

/**
 * Drop the generated row id from a set, after checking its shape.
 *
 * @param  ?array<string, mixed>  $set  The set
 * @return array<string, mixed> The set without its id
 */
function embeddedFormWithoutId(?array $set): array
{
    expect($set)->toBeArray()
        ->and($set['id'] ?? null)->toBeString()->toMatch('/^[A-Za-z0-9]{8}$/');

    assert(is_array($set));
    unset($set['id']);

    return $set;
}

/**
 * The content warnings of one type, without the keys every warning carries.
 *
 * @param  string  $type  The warning type
 * @return list<array<mixed>> The warnings
 */
function embeddedFormWarnings(string $type): array
{
    return array_values(array_filter(ImportWarningManager::getWarnings('content', $type), is_array(...)));
}

it('maps the inline block onto an embedded form set', function (): void {
    $set = new EmbeddedFormParser()->parse('uamswp/embedded-form', [
        'url' => ' https://forms.example.org/refer ',
        'showFallbackLink' => true,
    ], 'about');

    expect(embeddedFormWithoutId($set))->toBe([
        'type' => 'uamsweb_block_embedded_form',
        'enabled' => true,
        'form_url' => 'https://forms.example.org/refer',
        'show_fallback_link' => true,
    ])
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
});

it('leaves the fallback link off unless the block turns it on', function (mixed $value): void {
    $set = new EmbeddedFormParser()->parse('uamswp/embedded-form', ['url' => 'https://f.example.org', 'showFallbackLink' => $value]);

    expect($set['show_fallback_link'] ?? null)->toBeFalse();
})->with([
    'false' => [false],
    'a truthy string' => ['true'],
    'one' => [1],
    'null' => [null],
]);

it('maps the module block onto a UAMS embedded form set', function (string $background): void {
    $set = new EmbeddedFormParser()->parse('uamswp/embedded-form-module', [
        'heading' => ' Request an appointment ',
        'hideHeading' => true,
        'description' => ' Tell us how to reach you. ',
        'background' => $background,
        'url' => 'https://forms.example.org/appointment',
        'showFallbackLink' => true,
    ], 'about');

    expect(embeddedFormWithoutId($set))->toBe([
        'type' => 'uamsweb_block_embedded_form_module',
        'enabled' => true,
        'form_url' => 'https://forms.example.org/appointment',
        'show_fallback_link' => true,
        'block_heading' => 'Request an appointment',
        'hide_block_heading' => true,
        'block_description' => 'Tell us how to reach you.',
        'background_color' => $background,
    ])
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
})->with(['bg-auto', 'bg-white', 'bg-gray']);

it('gives the module block its defaults for what the block leaves out', function (): void {
    $set = new EmbeddedFormParser()->parse('uamswp/embedded-form-module', ['url' => 'https://f.example.org']);

    expect(embeddedFormWithoutId($set))->toBe([
        'type' => 'uamsweb_block_embedded_form_module',
        'enabled' => true,
        'form_url' => 'https://f.example.org',
        'show_fallback_link' => false,
        'block_heading' => '',
        'hide_block_heading' => false,
        'background_color' => 'bg-auto',
    ]);
});

it('imports a description over the field limit whole and reports it', function (): void {
    $description = str_repeat('é', 291);

    $set = new EmbeddedFormParser()->parse('uamswp/embedded-form-module', ['url' => 'https://f.example.org', 'description' => $description], 'about');

    expect($set['block_description'] ?? null)->toBe($description)
        ->and(embeddedFormWarnings('embedded_form_over_character_limit'))->toBe([[
            'block' => 'uamswp/embedded-form-module',
            'page_slug' => 'about',
            'page_url' => 'https://example.test/forms/',
            'form_url' => 'https://f.example.org',
            'handle' => 'block_description',
            'limit' => 290,
            'length' => 291,
            'reason' => 'The description is longer than the field allows; it was imported whole for an editor to shorten before the entry can be saved.',
        ]]);
});

it('reports nothing for a description at the field limit', function (): void {
    new EmbeddedFormParser()->parse('uamswp/embedded-form-module', ['url' => 'https://f.example.org', 'description' => str_repeat('é', 290)]);

    expect(ImportWarningManager::getAllWarnings())->toBe([]);
});

it('imports a background the page builder has no option for as bg-auto, and reports it', function (mixed $background, string $reported): void {
    $set = new EmbeddedFormParser()->parse('uamswp/embedded-form-module', ['url' => 'https://f.example.org', 'background' => $background], 'about');

    expect($set['background_color'] ?? null)->toBe('bg-auto')
        ->and(embeddedFormWarnings('embedded_form_unmapped_attributes'))->toBe([[
            'block' => 'uamswp/embedded-form-module',
            'page_slug' => 'about',
            'page_url' => 'https://example.test/forms/',
            'form_url' => 'https://f.example.org',
            'attribute' => 'background',
            'value' => $reported,
            'reason' => 'The page builder has no such background, so the block was imported with bg-auto.',
        ]]);
})->with([
    'another color' => ['bg-red', 'bg-red'],
    'a list' => [['bg-gray'], '["bg-gray"]'],
]);

it('reports each attribute the page builder has no field for, and imports the block without it', function (string $block): void {
    $set = new EmbeddedFormParser()->parse($block, [
        'url' => 'https://f.example.org',
        'startingHeight' => 800,
        'align' => 'wide',
        'anchor' => 'refer',
        'className' => 'is-style-x',
        'style' => ['spacing' => ['margin' => ['top' => '2rem']]],
    ], 'about');

    expect($set)->not->toHaveKeys(['startingHeight', 'align', 'anchor', 'className', 'style', 'starting_height'])
        ->and(array_map(
            static fn (array $warning): array => [$warning['block'] ?? null, $warning['attribute'] ?? null, $warning['value'] ?? null, $warning['page_slug'] ?? null, $warning['page_url'] ?? null, $warning['form_url'] ?? null],
            embeddedFormWarnings('embedded_form_unmapped_attributes')
        ))->toBe([
            [$block, 'startingHeight', '800', 'about', 'https://example.test/forms/', 'https://f.example.org'],
            [$block, 'align', 'wide', 'about', 'https://example.test/forms/', 'https://f.example.org'],
            [$block, 'anchor', 'refer', 'about', 'https://example.test/forms/', 'https://f.example.org'],
            [$block, 'className', 'is-style-x', 'about', 'https://example.test/forms/', 'https://f.example.org'],
            [$block, 'style', '{"spacing":{"margin":{"top":"2rem"}}}', 'about', 'https://example.test/forms/', 'https://f.example.org'],
        ])
        ->and(embeddedFormWarnings('embedded_form_unmapped_attributes')[0]['reason'] ?? null)
        ->toBe('The page builder has no field for this attribute, so the block was imported without it.');
})->with(['uamswp/embedded-form', 'uamswp/embedded-form-module']);

it('reports an unmapped attribute whose value is not scalar as JSON', function (): void {
    new EmbeddedFormParser()->parse('uamswp/embedded-form', ['url' => 'https://f.example.org', 'anchor' => ['a' => 1]]);

    expect(embeddedFormWarnings('embedded_form_unmapped_attributes')[0]['value'] ?? null)->toBe('{"a":1}');
});

it('skips and reports a block with no form address', function (string $block, array $attributes): void {
    $set = new EmbeddedFormParser()->parse($block, $attributes, 'about');

    expect($set)->toBeNull()
        ->and(embeddedFormWarnings('embedded_form_without_address'))->toBe([[
            'block' => $block,
            'page_slug' => 'about',
            'page_url' => 'https://example.test/forms/',
            'form_url' => null,
            'reason' => 'The block has no form address, and the page builder requires one, so the block was not imported.',
        ]]);
})->with([
    'inline, no url' => ['uamswp/embedded-form', []],
    'inline, blank url' => ['uamswp/embedded-form', ['url' => '   ']],
    'module, url not a string' => ['uamswp/embedded-form-module', ['url' => ['https://f.example.org']]],
]);

it('names the block a comment opens, telling the two apart', function (string $comment, ?string $expected): void {
    expect(EmbeddedFormParser::blockNameOf($comment))->toBe($expected);
})->with([
    'inline, self-closing' => ['wp:uamswp/embedded-form {"url":"x"} /', 'uamswp/embedded-form'],
    'inline, bare' => [' wp:uamswp/embedded-form ', 'uamswp/embedded-form'],
    'inline, no space before the slash' => ['wp:uamswp/embedded-form/', 'uamswp/embedded-form'],
    'module' => ['wp:uamswp/embedded-form-module {"url":"x"} /', 'uamswp/embedded-form-module'],
    'a closing comment' => ['/wp:uamswp/embedded-form', null],
    'a longer name' => ['wp:uamswp/embedded-forms {}', null],
    'another block' => ['wp:rss {}', null],
]);

it('takes every block out of a fragment, in order, and reports each one moved', function (): void {
    $html = '<p>Before</p>'
        .'<!-- wp:uamswp/embedded-form {"url":"https://a.example.org"} /-->'
        .'<p>Between</p>'
        .'<!-- wp:uamswp/embedded-form-module {"url":"https://b.example.org","heading":"B"} -->'
        .'<div>saved markup</div>'
        .'<!-- /wp:uamswp/embedded-form-module -->'
        .'<p>After</p>';

    $result = new EmbeddedFormParser()->extractFromHtml($html, 'acf/uams-section', 'about');

    expect($result['html'])->toBe('<p>Before</p><p>Between</p><p>After</p>')
        ->and(array_column($result['sets'], 'type'))->toBe(['uamsweb_block_embedded_form', 'uamsweb_block_embedded_form_module'])
        ->and(array_column($result['sets'], 'form_url'))->toBe(['https://a.example.org', 'https://b.example.org'])
        ->and(embeddedFormWarnings('embedded_form_moved'))->toBe([
            [
                'block' => 'uamswp/embedded-form',
                'page_slug' => 'about',
                'page_url' => 'https://example.test/forms/',
                'form_url' => 'https://a.example.org',
                'container' => 'acf/uams-section',
                'reason' => 'The page builder cannot hold an embedded form inside this block, so the form was placed directly after it.',
            ],
            [
                'block' => 'uamswp/embedded-form-module',
                'page_slug' => 'about',
                'page_url' => 'https://example.test/forms/',
                'form_url' => 'https://b.example.org',
                'container' => 'acf/uams-section',
                'reason' => 'The page builder cannot hold an embedded form inside this block, so the form was placed directly after it.',
            ],
        ]);
});

it('ends a self-closing block at its own comment, though a later block of the same name has a closing comment', function (): void {
    $html = '<!-- wp:uamswp/embedded-form {"url":"https://a.example.org"} /-->'
        .'<p>Kept</p>'
        .'<!-- wp:uamswp/embedded-form {"url":"https://b.example.org"} --><!-- /wp:uamswp/embedded-form -->';

    $result = new EmbeddedFormParser()->extractFromHtml($html, 'x');

    expect($result['html'])->toBe('<p>Kept</p>')
        ->and(array_column($result['sets'], 'form_url'))->toBe(['https://a.example.org', 'https://b.example.org']);
});

it('reads a self-closing block with no attribute JSON as a block with no form address', function (): void {
    $result = new EmbeddedFormParser()->extractFromHtml('<!-- wp:uamswp/embedded-form-module /--><p>Kept</p>', 'x');

    expect($result)->toBe(['sets' => [], 'html' => '<p>Kept</p>'])
        ->and(embeddedFormWarnings('embedded_form_without_address'))->toHaveCount(1)
        ->and(embeddedFormWarnings('embedded_form_undecodable_attributes'))->toBe([]);
});

it('goes on to the next block in a fragment after one with no form address', function (): void {
    $result = new EmbeddedFormParser()->extractFromHtml(
        '<!-- wp:uamswp/embedded-form /--><p>A</p><!-- wp:uamswp/embedded-form {"url":"https://a.example.org"} /-->',
        'x'
    );

    expect($result['html'])->toBe('<p>A</p>')
        ->and(array_column($result['sets'], 'form_url'))->toBe(['https://a.example.org']);
});

it('removes a block with no form address from a fragment, reporting it as skipped rather than moved', function (): void {
    $result = new EmbeddedFormParser()->extractFromHtml('<p>A</p><!-- wp:uamswp/embedded-form /--><p>B</p>', 'acf/uams-section');

    expect($result)->toBe(['sets' => [], 'html' => '<p>A</p><p>B</p>'])
        ->and(embeddedFormWarnings('embedded_form_without_address'))->toHaveCount(1)
        ->and(embeddedFormWarnings('embedded_form_moved'))->toBe([]);
});

it('takes a paired block with no closing comment as its opening comment alone', function (): void {
    $result = new EmbeddedFormParser()->extractFromHtml('<!-- wp:uamswp/embedded-form {"url":"https://a.example.org"} --><p>Kept</p>', 'x');

    expect($result['html'])->toBe('<p>Kept</p>')
        ->and($result['sets'])->toHaveCount(1);
});

it('leaves a fragment that names neither block unchanged', function (string $html): void {
    expect(new EmbeddedFormParser()->extractFromHtml($html, 'x'))->toBe(['sets' => [], 'html' => $html])
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
})->with([
    'plain content' => ['<p>A</p><!-- wp:paragraph --><p>B</p><!-- /wp:paragraph -->'],
    'a longer block name' => ['<!-- wp:uamswp/embedded-forms {"url":"x"} /-->'],
]);

it('reports the same block once when a later pass reads it again', function (): void {
    $parser = new EmbeddedFormParser;

    $parser->parse('uamswp/embedded-form', ['anchor' => 'x'], 'about');
    $parser->parse('uamswp/embedded-form', ['anchor' => 'x'], 'about');
    $parser->parse('uamswp/embedded-form', ['anchor' => 'y'], 'about');

    expect(array_column(embeddedFormWarnings('embedded_form_unmapped_attributes'), 'value'))->toBe(['x', 'y'])
        ->and(embeddedFormWarnings('embedded_form_without_address'))->toHaveCount(1);
});

it('parses a block from its comment JSON, reporting JSON that does not decode instead of a missing address', function (): void {
    $parser = new EmbeddedFormParser;

    expect($parser->parseComment('uamswp/embedded-form', '{"url":"https://a.example.org"}')['form_url'] ?? null)->toBe('https://a.example.org')
        ->and($parser->parseComment('uamswp/embedded-form', '{"url":"https://a.example.org",}', 'about'))->toBeNull()
        ->and(embeddedFormWarnings('embedded_form_undecodable_attributes'))->toBe([[
            'block' => 'uamswp/embedded-form',
            'page_slug' => 'about',
            'page_url' => 'https://example.test/forms/',
            'form_url' => null,
            'attributes' => '{"url":"https://a.example.org",}',
            'reason' => 'The block\'s attributes could not be decoded, so the block was not imported.',
        ]])
        ->and(embeddedFormWarnings('embedded_form_without_address'))->toBe([]);
});

it('reads a comment with no JSON as a block with every attribute at its default', function (?string $json): void {
    expect(new EmbeddedFormParser()->parseComment('uamswp/embedded-form', $json))->toBeNull()
        ->and(embeddedFormWarnings('embedded_form_without_address'))->toHaveCount(1)
        ->and(embeddedFormWarnings('embedded_form_undecodable_attributes'))->toBe([]);
})->with([
    'none' => [null],
    'blank' => ['  '],
]);

it('reports JSON that is a list rather than an object as undecodable', function (): void {
    new EmbeddedFormParser()->parseComment('uamswp/embedded-form', '["https://a.example.org"]');

    expect(embeddedFormWarnings('embedded_form_undecodable_attributes'))->toHaveCount(1);
});

it('reports a container dropped once its form was taken out', function (): void {
    new EmbeddedFormParser()->reportContainerDropped('acf/uams-section', 'about');

    expect(embeddedFormWarnings('embedded_form_container_dropped'))->toBe([[
        'container' => 'acf/uams-section',
        'page_slug' => 'about',
        'page_url' => 'https://example.test/forms/',
        'reason' => 'The block held only an embedded form, which was placed after it, so the block itself, with its heading, was not imported.',
    ]]);
});

it('quotes at most the first 200 characters of attribute JSON that does not decode', function (): void {
    $json = '{"url":"'.str_repeat('a', 250).'",}';

    new EmbeddedFormParser()->parseComment('uamswp/embedded-form', $json);

    expect(array_column(embeddedFormWarnings('embedded_form_undecodable_attributes'), 'attributes'))->toBe([substr($json, 0, 200)]);
});

it('gives a module block an empty heading and no description when either is not text', function (): void {
    $set = new EmbeddedFormParser()->parse('uamswp/embedded-form-module', ['url' => 'https://f.example.org', 'heading' => 5, 'description' => ['x']]);

    expect($set['block_heading'] ?? null)->toBe('')
        ->and($set)->not->toHaveKey('block_description');
});

it('matches the background exactly, reporting a value that only loosely equals an option', function (mixed $background, string $reported): void {
    $set = new EmbeddedFormParser()->parse('uamswp/embedded-form-module', ['url' => 'https://f.example.org', 'background' => $background]);

    expect($set['background_color'] ?? null)->toBe('bg-auto')
        ->and(array_column(embeddedFormWarnings('embedded_form_unmapped_attributes'), 'value'))->toBe([$reported]);
})->with([
    'true' => [true, '1'],
    'a number' => [5, '5'],
]);

it('reports an unmapped attribute of a block with no form address without one', function (): void {
    new EmbeddedFormParser()->parse('uamswp/embedded-form', ['anchor' => 'x']);

    expect(array_column(embeddedFormWarnings('embedded_form_unmapped_attributes'), 'form_url'))->toBe([null]);
});

it('takes a block saved inside a paired block out with it, and goes on to the block after', function (): void {
    $html = '<!-- wp:uamswp/embedded-form-module {"url":"https://a.example.org"} -->'
        .'<!-- wp:uamswp/embedded-form {"url":"https://nested.example.org"} /-->'
        .'<!-- /wp:uamswp/embedded-form-module -->'
        .'<p>Kept</p>'
        .'<!-- wp:uamswp/embedded-form {"url":"https://b.example.org"} /-->';

    $result = new EmbeddedFormParser()->extractFromHtml($html, 'x');

    expect($result['html'])->toBe('<p>Kept</p>')
        ->and(array_column($result['sets'], 'form_url'))->toBe(['https://a.example.org', 'https://b.example.org']);
});
