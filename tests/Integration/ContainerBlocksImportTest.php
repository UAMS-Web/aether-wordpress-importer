<?php

declare(strict_types=1);

/**
 * Tests that a page's blocks inside a Group, Columns, Details, Media & Text or Cover
 * block import as they do outside one, in order and once, and that a picture left out
 * of the page is named in the run's summary (#1405).
 *
 * @command  php vendor/bin/pest tests/Integration/ContainerBlocksImportTest.php
 */

use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Output\NullOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\PageBuilder\ContainerBlocks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\PageBuilder\NonAcfBlockParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\WpDetailsBlockProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\VideoIframes;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\FakeAssetImporter;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

uses(StatamicTestCase::class);

covers(ContainerBlocks::class, ContentProcessor::class, NonAcfBlockParser::class, VideoIframes::class, WpDetailsBlockProcessor::class);

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearEntryData();
    ProcessingContext::clearWordPressPageLink();
});

/**
 * Imports a page that ends with a section, and describes what its sets hold, in order.
 *
 * @param  string  $html  The page's content ahead of the section
 * @param  ?FakeAssetImporter  $assets  Imports the pictures, or one that finds each of them
 * @return list<string> Each heading, paragraph and set, without the last section's
 */
function containerBlocksOutline(string $html, ?FakeAssetImporter $assets = null): array
{
    $xml = new XmlParser;
    $xml->parse(MigrationApiFixtures::wxr([]));
    Http::fake(['*' => Http::response('', 404)]);
    $end = '<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"End"}} --><!-- wp:paragraph --><p>End</p><!-- /wp:paragraph --><!-- /wp:acf/uams-section -->';
    $sets = (new ContentProcessor)->process(
        $html.$end,
        'default',
        $assets ?? new FakeAssetImporter(imported: 'health/pic.png', baseBlogUrl: 'https://example.test'),
        new NullOutput,
        $xml,
        'Our Page',
        '7',
        'https://example.test/our-page/',
        collectionHandle: 'pages',
        pageSlug: 'our-page'
    )['page_builder'];

    expect(array_pop($sets))->toMatchArray(['type' => 'uamsweb_block_content', 'block_heading' => 'End']);

    $lines = [];

    foreach ($sets as $set) {
        $heading = data_get($set, 'block_heading');

        if (is_string($heading) && $heading !== 'Our Page') {
            $lines[] = 'section '.$heading;
        }

        $body = data_get($set, 'body');

        foreach (is_array($body) ? $body : [] as $node) {
            $type = data_get($node, 'attrs.values.type');
            $texts = [];
            $content = data_get($node, 'content');

            if (is_array($content)) {
                array_walk_recursive($content, static function (mixed $value, int|string $key) use (&$texts): void {
                    if ($key === 'text' && is_string($value)) {
                        $texts[] = $value;
                    }
                });
            }

            $level = data_get($node, 'attrs.level');
            $name = is_string($type) ? $type : data_get($node, 'type');
            $alt = data_get($node, 'attrs.values.alt_override');
            $lines[] = trim((is_string($name) ? $name : '?').(is_int($level) ? $level : '').' '.(is_string($alt) ? $alt : implode(' ', $texts)));
        }
    }

    return $lines;
}

/**
 * An Image block as WordPress saves it, with its line breaks.
 *
 * @param  string  $alt  The picture's alternative text
 * @param  string  $caption  The caption's element
 * @return string The block
 */
function containerBlocksImage(string $alt, string $caption = ''): string
{
    return "<!-- wp:image {\"id\":5} -->\n<figure class=\"wp-block-image\"><img src=\"https://example.test/wp-content/uploads/2024/07/{$alt}.png\" alt=\"{$alt}\" class=\"wp-image-5\"/>{$caption}</figure>\n<!-- /wp:image -->";
}

/**
 * A Paragraph block.
 *
 * @param  string  $text  The text
 * @return string The block
 */
function containerBlocksParagraph(string $text): string
{
    return "<!-- wp:paragraph -->\n<p>{$text}</p>\n<!-- /wp:paragraph -->";
}

