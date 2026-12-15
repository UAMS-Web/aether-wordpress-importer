<?php

declare(strict_types=1);

/**
 * Tests an asset download into a real asset container, into folders that do not exist yet (#612).
 *
 * An imported attachment lands at a year and month path such as `news/2024/05/x.png`, and on a
 * fresh container none of those folders exist. `AssetDownloader::download()` hands the file to
 * Statamic's `Asset::upload()`, which writes it through the container's Flysystem disk.
 * `statamic/cms` `v6.42.0` stopped creating the directory before each write
 * (statamic/cms#15855), so these tests pin that the file and its `.meta` file still land at the
 * nested path. `AssetDownloaderPathsTest` covers the same method with a recording asset in
 * place of a real container, so it cannot see this.
 *
 * Hosts are public IP literals, so the egress guard allows them without a DNS lookup and the
 * suite stays offline.
 *
 * @command  php vendor/bin/pest tests/Integration/AssetDownloaderNestedUploadTest.php
 */

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer as ConcreteAssetContainer;
use Statamic\Facades\Asset as AssetFacade;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\YAML;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetDownloader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\FailedAssetCollector;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

/**
 * The root of the disk behind the test's asset container.
 */
function nestedUploadDiskRoot(): string
{
    return \str_replace('\\', '/', \sys_get_temp_dir()).'/wordpress-importer-nested-upload-'.\getmypid();
}

/**
 * A one-pixel PNG.
 */
function nestedUploadPng(): string
{
    return \base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
}

beforeEach(function (): void {
    Sleep::fake();
    FailedAssetCollector::clearFailedUrls();
    NestedUploadServed::$faked = false;

    // A fresh local disk with nothing under it, and a container on it
    File::deleteDirectory(nestedUploadDiskRoot());
    File::ensureDirectoryExists(nestedUploadDiskRoot());
    config(['filesystems.disks.nested_upload' => ['driver' => 'local', 'root' => nestedUploadDiskRoot()]]);

    $container = AssetContainer::make('nested_upload');
    \assert($container instanceof ConcreteAssetContainer);
    $container->disk('nested_upload');
    $container->save();
});

afterEach(function (): void {
    FailedAssetCollector::clearFailedUrls();
    AssetDownloader::forgetWrittenAssets();
    AssetContainer::find('nested_upload')?->delete();
    File::deleteDirectory(nestedUploadDiskRoot());
});

it('writes a downloaded file and its meta file into folders that did not exist', function (): void {
    Http::fake(['https://93.184.216.34/x.png' => Http::response(nestedUploadPng(), 200)]);
    $root = nestedUploadDiskRoot();

    // Nothing below the disk root exists before the download
    expect(\is_dir($root.'/news'))->toBeFalse();

    $saved = (new AssetDownloader)->download('https://93.184.216.34/x.png', 'news/2024/05/x.png', 'nested_upload', new BufferedOutput, 60, 1);

    expect($saved)->toBe('news/2024/05/x.png')
        ->and(\file_get_contents($root.'/news/2024/05/x.png'))->toBe(nestedUploadPng())
        ->and(\is_file($root.'/news/2024/05/.meta/x.png.yaml'))->toBeTrue()
        ->and(FailedAssetCollector::getFailedUrls())->toBe([]);
});

it('writes a second file beside the first in the folder the first created', function (): void {
    // A fresh response per request: one response's body can be read only once
    Http::fake(static fn () => Http::response(nestedUploadPng(), 200));
    $root = nestedUploadDiskRoot();
    $downloader = new AssetDownloader;

    $first = $downloader->download('https://93.184.216.34/a.png', 'news/2024/05/a.png', 'nested_upload', new BufferedOutput, 60, 1);
    $second = $downloader->download('https://93.184.216.34/b.png', 'news/2024/05/b.png', 'nested_upload', new BufferedOutput, 60, 1);

    expect([$first, $second])->toBe(['news/2024/05/a.png', 'news/2024/05/b.png'])
        ->and(\is_file($root.'/news/2024/05/a.png'))->toBeTrue()
        ->and(\is_file($root.'/news/2024/05/b.png'))->toBeTrue()
        ->and(\is_file($root.'/news/2024/05/.meta/b.png.yaml'))->toBeTrue();
});

