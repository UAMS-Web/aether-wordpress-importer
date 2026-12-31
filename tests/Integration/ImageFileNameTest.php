<?php

declare(strict_types=1);

/**
 * Tests that an image whose address has no image extension is stored with the one that fits its content (#1301).
 *
 * The files go through `OverwriteHandler` into a real container on a local disk. Hosts are public
 * IP literals, so the egress guard allows them without a DNS lookup and the suite stays offline.
 *
 * @command  php vendor/bin/pest tests/Integration/ImageFileNameTest.php
 */

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer as ConcreteAssetContainer;
use Statamic\Events\AssetReuploaded;
use Statamic\Facades\Asset as AssetFacade;
use Statamic\Facades\AssetContainer;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetDownloader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\FailedAssetCollector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\ImageFileName;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\MetadataSetter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\OverwriteHandler;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * The root of the disk behind the test's containers.
 */
function imageNameRoot(): string
{
    return \str_replace('\\', '/', \sys_get_temp_dir()).'/wordpress-importer-image-name-'.\getmypid();
}

/**
 * A small file of each type. The AVIF one is only its start, which tells its type.
 *
 * @param  string  $type  The type
 */
function imageNameBytes(string $type): string
{
    return match ($type) {
        'png' => \base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true),
        'jpg' => \base64_decode('/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2ODApLCBxdWFsaXR5ID0gMTAK/9sAQwBQNzxGPDJQRkFGWlVQX3jIgnhubnj1r7mRyP///////////////////////////////////////////////////9sAQwFVWlp4aXjrgoLr/////////////////////////////////////////////////////////////////////////8AAEQgAAQABAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8ApUUUUAf/2Q==', true),
        'gif' => \base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', true),
        'webp' => \base64_decode('UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==', true),
        'avif' => "\x00\x00\x00\x1CftypavifX\x00\x00\x00avifmif1miaf",
        'svg' => '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"></svg>',
        default => 'Some words, not an image.',
    };
}

/**
 * Import one file as a new run does.
 *
 * @param  string  $name  The last part of the address, which also names the file
 * @param  string  $container  The container
 * @param  string  $behavior  What to do when the file is already stored
 * @param  bool  $newRun  Whether this is the first import of its run
 * @param  bool  $asFile  Whether to import into the `images` container as a file, as an image without an attachment is
 * @return ?string The path the field gets
 */
function imageNameImport(string $name, string $container = 'images', string $behavior = 'Overwrite matching files', bool $newRun = true, bool $asFile = false): ?string
{
    if ($newRun) {
        AssetDownloader::forgetWrittenAssets();
        ImportWarningManager::clearWarnings();
    }

    $handler = new OverwriteHandler;
    $handler->setBehavior($behavior);
    $url = 'https://93.184.216.34/'.$name;

    return $container === 'images' && ! $asFile
        ? $handler->handleImageImport($url, 'news/2026-12-'.$name, 'news', new BufferedOutput, new AssetDownloader, new MetadataSetter, 'An alt text', '', 'https://example.test/page/')
        : $handler->handleFileImport($url, 'news/2026-12-'.$name, 'news', $container, new BufferedOutput, new AssetDownloader, new MetadataSetter, 'https://example.test/page/');
}

/**
 * The files stored in the site's folder.
 *
 * @return list<string> Their names
 */
function imageNameFiles(): array
{
    return \array_values(\array_diff((array) \scandir(imageNameRoot().'/news'), ['.', '..', '.meta']));
}

/**
 * Serve a type of file at every address.
 *
 * @param  string  $type  The type
 */
function imageNameServe(string $type): void
{
    Http::fake(static fn (Request $request) => Http::response(imageNameBytes($type), 200));
}

/**
 * The summary's lines about images without an extension.
 *
 * @return list<mixed>
 */
function imageNameWarnings(): array
{
    return \array_values(ImportWarningManager::getWarnings('assets', 'images_without_extension'));
}

/**
 * What the asset at a path stores under a handle.
 *
 * @param  string  $path  The path in the `images` container
 * @param  string  $handle  The handle
 */
function imageNameStored(string $path, string $handle): mixed
{
    $asset = AssetFacade::find('images::'.$path);

    return $asset instanceof Asset ? $asset->get($handle) : null;
}

