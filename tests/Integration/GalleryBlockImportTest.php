<?php

declare(strict_types=1);

/**
 * Tests that a Gallery block becomes a gallery set with its pictures in order, in both
 * forms WordPress saves it in, wherever the block stands (#1408).
 *
 * @command  php vendor/bin/pest tests/Integration/GalleryBlockImportTest.php
 */

use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\SameSitePolicy;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\TextProcessor;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

uses(StatamicTestCase::class);

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearEntryData();
    ProcessingContext::clearWordPressPageLink();
});

/**
 * An importer that stores each picture under its WordPress ID, and has no picture 9.
 *
 * @return AssetImporter The importer
 */
function galleryBlockImporter(): AssetImporter
{
    return new class('https://example.test') extends AssetImporter
    {
        /** {@inheritDoc} */
        #[Override]
        public function importImage(
            string $attachmentId,
            string $site,
            array $attachments,
            OutputInterface $output,
            SameSitePolicy $sameSitePolicy = SameSitePolicy::ALWAYS_IMPORT,
            ?string $pageUrl = null,
            string $container = 'images',
            bool $hasFallbackUrl = true
        ): ?string {
            return $attachmentId === '9' ? null : "health/{$attachmentId}.png";
        }

        /** {@inheritDoc} */
        #[Override]
        public function importFile(
            string $url,
            string $site,
            OutputInterface $output,
            string $container = 'files',
            SameSitePolicy $sameSitePolicy = SameSitePolicy::SKIP_DIFFERENT_SITE,
            ?string $pageUrl = null,
            ?string $title = null,
            ?array $additionalFileMetadata = null,
            ?string $attachmentPageUrl = null
        ): string {
            // A picture of the gallery is never read as a file
            expect($url)->toEndWith('.pdf');

            return 'health/'.basename($url);
        }
    };
}

/**
 * A Gallery block in one of its forms.
 *
 * @param  string  $form  `list`, `blocks`, or `plain` for the blocks without settings
 * @param  list<int>  $ids  The IDs of the pictures
 * @return string The block
 */
function galleryBlock(string $form, array $ids): string
{
    $pictures = array_map(static fn (int $id): string => $form === 'list'
        ? "<li class=\"blocks-gallery-item\"><figure><a href=\"https://example.test/{$id}.png\"><img src=\"https://example.test/{$id}.png\" alt=\"\" data-id=\"{$id}\" class=\"wp-image-{$id}\"/></a></figure></li>"
        : "<!-- wp:image {\"id\":{$id},\"linkDestination\":\"media\"} -->\n<figure class=\"wp-block-image size-large\"><a href=\"https://example.test/{$id}.png\"><img src=\"https://example.test/{$id}.png\" alt=\"\" class=\"wp-image-{$id}\"/></a></figure>\n<!-- /wp:image -->", $ids);

    return match ($form) {
        'list' => '<!-- wp:gallery {"ids":['.implode(',', $ids).'],"linkTo":"media"} -->'."\n".'<figure class="wp-block-gallery columns-2"><ul class="blocks-gallery-grid">'.implode('', $pictures)."</ul></figure>\n<!-- /wp:gallery -->",
        'blocks' => '<!-- wp:gallery {"linkTo":"media"} -->'."\n".'<figure class="wp-block-gallery has-nested-images columns-default">'.implode("\n\n", $pictures)."</figure>\n<!-- /wp:gallery -->",
        default => "<!-- wp:gallery -->\n".'<figure class="wp-block-gallery has-nested-images columns-default">'.implode("\n\n", $pictures)."</figure>\n<!-- /wp:gallery -->",
    };
}

/**
 * Imports content and gives what its rich text holds, in order: the pictures of each
 * gallery, and the type or text of everything else.
 *
 * @param  string  $html  The content
 * @param  string  $place  `page`, `group`, `section` or `post`
 * @return list<mixed> What the rich text holds
 */
function galleryBlockOutline(string $html, string $place): array
{
    $section = static fn (string $content): string => '<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"S"}} -->'.$content.'<!-- /wp:acf/uams-section -->';
    $importer = galleryBlockImporter();
    ProcessingContext::setWordPressPageLink('https://example.test/our-page/');

    if ($place === 'post') {
        $stored = TextProcessor::processForBard($html, 'default', $importer, new NullOutput);
    } else {
        $xml = new XmlParser;
        $xml->parse(MigrationApiFixtures::wxr([]));
        $stored = (new ContentProcessor)->process(
            match ($place) {
                'group' => '<!-- wp:group --><div class="wp-block-group">'.$html.'</div><!-- /wp:group -->',
                'section' => $section($html),
                default => $html,
            }.$section('<p>End</p>'),
            'default',
            $importer,
            new NullOutput,
            $xml,
            'Our Page',
            '7',
            'https://example.test/our-page/',
            collectionHandle: 'pages',
            pageSlug: 'our-page'
        )['page_builder'];
    }

    $outline = [];
    $read = static function (mixed $value) use (&$read, &$outline): void {
        if (! is_array($value)) {
            return;
        }

        if (($value['type'] ?? null) === 'gallery') {
            $outline[] = $value['images'] ?? null;
        } elseif (in_array($value['type'] ?? null, ['image', 'bulletList', 'horizontalRule'], true)) {
            $outline[] = $value['type'];
        } elseif (is_string($value['text'] ?? null)) {
            $outline[] = $value['text'];
        }

        array_map($read, $value);
    };
    $read($stored);

    return $outline;
}

