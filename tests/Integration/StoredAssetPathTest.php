<?php

declare(strict_types=1);

/**
 * Tests that a later import finds the file an earlier one stored under another name (#1306).
 *
 * The files go through `AssetImporter` into a real container on a local disk. An earlier month's
 * import is made by storing its file under that month's name, with the address it records. Hosts
 * are public IP literals, so the egress guard allows them without a DNS lookup and the suite
 * stays offline.
 *
 * @command  php vendor/bin/pest tests/Integration/StoredAssetPathTest.php
 */

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Statamic\Assets\AssetContainer as ConcreteAssetContainer;
use Statamic\Facades\Asset as AssetFacade;
use Statamic\Facades\AssetContainer;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetDownloader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\FailedAssetCollector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\SameSitePolicy;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\StoredAssetPath;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * The folder of the WordPress uploads of one month.
 */
const STORED_PATH_UPLOADS = 'https://93.184.216.34/wp-content/uploads/2023/12/';

/**
 * The root of the disk behind the test's containers.
 */
function storedPathRoot(): string
{
    return \str_replace('\\', '/', \sys_get_temp_dir()).'/wordpress-importer-stored-path-'.\getmypid();
}

/**
 * A one-pixel PNG.
 */
function storedPathPng(): string
{
    return \base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
}

/**
 * Store a file as an earlier import left it.
 *
 * @param  string  $path  Its path in the container
 * @param  ?string  $url  The address it records, or null for none
 * @param  string  $container  The container
 */
function storedPathEarlier(string $path, ?string $url, string $container = 'images'): void
{
    File::ensureDirectoryExists(\dirname(storedPathRoot().'/'.$path));
    File::put(storedPathRoot().'/'.$path, 'an earlier file');
    $assets = AssetContainer::find($container);
    \assert($assets instanceof ConcreteAssetContainer);
    $asset = $assets->makeAsset($path);
    $asset->data($url === null ? [] : ['original_wordpress_url' => $url]);
    $asset->save();
}

/**
 * Import an address as a new run does.
 *
 * @param  string  $url  The address
 * @param  string  $behavior  What to do when the file is already stored
 * @param  string  $container  The container
 */
function storedPathImport(string $url, string $behavior = 'Overwrite matching files', string $container = 'images'): ?string
{
    AssetDownloader::forgetWrittenAssets();
    AssetImporter::clearFileCache();
    $importer = new AssetImporter;
    $importer->setAssetOverwriteBehavior($behavior);

    return $importer->importFile($url, 'news', new BufferedOutput, $container, SameSitePolicy::ALWAYS_IMPORT);
}

/**
 * The files stored in a folder.
 *
 * @param  string  $folder  The folder
 * @return list<string> Their names
 */
function storedPathFiles(string $folder = 'news'): array
{
    return \array_values(\array_diff((array) \scandir(storedPathRoot().'/'.$folder), ['.', '..', '.meta', 'news']));
}

/**
 * The name an import of this month gives a file of an address without a month.
 *
 * @param  string  $name  The rest of the name
 */
function storedPathNow(string $name): string
{
    return \date('Y-m').'-'.$name;
}

beforeEach(function (): void {
    Sleep::fake();
    FailedAssetCollector::clearFailedUrls();
    File::deleteDirectory(storedPathRoot());
    File::ensureDirectoryExists(storedPathRoot());
    config(['filesystems.disks.stored_path' => ['driver' => 'local', 'root' => storedPathRoot()]]);

    foreach (['images', 'files'] as $handle) {
        $container = AssetContainer::make($handle);
        \assert($container instanceof ConcreteAssetContainer);
        $container->disk('stored_path');
        $container->save();
    }

    Http::fake(static fn (Request $request) => Http::response(storedPathPng(), 200));
});

afterEach(function (): void {
    FailedAssetCollector::clearFailedUrls();
    ImportWarningManager::clearWarnings();
    AssetDownloader::forgetWrittenAssets();
    AssetImporter::clearFileCache();
    AssetContainer::find('images')?->delete();
    AssetContainer::find('files')?->delete();
    File::deleteDirectory(storedPathRoot());
});

