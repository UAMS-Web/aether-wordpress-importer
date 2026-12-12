<?php

declare(strict_types=1);

/**
 * Tests where the two `uamswp-embedded-forms` blocks land when a whole page is
 * parsed by the real page builder parsers: a block in page content becomes a page
 * builder set in its place, and one inside a section, a content block or a group
 * is taken out of that block's Bard body and placed directly after it (#731).
 *
 * Each placement test has a control without the embedded form, so a test fails
 * when the mapping it names is removed rather than passing over a page that
 * never carried the block.
 *
 * @command  php vendor/bin/pest tests/Integration/EmbeddedFormPlacementTest.php
 */

use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Output\NullOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\PageBuilder\AcfBlockParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\PageBuilder\PageBuilderParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\FakeAssetImporter;

uses(StatamicTestCase::class);

beforeEach(function (): void {
    Http::fake(['*' => Http::response('', 404)]);
    ImportWarningManager::clearWarnings();
    ProcessingContext::setWordPressPageLink('https://example.test/forms/');
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearWordPressPageLink();
});

/**
 * Parse a page's content into page builder sets, node by node, as ContentProcessor does.
 *
 * @param  string  $html  The page's content
 * @return list<array<mixed>> The page builder sets
 */
function embeddedFormPage(string $html): array
{
    $document = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>'.$html.'</body></html>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $body = $document->getElementsByTagName('body')->item(0);
    assert($body instanceof DOMNode);

    $parser = new PageBuilderParser;
    $parser->resetStaticVariables();
    $assetImporter = new FakeAssetImporter;
    $output = new NullOutput;
    $content = [];
    $unaddressed = [];
    $nodes = $body->childNodes;
    $i = 0;

    while (($node = $nodes->item($i)) instanceof DOMNode) {
        $result = $parser->parseNode($node, $i, $nodes, $content, 'default', $assetImporter, $output, [], [], [], $unaddressed, 'forms');
        $skip = $result['skipCount'];
        $i += is_int($skip) && $skip > 0 ? $skip : 1;
    }

    $parser->forceFinalization($content, 'default', $assetImporter, $output);

    // Keep the sets, which are every entry the parser writes
    return array_values(array_filter($content, is_array(...)));
}

/**
 * The type of each set, with a section's or content block's body text beside it.
 *
 * @param  list<array<mixed>>  $sets  The page builder sets
 * @return list<string> One line per set
 */
function embeddedFormOutline(array $sets): array
{
    return array_map(static function (array $set): string {
        $type = is_string($set['type'] ?? null) ? $set['type'] : '?';

        if (isset($set['form_url']) && is_string($set['form_url'])) {
            return $type.' '.$set['form_url'];
        }

        $body = json_encode($set['body'] ?? $set['content'] ?? null);

        return $type.(is_string($body) && str_contains($body, 'embedded-form') ? ' (body carries the block)' : '');
    }, $sets);
}

/**
 * A uams-section block around the given inner content.
 *
 * @param  string  $inner  The section's inner content
 * @return string The block markup
 */
function embeddedFormSection(string $inner): string
{
    return '<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"Contact us"},"mode":"preview"} -->'
        .$inner
        .'<!-- /wp:acf/uams-section -->';
}

it('makes a page builder set of each block in page content, in its place', function (): void {
    $sets = embeddedFormPage(
        '<!-- wp:paragraph --><p>Intro</p><!-- /wp:paragraph -->'
        .'<!-- wp:uamswp/embedded-form {"url":"https://a.example.org","showFallbackLink":true} /-->'
        .'<!-- wp:paragraph --><p>Middle</p><!-- /wp:paragraph -->'
        .'<!-- wp:uamswp/embedded-form-module {"heading":"Refer a patient","description":"Send a referral.","background":"bg-gray","url":"https://b.example.org"} /-->'
        .'<!-- wp:paragraph --><p>End</p><!-- /wp:paragraph -->'
    );

    expect(embeddedFormOutline($sets))->toBe([
        'uamsweb_block_content',
        'uamsweb_block_embedded_form https://a.example.org',
        'uamsweb_block_content',
        'uamsweb_block_embedded_form_module https://b.example.org',
        'uamsweb_block_content',
    ])
        ->and($sets[1]['show_fallback_link'] ?? null)->toBeTrue()
        ->and([$sets[3]['block_heading'] ?? null, $sets[3]['block_description'] ?? null, $sets[3]['background_color'] ?? null])
        ->toBe(['Refer a patient', 'Send a referral.', 'bg-gray']);
});