/**
 * Two pictures whose addresses differ only after the first 100 characters.
 *
 * @return string The `<img>` tags
 */
function containerBlocksLostPictures(): string
{
    $folder = 'https://example.test/'.str_repeat('long-folder-name/', 8);

    return "<img src=\"{$folder}one.png\" alt=\"\"/><img src=\"{$folder}two.png\" alt=\"\"/>";
}

dataset('held blocks', [
    'a picture' => [fn (): string => containerBlocksImage('Logo'), ['image Logo']],
    'a table' => ["<!-- wp:table -->\n<figure class=\"wp-block-table\"><table><tbody><tr><td>Cell</td></tr></tbody></table></figure>\n<!-- /wp:table -->", ['table']],
    'a video' => ["<!-- wp:embed {\"url\":\"https://www.youtube.com/watch?v=abcdefghijk\",\"type\":\"video\",\"providerNameSlug\":\"youtube\"} -->\n<figure class=\"wp-block-embed is-type-video is-provider-youtube\"><div class=\"wp-block-embed__wrapper\">\nhttps://www.youtube.com/watch?v=abcdefghijk\n</div></figure>\n<!-- /wp:embed -->", ['youtube']],
    'a quote' => ["<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\"><p>Said</p><cite>Who</cite></blockquote>\n<!-- /wp:quote -->", ['pull_quote']],
    'text' => [fn (): string => containerBlocksParagraph('Text'), ['paragraph Text']],
]);

dataset('containers', [
    'none' => ['%s'],
    'a group' => ["<!-- wp:group {\"layout\":{\"type\":\"flex\"}} -->\n<div class=\"wp-block-group alignwide\" id=\"here\">%s</div>\n<!-- /wp:group -->"],
    'a group that is a section' => ["<!-- wp:group {\"tagName\":\"section\"} -->\n<section class=\"wp-block-group\"><div class=\"wp-block-group__inner-container\">%s</div></section>\n<!-- /wp:group -->"],
    'columns' => ["<!-- wp:columns -->\n<div class=\"wp-block-columns\"><!-- wp:column -->\n<div class=\"wp-block-column\">%s</div>\n<!-- /wp:column --></div>\n<!-- /wp:columns -->"],
    'details' => ["<!-- wp:details -->\n<details class=\"wp-block-details\">%s</details>\n<!-- /wp:details -->"],
    'the text of media and text' => ["<!-- wp:media-text -->\n<div class=\"wp-block-media-text\"><div class=\"wp-block-media-text__content\">%s</div></div>\n<!-- /wp:media-text -->"],
    'a cover' => ["<!-- wp:cover -->\n<div class=\"wp-block-cover\"><div class=\"wp-block-cover__inner-container\">%s</div></div>\n<!-- /wp:cover -->"],
    'a group in columns in a group' => ["<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:columns -->\n<div class=\"wp-block-columns\"><!-- wp:column -->\n<div class=\"wp-block-column\"><!-- wp:group -->\n<div class=\"wp-block-group\">%s</div>\n<!-- /wp:group --></div>\n<!-- /wp:column --></div>\n<!-- /wp:columns --></div>\n<!-- /wp:group -->"],
]);

it('imports a block inside a container as it does outside one, in place and once', function (string $container, string|Closure $block, array $expected): void {
    $block = $block instanceof Closure ? $block() : $block;
    assert(is_string($block));
    $html = containerBlocksParagraph('Before').sprintf($container, containerBlocksParagraph('First').$block.containerBlocksParagraph('Last')).containerBlocksParagraph('After');

    expect(containerBlocksOutline($html))->toBe(['paragraph Before', 'paragraph First', ...$expected, 'paragraph Last', 'paragraph After'])
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
})->with('containers')->with('held blocks');

it('downloads a picture in a group once', function (): void {
    $assets = new FakeAssetImporter(imported: 'health/pic.png', baseBlogUrl: 'https://example.test');
    containerBlocksOutline('<!-- wp:group --><div class="wp-block-group">'.containerBlocksImage('Logo').'</div><!-- /wp:group -->', $assets);

    expect($assets->importedImages)->toHaveCount(1);
});