it('finds the file of an address without a month that an earlier month stored (#1306)', function (string $name, string $stored): void {
    $url = 'https://93.184.216.34/pictures/'.$name;
    storedPathEarlier('news/'.$stored, $url);

    expect(storedPathImport($url))->toBe('news/'.$stored)
        ->and(storedPathFiles())->toBe([$stored])
        ->and(\file_get_contents(storedPathRoot().'/news/'.$stored))->toBe(storedPathPng());
})->with([
    'an ordinary name' => ['scan.png', '2023-11-scan.png'],
    'a name Statamic changed' => ['my%20scan.png', '2023-11-my-scan.png'],
    'a name that ends in a number' => ['scan-2.png', '2023-11-scan-2.png'],
    'a timestamp behind a name that was taken' => ['scan.png', '2023-11-scan-1700000000.png'],
    'an image given its extension' => ['mri%20scan.300x300', '2023-11-mri-scan.300x300.png'],
    'an image given its extension, numbered' => ['scan.300x300', '2023-11-scan.300x300-1.png'],
    'an image an earlier release gave none' => ['scan.300x300', '2023-11-scan.300x300'],
]);

it('stores one file for an address with a character Statamic replaces (#1306)', function (string $folder, string $name, string $stored): void {
    $stored = $folder === STORED_PATH_UPLOADS ? '2023-12-'.$stored : storedPathNow($stored);

    // The first import, a second one, and one that skips what is stored
    $paths = [storedPathImport($folder.$name), storedPathImport($folder.$name), storedPathImport($folder.$name, 'Skip matching files')];

    expect($paths)->toBe(\array_fill(0, 3, 'news/'.$stored))
        ->and(storedPathFiles())->toBe([$stored]);

    // The last one downloaded nothing
    Http::assertSentCount(2);
})->with([
    'an upload' => STORED_PATH_UPLOADS,
    'another address' => 'https://93.184.216.34/pictures/',
])->with([
    'a percent code' => ['a%20b.png', 'a-b.png'],
    'a space' => ['a b.png', 'a-b.png'],
    'an apostrophe' => ["a'b.png", 'a-b.png'],
    'an accented letter' => ['café.png', 'cafe.png'],
    'two hyphens' => ['a--b.png', 'a-b.png'],
    'a hyphen between spaces' => ['a - b.png', 'a--b.png'],
    'no image extension' => ['scan.300x300', 'scan.300x300.png'],
    'one before the extension an image is given' => ['a%20b.300x300', 'a-b.300x300.png'],
]);

it('skips or numbers the file an earlier month stored (#1306)', function (string $behavior, string $path, array $files): void {
    $url = 'https://93.184.216.34/pictures/scan.png';

    // The first number is taken, so code that looks for a taken name stops there instead of counting forever
    File::ensureDirectoryExists(storedPathRoot().'/news');
    File::put(storedPathRoot().'/news/2023-11-scan-1.png', 'a numbered file');
    storedPathEarlier('news/2023-11-scan.png', $url);

    expect(storedPathImport($url, $behavior))->toBe($path)
        ->and(storedPathFiles())->toBe($files)
        ->and(\file_get_contents(storedPathRoot().'/news/2023-11-scan.png'))->toBe('an earlier file');
})->with([
    'skip' => ['Skip matching files', 'news/2023-11-scan.png', ['2023-11-scan-1.png', '2023-11-scan.png']],
    'additional' => ['Create an additional file', 'news/2023-11-scan-2.png', ['2023-11-scan-1.png', '2023-11-scan-2.png', '2023-11-scan.png']],
]);

it('takes no file that another address stored (#1306)', function (string $url, string $earlier, ?string $recorded): void {
    storedPathEarlier('news/'.$earlier, $recorded);
    $path = storedPathImport($url);

    expect($path)->not->toBe('news/'.$earlier)
        ->and(storedPathFiles())->toHaveCount(2)
        ->and(\file_get_contents(storedPathRoot().'/news/'.$earlier))->toBe('an earlier file')
        // Its own file is found again
        ->and(storedPathImport($url))->toBe($path)
        ->and(storedPathFiles())->toHaveCount(2);
})->with([
    'the same name on another site' => ['https://93.184.216.34/one/scan.png', '2023-11-scan.png', 'https://93.184.216.34/two/scan.png'],
    'a name that differs in a replaced character' => [STORED_PATH_UPLOADS.'a%20b.png', '2023-12-a-b.png', STORED_PATH_UPLOADS.'a-b.png'],
    'the same, with an extension given' => [STORED_PATH_UPLOADS.'a%20b.300x300', '2023-12-a-b.300x300.jpg', STORED_PATH_UPLOADS.'a-b.300x300'],
    'no recorded address' => ['https://93.184.216.34/one/scan.png', '2023-11-scan.png', null],
]);