it('makes exactly one set of a block that is the last node of the page', function (): void {
    $sets = embeddedFormPage(
        '<!-- wp:paragraph --><p>Intro</p><!-- /wp:paragraph -->'
        .'<!-- wp:uamswp/embedded-form {"url":"https://a.example.org"} /-->'
    );

    expect(embeddedFormOutline($sets))->toBe([
        'uamsweb_block_content',
        'uamsweb_block_embedded_form https://a.example.org',
    ]);
});

it('places a block from inside a section directly after the section, out of its body', function (): void {
    $sets = embeddedFormPage(
        embeddedFormSection(
            '<!-- wp:paragraph --><p>Call or write.</p><!-- /wp:paragraph -->'
            .'<!-- wp:uamswp/embedded-form {"url":"https://a.example.org"} /-->'
        )
        .'<!-- wp:paragraph --><p>After</p><!-- /wp:paragraph -->'
    );

    expect(embeddedFormOutline($sets))->toBe([
        'uamsweb_block_content',
        'uamsweb_block_embedded_form https://a.example.org',
        'uamsweb_block_content',
    ])
        ->and($sets[0]['block_heading'] ?? null)->toBe('Contact us')
        ->and(array_column(ImportWarningManager::getWarnings('content', 'embedded_form_moved'), 'container'))->toBe(['acf/uams-section']);
});

it('makes nothing extra for a section without the block', function (): void {
    $sets = embeddedFormPage(
        embeddedFormSection('<!-- wp:paragraph --><p>Call or write.</p><!-- /wp:paragraph -->')
        .'<!-- wp:paragraph --><p>After</p><!-- /wp:paragraph -->'
    );

    expect(embeddedFormOutline($sets))->toBe(['uamsweb_block_content', 'uamsweb_block_content'])
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
});

it('keeps the block of a section that holds nothing else, though the section itself is dropped for an empty body', function (): void {
    $sets = embeddedFormPage(
        embeddedFormSection('<!-- wp:uamswp/embedded-form {"url":"https://a.example.org"} /-->')
        .'<!-- wp:paragraph --><p>After</p><!-- /wp:paragraph -->'
    );

    expect(embeddedFormOutline($sets))->toBe([
        'uamsweb_block_embedded_form https://a.example.org',
        'uamsweb_block_content',
    ])
        ->and(array_column(ImportWarningManager::getWarnings('content', 'embedded_form_container_dropped'), 'container'))->toBe(['acf/uams-section']);
});

it('places a block from inside a group directly after the group content', function (): void {
    $sets = embeddedFormPage(
        '<!-- wp:group --><div class="wp-block-group">'
        .'<!-- wp:paragraph --><p>Grouped</p><!-- /wp:paragraph -->'
        .'<!-- wp:uamswp/embedded-form {"url":"https://a.example.org"} /-->'
        .'</div><!-- /wp:group -->'
        .'<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"Next"}} --><!-- wp:paragraph --><p>Next</p><!-- /wp:paragraph --><!-- /wp:acf/uams-section -->'
    );

    expect(embeddedFormOutline($sets))->toBe([
        'uamsweb_block_content',
        'uamsweb_block_embedded_form https://a.example.org',
        'uamsweb_block_content',
    ])
        ->and(array_column(ImportWarningManager::getWarnings('content', 'embedded_form_moved'), 'container'))->toBe(['the content around it']);
});

