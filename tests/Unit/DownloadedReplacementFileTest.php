<?php

declare(strict_types=1);

/**
 * Unit tests for the downloaded file an existing asset takes in place (#820).
 *
 * @command  php vendor/bin/pest tests/Unit/DownloadedReplacementFileTest.php
 */

use Illuminate\Contracts\Filesystem\Filesystem;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\DownloadedReplacementFile;

/**
 * A disk that records the stream each write was handed, and answers with the given result.
 */
final class DownloadedReplacementFileDisk
{
    /**
     * The path, the contents read and the stream of each write.
     *
     * @var list<array{mixed, mixed, mixed}>
     */
    public array $puts = [];

    /**
     * A mocked disk whose put() records its arguments and returns the given result.
     *
     * @param  bool  $result  What put() returns
     * @return Filesystem The disk
     */
    public function disk(bool $result): Filesystem
    {
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('put')->andReturnUsing(function (mixed $path, mixed $contents) use ($result): bool {
            $this->puts[] = [$path, \is_resource($contents) ? \stream_get_contents($contents) : $contents, $contents];

            return $result;
        });
        \assert($disk instanceof Filesystem);

        return $disk;
    }
}

/**
 * A temporary file holding the given bytes.
 *
 * @param  string  $bytes  The contents
 * @return string The path
 */
function downloadedReplacementFilePath(string $bytes): string
{
    $path = \tempnam(\sys_get_temp_dir(), 'drf_');

    if (! \is_string($path)) {
        throw new RuntimeException('No temporary file.');
    }

    \file_put_contents($path, $bytes);

    return $path;
}

afterEach(function (): void {
    Mockery::close();
});

it('answers with the download\'s path and the replaced asset\'s name and extension', function (): void {
    $file = new DownloadedReplacementFile('/tmp/wp_import_abc', 'news/photo.jpg');

    expect($file->path())->toBe('/tmp/wp_import_abc')
        ->and($file->basename())->toBe('photo.jpg')
        ->and($file->extension())->toBe('jpg');
});

it('writes the download to the asset\'s path, and closes the file it read', function (): void {
    $source = downloadedReplacementFilePath('bytes');
    $recorder = new DownloadedReplacementFileDisk;

    (new DownloadedReplacementFile($source, 'news/photo.jpg'))->writeTo($recorder->disk(true), 'news/photo.jpg');
    \unlink($source);

    expect(\array_map(static fn (array $put): array => [$put[0], $put[1]], $recorder->puts))->toBe([['news/photo.jpg', 'bytes']])
        ->and(\is_resource($recorder->puts[0][2] ?? null))->toBeFalse();
});

it('closes the file it read when the write fails', function (): void {
    $source = downloadedReplacementFilePath('bytes');
    $recorder = new DownloadedReplacementFileDisk;

    expect(static fn () => (new DownloadedReplacementFile($source, 'news/photo.jpg'))->writeTo($recorder->disk(false), 'news/photo.jpg'))
        ->toThrow(RuntimeException::class, "The downloaded file could not be written to the asset's path.");

    \unlink($source);

    expect(\is_resource($recorder->puts[0][2] ?? null))->toBeFalse();
});

it('names a download it cannot open, and writes nothing', function (): void {
    $source = \sys_get_temp_dir().'/drf-missing-'.\bin2hex(\random_bytes(4));
    $recorder = new DownloadedReplacementFileDisk;

    expect(static fn () => (new DownloadedReplacementFile($source, 'news/photo.jpg'))->writeTo($recorder->disk(true), 'news/photo.jpg'))
        ->toThrow(RuntimeException::class, "The downloaded file '{$source}' could not be opened.")
        ->and($recorder->puts)->toBe([]);
});

it('refuses an asset path that is not a string', function (): void {
    $recorder = new DownloadedReplacementFileDisk;

    expect(static fn () => (new DownloadedReplacementFile('/tmp/wp_import_abc', 'news/photo.jpg'))->writeTo($recorder->disk(true), 5))
        ->toThrow(RuntimeException::class, 'The asset path to write the downloaded file to is not a string.')
        ->and($recorder->puts)->toBe([]);
});
