<?php

declare(strict_types=1);

/**
 * Tests how a `uams-section` block inside a `wp:group` reaches the page builder
 * when a whole page is parsed by the real page builder parsers: the section
 * becomes its own set, and the group's content around it stays in order, with
 * no content set repeating the section's body (#736).
 *
 * @command  php vendor/bin/pest tests/Integration/GroupedSectionImportTest.php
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
    ProcessingContext::setEntryData(['title' => 'Our Page']);
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearEntryData();
});

/**
 * Parse a page's content into page builder sets, node by node, as ContentProcessor
 * does, and describe each set by its type, heading and body text.
 *
 * @param  string  $html  The page's content
 * @return list<string> One line per set: type, heading and body text
 */
function groupedSectionOutline(string $html): array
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
        $result = $parser->parseNode($node, $i, $nodes, $content, 'default', $assetImporter, $output, [], [], [], $unaddressed, 'grouped');
        $skip = $result['skipCount'];
        $i += is_int($skip) && $skip > 0 ? $skip : 1;
    }

    $parser->forceFinalization($content, 'default', $assetImporter, $output);

    // Describe each set by its type, heading and the text of its body
    return array_values(array_map(static function (array $set): string {
        $type = is_string($set['type'] ?? null) ? $set['type'] : '?';
        $heading = is_string($set['block_heading'] ?? null) ? $set['block_heading'] : '';
        preg_match_all('/"text":"([^"]*)"/', (string) json_encode($set['body'] ?? null), $texts);

        return trim($type.' '.$heading.' | '.implode(' ', $texts[1]));
    }, array_filter($content, is_array(...))));
}

it('imports a section inside a group as its own set only', function (): void {
    // The page from the ticket: a section in a group, then a section on its own
    $html = '<!-- wp:group --><div class="wp-block-group"><!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"Contact us"}} --><!-- wp:paragraph --><p>Call or write.</p><!-- /wp:paragraph --><!-- /wp:acf/uams-section --></div><!-- /wp:group -->'
        .'<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"Next"}} --><!-- wp:paragraph --><p>Next</p><!-- /wp:paragraph --><!-- /wp:acf/uams-section -->';

    expect(groupedSectionOutline($html))->toBe([
        'uamsweb_block_content Contact us | Call or write.',
        'uamsweb_block_content Next | Next',
    ]);
});

it('keeps the group\'s content before and after the section, in order', function (): void {
    $html = '<!-- wp:paragraph --><p>Lead</p><!-- /wp:paragraph -->'
        .'<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>Before</p><!-- /wp:paragraph -->'
        .'<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"Contact us"}} --><!-- wp:paragraph --><p>Call or write.</p><!-- /wp:paragraph --><!-- /wp:acf/uams-section -->'
        .'<!-- wp:paragraph --><p>After</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
        .'<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"Next"}} --><!-- wp:paragraph --><p>Next</p><!-- /wp:paragraph --><!-- /wp:acf/uams-section -->';

    expect(groupedSectionOutline($html))->toBe([
        'uamsweb_block_content Our Page | Lead Before',
        'uamsweb_block_content Contact us | Call or write.',
        'uamsweb_block_content Our Page | After',
        'uamsweb_block_content Next | Next',
    ]);
});

it('leaves a group with no section as one content set, as a control', function (): void {
    $html = '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>Call or write.</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
        .'<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"Next"}} --><!-- wp:paragraph --><p>Next</p><!-- /wp:paragraph --><!-- /wp:acf/uams-section -->';

    expect(groupedSectionOutline($html))->toBe([
        'uamsweb_block_content Our Page | Call or write.',
        'uamsweb_block_content Next | Next',
    ]);
});
