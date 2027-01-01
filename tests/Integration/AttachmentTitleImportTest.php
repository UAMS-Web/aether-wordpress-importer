<?php

declare(strict_types=1);

/**
 * Tests that an image or file keeps the title and page address WordPress has for it, whichever
 * way it is imported and however often (#1362).
 *
 * A location imports its image as a featured image, page content imports it as an image, and a
 * link names a document by its address alone. A listener stands in for the site's own, which
 * gives a file without a title one read from the file, such as a stock photo number.
 *
 * Hosts are public IP literals, so the egress guard allows them without a DNS lookup and the
 * suite stays offline.
 *
 * @command  php vendor/bin/pest tests/Integration/AttachmentTitleImportTest.php
 */

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer as ConcreteAssetContainer;
use Statamic\Events\AssetReuploaded;
use Statamic\Events\AssetUploaded;
use Statamic\Facades\Asset as AssetFacade;
use Statamic\Facades\AssetContainer;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetDownloader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\FailedAssetCollector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\SameSitePolicy;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FileProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * The root of the disk behind the test's asset containers.
 */
function attachmentTitleDiskRoot(): string
{
    return \str_replace('\\', '/', \sys_get_temp_dir()).'/wordpress-importer-attachment-title-'.\getmypid();
}

beforeEach(function (): void {
    Sleep::fake();
    FailedAssetCollector::clearFailedUrls();
    File::deleteDirectory(attachmentTitleDiskRoot());

    foreach (['images', 'files'] as $handle) {
        File::ensureDirectoryExists(attachmentTitleDiskRoot().'/'.$handle);
        config(["filesystems.disks.title_{$handle}" => ['driver' => 'local', 'root' => attachmentTitleDiskRoot().'/'.$handle]]);
        $container = AssetContainer::make($handle);
        \assert($container instanceof ConcreteAssetContainer);
        $container->disk("title_{$handle}");
        $container->save();
    }

    Event::listen([AssetUploaded::class, AssetReuploaded::class], static function (AssetUploaded|AssetReuploaded $event): void {
        $asset = $event->asset;
        \assert($asset instanceof Asset);

        if (\in_array($asset->get('title'), [null, ''], true)) {
            $asset->set('title', '173298436');
            $asset->save();
        }
    });

    // A server that sends a file only if it changed
    Http::fake(static fn (Request $request) => $request->header('If-None-Match') === ['"one"']
        ? Http::response('', 304)
        : Http::response(
            \base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true),
            200,
            \str_contains($request->url(), 'untagged') ? [] : ['ETag' => '"one"']
        ));
});

afterEach(function (): void {
    FailedAssetCollector::clearFailedUrls();
    attachmentTitleNewRun();

    foreach (['images', 'files'] as $handle) {
        AssetContainer::find($handle)?->delete();
    }

    File::deleteDirectory(attachmentTitleDiskRoot());
});

/**
 * Start a run of its own.
 */
function attachmentTitleNewRun(): void
{
    AssetDownloader::forgetWrittenAssets();
    AssetImporter::clearFileCache();
}

/**
 * An export's one attachment.
 *
 * @param  string  $file  The file name
 * @param  string  $title  The title WordPress has for it
 * @param  string  $page  The address of its page
 * @return list<SimpleXMLElement>
 */
function attachmentTitleExport(string $file, string $title = 'Main Entrance', string $page = 'https://93.184.216.34/main-entrance/'): array
{
    $rss = \simplexml_load_string(
        '<rss xmlns:wp="http://wordpress.org/export/1.2/" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/"><item>'
        ."<title>{$title}</title><link>{$page}</link><wp:post_id>5</wp:post_id><wp:post_type>attachment</wp:post_type>"
        ."<wp:attachment_url>https://93.184.216.34/wp-content/uploads/2020/01/{$file}</wp:attachment_url></item></rss>"
    );
    \assert($rss instanceof SimpleXMLElement && $rss->item instanceof SimpleXMLElement);

    return [$rss->item];
}

/**
 * Import the attachment as a location's image is.
 *
 * @param  list<SimpleXMLElement>  $attachments  The export's attachments
 */
function attachmentTitleImportLocation(array $attachments): ?string
{
    return FileProcessor::importFileFromAttachmentWithDisabledUploadHandling('5', $attachments, 'news', new AssetImporter('https://93.184.216.34'), new BufferedOutput, 'images');
}

/**
 * Import the attachment as a document an entry names by its ID is.
 *
 * @param  list<SimpleXMLElement>  $attachments  The export's attachments
 */
function attachmentTitleImportDocument(array $attachments): ?string
{
    return FileProcessor::importFileFromAttachmentWithDisabledUploadHandling('5', $attachments, 'news', new AssetImporter('https://93.184.216.34'), new BufferedOutput, 'files');
}