/**
 * What the faked URL serves to a download in the overwrite tests.
 */
final class NestedUploadServed
{
    /**
     * The bytes served.
     */
    public static string $body = '';

    /**
     * Whether this test has faked the URL yet.
     */
    public static bool $faked = false;
}

/**
 * Download the file at the given URL to `news/x.png`, serving the given bytes.
 *
 * The URL is faked once per test: a second `Http::fake()` is checked after the first,
 * so it would never be reached.
 *
 * @param  string  $bytes  The file the URL serves
 * @return ?string The saved path
 */
function nestedUploadDownloadAgain(string $bytes): ?string
{
    NestedUploadServed::$body = $bytes;

    if (! NestedUploadServed::$faked) {
        Http::fake(static fn () => Http::response(NestedUploadServed::$body, 200));
        NestedUploadServed::$faked = true;
    }

    return (new AssetDownloader)->download('https://93.184.216.34/x.png', 'news/x.png', 'nested_upload', new BufferedOutput, 60, 1);
}

/**
 * The data the asset's meta file holds on disk.
 *
 * @return array<int|string, mixed> The data
 */
function nestedUploadMetaData(): array
{
    $meta = YAML::parse((string) \file_get_contents(nestedUploadDiskRoot().'/news/.meta/x.png.yaml'));
    $data = $meta['data'] ?? [];

    return \is_array($data) ? $data : [];
}

it('replaces an imported file in place on a later run, keeping the asset and dropping an edit by hand (#820)', function (): void {
    AssetDownloader::forgetWrittenAssets();
    nestedUploadDownloadAgain(nestedUploadPng());
    $asset = AssetFacade::find('nested_upload::news/x.png');
    \assert($asset instanceof Asset);
    $id = $asset->id();
    $asset->set('alt', 'By hand');
    $asset->save();

    // A new run, serving a changed file
    AssetDownloader::forgetWrittenAssets();
    $saved = nestedUploadDownloadAgain(nestedUploadPng().'changed');
    $after = AssetFacade::find('nested_upload::news/x.png');

    expect($saved)->toBe('news/x.png')
        ->and($after instanceof Asset ? $after->id() : null)->toBe($id)
        ->and(\file_get_contents(nestedUploadDiskRoot().'/news/x.png'))->toBe(nestedUploadPng().'changed')
        ->and(\glob(nestedUploadDiskRoot().'/news/*.png'))->toHaveCount(1)
        ->and(nestedUploadMetaData())->toBe(['original_wordpress_url' => 'https://93.184.216.34/x.png'])
        ->and(FailedAssetCollector::getFailedUrls())->toBe([]);
});

it('keeps what the same run wrote to an asset when a later pass replaces its file (#820)', function (): void {
    AssetDownloader::forgetWrittenAssets();
    nestedUploadDownloadAgain(nestedUploadPng());
    $asset = AssetFacade::find('nested_upload::news/x.png');
    \assert($asset instanceof Asset);
    $asset->set('alt', 'From the first pass');
    $asset->save();

    nestedUploadDownloadAgain(nestedUploadPng());

    expect(nestedUploadMetaData())->toBe(['original_wordpress_url' => 'https://93.184.216.34/x.png', 'alt' => 'From the first pass']);
});

it('leaves an imported image as it was when a later download is not an image (#820)', function (): void {
    AssetDownloader::forgetWrittenAssets();
    nestedUploadDownloadAgain(nestedUploadPng());
    $asset = AssetFacade::find('nested_upload::news/x.png');
    \assert($asset instanceof Asset);
    $asset->set('alt', 'Kept');
    $asset->save();
    AssetDownloader::forgetWrittenAssets();

    $saved = nestedUploadDownloadAgain('<html>not an image</html>');

    expect($saved)->toBeNull()
        ->and(\file_get_contents(nestedUploadDiskRoot().'/news/x.png'))->toBe(nestedUploadPng())
        ->and(nestedUploadMetaData())->toBe(['original_wordpress_url' => 'https://93.184.216.34/x.png', 'alt' => 'Kept'])
        ->and(FailedAssetCollector::getFailedUrls())->toBe(['https://93.184.216.34/x.png']);
});