beforeEach(function (): void {
    Sleep::fake();
    FailedAssetCollector::clearFailedUrls();
    File::deleteDirectory(imageNameRoot());
    File::ensureDirectoryExists(imageNameRoot());
    config(['filesystems.disks.image_name' => ['driver' => 'local', 'root' => imageNameRoot()]]);

    foreach (['images', 'files'] as $handle) {
        $container = AssetContainer::make($handle);
        \assert($container instanceof ConcreteAssetContainer);
        $container->disk('image_name');
        $container->save();
    }
});

afterEach(function (): void {
    FailedAssetCollector::clearFailedUrls();
    ImportWarningManager::clearWarnings();
    AssetDownloader::forgetWrittenAssets();
    AssetContainer::find('images')?->delete();
    AssetContainer::find('files')?->delete();
    File::deleteDirectory(imageNameRoot());
});

it('stores an image under the extension that fits its content (#1301)', function (string $name, string $type, string $stored): void {
    imageNameServe($type);

    $path = imageNameImport($name);
    $asset = AssetFacade::find('images::news/'.$stored);

    expect($path)->toBe('news/'.$stored)
        ->and(imageNameFiles())->toBe([$stored])
        ->and($asset instanceof Asset && ($asset->isImage() || $asset->isSvg()))->toBeTrue()
        ->and(imageNameStored('news/'.$stored, 'alt'))->toBe('An alt text')
        ->and(imageNameStored('news/'.$stored, 'original_wordpress_url'))->toBe('https://93.184.216.34/'.$name)
        ->and(imageNameWarnings())->toBe([]);
})->with([
    'a size for an extension' => ['mri-scan.300x300', 'jpg', '2026-12-mri-scan.300x300.jpg'],
    'no extension' => ['mri-scan', 'png', '2026-12-mri-scan.png'],
    'another type of file' => ['image.aspx', 'gif', '2026-12-image.aspx.gif'],
    'a character Statamic replaces' => ['a%20b.300x300', 'webp', '2026-12-a-b.300x300.webp'],
    'SVG' => ['scan', 'svg', '2026-12-scan.svg'],
]);

it('reads the type of an AVIF image, with or without a folder in the path (#1301)', function (string $path): void {
    $file = imageNameRoot().'/download';
    File::put($file, imageNameBytes('avif'));

    expect(ImageFileName::fromContent($path, $file))->toBe($path.'.avif');
})->with(['news/scan', 'scan']);

it('keeps the name of an image whose address ends in an image extension (#1301)', function (string $name, string $type, string $stored): void {
    imageNameServe($type);

    expect(imageNameImport($name))->toBe('news/'.$stored)
        ->and(imageNameFiles())->toBe([$stored])
        ->and(imageNameWarnings())->toBe([]);
})->with([
    'its own' => ['scan.png', 'png', '2026-12-scan.png'],
    // Statamic stores the extension in lower case
    'in capitals' => ['scan.PNG', 'png', '2026-12-scan.png'],
    'JPEG' => ['scan.jpeg', 'jpg', '2026-12-scan.jpeg'],
    'SVG' => ['scan.svg', 'svg', '2026-12-scan.svg'],
]);

it('finds the stored image on a later import and stores no second copy (#1301)', function (string $name, string $stored): void {
    imageNameServe('jpg');
    imageNameImport($name);

    // A new run, the same address again in that run, and a run that skips what is stored
    $paths = [
        imageNameImport($name),
        imageNameImport($name, newRun: false),
        imageNameImport($name, behavior: 'Skip matching files'),
    ];

    expect($paths)->toBe(['news/'.$stored, 'news/'.$stored, 'news/'.$stored])
        ->and(imageNameFiles())->toBe([$stored])
        ->and(imageNameWarnings())->toBe([]);

    // Only the first run and the second downloaded it
    Http::assertSentCount(2);
})->with([
    'a size for an extension' => ['mri-scan.300x300', '2026-12-mri-scan.300x300.jpg'],
    'a character Statamic replaces' => ['a%20b.300x300', '2026-12-a-b.300x300.jpg'],
]);