it('prints the caption of a picture once', function (): void {
    expect(containerBlocksOutline(containerBlocksImage('Logo', '<figcaption>Caption</figcaption>').containerBlocksParagraph('After')))
        ->toBe(['image Logo', 'paragraph After']);
});

it('imports the picture a container has of its own, ahead of its text', function (string $html): void {
    expect(containerBlocksOutline($html))->toBe(['image Own', 'paragraph Text']);
})->with([
    'media and text' => fn (): string => '<!-- wp:media-text {"mediaId":5} --><div class="wp-block-media-text"><figure class="wp-block-media-text__media"><img src="https://example.test/wp-content/uploads/2024/07/own.png" alt="Own" class="wp-image-5"/></figure><div class="wp-block-media-text__content">'.containerBlocksParagraph('Text').'</div></div><!-- /wp:media-text -->',
    'a cover' => fn (): string => '<!-- wp:cover {"id":5} --><div class="wp-block-cover"><img src="https://example.test/wp-content/uploads/2024/07/own.png" alt="Own" class="wp-block-cover__image-background wp-image-5"/><div class="wp-block-cover__inner-container">'.containerBlocksParagraph('Text').'</div></div><!-- /wp:cover -->',
]);

it('imports the picture a cover shows as its background', function (string $cover, array $images, array $files): void {
    $assets = new FakeAssetImporter(imported: 'health/pic.png', importedFile: 'health/pic.png', baseBlogUrl: 'https://example.test');

    expect(containerBlocksOutline('<!-- wp:cover -->'.sprintf($cover, 'https://example.test/wp-content/uploads/2024/07/own.png', containerBlocksParagraph('Text')).'<!-- /wp:cover -->', $assets))
        ->toBe(['image Own', 'paragraph Text'])
        ->and(array_column($assets->importedImages, 0))->toBe($images)
        ->and(array_column($assets->importedFiles, 0))->toBe($files);
})->with([
    'fixed' => ['<div class="wp-block-cover"><div role="img" aria-label="Own" class="wp-block-cover__image-background wp-image-5 has-parallax" style="background-position:50%% 50%%;background-image:url(%s)"></div><div class="wp-block-cover__inner-container">%s</div></div>', ['5'], []],
    'of an older block' => ['<div class="wp-block-cover has-background-dim" aria-label="Own" style="background-image: url(%s)"><div class="wp-block-cover__inner-container">%s</div></div>', [], ['https://example.test/wp-content/uploads/2024/07/own.png']],
]);

it('names a video file it leaves out once, with the page', function (string $video): void {
    $warning = ['page_link' => 'https://example.test/our-page/', 'video_address' => 'https://example.test/a.mp4', 'reason' => 'A video file is not imported.'];
    containerBlocksOutline('<!-- <video src="https://example.test/b.mp4"></video> --><!-- wp:cover --><div class="wp-block-cover">'.$video.$video.'<div class="wp-block-cover__inner-container">'.containerBlocksParagraph('Text').'</div></div><!-- /wp:cover -->');

    expect(array_values(ImportWarningManager::getWarnings('content', 'videos_not_imported')))->toBe([$warning]);
})->with([
    'by its address' => ['<video class="wp-block-cover__video-background" autoplay src="https://example.test/a.mp4"></video>'],
    'by a source' => ['<video><source type="video/mp4" src="https://example.test/a.mp4"></video>'],
]);

it('keeps the text of a media and text block that holds a video file', function (): void {
    $html = '<!-- wp:media-text --><div class="wp-block-media-text"><figure class="wp-block-media-text__media"><video src="https://example.test/a.mp4"></video></figure><div class="wp-block-media-text__content">'.containerBlocksParagraph('Text').'</div></div><!-- /wp:media-text -->';

    expect(containerBlocksOutline($html))->toContain('paragraph Text')->not->toContain('image');
});

