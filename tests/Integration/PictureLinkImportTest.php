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
    expect(pictureLinkValues(pictureLinkSection('<p>'.pictureLink('statamic://entry::abc').'</p>')))->toBe([['link_url' => 'entry::abc']])
        ->and(ImportWarningManager::getWarnings('content', 'picture_links_not_kept'))->toBe([]);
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
    'the title of the link when the label is blank' => [' aria-label=" " title="Link title"', '', 'Link title'],
]);

it('keeps a link that nothing names, and reports it', function (): void {
    expect(pictureLinkValues(pictureLinkBlock(pictureLink('https://pods.example/', ''))))->toBe([['link_url' => 'https://pods.example/']])
        ->and(ImportWarningManager::getWarnings('content', 'picture_links_without_name'))->toHaveCount(1)
        ->and(data_get(ImportWarningManager::getWarnings('content', 'picture_links_without_name'), '0.url'))->toBe('https://pods.example/');
});

/**
 * Reads the link around an image, as the step between the image's import and its set does.
 *
 * @param  string  $html  The image, in its link
 * @param  array<string, mixed>  $context  What the earlier steps found
 * @return array<int|string, mixed> The context after the step, without the image
 */
function pictureLinkContext(string $html, array $context): array
{
    $document = new DOMDocument;
    $document->loadHTML('<!DOCTYPE html>'.$html, LIBXML_NOERROR);
    $image = $document->getElementsByTagName('img')->item(0);
    Http::fake(['*' => Http::response('', 404)]);
    $read = (new LinkExtractor)->process(
        [...$context, 'img' => $image],
        'default',
        new FakeAssetImporter(baseBlogUrl: 'https://example.test'),
        new NullOutput
    );
    unset($read['img']);

    return $read;
}

it('leaves the context as it is without an imported image', function (array $context): void {
    expect((new LinkExtractor)->process($context, 'default', new FakeAssetImporter, new NullOutput))->toBe($context);
})->with([
    'no image element' => [['imagePath' => 'health/logo.png']],
    'nothing' => [[]],
]);

it('leaves the context as it is when the image was not imported', function (): void {
    expect(pictureLinkContext('<a href="https://pods.example/"><img src="a.png" title="T"></a>', []))->toBe([]);
});

it('takes the name from a title only when neither the picture nor its asset has alternative text', function (array $context, array $link): void {
    /** @var array<string, string> $context */
    expect(pictureLinkContext('<a href="https://pods.example/"><img src="a.png" title="T"></a>', ['imagePath' => 'health/a.png', ...$context])['link'] ?? null)
        ->toBe(['link_url' => 'https://pods.example/', ...$link]);
})->with([
    'neither known' => [[], ['link_description' => 'T']],
    'both empty' => [['imgAlt' => '', 'attachmentAlt' => ''], ['link_description' => 'T']],
    'the picture has one' => [['imgAlt' => 'Logo', 'attachmentAlt' => ''], []],
    'the asset has one' => [['imgAlt' => '', 'attachmentAlt' => 'Logo'], []],
]);

it('tells the own file of a picture by either of its names', function (string $href, string $source, string $imported, bool $kept): void {
    $read = pictureLinkContext("<a href=\"{$href}\"><img src=\"{$source}\" title=\"T\"></a>", ['imagePath' => $imported]);

    expect(isset($read['link']))->toBe($kept);
})->with([
    'the name in the text' => ['https://example.test/2024/07/logo.png', 'https://example.test/2024/07/logo-300x200.png?v=1', 'health/renamed.png', false],
    'the name of the import' => ['https://example.test/2024/07/logo.png', 'https://cdn.example/x.png', 'health/2024-07-logo.png', false],
    'a name the import writes differently' => ['https://example.test/2024/07/My%20Logo.png', 'https://cdn.example/x.png', 'health/2024-07-my-logo.png', false],
    'neither name' => ['https://other.example/map.png', 'https://cdn.example/x.png', 'health/2024-07-logo.png', true],
    'a name that is only the same number' => ['https://other.example/010.png', 'https://cdn.example/x.png', 'health/10.png', true],
]);

it('stores a file a link in text was converted to as a Link field holds it', function (string $href, string $value, int $warnings): void {
    $read = pictureLinkContext("<a href=\"{$href}\"><img src=\"a.png\" alt=\"Map\"></a>", ['imagePath' => 'health/a.png', 'imgAlt' => 'Map']);

    expect($read['link'] ?? null)->toBe(['link_url' => $value])
        ->and(ImportWarningManager::getWarnings('content', 'picture_links_not_kept'))->toHaveCount($warnings);
})->with([
    'the file alone' => ['statamic://asset::files::health/map.pdf', 'asset::files::health/map.pdf', 0],
    'a fragment the field cannot hold' => ['statamic://asset::files::health/map.pdf#page=2', 'asset::files::health/map.pdf', 1],
    'the same for an encoded name' => ['statamic://asset::files::health/my%20map.pdf#page=2', 'asset::files::health/my map.pdf', 1],
]);

it('names a link without a page when none is being read', function (): void {
    ProcessingContext::clearWordPressPageLink();
    pictureLinkContext('<a href="https://pods.example/"><img src="a.png"></a>', ['imagePath' => 'health/a.png']);

    expect(data_get(ImportWarningManager::getWarnings('content', 'picture_links_without_name'), '0.page_link'))->toBe('');
});

it('names the link when the site has no image set at all', function (): void {
    Fieldset::addNamespace('aether-page-builder', storage_path('picture-link-fieldsets/none'));

    expect(pictureLinkContext('<a href="https://pods.example/"><img src="a.png"></a>', ['imagePath' => 'health/a.png']))->toBe(['imagePath' => 'health/a.png'])
        ->and(ImportWarningManager::getWarnings('content', 'picture_links_not_kept'))->toHaveCount(1);
});

it('reports a link that nothing names once, however many passes read the picture', function (): void {
    pictureLinkContext('<a href="https://pods.example/"><img src="a.png"></a>', ['imagePath' => 'health/a.png']);
    pictureLinkContext('<a href="https://pods.example/"><img src="a.png"></a>', ['imagePath' => 'health/a.png']);

    expect(ImportWarningManager::getWarnings('content', 'picture_links_without_name'))->toHaveCount(1);
});
