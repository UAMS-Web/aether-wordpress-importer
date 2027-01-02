<?php

declare(strict_types=1);

/**
 * Tests that the link around a picture is stored on its image set, and that a link
 * the site cannot hold or print is named in the run's summary (#1406).
 *
 * @command  php vendor/bin/pest tests/Integration/PictureLinkImportTest.php
 */

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Statamic\Facades\Fieldset;
use Symfony\Component\Console\Output\NullOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\ImageProcessor\LinkExtractor;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\FakeAssetImporter;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

uses(StatamicTestCase::class);

covers(LinkExtractor::class);

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
    pictureLinkFields(['image', 'align', 'link_url', 'link_target', 'link_description']);
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearEntryData();
    ProcessingContext::clearWordPressPageLink();
    File::deleteDirectory(storage_path('picture-link-fieldsets'));
});

/**
 * Gives the site's image set the fields named.
 *
 * @param  list<string>  $handles  The handles of the fields
 */
function pictureLinkFields(array $handles): void
{
    $directory = storage_path('picture-link-fieldsets/'.count($handles));
    $fields = array_map(static fn (string $handle): string => "  -\n    handle: {$handle}\n    field:\n      type: text\n", $handles);
    File::ensureDirectoryExists($directory);
    File::put($directory.'/uamsweb_set_image.yaml', "title: Image\nfields:\n".implode('', $fields));
    Fieldset::addNamespace('aether-page-builder', $directory);
}

/**
 * Imports a page and gives the values of its image sets, without those every picture has.
 *
 * @param  string  $html  The page's content
 * @return list<array<array-key, mixed>> The values of each image set
 */
function pictureLinkValues(string $html): array
{
    $xml = new XmlParser;
    $xml->parse(MigrationApiFixtures::wxr([]));
    Http::fake(['*' => Http::response('', 404)]);
    // Content outside a section is read as page rows only on a page that has a section
    $end = pictureLinkSection('<p>End</p>');
    $builder = (new ContentProcessor)->process(
        $html.$end,
        'default',
        new FakeAssetImporter(imported: 'health/2024-07-logo.png', baseBlogUrl: 'https://example.test'),
        new NullOutput,
        $xml,
        'Our Page',
        '7',
        'https://example.test/our-page/',
        collectionHandle: 'pages',
        pageSlug: 'our-page'
    )['page_builder'];
    $sets = [];
    $collect = static function (mixed $value) use (&$collect, &$sets): void {
        if (! is_array($value)) {
            return;
        }

        if (($value['type'] ?? null) === 'image') {
            $sets[] = array_diff_key($value, array_flip(['type', 'image', 'align', 'alt_override']));
        }

        array_map($collect, $value);
    };
    $collect($builder);

    return $sets;
}

/**
 * An `<img>` inside a link.
 *
 * @param  string  $href  The address of the link
 * @param  string  $alt  The picture's alternative text
 * @param  string  $link  More attributes of the link
 * @param  string  $image  More attributes of the picture
 * @return string The HTML
 */
function pictureLink(string $href, string $alt = 'Logo', string $link = '', string $image = ''): string
{
    return "<a href=\"{$href}\"{$link}><img src=\"https://example.test/wp-content/uploads/2024/07/logo-300x200.png\" alt=\"{$alt}\" class=\"wp-image-5\"{$image}/></a>";
}

/**
 * An Image block.
 *
 * @param  string  $content  What its figure holds
 * @return string The block
 */
function pictureLinkBlock(string $content): string
{
    return "<!-- wp:image {\"id\":5} -->\n<figure class=\"wp-block-image\">{$content}</figure>\n<!-- /wp:image -->";
}

/**
 * A section around content.
 *
 * @param  string  $content  The content
 * @return string The block
 */
function pictureLinkSection(string $content): string
{
    return '<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"S"}} -->'.$content.'<!-- /wp:acf/uams-section -->';
}

it('stores the link of a picture, wherever it stands', function (string $html): void {
    expect(pictureLinkValues($html))->toBe([['link_url' => 'https://pods.example/show?a=1&b=2']])
        ->and(ImportWarningManager::getWarnings('content', 'picture_links_not_kept'))->toBe([])
        ->and(ImportWarningManager::getWarnings('content', 'picture_links_without_name'))->toBe([]);
})->with(function (): array {
    $link = pictureLink('https://pods.example/show?a=1&amp;b=2');

    return [
        'an Image block' => [pictureLinkBlock($link)],
        'an Image block in a Group' => ['<!-- wp:group --><div class="wp-block-group">'.pictureLinkBlock($link).'</div><!-- /wp:group -->'],
        'an Image block in a section' => [pictureLinkSection(pictureLinkBlock($link))],
        'a paragraph in a section' => [pictureLinkSection('<p>Before '.$link.' after</p>')],
        'a link by itself in a section' => [pictureLinkSection($link)],
        'a link around an inline element' => [pictureLinkSection(str_replace(['<img', '/></a>'], ['<span><img', '/></span></a>'], $link))],
        'a figure inside the link' => [pictureLinkSection(str_replace(['<img', '/></a>'], ['<figure><img', '/></figure></a>'], $link))],
        'a table of photos' => [pictureLinkSection('<table><tr><td>'.$link.'</td></tr></table>')],
        'a caption shortcode' => [pictureLinkSection('[caption id="attachment_5" align="aligncenter" width="300"]'.$link.'[/caption]')],
    ];
});

