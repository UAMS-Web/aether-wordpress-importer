<?php

declare(strict_types=1);

/**
 * Tests that an image keeps the focal point its WordPress hotspot sets, whichever way it is
 * imported (#1311).
 *
 * An image in page content goes through `AssetImporter::importImage()`, and a portrait or
 * featured image through `FileProcessor`. Both write into a real asset container on a local
 * disk here, so what the asset holds afterward is what a site would read.
 *
 * Hosts are public IP literals, so the egress guard allows them without a DNS lookup and the
 * suite stays offline.
 *
 * @command  php vendor/bin/pest tests/Integration/FocalPointImportTest.php
 */

use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer as ConcreteAssetContainer;
use Statamic\Facades\Asset as AssetFacade;
use Statamic\Facades\AssetContainer;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetDownloader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\FailedAssetCollector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FileProcessor;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * The root of the disk behind the test's asset containers.
 */
function focalPointDiskRoot(): string
{
    return \str_replace('\\', '/', \sys_get_temp_dir()).'/wordpress-importer-focal-point-'.\getmypid();
}

beforeEach(function (): void {
    Sleep::fake();
    FailedAssetCollector::clearFailedUrls();
    File::deleteDirectory(focalPointDiskRoot());

    foreach (['images', 'portraits', 'portraits_wide', 'files'] as $handle) {
        File::ensureDirectoryExists(focalPointDiskRoot().'/'.$handle);
        config(["filesystems.disks.focal_{$handle}" => ['driver' => 'local', 'root' => focalPointDiskRoot().'/'.$handle]]);
        $container = AssetContainer::make($handle);
        \assert($container instanceof ConcreteAssetContainer);
        $container->disk("focal_{$handle}");
        $container->save();
    }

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
    AssetDownloader::forgetWrittenAssets();
    AssetImporter::clearFileCache();

    foreach (['images', 'portraits', 'portraits_wide', 'files'] as $handle) {
        AssetContainer::find($handle)?->delete();
    }

    File::deleteDirectory(focalPointDiskRoot());
});

/**
 * An export's one attachment, a 1000 by 1000 image.
 *
 * @param  ?string  $meta  The meta key its point is under, `hotspots` or `faces`, or null for none
 * @param  string  $file  The file name
 * @return list<SimpleXMLElement>
 */
function focalPointAttachments(?string $meta = 'hotspots', string $file = 'photo.png'): array
{
    $rows = ['_wp_attachment_metadata' => ['width' => 1000, 'height' => 1000]];

    if ($meta !== null) {
        $rows[$meta] = [['x' => '700', 'y' => '200']];
    }

    $xml = '<rss xmlns:wp="http://wordpress.org/export/1.2/" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/"><item>'
        .'<title>Photo</title><link>https://93.184.216.34/photo/</link><wp:post_id>5</wp:post_id><wp:post_type>attachment</wp:post_type>'
        ."<wp:attachment_url>https://93.184.216.34/wp-content/uploads/2020/01/{$file}</wp:attachment_url>";

    foreach ($rows as $key => $value) {
        $xml .= "<wp:postmeta><wp:meta_key>{$key}</wp:meta_key><wp:meta_value><![CDATA[".\serialize($value).']]></wp:meta_value></wp:postmeta>';
    }

    $rss = \simplexml_load_string($xml.'</item></rss>');
    \assert($rss instanceof SimpleXMLElement && $rss->item instanceof SimpleXMLElement);

    return [$rss->item];
}

/**
 * Start a run of its own.
 */
function focalPointNewRun(): void
{
    AssetDownloader::forgetWrittenAssets();
    AssetImporter::clearFileCache();
}

/**
 * Import the attachment as a portrait or featured image is.
 *
 * @param  list<SimpleXMLElement>  $attachments  The export's attachments
 * @param  string  $container  The container
 */
function focalPointImportFile(array $attachments, string $container = 'images'): ?string
{
    return FileProcessor::importFileFromAttachmentWithDisabledUploadHandling('5', $attachments, 'news', new AssetImporter('https://93.184.216.34'), new BufferedOutput, $container);
}

/**
 * Import the attachment as an image in page content is.
 *
 * @param  list<SimpleXMLElement>  $attachments  The export's attachments
 */
function focalPointImportImage(array $attachments): ?string
{
    return (new AssetImporter('https://93.184.216.34'))->importImage('5', 'news', $attachments, new BufferedOutput);
}

/**
 * The one asset in a container.
 *
 * @param  string  $container  The container
 */
function focalPointAsset(string $container = 'images'): Asset
{
    $assets = AssetFacade::whereContainer($container);
    expect($assets)->toHaveCount(1);
    $asset = $assets->first();
    \assert($asset instanceof Asset);

    return $asset;
}