it('keeps a section inside a group, and the blocks around it', function (): void {
    $section = '<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"Contact"}} --><!-- wp:group --><div class="wp-block-group">'.containerBlocksImage('Inside').containerBlocksParagraph('Call').'</div><!-- /wp:group --><!-- /wp:acf/uams-section -->';
    $html = '<!-- wp:group --><div class="wp-block-group">'.containerBlocksImage('Ahead').$section.containerBlocksImage('Behind').'</div><!-- /wp:group -->';

    expect(containerBlocksOutline($html))->toBe(['image Ahead', 'section Contact', 'image Inside', 'paragraph Call', 'image Behind']);
});

it('makes the summary of a Details block a heading below the one before it', function (string $before, string $heading): void {
    $details = '<!-- wp:details --><details class="wp-block-details"><summary>More <em>facts</em></summary>'.containerBlocksImage('Logo').'</details><!-- /wp:details -->';

    // A second block after the first takes the same level
    $outline = containerBlocksOutline($before.$details.$details);

    expect(array_slice($outline, -4))->toBe([$heading, 'image Logo', $heading, 'image Logo']);
})->with([
    // The page builder moves every heading one level down
    'no heading' => ['', 'heading3 More  facts'],
    'a level 3 heading' => ['<!-- wp:heading {"level":3} --><h3>Title</h3><!-- /wp:heading -->', 'heading5 More  facts'],
]);

it('makes the summary in a container a heading below the last one on the page', function (string $html, array $expected): void {
    expect(containerBlocksOutline($html))->toBe($expected);
})->with(function (): array {
    $heading = '<!-- wp:heading {"level":3} --><h3>Title</h3><!-- /wp:heading -->';
    $details = '<!-- wp:details --><details class="wp-block-details"><summary>More</summary>%s</details><!-- /wp:details -->';
    $group = '<!-- wp:group --><div class="wp-block-group">%s</div><!-- /wp:group -->';
    $plain = sprintf($details, '<p>Text</p>');

    return [
        'the heading before the group' => [$heading.sprintf($group, $plain), ['heading4 Title', 'heading5 More', 'paragraph Text']],
        'the heading in a group before it' => [sprintf($group, $heading.'<p>Text</p>').$plain, ['heading4 Title', 'paragraph Text', 'heading5 More', 'paragraph Text']],
        'a block in another one' => [$heading.sprintf($details, $plain), ['heading4 Title', 'heading5 More', 'heading6 More', 'paragraph Text']],
        'a block after one with a heading' => [$heading.sprintf($details, '<h5>Inside</h5>').$plain, ['heading4 Title', 'heading5 More', 'heading6 Inside', 'heading5 More', 'paragraph Text']],
    ];
});

it('replaces each container with what it holds, and leaves the rest as it is', function (string $html, string $unwrapped): void {
    $document = new DOMDocument;
    $document->loadXML("<body>{$html}</body>");
    $body = $document->documentElement;
    assert($body instanceof DOMElement);

    ContainerBlocks::unwrap($body);

    expect($document->saveXML($body))->toBe("<body>{$unwrapped}</body>");
})->with([
    'a summary after a level 6 heading' => [
        '<h6>Title</h6><details class="wp-block-details"><summary>More</summary><p>Text</p></details>',
        '<h6>Title</h6><h6>More</h6><p>Text</p>',
    ],
    'a summary after a line break' => [
        "<h3>Title</h3><details class=\"wp-block-details\">\n<summary>More</summary><p>Text</p></details>",
        '<h3>Title</h3><h4>More</h4><p>Text</p>',
    ],
    'an ACF block, and a group after it' => [
        "<!-- wp:acf/uams-section {\"a\":1} -->\n<div class=\"wp-block-group\"><p>A</p></div><!-- /wp:acf/other --><div class=\"wp-block-group\"><p>B</p></div><!-- /wp:acf/uams-section -->\n<div class=\"wp-block-group\"><p>C</p></div>",
        "<!-- wp:acf/uams-section {\"a\":1} -->\n<div class=\"wp-block-group\"><p>A</p></div><!-- /wp:acf/other --><div class=\"wp-block-group\"><p>B</p></div><!-- /wp:acf/uams-section --><p>C</p>",
    ],
    'an ACF block that is never closed' => [
        '<!-- wp:acf/uams-section --><div class="wp-block-group"><p>A</p></div>',
        '<!-- wp:acf/uams-section --><p>A</p>',
    ],
    'an ACF block without content' => [
        '<!-- wp:acf/uams-map {"a":1} /--><div class="wp-block-group"><p>A</p></div>',
        '<!-- wp:acf/uams-map {"a":1} /--><p>A</p>',
    ],
    'a picture of a cover' => [
        '<div class="wp-block-cover"><img src="a.png" class="wp-block-cover__image-background"/></div>',
        '<!-- wp:image {} --><figure><img src="a.png" class="wp-block-cover__image-background"/></figure><!-- /wp:image -->',
    ],
    'a video file beside text' => [
        '<div class="wp-block-media-text"><figure class="wp-block-media-text__media"><video src="a.mp4"/></figure></div>',
        '<figure class="wp-block-media-text__media"><video src="a.mp4"/></figure>',
    ],
]);