it('keeps each link with its own picture, and no link in the text around it', function (): void {
    $html = '<p>'.pictureLink('https://one.example/').' and '.pictureLink('https://two.example/').' and <img src="https://example.test/wp-content/uploads/2024/07/plain.png" alt="Plain" class="wp-image-6"/></p>';

    expect(pictureLinkValues(pictureLinkSection($html)))->toBe([['link_url' => 'https://one.example/'], ['link_url' => 'https://two.example/'], []]);
});

it('opens the link in a new window when WordPress does', function (string $html): void {
    expect(pictureLinkValues($html))->toBe([['link_url' => 'https://pods.example/', 'link_target' => true]]);
})->with([
    'an Image block' => [fn (): string => pictureLinkBlock(pictureLink('https://pods.example/', link: ' target="_blank"'))],
    'text' => [fn (): string => pictureLinkSection('<p>'.pictureLink('https://pods.example/', link: ' target="_BLANK"').'</p>')],
]);

it('stores no link for a picture that only opens itself', function (string $href, string $attributes): void {
    expect(pictureLinkValues(pictureLinkBlock(pictureLink($href, link: $attributes))))->toBe([[]])
        ->and(ImportWarningManager::getWarnings('content', 'picture_links_not_kept'))->toBe([]);
})->with([
    'the full size' => ['https://example.test/wp-content/uploads/2024/07/logo.png', ''],
    'another size' => ['https://example.test/wp-content/uploads/2024/07/Logo-1024x683.PNG?ver=2', ''],
    'the imported file' => ['statamic://asset::files::health/2024-07-logo.png', ''],
    'its own page' => ['https://example.test/our-page/logo/', ' rel="attachment wp-att-5"'],
    'no address' => [' ', ''],
]);

it('keeps a link to another file', function (string $href): void {
    expect(pictureLinkValues(pictureLinkBlock(pictureLink($href))))->toBe([['link_url' => $href]]);
})->with(['https://other.example/map.png', 'https://other.example/logo']);

it('stores an entry a link in text was converted to as a Link field holds it', function (): void {
    expect(pictureLinkValues(pictureLinkSection('<p>'.pictureLink('statamic://entry::abc').'</p>')))->toBe([['link_url' => 'entry::abc']]);
});

it('links to the entry when the field cannot hold the fragment, and says so', function (): void {
    expect(pictureLinkValues(pictureLinkSection('<p>'.pictureLink('statamic://entry::abc#hours').'</p>')))->toBe([['link_url' => 'entry::abc']])
        ->and(ImportWarningManager::getWarnings('content', 'picture_links_not_kept'))->toHaveCount(1);
});

it('names a link the image set of the site has no field for', function (): void {
    pictureLinkFields(['image', 'align']);

    expect(pictureLinkValues(pictureLinkBlock(pictureLink('https://pods.example/')).pictureLinkBlock(pictureLink('https://pods.example/'))))->toBe([[], []])
        ->and(ImportWarningManager::getWarnings('content', 'picture_links_not_kept'))->toBe([[
            'page_link' => 'https://example.test/our-page/',
            'url' => 'https://pods.example/',
            'consequence' => 'the image set of the site has no link field, so the picture is imported without its link',
        ]]);
});

it('takes the name of the link from WordPress when the picture has no alternative text', function (string $link, string $image, string $name): void {
    expect(pictureLinkValues(pictureLinkBlock(pictureLink('https://pods.example/', '', $link, $image))))->toBe([['link_url' => 'https://pods.example/', 'link_description' => $name]])
        ->and(ImportWarningManager::getWarnings('content', 'picture_links_without_name'))->toBe([]);
})->with([
    'the label of the link' => [' aria-label=" Listen " title="Link title"', ' title="Picture title"', 'Listen'],
    'the title of the picture' => [' title="Link title"', ' title="Picture title"', 'Picture title'],
    'the title of the link' => [' title="Link title"', '', 'Link title'],
]);

it('keeps a link that nothing names, and reports it', function (): void {
    expect(pictureLinkValues(pictureLinkBlock(pictureLink('https://pods.example/', ''))))->toBe([['link_url' => 'https://pods.example/']])
        ->and(ImportWarningManager::getWarnings('content', 'picture_links_without_name'))->toHaveCount(1)
        ->and(data_get(ImportWarningManager::getWarnings('content', 'picture_links_without_name'), '0.url'))->toBe('https://pods.example/');
});