it('finds the stored image when it is imported by its address alone (#1301)', function (): void {
    imageNameServe('jpg');

    expect(imageNameImport('scan.300x300', asFile: true))->toBe('news/2026-12-scan.300x300.jpg')
        ->and(imageNameImport('scan.300x300', asFile: true))->toBe('news/2026-12-scan.300x300.jpg')
        ->and(imageNameFiles())->toBe(['2026-12-scan.300x300.jpg']);
});

it('takes no other image for the one an address names (#1301)', function (string $name): void {
    File::ensureDirectoryExists(imageNameRoot().'/news');
    File::put(imageNameRoot().'/news/2026-12-'.$name.'.jpg', imageNameBytes('jpg'));
    File::put(imageNameRoot().'/news/2026-12-scan.300x300', imageNameBytes('jpg'));
    imageNameServe('png');

    expect(imageNameImport($name))->toBe('news/2026-12-'.$name)
        ->and(\file_get_contents(imageNameRoot().'/news/2026-12-'.$name.'.jpg'))->toBe(imageNameBytes('jpg'));
})->with(['an image extension of its own' => 'scan.png', 'a file stored under its own name' => 'scan.300x300']);

it('numbers an additional copy before the extension it added (#1301)', function (): void {
    // The first number is taken, so code that looks for a taken name stops there instead of counting forever
    File::ensureDirectoryExists(imageNameRoot().'/news');
    File::put(imageNameRoot().'/news/2026-12-scan.300x300-1.jpg', imageNameBytes('jpg'));
    imageNameServe('jpg');
    imageNameImport('scan.300x300');

    expect(imageNameImport('scan.300x300', behavior: 'Create an additional file'))->toBe('news/2026-12-scan.300x300-2.jpg')
        ->and(imageNameFiles())->toBe(['2026-12-scan.300x300-1.jpg', '2026-12-scan.300x300-2.jpg', '2026-12-scan.300x300.jpg']);
});

it('keeps and lists a file whose type cannot be told, on each import (#1301)', function (): void {
    imageNameServe('text');
    $line = ['url' => 'https://93.184.216.34/scan.300x300', 'container' => 'images', 'path' => 'news/2026-12-scan.300x300', 'page_url' => 'https://example.test/page/'];

    foreach (['first', 'second'] as $run) {
        expect(imageNameImport('scan.300x300'))->toBe('news/2026-12-scan.300x300', $run)
            ->and(imageNameFiles())->toBe(['2026-12-scan.300x300'])
            ->and(imageNameWarnings())->toBe([$line]);
    }
});

it('keeps and lists an image an earlier release stored without its extension (#1301)', function (): void {
    File::ensureDirectoryExists(imageNameRoot().'/news');
    File::put(imageNameRoot().'/news/2026-12-scan.300x300', imageNameBytes('png'));
    imageNameServe('jpg');

    expect(imageNameImport('scan.300x300'))->toBe('news/2026-12-scan.300x300')
        ->and(imageNameFiles())->toBe(['2026-12-scan.300x300'])
        ->and(\file_get_contents(imageNameRoot().'/news/2026-12-scan.300x300'))->toBe(imageNameBytes('jpg'))
        ->and(imageNameWarnings())->toHaveCount(1);
});

it('leaves a file in another container under its own name (#1301)', function (): void {
    imageNameServe('jpg');

    expect(imageNameImport('scan.300x300', 'files'))->toBe('news/2026-12-scan.300x300')
        ->and(imageNameImport('scan.300x300', 'files'))->toBe('news/2026-12-scan.300x300')
        ->and(imageNameFiles())->toBe(['2026-12-scan.300x300'])
        ->and(imageNameWarnings())->toBe([]);
});

it('lists no image that could not be replaced (#1301)', function (): void {
    imageNameServe('text');
    imageNameImport('scan.300x300');
    Event::listen(AssetReuploaded::class, static fn () => throw new RuntimeException('Refused.'));

    expect(imageNameImport('scan.300x300'))->toBeNull()
        ->and(imageNameWarnings())->toBe([]);
});

it('lists no image that could not be stored (#1301)', function (): void {
    Http::fake(['*' => Http::response('', 404)]);

    expect(imageNameImport('scan.300x300'))->toBeNull()
        ->and(imageNameWarnings())->toBe([])
        ->and(FailedAssetCollector::getFailedUrls())->toBe(['https://93.184.216.34/scan.300x300']);
});