/**
 * Set the focal point of an image a run already saved, as an editor does in Statamic.
 *
 * @param  ?string  $focus  The focal point, or null to remove it
 */
function focalPointEdit(?string $focus): void
{
    $asset = focalPointAsset();
    $focus === null ? $asset->remove('focus') : $asset->set('focus', $focus);
    $asset->save();
}

it('saves the point of a portrait, a wide portrait and a featured image', function (string $container, string $meta): void {
    focalPointImportFile(focalPointAttachments($meta), $container);

    expect(focalPointAsset($container)->get('focus'))->toBe('70-20-1')
        ->and(focalPointAsset($container)->get('title'))->toBe('Photo');
})->with(['portraits', 'portraits_wide', 'images'])->with(['hotspots', 'faces']);

it('saves the point of an image in page content', function (): void {
    focalPointImportImage(focalPointAttachments());

    expect(focalPointAsset()->get('focus'))->toBe('70-20-1');
});

$paths = [
    'as a featured image' => [focalPointImportFile(...)],
    'in page content' => [focalPointImportImage(...)],
];

it('saves an image without a point without one', function (Closure $import): void {
    expect($import(focalPointAttachments(null)))->toBeString()
        ->and(focalPointAsset()->get('focus'))->toBeNull()
        ->and(focalPointAsset()->get('original_wordpress_url'))->toBe('https://93.184.216.34/wp-content/uploads/2020/01/photo.png');
})->with($paths);

it('adds a missing point on a later run, and keeps one set in Statamic', function (Closure $import, string $file, ?string $set, string $expected): void {
    $attachments = focalPointAttachments('hotspots', $file);
    $import($attachments);
    focalPointEdit($set);
    $sent = \count(Http::recorded());

    // The second later run finds what the first one left
    foreach (['second', 'third'] as $run) {
        focalPointNewRun();
        $import($attachments);

        expect(focalPointAsset()->get('focus'))->toBe($expected, $run);
    }

    // One file the server says has not changed, and one it sends again
    foreach (Http::recorded()->slice($sent) as $record) {
        \assert(\is_array($record) && $record[1] instanceof Response);
        expect($record[1]->status())->toBe($file === 'photo.png' ? 304 : 200);
    }

    expect(Http::recorded())->toHaveCount($sent + 2);
})->with($paths)->with([
    'an unchanged file' => ['photo.png'],
    'a file downloaded again' => ['untagged.png'],
])->with([
    'none' => [null, '70-20-1'],
    'the default an earlier release wrote' => ['50-50-1', '70-20-1'],
    'one set in Statamic' => ['10-90-2', '10-90-2'],
]);

it('keeps a point set in Statamic on an image WordPress has none for', function (Closure $import, string $file, string $set, ?string $expected): void {
    $attachments = focalPointAttachments(null, $file);
    $import($attachments);
    focalPointEdit($set);
    focalPointNewRun();
    $import($attachments);

    expect(focalPointAsset()->get('focus'))->toBe($expected);
})->with($paths)->with(['photo.png', 'untagged.png'])->with([
    'a point' => ['10-90-2', '10-90-2'],
    'the default an earlier release wrote' => ['50-50-1', null],
]);

it('does not record the point as a detail read from the file', function (): void {
    $attachments = focalPointAttachments(null, 'photo.png');
    focalPointImportFile($attachments);
    focalPointEdit('10-90-2');

    // Make the stored file differ from its record, so the next run downloads it
    \file_put_contents(focalPointDiskRoot().'/images/news/2020-01-photo.png', 'another file');
    focalPointNewRun();
    focalPointImportFile($attachments);
    focalPointEdit(null);
    focalPointNewRun();
    focalPointImportFile($attachments);

    expect(focalPointAsset()->get('focus'))->toBeNull();
});

it('ends with the same point whichever way an image is imported first', function (Closure $first, Closure $second): void {
    foreach ([$first, $second] as $import) {
        $import(focalPointAttachments());
        AssetImporter::clearFileCache();
    }

    expect(focalPointAsset()->get('focus'))->toBe('70-20-1');
})->with([
    'the featured image first' => [focalPointImportFile(...), focalPointImportImage(...)],
    'the page content first' => [focalPointImportImage(...), focalPointImportFile(...)],
]);

it('gives no point to a file that is not an image', function (): void {
    focalPointImportFile(focalPointAttachments('hotspots', 'form.pdf'), 'files');

    expect(focalPointAsset('files')->get('focus'))->toBeNull()
        ->and(focalPointAsset('files')->get('title'))->toBe('Photo');
});
