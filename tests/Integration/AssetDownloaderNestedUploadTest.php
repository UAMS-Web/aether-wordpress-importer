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

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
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
use Statamic\Facades\YAML;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetDownloader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\FailedAssetCollector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\MetadataSetter;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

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
    AssetContainer::find('images')?->delete();
    File::deleteDirectory(nestedUploadDiskRoot());
});

it('saves its asset container outside the fixtures folder that every test process shares', function (): void {
    $container = AssetContainer::find('nested_upload');
    \assert($container instanceof ConcreteAssetContainer);
    $path = $container->path();
    \assert(\is_string($path));

    expect(\is_file($path))->toBeTrue()
        ->and(\is_file(\dirname(__DIR__).'/__fixtures__/content/assets/nested_upload.yaml'))->toBeFalse();
});

it('writes a downloaded file and its meta file into folders that did not exist', function (): void {
    Http::fake(['https://93.184.216.34/x.png*' => Http::response(nestedUploadPng(), 200)]);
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
 * @param  string  $url  The URL; one this run already stored is not downloaded again (#1270)
 * @return ?string The saved path
 */
function nestedUploadDownloadAgain(string $bytes, string $url = 'https://93.184.216.34/x.png'): ?string
{
    NestedUploadServed::$body = $bytes;

    if (! NestedUploadServed::$faked) {
        Http::fake(static fn () => Http::response(NestedUploadServed::$body, 200));
        NestedUploadServed::$faked = true;
    }

    return (new AssetDownloader)->download($url, 'news/x.png', 'nested_upload', new BufferedOutput, 60, 1);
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

    nestedUploadDownloadAgain(nestedUploadPng().'changed', 'https://93.184.216.34/a/x.png');

    expect(nestedUploadMetaData())->toBe(['original_wordpress_url' => 'https://93.184.216.34/a/x.png', 'alt' => 'From the first pass'])
        ->and(\file_get_contents(nestedUploadDiskRoot().'/news/x.png'))->toBe(nestedUploadPng().'changed');
});

it('keeps the file and details of an address this run already stored, without downloading it again (#1270)', function (): void {
    nestedUploadDownloadAgain(nestedUploadPng());
    $asset = AssetFacade::find('nested_upload::news/x.png');
    \assert($asset instanceof Asset);
    $asset->set('alt', 'From the first pass');
    $asset->save();

    $saved = nestedUploadDownloadAgain(nestedUploadPng().'changed');

    expect($saved)->toBe('news/x.png')
        ->and(\file_get_contents(nestedUploadDiskRoot().'/news/x.png'))->toBe(nestedUploadPng())
        ->and(nestedUploadMetaData())->toBe(['original_wordpress_url' => 'https://93.184.216.34/x.png', 'alt' => 'From the first pass']);
    Http::assertSentCount(1);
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

/**
 * Fill in an asset's empty fields when its file is stored, as a site's own listener does.
 *
 * @param  array<string, mixed>  $values  The values read from the file
 */
function nestedUploadSiteFills(array $values): void
{
    Event::listen([AssetUploaded::class, AssetReuploaded::class], static function (AssetUploaded|AssetReuploaded $event) use ($values): void {
        $asset = $event->asset;
        \assert($asset instanceof Asset);

        foreach ($values as $field => $value) {
            // Leave a field that already holds something
            if ($asset->get($field) === null) {
                $asset->set($field, $value);
            }
        }

        $asset->save();
    });
}

/**
 * A one-second silent WAV file.
 */
function nestedUploadWav(): string
{
    $samples = \str_repeat("\x80", 8000);

    return 'RIFF'.\pack('V', 36 + \strlen($samples)).'WAVEfmt '.\pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8)
        .'data'.\pack('V', \strlen($samples)).$samples;
}

it('keeps what the site fills in when a new image is stored (#1261)', function (): void {
    nestedUploadSiteFills(['copyright' => 'From the file']);

    nestedUploadDownloadAgain(nestedUploadPng());

    expect(nestedUploadMetaData())->toBe([
        'copyright' => 'From the file',
        'original_wordpress_url' => 'https://93.184.216.34/x.png',
    ]);
});

it('keeps what the site fills in when audio is stored or replaced, and leaves its length to Statamic (#1261)', function (): void {
    Http::fake(static fn () => Http::response(nestedUploadWav(), 200));
    nestedUploadSiteFills(['copyright' => 'From the file']);
    $expected = ['copyright' => 'From the file', 'original_wordpress_url' => 'https://93.184.216.34/x.wav'];

    // The first pass stores the file and the second replaces it
    foreach (['new', 'replaced'] as $pass) {
        AssetDownloader::forgetWrittenAssets();
        (new AssetDownloader)->download('https://93.184.216.34/x.wav', 'news/x.wav', 'nested_upload', new BufferedOutput, 60, 1);
        $asset = AssetFacade::find('nested_upload::news/x.wav');
        \assert($asset instanceof Asset);
        $data = $asset->data();
        \assert($data instanceof Collection);

        expect($data->all())->toBe($expected, $pass)
            ->and($asset->duration())->toEqual(1);
    }
});

it('replaces an earlier run\'s details with what the site reads from the new file (#1261)', function (): void {
    nestedUploadDownloadAgain(nestedUploadPng());
    $asset = AssetFacade::find('nested_upload::news/x.png');
    \assert($asset instanceof Asset);
    $asset->set('copyright', 'From the old file');
    $asset->set('usage_terms', 'Only the old file had these');
    $asset->save();
    AssetDownloader::forgetWrittenAssets();
    nestedUploadSiteFills(['copyright' => 'From the new file']);

    nestedUploadDownloadAgain(nestedUploadPng().'changed');

    expect(nestedUploadMetaData())->toBe([
        'copyright' => 'From the new file',
        'original_wordpress_url' => 'https://93.184.216.34/x.png',
    ]);
});

it('keeps this run\'s details over what the site writes when the file is replaced (#1261)', function (): void {
    nestedUploadDownloadAgain(nestedUploadPng());
    $asset = AssetFacade::find('nested_upload::news/x.png');
    \assert($asset instanceof Asset);
    $asset->set('alt', 'From the first pass');
    $asset->save();

    // This listener overwrites a field whether or not it is empty
    Event::listen(AssetReuploaded::class, static function (AssetReuploaded $event): void {
        \assert($event->asset instanceof Asset);
        $event->asset->set('alt', 'From the file');
        $event->asset->set('copyright', 'From the file');
        $event->asset->save();
    });

    nestedUploadDownloadAgain(nestedUploadPng(), 'https://93.184.216.34/a/x.png');
    $data = nestedUploadMetaData();

    expect($data['alt'] ?? null)->toBe('From the first pass')
        ->and($data['copyright'] ?? null)->toBe('From the file');
});

it('lets WordPress details win over what the site fills in (#1261)', function (): void {
    $images = AssetContainer::make('images');
    \assert($images instanceof ConcreteAssetContainer);
    $images->disk('nested_upload');
    $images->save();
    Http::fake(static fn () => Http::response(nestedUploadPng(), 200));
    nestedUploadSiteFills(['title' => 'File title', 'alt' => 'File alt', 'caption' => 'File caption', 'copyright' => 'From the file']);

    (new AssetDownloader)->download('https://93.184.216.34/x.png', 'news/x.png', 'images', new BufferedOutput, 60, 1);
    (new MetadataSetter)->setFileMetadata('news/x.png', 'images', null, 'WordPress title');
    (new MetadataSetter)->setImageMetadata('news/x.png', 'images', 'WordPress alt', 'WordPress caption');
    $data = nestedUploadMetaData();

    expect($data['title'] ?? null)->toBe('WordPress title')
        ->and($data['alt'] ?? null)->toBe('WordPress alt')
        ->and($data['caption'] ?? null)->toBe('WordPress caption')
        ->and($data['copyright'] ?? null)->toBe('From the file');
});

it('puts the old details back when the replacement fails after the file is written (#1261)', function (): void {
    nestedUploadDownloadAgain(nestedUploadPng());
    $asset = AssetFacade::find('nested_upload::news/x.png');
    \assert($asset instanceof Asset);
    $asset->set('alt', 'Kept');
    $asset->save();
    AssetDownloader::forgetWrittenAssets();
    Event::listen(AssetReuploaded::class, static function (): never {
        throw new RuntimeException('The thumbnail could not be written.');
    });

    $saved = nestedUploadDownloadAgain(nestedUploadPng());

    expect($saved)->toBeNull()
        ->and(nestedUploadMetaData())->toBe(['original_wordpress_url' => 'https://93.184.216.34/x.png', 'alt' => 'Kept']);
});

describe('a file an earlier run stored (#1271)', function (): void {
    /**
     * Serve bytes at every address as a server that answers conditional requests does.
     *
     * @param  string  $bytes  The file the server holds
     * @param  array<array-key, mixed>  $headers  What it sends with the file, `ETag` first when both are sent
     */
    function nestedUploadServe(string $bytes, array $headers): void
    {
        // Replaces the last server, since the first fake that matches answers
        Http::swap(new Factory);
        Http::fake(static function (Request $request) use ($bytes, $headers) {
            $asked = ['ETag' => 'If-None-Match', 'Last-Modified' => 'If-Modified-Since'];

            foreach ($headers as $name => $value) {
                if (isset($asked[$name]) && $request->header($asked[$name]) === [$value]) {
                    return Http::response('', 304, $headers);
                }
            }

            return Http::response($bytes, 200, $headers);
        });
    }

    /**
     * Import `x.png` in a run of its own.
     *
     * @param  string  $url  The address
     * @return array{?string, list<string>, list<int>} The saved path, the console lines and each answer's status
     */
    function nestedUploadNewRun(string $url = 'https://93.184.216.34/x.png'): array
    {
        AssetDownloader::forgetWrittenAssets();
        $output = new BufferedOutput;
        $before = \count(Http::recorded());
        $saved = (new AssetDownloader)->download($url, 'news/x.png', 'nested_upload', $output, 60, 1);
        $statuses = [];

        foreach (Http::recorded()->slice($before) as $record) {
            \assert(\is_array($record) && $record[1] instanceof Response);
            $statuses[] = $record[1]->status();
        }

        return [$saved, \array_values(\array_filter(\array_map(static fn (string $line): string => \trim($line, " -\r"), \explode("\n", $output->fetch())), static fn (string $line): bool => $line !== '')), $statuses];
    }

    /**
     * Edit the stored asset's data as a person would.
     *
     * @param  array<string, mixed>  $values  The values set
     */
    function nestedUploadEdit(array $values): void
    {
        $asset = AssetFacade::find('nested_upload::news/x.png');
        \assert($asset instanceof Asset);

        foreach ($values as $field => $value) {
            $asset->set($field, $value);
        }

        $asset->save();
    }

    /**
     * The record an asset holds of the one-pixel PNG.
     *
     * @param  array<array-key, mixed>  $identifier  The identifier, by its key
     * @param  array<string, mixed>  $details  What the site read from the file
     * @return array<array-key, mixed>
     */
    function nestedUploadRecord(array $identifier, array $details = []): array
    {
        return ['url' => 'https://93.184.216.34/x.png', ...$identifier, 'size' => \strlen(nestedUploadPng()), 'details' => $details];
    }

    $kept = 'The source file has not changed. Keeping the stored file.';

    it('keeps the stored file of an unchanged source, and drops an edit by hand', function (array $headers, array $identifier) use ($kept): void {
        nestedUploadSiteFills(['copyright' => 'From the file']);
        nestedUploadServe(nestedUploadPng(), $headers);
        nestedUploadNewRun();
        $expected = [
            'copyright' => 'From the file',
            'original_wordpress_url' => 'https://93.184.216.34/x.png',
            'wordpress_source_file' => nestedUploadRecord($identifier, ['copyright' => 'From the file']),
        ];
        expect(nestedUploadMetaData())->toBe($expected);
        nestedUploadEdit(['alt' => 'By hand', 'copyright' => 'By hand']);
        $file = nestedUploadDiskRoot().'/news/x.png';
        \touch($file, 1_000_000_000);

        // The record is kept as well, so the run after this one does not download it either
        foreach (['second', 'third'] as $run) {
            expect(nestedUploadNewRun())->toBe(['news/x.png', [$kept], [304]], $run)
                ->and(nestedUploadMetaData())->toBe($expected, $run);
        }

        \clearstatcache();
        expect(\filemtime($file))->toBe(1_000_000_000)
            ->and(\file_get_contents($file))->toBe(nestedUploadPng())
            ->and(FailedAssetCollector::getFailedUrls())->toBe([]);
    })->with([
        'an ETag' => [['ETag' => '"one"'], ['etag' => '"one"']],
        'a date' => [['Last-Modified' => 'Wed, 01 Jan 2025 00:00:00 GMT'], ['last_modified' => 'Wed, 01 Jan 2025 00:00:00 GMT']],
        'both, of which the ETag is used' => [['ETag' => '"one"', 'Last-Modified' => 'Wed, 01 Jan 2025 00:00:00 GMT'], ['etag' => '"one"']],
    ]);

    it('replaces the stored file when the source changed, and records the new one', function (): void {
        nestedUploadServe(nestedUploadPng(), ['ETag' => '"one"']);
        nestedUploadNewRun();
        nestedUploadServe(nestedUploadPng().'changed', ['ETag' => '"two"']);

        expect(nestedUploadNewRun())->toBe(['news/x.png', ['Asset replaced successfully.'], [200]])
            ->and(\file_get_contents(nestedUploadDiskRoot().'/news/x.png'))->toBe(nestedUploadPng().'changed')
            ->and(nestedUploadMetaData()['wordpress_source_file'] ?? null)
            ->toBe([...nestedUploadRecord(['etag' => '"two"']), 'size' => \strlen(nestedUploadPng().'changed')])
            ->and(nestedUploadNewRun()[2])->toBe([304]);
    });

    it('writes the details of the import on a run that keeps the file', function (): void {
        nestedUploadServe(nestedUploadPng(), ['ETag' => '"one"']);
        nestedUploadNewRun();
        nestedUploadEdit(['title' => 'By hand']);
        nestedUploadNewRun();

        (new MetadataSetter)->setFileMetadata('news/x.png', 'nested_upload', null, 'WordPress title');

        expect(nestedUploadMetaData())->toBe([
            'original_wordpress_url' => 'https://93.184.216.34/x.png',
            'wordpress_source_file' => nestedUploadRecord(['etag' => '"one"']),
            'title' => 'WordPress title',
        ])
            // Writing the details keeps the record
            ->and(nestedUploadNewRun()[2])->toBe([304]);
    });

    it('does not ask again within a run about a file it kept', function (): void {
        nestedUploadServe(nestedUploadPng(), ['ETag' => '"one"']);
        nestedUploadNewRun();
        nestedUploadNewRun();
        nestedUploadEdit(['alt' => 'From this run']);

        (new AssetDownloader)->download('https://93.184.216.34/x.png', 'news/x.png', 'nested_upload', new BufferedOutput, 60, 1);

        expect(Http::recorded())->toHaveCount(2)
            ->and(nestedUploadMetaData()['alt'] ?? null)->toBe('From this run');
    });

    it('downloads a file whose server sent nothing to identify it', function (): void {
        nestedUploadServe(nestedUploadPng(), []);
        nestedUploadNewRun();

        expect(nestedUploadMetaData())->toBe(['original_wordpress_url' => 'https://93.184.216.34/x.png'])
            ->and(nestedUploadNewRun())->toBe(['news/x.png', ['Asset replaced successfully.'], [200]]);
    });

    it('downloads a file with no usable record', function (mixed $record): void {
        nestedUploadServe(nestedUploadPng(), ['ETag' => '"one"']);
        nestedUploadNewRun();
        nestedUploadEdit(['wordpress_source_file' => $record]);

        expect(nestedUploadNewRun()[2])->toBe([200])
            ->and(nestedUploadMetaData()['wordpress_source_file'] ?? null)->toBe(nestedUploadRecord(['etag' => '"one"']));
    })->with([
        'not a record' => ['"one"'],
        'no address' => [\array_diff_key(nestedUploadRecord(['etag' => '"one"']), ['url' => null])],
        'no identifier' => [nestedUploadRecord([])],
        'an empty identifier' => [nestedUploadRecord(['etag' => ''])],
        'an identifier that is not text' => [nestedUploadRecord(['etag' => 1])],
        'no size' => [\array_diff_key(nestedUploadRecord(['etag' => '"one"']), ['size' => null])],
        'no details' => [\array_diff_key(nestedUploadRecord(['etag' => '"one"']), ['details' => null])],
    ]);

    it('downloads another address without asking about the stored file', function (): void {
        nestedUploadServe(nestedUploadPng(), ['ETag' => '"one"']);
        nestedUploadNewRun();

        expect(nestedUploadNewRun('https://93.184.216.34/a/x.png')[2])->toBe([200])
            ->and(nestedUploadNewRun('https://93.184.216.34/a/x.png')[2])->toBe([304]);
    });

    it('downloads again a file that is missing from the disk or was replaced by hand', function (?string $bytes): void {
        nestedUploadServe(nestedUploadPng(), ['ETag' => '"one"']);
        nestedUploadNewRun();
        $file = nestedUploadDiskRoot().'/news/x.png';
        $bytes === null ? \unlink($file) : \file_put_contents($file, $bytes);

        expect(nestedUploadNewRun()[2])->toBe([200])
            ->and(\file_get_contents($file))->toBe(nestedUploadPng());
    })->with(['missing' => [null], 'replaced' => ['another file']]);

    it('asks for the original again after an optimized copy was served', function (): void {
        nestedUploadServe(nestedUploadPng(), ['ETag' => '"one"', 'cf-polished' => 'origSize=900']);
        nestedUploadNewRun();

        expect(nestedUploadMetaData())->toBe(['original_wordpress_url' => 'https://93.184.216.34/x.png'])
            ->and(nestedUploadNewRun()[2])->toBe([200]);
    });

    it('records nothing for a file replaced beside details the same run wrote', function (): void {
        nestedUploadServe(nestedUploadPng(), ['ETag' => '"one"']);
        nestedUploadNewRun();
        nestedUploadEdit(['alt' => 'From the first pass']);

        // Another address in the same run
        (new AssetDownloader)->download('https://93.184.216.34/a/x.png', 'news/x.png', 'nested_upload', new BufferedOutput, 60, 1);

        expect(nestedUploadMetaData())->toBe(['original_wordpress_url' => 'https://93.184.216.34/a/x.png', 'alt' => 'From the first pass']);
    });

    it('asks a host that refuses the changed address about the file at the plain one', function () use ($kept): void {
        nestedUploadServe(nestedUploadPng(), ['ETag' => '"one"']);
        nestedUploadNewRun();
        Http::swap(new Factory);
        Http::fake(static fn (Request $request) => \str_contains($request->url(), '?')
            ? Http::response('', 403)
            : Http::response('', $request->header('If-None-Match') === ['"one"'] ? 304 : 500));

        expect(nestedUploadNewRun())->toBe(['news/x.png', [$kept], [403, 304]]);
    });

    it('fails a download that a server calls unchanged without being asked', function (): void {
        Http::fake(static fn () => Http::response('', 304));

        expect(nestedUploadNewRun()[0])->toBeNull()
            ->and(FailedAssetCollector::getFailedUrls())->toBe(['https://93.184.216.34/x.png']);
    });
});