it('looks at files whose name fits the address only (#1306)', function (string $url, string $earlier): void {
    storedPathEarlier('news/'.$earlier, $url);
    $path = 'news/2023-12-'.\basename($url);

    expect(StoredAssetPath::find($url, 'images', $path, null))->toBe($path);
})->with([
    'another name' => ['https://93.184.216.34/one/scan.png', '2023-11-other-scan.png'],
    'another extension' => ['https://93.184.216.34/one/scan.png', '2023-11-scan.png.jpg'],
    'a dot for another character' => ['https://93.184.216.34/one/a.b.png', '2023-11-axb.png'],
    'no extension' => ['https://93.184.216.34/one/scan', '2023-11-scan'],
    'more before the month' => ['https://93.184.216.34/one/scan.png', '12023-11-scan.png'],
    'a number behind an ordinary upload' => [STORED_PATH_UPLOADS.'scan.png', '2023-12-scan-1.png'],
    'no month' => ['https://93.184.216.34/one/scan.png', 'scan.png'],
    'the month of an upload' => [STORED_PATH_UPLOADS.'a%20b.png', '2023-11-a-b.png'],
    'another type of image given to it' => ['https://93.184.216.34/one/scan.300x300', '2023-11-scan.300x300.pdf'],
]);

it('uses the oldest file without a number when several record the address (#1306)', function (): void {
    $url = 'https://93.184.216.34/pictures/scan.png';

    foreach (['2023-10-scan-1.png', '2024-01-scan.png', '2023-11-scan.png'] as $name) {
        storedPathEarlier('news/'.$name, $url);
    }

    expect(storedPathImport($url))->toBe('news/2023-11-scan.png')
        ->and(storedPathFiles())->toHaveCount(3);
});

it('passes over a stored file whose details cannot be read (#1306)', function (): void {
    $url = 'https://93.184.216.34/pictures/scan.png';
    storedPathEarlier('news/2023-11-scan.png', $url);
    $new = 'news/'.storedPathNow('scan.png');

    expect(StoredAssetPath::find($url, 'images', $new, null))->toBe('news/2023-11-scan.png');

    AssetFacade::shouldReceive('find')->andThrow(new UniqueConstraintViolationException('mysql', 'insert', [], new RuntimeException('Duplicate entry')));

    expect(StoredAssetPath::find($url, 'images', $new, null))->toBe($new);
});

it('keeps the name of a dated upload, whatever address the file records (#1306)', function (string $url): void {
    storedPathEarlier('news/2023-12-scan.png', $url);

    expect(storedPathImport(STORED_PATH_UPLOADS.'scan.png'))->toBe('news/2023-12-scan.png')
        ->and(storedPathFiles())->toBe(['2023-12-scan.png']);
})->with(['its own' => STORED_PATH_UPLOADS.'scan.png', 'another' => 'https://example.test/scan.png']);

it('finds a file whose extension holds a sign with a meaning in a pattern (#1306)', function (): void {
    $url = 'https://93.184.216.34/documents/plan.c++';
    storedPathEarlier('news/2023-11-plan.c++', $url, 'files');

    expect(StoredAssetPath::find($url, 'files', 'news/2026-12-plan.c++', null))->toBe('news/2023-11-plan.c++');
});

it('finds the file in a container without site folders, and in no other folder (#1306)', function (): void {
    $url = 'https://93.184.216.34/documents/plan.pdf';
    storedPathEarlier('news/2023-11-plan.pdf', $url, 'files');
    storedPathEarlier('2023-10-plan.pdf', $url, 'files');

    expect(StoredAssetPath::find($url, 'files', '2026-12-plan.pdf', null))->toBe('2023-10-plan.pdf')
        ->and(StoredAssetPath::find($url, 'files', 'news/2026-12-plan.pdf', null))->toBe('news/2023-11-plan.pdf')
        ->and(StoredAssetPath::find($url, 'files', 'other/2026-12-plan.pdf', null))->toBe('other/2026-12-plan.pdf')
        ->and(StoredAssetPath::find($url, 'missing', 'news/2026-12-plan.pdf', null))->toBe('news/2026-12-plan.pdf');
});