it('names a video file without an address or a known page', function (): void {
    VideoIframes::report('<video></video><video controls>', []);

    expect(array_values(ImportWarningManager::getWarnings('content', 'videos_not_imported')))
        ->toBe([['page_link' => '', 'video_address' => '', 'reason' => 'A video file is not imported.']]);
});

it('names a picture it leaves out, with the page', function (string $html): void {
    containerBlocksOutline($html, new FakeAssetImporter(baseBlogUrl: 'https://example.test'));

    $warnings = array_values(ImportWarningManager::getWarnings('content', 'images_not_imported'));

    expect($warnings)->toHaveCount(1)
        ->and($warnings[0] ?? null)->toMatchArray(['page_link' => 'https://example.test/our-page/', 'reason' => 'An image in the content did not import.'])
        ->and(data_get($warnings, '0.content_snippet'))->toContain('lost.png');
})->with([
    'a picture in text' => ['<p>Text <img title="a > b" src="https://example.test/lost.png" alt=""/></p>'],
    'a picture in a group that cannot be fetched' => ['<!-- wp:group --><div class="wp-block-group"><!-- wp:image {"id":5} --><figure class="wp-block-image"><img src="https://example.test/lost.png" alt=""/></figure><!-- /wp:image --></div><!-- /wp:group -->'],
]);

it('names each picture it leaves out by its whole address', function (string $html): void {
    containerBlocksOutline($html, new FakeAssetImporter(baseBlogUrl: 'https://example.test'));

    $path = str_repeat('long-folder-name/', 8);
    $snippets = array_column(ImportWarningManager::getWarnings('content', 'images_not_imported'), 'content_snippet');

    expect($snippets)->toHaveCount(2)
        ->and($snippets[0])->toContain($path.'one.png')->not->toContain('two.png')
        ->and($snippets[1])->toContain($path.'two.png');
})->with([
    'pictures in text' => fn (): string => '<p>'.containerBlocksLostPictures().'</p>',
    'a gallery in a section' => fn (): string => '<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"Photos"}} --><!-- wp:gallery --><figure class="wp-block-gallery">'.containerBlocksLostPictures().'</figure><!-- /wp:gallery --><!-- /wp:acf/uams-section -->',
]);

it('shortens a picture that is written into the page', function (): void {
    containerBlocksOutline('<p><img alt="" src="data:image/png;base64,'.str_repeat('A', 400).'"/></p>');

    $warnings = array_values(ImportWarningManager::getWarnings('content', 'images_not_imported'));

    expect($warnings)->toHaveCount(1)
        ->and(data_get($warnings, '0.content_snippet'))->toHaveLength(103);
});

it('does not name a picture that is only in a comment', function (): void {
    containerBlocksOutline('<!-- old: <img src="https://example.test/lost.png"> --><p>Text</p>');

    expect(ImportWarningManager::getAllWarnings())->toBe([]);
});