/**
 * Import the attachment as an image in page content is.
 *
 * @param  list<SimpleXMLElement>  $attachments  The export's attachments
 */
function attachmentTitleImportImage(array $attachments): ?string
{
    return (new AssetImporter('https://93.184.216.34'))->importImage('5', 'news', $attachments, new BufferedOutput);
}

/**
 * Import the attachment's file as a linked document, known by its address alone, is.
 *
 * @param  list<SimpleXMLElement>  $attachments  The export's attachments
 * @param  string  $container  The container
 */
function attachmentTitleImportLink(array $attachments, string $container = 'files'): ?string
{
    $importer = new AssetImporter('https://93.184.216.34');
    $importer->setAttachmentSource(static fn (): array => $attachments);

    return $importer->importFile(
        XpathHelper::getStringValue($attachments[0] ?? new SimpleXMLElement('<item/>'), 'wp:attachment_url'),
        'news',
        new BufferedOutput,
        $container,
        SameSitePolicy::ALWAYS_IMPORT
    );
}

/**
 * Import the attachment's file as an image known by its address alone is.
 *
 * @param  list<SimpleXMLElement>  $attachments  The export's attachments
 */
function attachmentTitleImportImageLink(array $attachments): ?string
{
    return attachmentTitleImportLink($attachments, 'images');
}

/**
 * The one asset in a container.
 *
 * @param  string  $container  The container
 */
function attachmentTitleAsset(string $container): Asset
{
    $assets = AssetFacade::whereContainer($container);
    expect($assets)->toHaveCount(1);
    $asset = $assets->first();
    \assert($asset instanceof Asset);

    return $asset;
}

it('keeps the title of an image that a location and a page use', function (Closure $first, Closure $second, string $file, bool $sameRun): void {
    $attachments = attachmentTitleExport($file);

    foreach ([$first, $second] as $import) {
        $import($attachments);
        $sameRun ? AssetImporter::clearFileCache() : attachmentTitleNewRun();

        expect(attachmentTitleAsset('images')->get('title'))->toBe('Main Entrance')
            ->and(attachmentTitleAsset('images')->get('wordpress_attachment_page_url'))->toBe('https://93.184.216.34/main-entrance/');
    }
})->with([
    'the location first' => [attachmentTitleImportLocation(...), attachmentTitleImportImage(...)],
    'the page first' => [attachmentTitleImportImage(...), attachmentTitleImportLocation(...)],
    'only pages' => [attachmentTitleImportImage(...), attachmentTitleImportImage(...)],
])->with([
    'an unchanged file' => ['photo.png'],
    'a file downloaded again' => ['untagged.png'],
])->with([
    'in one run' => [true],
    'in two runs' => [false],
]);

it('corrects a title an earlier version replaced', function (string $file): void {
    $attachments = attachmentTitleExport($file);
    attachmentTitleImportImage($attachments);
    $asset = attachmentTitleAsset('images');
    $asset->set('title', '173298436');
    $asset->save();
    attachmentTitleNewRun();
    attachmentTitleImportImage($attachments);

    expect(attachmentTitleAsset('images')->get('title'))->toBe('Main Entrance');
})->with(['photo.png', 'untagged.png']);

it('leaves the title the site gives an attachment that has none in WordPress', function (Closure $import): void {
    $import(attachmentTitleExport('photo.png', '', ''));

    expect(attachmentTitleAsset('images')->get('title'))->toBe('173298436')
        ->and(attachmentTitleAsset('images')->get('wordpress_attachment_page_url'))->toBeNull();
})->with([
    'in page content' => [attachmentTitleImportImage(...)],
    'by its address' => [attachmentTitleImportImageLink(...)],
]);

it('keeps the title and page address of a document that is linked to', function (Closure $first, Closure $second, string $file): void {
    $attachments = attachmentTitleExport($file, 'Visitor Guide');

    foreach ([$first, $second] as $import) {
        $import($attachments);
        attachmentTitleNewRun();

        expect(attachmentTitleAsset('files')->get('title'))->toBe('Visitor Guide')
            ->and(attachmentTitleAsset('files')->get('wordpress_attachment_page_url'))->toBe('https://93.184.216.34/main-entrance/');
    }
})->with([
    'the document first' => [attachmentTitleImportDocument(...), attachmentTitleImportLink(...)],
    'the link first' => [attachmentTitleImportLink(...), attachmentTitleImportDocument(...)],
    'only links' => [attachmentTitleImportLink(...), attachmentTitleImportLink(...)],
])->with([
    'an unchanged file' => ['guide.pdf'],
    'a file downloaded again' => ['untagged.pdf'],
]);
