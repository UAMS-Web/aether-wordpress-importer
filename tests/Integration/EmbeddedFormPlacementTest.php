<?php

declare(strict_types=1);

/**
 * Tests where the two `uamswp-embedded-forms` blocks land when a whole page is
 * parsed by the real page builder parsers: a block in page content becomes a page
 * builder set in its place (#731).
 *
 * @command  php vendor/bin/pest tests/Integration/EmbeddedFormPlacementTest.php
 */

use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Output\NullOutput;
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