it('places a block from inside a section inside a group directly after the section', function (): void {
    $page = static fn (string $form): array => embeddedFormPage(
        '<!-- wp:group --><div class="wp-block-group">'
        .embeddedFormSection('<!-- wp:paragraph --><p>Call or write.</p><!-- /wp:paragraph -->'.$form)
        .'</div><!-- /wp:group -->'
        .'<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"Next"}} --><!-- wp:paragraph --><p>Next</p><!-- /wp:paragraph --><!-- /wp:acf/uams-section -->'
    );

    // The same page without the form is the control: the group path's own sets are
    // whatever it makes today, and the form adds exactly one set after its section
    $baseline = $page('');
    $sets = $page('<!-- wp:uamswp/embedded-form {"url":"https://a.example.org"} /-->');
    $section = array_search('Contact us', array_map(static fn (array $set): mixed => $set['block_heading'] ?? null, $baseline), true);
    assert(is_int($section));
    $expected = embeddedFormOutline($baseline);
    array_splice($expected, $section + 1, 0, ['uamsweb_block_embedded_form https://a.example.org']);

    expect(embeddedFormOutline($sets))->toBe($expected)
        ->and(array_column($sets, 'block_heading'))->toContain('Contact us', 'Next');
});

it('places a block from inside a content block directly after it', function (): void {
    $sets = embeddedFormPage(
        '<!-- wp:acf/uams-content {"name":"acf/uams-content","data":{"content_heading":"Write to us","content_content":"<p>Write.</p>"}} -->'
        .'<!-- wp:paragraph --><p>Write.</p><!-- /wp:paragraph -->'
        .'<!-- wp:uamswp/embedded-form-module {"url":"https://b.example.org","heading":"Form"} /-->'
        .'<!-- /wp:acf/uams-content -->'
        .'<!-- wp:paragraph --><p>After</p><!-- /wp:paragraph -->'
    );

    expect(embeddedFormOutline($sets))->toBe([
        'uamsweb_block_content',
        'uamsweb_block_embedded_form_module https://b.example.org',
        'uamsweb_block_content',
    ])
        ->and(array_column(ImportWarningManager::getWarnings('content', 'embedded_form_moved'), 'container'))->toBe(['acf/uams-content']);
});

it('reports a block with no form address in a dropped section inside a group once', function (): void {
    embeddedFormPage(
        '<!-- wp:group --><div class="wp-block-group">'
        .'<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{}} --><!-- wp:uamswp/embedded-form {"anchor":"x"} /--><!-- /wp:acf/uams-section -->'
        .'<p>Grouped</p></div><!-- /wp:group -->'
    );

    expect(ImportWarningManager::getWarnings('content', 'embedded_form_without_address'))->toHaveCount(1)
        ->and(ImportWarningManager::getWarnings('content', 'embedded_form_unmapped_attributes'))->toHaveCount(1);
});

it('drops a set a previous page left undrained when the parser is reset for the next page', function (): void {
    $parser = new PageBuilderParser;
    $acfParser = new ReflectionProperty(PageBuilderParser::class, 'acfParser')->getValue($parser);
    assert($acfParser instanceof AcfBlockParser);
    $followingSets = new ReflectionProperty(AcfBlockParser::class, 'followingSets');
    $followingSets->setValue($acfParser, [['type' => 'uamsweb_block_embedded_form', 'form_url' => 'https://a.example.org']]);

    $parser->resetStaticVariables();

    expect($acfParser->takeFollowingSets())->toBe([]);
});

it('reports no dropped section for a section that keeps its body, nor for an empty section with no form', function (): void {
    embeddedFormPage(
        embeddedFormSection('<!-- wp:paragraph --><p>Body</p><!-- /wp:paragraph --><!-- wp:uamswp/embedded-form {"url":"https://a.example.org"} /-->')
        .'<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"Empty"}} --><!-- /wp:acf/uams-section -->'
    );

    expect(ImportWarningManager::getWarnings('content', 'embedded_form_container_dropped'))->toBe([])
        ->and(ImportWarningManager::getWarnings('content', 'embedded_form_moved'))->toHaveCount(1);
});

it('reads a section inside a group whose markup libxml warns about without raising the warning', function (): void {
    $sets = embeddedFormPage(
        '<!-- wp:group --><div class="wp-block-group">'
        .embeddedFormSection('<!-- wp:html --><custom-widget>Call</custom-widget><p>Write</div><!-- /wp:html --><!-- wp:uamswp/embedded-form {"url":"https://a.example.org"} /-->')
        .'</div><!-- /wp:group -->'
    );

    expect(embeddedFormOutline($sets))->toContain('uamsweb_block_embedded_form https://a.example.org');
});
