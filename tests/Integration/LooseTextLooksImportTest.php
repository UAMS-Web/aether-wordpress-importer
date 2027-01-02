<?php

declare(strict_types=1);

/**
 * Tests that text outside the page builder blocks of a page keeps its centered, lead
 * and alert looks and its `id`, and that other text is stored without them (#1407).
 *
 * @command  php vendor/bin/pest tests/Integration/LooseTextLooksImportTest.php
 */

use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Output\NullOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\PageBuilder\NonAcfBlockParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HeadingDemoter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\FakeAssetImporter;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

uses(StatamicTestCase::class);

covers(NonAcfBlockParser::class, HeadingDemoter::class);

beforeEach(function (): void {
    config()->set('statamic.bard_texstyle.attributes', [
        'heading' => ['clearboth' => [], 'centered' => [], 'id' => []],
        'paragraph' => ['centered' => [], 'lead' => [], 'alert' => [], 'id' => []],
        'ordered_list' => ['start' => [], 'reversed' => [], 'id' => []],
    ]);
    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearEntryData();
    ProcessingContext::clearWordPressPageLink();
});

/**
 * Imports a page that ends with a section, and returns the text ahead of it.
 *
 * @param  string  $html  The page's content ahead of the section
 * @return mixed The body of the page's first set
 */
function looseTextBody(string $html): mixed
{
    $xml = new XmlParser;
    $xml->parse(MigrationApiFixtures::wxr([]));
    Http::fake(['*' => Http::response('', 404)]);
    $end = '<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"End"}} --><!-- wp:paragraph --><p>End</p><!-- /wp:paragraph --><!-- /wp:acf/uams-section -->';
    $sets = (new ContentProcessor)->process(
        $html.$end,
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

    return data_get($sets, '0.body');
}

it('keeps the look of text outside the blocks of a page', function (string $html, string $type, array $attrs): void {
    $node = data_get(looseTextBody($html), 0);

    expect(data_get($node, 'type'))->toBe($type)
        ->and(data_get($node, 'attrs'))->toBe($attrs);
})->with([
    'a centered heading' => ['<!-- wp:heading {"textAlign":"center"} --><h2 class="wp-block-heading has-text-align-center">Our team</h2><!-- /wp:heading -->', 'heading', ['level' => 3, 'centered' => 'text-center']],
    'a heading with an id' => ['<!-- wp:heading --><h2 class="wp-block-heading" id="team">Our team</h2><!-- /wp:heading -->', 'heading', ['level' => 3, 'id' => 'team']],
    'a centered paragraph' => ['<!-- wp:paragraph {"align":"center"} --><p class="has-text-align-center">Our team</p><!-- /wp:paragraph -->', 'paragraph', ['centered' => 'text-center']],
    'a lead paragraph' => ['<!-- wp:paragraph {"className":"lead"} --><p class="lead">Our team</p><!-- /wp:paragraph -->', 'paragraph', ['lead' => 'lead']],
    'a red alert box' => ['<!-- wp:html --><div class="alert alert-danger">Call 911.</div><!-- /wp:html -->', 'paragraph', ['alert' => 'danger']],
    'a centered sixth-level heading, which becomes a bold paragraph' => ['<!-- wp:heading {"level":6} --><h6 class="wp-block-heading has-text-align-center" id="team">Our team</h6><!-- /wp:heading -->', 'paragraph', ['id' => 'team', 'centered' => 'text-center']],
]);

it('stores text without a look as it was', function (): void {
    $link = ['type' => 'link', 'attrs' => ['href' => 'https://example.com/']];

    expect(looseTextBody('<h2>Our team</h2><h6>Hours</h6><p>Read <a href="https://example.com/">more</a>.</p><hr>'))->toBe([
        ['type' => 'heading', 'attrs' => ['level' => 3], 'content' => [['type' => 'text', 'text' => 'Our team']]],
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hours', 'marks' => [['type' => 'bold']]]]],
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'Read '],
            ['type' => 'text', 'text' => 'more', 'marks' => [$link]],
            ['type' => 'text', 'text' => '.'],
        ]],
        ['type' => 'horizontalRule'],
    ]);
});
