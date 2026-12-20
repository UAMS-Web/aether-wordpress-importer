<?php

declare(strict_types=1);

/**
 * Tests the small files that stand in for the live downloads of the
 * `tests/Feature` import files (#882).
 *
 * @command  php vendor/bin/pest tests/Integration/DownloadFakesTest.php
 */

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\DownloadFakes;

uses(StatamicTestCase::class);

it('answers each download, repeats included, with a file of its type', function (string $url, string $type): void {
    DownloadFakes::register([$url]);

    // The importer streams each download to a file, and judges its type from the bytes
    foreach (['first', 'second'] as $download) {
        $path = (string) tempnam(sys_get_temp_dir(), 'fake');

        try {
            $response = Http::sink($path)->get($url);

            expect($response->header('Content-Type'))->toBe($type)
                ->and(mime_content_type($path))->toBe($type, $download);
        } finally {
            unlink($path);
        }
    }
})->with([
    'image' => ['https://faked.test/a.jpg', 'image/jpeg'],
    'document' => ['https://faked.test/a.pdf', 'application/pdf'],
    'audio' => ['https://faked.test/a.mp3', 'audio/mpeg'],
]);

it('answers only the exact address', function (): void {
    DownloadFakes::register(['https://faked.test/a.jpg']);

    expect(static fn () => Http::get('https://faked.test/b.jpg'))->toThrow(StrayRequestException::class);
});

it('refuses a type it has no file for', function (): void {
    expect(static fn () => DownloadFakes::register(['https://faked.test/a.zip']))
        ->toThrow(LogicException::class, 'https://faked.test/a.zip');
});
