<?php

declare(strict_types=1);

/**
 * Tests that an item read from an export carries none of its hidden blocks, whichever way
 * it is read, so that nothing such a block holds is imported, and that the run's summary
 * names each one (#1432).
 *
 * @command  php vendor/bin/pest tests/Integration/HiddenBlocksImportTest.php
 */

use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Output\NullOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\GravityForms\FormIdExtractor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlStreamParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HiddenBlocks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\WpBlockBlockProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\FakeAssetImporter;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

uses(StatamicTestCase::class);

covers(HiddenBlocks::class, XmlParser::class, XmlStreamParser::class, XpathHelper::class);

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearEntryData();
    ProcessingContext::clearWordPressPageLink();
});

/**
 * Writes an export with one item.
 *
 * @param  string  $content  The item's content
 * @param  string  $type  The item's post type
 * @return string The path of the export
 */
function hiddenBlocksExport(string $content, string $type = 'page'): string
{
    return MigrationApiFixtures::wxr([$type => [MigrationApiFixtures::post($type, [
        'id' => 7,
        'title' => 'Our Page',
        'slug' => 'our-page',
        'link' => 'https://example.test/our-page/',
        'content' => $content,
    ])]]);
}

/**
 * An Image block as WordPress saves it.
 *
 * @param  int  $id  The picture's post id
 * @param  string  $metadata  The block's metadata, as JSON
 * @return string The block
 */
function hiddenBlocksImage(int $id, string $metadata = '{}'): string
{
    return "<!-- wp:image {\"id\":{$id},\"metadata\":{$metadata}} -->\n<figure class=\"wp-block-image\"><img src=\"https://example.test/wp-content/uploads/2024/07/{$id}.png\" alt=\"{$id}\" class=\"wp-image-{$id}\"/></figure>\n<!-- /wp:image -->";
}

it('reads an item without its hidden blocks, and names each once', function (Closure $read, string $type): void {
    $kept = "<!-- wp:paragraph -->\n<p>Salt &amp; pepper &lt;b&gt;</p>\n<!-- /wp:paragraph -->";
    $path = hiddenBlocksExport(
        '<!-- wp:paragraph {"metadata":{"blockVisibility":false}} --><p>Gone</p><!-- /wp:paragraph -->'."\n\n".$kept
        .'<!-- wp:heading {"metadata":{"blockVisibility":{"viewport":{"mobile":false}}}} --><h2>Wide</h2><!-- /wp:heading -->',
        $type
    );

    for ($reading = 1; $reading <= 2; $reading++) {
        $item = $read($path, $type);

        expect($item)->toBeInstanceOf(SimpleXMLElement::class);
        assert($item instanceof SimpleXMLElement);
        expect(XpathHelper::getStringValue($item, 'content:encoded'))
            ->toBe($kept.'<!-- wp:heading {"metadata":{"blockVisibility":{"viewport":{"mobile":false}}}} --><h2>Wide</h2><!-- /wp:heading -->');
    }

    expect(ImportWarningManager::getWarningsByCategory('content'))->toBe([
        'hidden_blocks_not_imported' => [[
            'page_link' => 'https://example.test/our-page/',
            'post_id' => '7',
            'block' => 'paragraph',
            'text' => 'Gone',
            'hidden_on' => 'mobile, tablet, desktop',
            'reason' => 'The block is hidden in WordPress.',
        ]],
        'blocks_hidden_on_some_screens' => [[
            'page_link' => 'https://example.test/our-page/',
            'post_id' => '7',
            'block' => 'heading',
            'text' => 'Wide',
            'hidden_on' => 'mobile',
            'reason' => 'WordPress hides the block on some screen sizes. It is imported, and shows on every size.',
        ]],
    ]);
})->with([
    'streamed' => [static fn (string $path, string $type): mixed => iterator_to_array((new XmlStreamParser($path))->streamItems($type), false)[0] ?? null],
    'loaded' => [static function (string $path, string $type): mixed {
        $parser = new XmlParser;
        $parser->parse($path);

        return $parser->getItems($type)[0] ?? null;
    }],
    'found by its post id' => [static fn (string $path, string $type): mixed => XpathHelper::findItemByPostId($path, '7', $type)],
])->with(['page', 'post', 'wp_block']);

it('names two blocks whose texts are equal only as numbers', function (): void {
    $block = '<!-- wp:paragraph {"metadata":{"blockVisibility":false}} --><p>%s</p><!-- /wp:paragraph -->';

    XpathHelper::findItemByPostId(hiddenBlocksExport(sprintf($block, '10').sprintf($block, '10.0')), '7', 'page');

    expect(array_column(ImportWarningManager::getWarnings('content', 'hidden_blocks_not_imported'), 'text'))->toBe(['10', '10.0']);
});

it('names no block of an item it only counts', function (): void {
    $path = hiddenBlocksExport('<!-- wp:spacer {"metadata":{"blockVisibility":false}} /-->');

    expect((new XmlStreamParser($path))->countItems('page'))->toBe(1)
        ->and(ImportWarningManager::hasWarnings())->toBeFalse();
});

it('imports no picture that only a hidden block holds', function (): void {
    $hidden = '{"blockVisibility":false}';
    $path = hiddenBlocksExport(
        hiddenBlocksImage(5)
        .'<!-- wp:group {"metadata":'.$hidden.'} --><div class="wp-block-group">'.hiddenBlocksImage(8).'</div><!-- /wp:group -->'
        .hiddenBlocksImage(9, $hidden)
        .hiddenBlocksImage(6)
    );
    Http::fake(['*' => Http::response('', 404)]);
    $xml = new XmlParser;
    $xml->parse($path);
    $assets = new FakeAssetImporter(imported: 'health/pic.png', baseBlogUrl: 'https://example.test');
    $page = $xml->getItems('page')[0];

    (new ContentProcessor)->process(
        XpathHelper::getStringValue($page, 'content:encoded'),
        'default',
        $assets,
        new NullOutput,
        $xml,
        'Our Page',
        '7',
        'https://example.test/our-page/',
        collectionHandle: 'pages',
        pageSlug: 'our-page'
    );

    expect(array_values(array_unique(array_column($assets->importedImages, 0))))->toBe(['5', '6']);
});

it('finds no form and no reusable block that only a hidden block holds', function (): void {
    $path = hiddenBlocksExport(
        '<!-- wp:gravityforms/form {"formId":"3"} /--><!-- wp:block {"ref":21} /-->'
        .'<!-- wp:gravityforms/form {"formId":"4","metadata":{"blockVisibility":false}} /-->'
        .'<!-- wp:block {"ref":22,"metadata":{"blockVisibility":false}} /-->'
    );
    $xml = new XmlParser;
    $xml->parse($path);

    expect(array_map(strval(...), array_keys((new FormIdExtractor)->getFormIdsUsedWithPageSlugs($xml))))->toBe(['3'])
        ->and(WpBlockBlockProcessor::extractWpBlockPostIdsFromContent(XpathHelper::getStringValue($xml->getItems('page')[0], 'content:encoded')))->toBe(['21']);
});