it('stores the pictures of a Gallery block in a gallery, in order', function (string $place, string $form): void {
    $html = "<!-- wp:paragraph -->\n<p>Before</p>\n<!-- /wp:paragraph -->\n\n".galleryBlock($form, [5, 3, 7])."\n\n<!-- wp:paragraph -->\n<p>After</p>\n<!-- /wp:paragraph -->";

    expect(galleryBlockOutline($html, $place))->toBe(['Before', ['health/5.png', 'health/3.png', 'health/7.png'], 'After', ...($place === 'post' ? [] : ['End'])])
        ->and(ImportWarningManager::getWarnings('content', 'images_not_imported'))->toBe([]);
})->with(['page', 'group', 'section', 'post'])->with(['list', 'blocks', 'plain']);

it('names a picture of the gallery that did not import', function (string $place, string $form): void {
    expect(galleryBlockOutline(galleryBlock($form, [5, 9, 7]), $place))->toBe([['health/5.png', 'health/7.png'], ...($place === 'post' ? [] : ['End'])]);

    $warnings = ImportWarningManager::getWarnings('content', 'images_not_imported');

    expect($warnings)->toHaveCount(1)
        ->and(data_get($warnings, '0.page_link'))->toBe('https://example.test/our-page/')
        ->and(data_get($warnings, '0.content_snippet'))->toContain('https://example.test/9.png');
})->with(['page', 'group', 'section', 'post'])->with(['list', 'blocks']);

it('names a picture that only the settings of the block hold by its ID', function (): void {
    galleryBlockOutline(str_replace('"ids":[5,7]', '"ids":[5,7,9]', galleryBlock('list', [5, 7])), 'page');

    expect(data_get(ImportWarningManager::getWarnings('content', 'images_not_imported'), '0.content_snippet'))->toBe('<img class="wp-image-9">');
});

it('stores the one picture left of a gallery as a picture, and names the other', function (string $place, string $form): void {
    expect(galleryBlockOutline('<p>Before</p>'.galleryBlock($form, [5, 9]).'<p>After</p>', $place))->toBe(['Before', 'image', 'After', ...($place === 'post' ? [] : ['End'])])
        ->and(ImportWarningManager::getWarnings('content', 'images_not_imported'))->toHaveCount(1);
})->with(['page', 'group', 'section', 'post'])->with(['list', 'blocks']);

it('stores nothing for a gallery of which no picture is left, and names each', function (string $place, string $form): void {
    expect(galleryBlockOutline('<p>Before</p>'.galleryBlock($form, [9]).'<p>After</p>', $place))->toBe(['Before', 'After', ...($place === 'post' ? [] : ['End'])])
        ->and(ImportWarningManager::getWarnings('content', 'images_not_imported'))->toHaveCount(1);
})->with(['page', 'group', 'section', 'post'])->with(['list', 'blocks']);

it('reads a gallery ahead of a picture that stands on its own', function (string $place): void {
    $picture = '<!-- wp:image {"id":4} --><figure class="wp-block-image"><img src="https://example.test/4.png" alt="Map" class="wp-image-4"/></figure><!-- /wp:image -->';

    expect(galleryBlockOutline(galleryBlock('blocks', [5, 7]).$picture, $place))->toBe([['health/5.png', 'health/7.png'], 'image', ...($place === 'post' ? [] : ['End'])]);
})->with(['page', 'section', 'post']);

it('reads a gallery in a container once', function (string $place): void {
    $html = str_replace(['<figure class="wp-block-gallery', "</figure>\n<!-- /wp:gallery -->"], ['<div><figure class="wp-block-gallery', "</figure></div>\n<!-- /wp:gallery -->"], galleryBlock('list', [5, 9, 7]));

    expect(galleryBlockOutline($html.'<p>After</p>', $place))->toBe([['health/5.png', 'health/7.png'], 'After', 'End'])
        ->and(ImportWarningManager::getWarnings('content', 'images_not_imported'))->toHaveCount(1);
})->with(['page', 'section']);

it('reads on after a block that no element follows', function (): void {
    expect(galleryBlockOutline('<!-- wp:file {"id":5,"href":"https://example.test/5.pdf"} --><!-- /wp:file --><p>After</p>', 'section'))->toBe(['After', 'End']);
});
