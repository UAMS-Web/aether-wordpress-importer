<?php

declare(strict_types=1);

/**
 * Tests that an overwrite import keeps the details of an image it knows by its address alone (#1357).
 *
 * The rich text of a location or a provider is converted without the export's attachments, so
 * nothing says what WordPress has for an image in it. A listener stands in for the site's own,
 * which gives an image without a title one read from the file.
 *
 * Hosts are public IP literals, so the egress guard allows them without a DNS lookup and the
 * suite stays offline.
 *
 * @command  php vendor/bin/pest tests/Integration/UnreadImageDetailsTest.php
 */

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer as ConcreteAssetContainer;
use Statamic\Events\AssetReuploaded;
use Statamic\Events\AssetSaved;
use Statamic\Events\AssetUploaded;
use Statamic\Facades\Asset as AssetFacade;
use Statamic\Facades\AssetContainer;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetDownloader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\FailedAssetCollector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\SameSitePolicy;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\UnreadImageDetails;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImageProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\RichTextFieldSets;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * The root of the disk behind the test's asset containers.
 */
function unreadImageDiskRoot(): string
{
    return \str_replace('\\', '/', \sys_get_temp_dir()).'/wordpress-importer-unread-image-'.\getmypid();
}

beforeEach(function (): void {
    Sleep::fake();
    FailedAssetCollector::clearFailedUrls();
    unreadImageNewRun();
    File::deleteDirectory(unreadImageDiskRoot());

    foreach (['images', 'files'] as $handle) {
        File::ensureDirectoryExists(unreadImageDiskRoot().'/'.$handle);
        config(["filesystems.disks.unread_{$handle}" => ['driver' => 'local', 'root' => unreadImageDiskRoot().'/'.$handle]]);
        $container = AssetContainer::make($handle);
        \assert($container instanceof ConcreteAssetContainer);
        $container->disk("unread_{$handle}");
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
    unreadImageNewRun();

    foreach (['images', 'files'] as $handle) {
        AssetContainer::find($handle)?->delete();
    }

    File::deleteDirectory(unreadImageDiskRoot());
});

/**
 * Start a run of its own.
 */
function unreadImageNewRun(): void
{
    AssetDownloader::forgetWrittenAssets();
    AssetImporter::clearFileCache();
}

/**
 * The address of a file.
 *
 * @param  string  $file  The file name
 */
function unreadImageUrl(string $file): string
{
    return "https://93.184.216.34/wp-content/uploads/2020/01/{$file}";
}

/**
 * Import an image as one in page content is, with what its attachment holds.
 *
 * @param  string  $file  The file name
 * @param  string  $title  The title WordPress has
 * @param  string  $alt  The alternative text WordPress has
 * @param  ?AssetImporter  $importer  The run's importer, or null for one of its own
 */
function unreadImageKnown(string $file, string $title = 'Main Entrance', string $alt = 'The main entrance', ?AssetImporter $importer = null): void
{
    $rss = \simplexml_load_string(
        '<rss xmlns:wp="http://wordpress.org/export/1.2/"><item>'
        ."<title>{$title}</title><link>https://93.184.216.34/main-entrance/</link><wp:post_id>5</wp:post_id><wp:post_type>attachment</wp:post_type>"
        .'<wp:attachment_url>'.unreadImageUrl($file).'</wp:attachment_url>'
        ."<wp:postmeta><wp:meta_key>_wp_attachment_image_alt</wp:meta_key><wp:meta_value>{$alt}</wp:meta_value></wp:postmeta></item></rss>"
    );
    \assert($rss instanceof SimpleXMLElement && $rss->item instanceof SimpleXMLElement);

    ($importer ?? new AssetImporter('https://93.184.216.34'))->importImage('5', 'news', [$rss->item], new BufferedOutput);
}

/**
 * Convert an image in rich text that is read without attachments.
 *
 * @param  string  $file  The file name
 * @param  ?AssetImporter  $importer  The run's importer, or null for one of its own
 * @return array<int|string, mixed> The image set
 */
function unreadImageInRichText(string $file, ?AssetImporter $importer = null): array
{
    $set = (new ImageProcessor)->processImage(
        '<img src="'.unreadImageUrl($file).'" alt="">',
        'news',
        $importer ?? new AssetImporter('https://93.184.216.34'),
        new BufferedOutput
    );
    \assert($set !== null);

    return $set;
}

/**
 * The one asset in a container.
 *
 * @param  string  $container  The container
 */
function unreadImageAsset(string $container = 'images'): Asset
{
    $assets = AssetFacade::whereContainer($container);
    expect($assets)->toHaveCount(1);
    $asset = $assets->first();
    \assert($asset instanceof Asset);

    return $asset;
}

/**
 * The details of the one image that come from its attachment.
 *
 * @return array<string, mixed>
 */
function unreadImageDetails(): array
{
    return UnreadImageDetails::of(unreadImageAsset());
}

it('leaves the details of an image as they were when the field cannot hold it', function (string $file): void {
    unreadImageKnown($file);
    $asset = unreadImageAsset();
    $asset->set('caption', 'Seen from the street');
    $asset->set('creator', 'A Photographer');
    $asset->save();
    unreadImageNewRun();

    $converted = RichTextFieldSets::withoutOtherSets([unreadImageInRichText($file)], []);

    expect($converted)->toBe(['content' => [], 'removed' => ["the image 'news/2020-01-{$file}'"]])
        ->and(unreadImageDetails())->toBe([
            'alt' => 'The main entrance',
            'caption' => 'Seen from the street',
            'creator' => 'A Photographer',
            'exempt_from_alt' => false,
            'title' => 'Main Entrance',
            'wordpress_attachment_page_url' => 'https://93.184.216.34/main-entrance/',
        ])
        ->and(unreadImageAsset()->get('original_wordpress_url'))->toBe(unreadImageUrl($file));
})->with([
    'an unchanged file' => ['photo.png'],
    'a file downloaded again' => ['untagged.png'],
]);

it('leaves the details of an image that comes up again in the same run', function (): void {
    unreadImageKnown('photo.png');
    unreadImageNewRun();
    $importer = new AssetImporter('https://93.184.216.34');
    unreadImageInRichText('photo.png', $importer);
    AssetImporter::clearFileCache();
    $saves = 0;
    Event::listen(AssetSaved::class, static function () use (&$saves): void {
        $saves++;
    });
    unreadImageInRichText('photo.png', $importer);

    // The one save is of the source address. Nothing was lost, so nothing is given back
    expect(unreadImageDetails())->toMatchArray(['alt' => 'The main entrance', 'title' => 'Main Entrance'])
        ->and($saves)->toBe(1);
});

it('replaces the kept details once the import reads the image itself', function (string $file, string $title, string $alt, array $expected): void {
    unreadImageKnown($file);
    unreadImageNewRun();
    $importer = new AssetImporter('https://93.184.216.34');
    unreadImageInRichText($file, $importer);
    unreadImageKnown($file, $title, $alt, $importer);

    expect(unreadImageDetails())->toBe([
        ...$expected,
        'wordpress_attachment_page_url' => 'https://93.184.216.34/main-entrance/',
    ]);
})->with([
    'an unchanged file' => ['photo.png'],
    'a file downloaded again' => ['untagged.png'],
])->with([
    'new values' => ['Front Door', 'The front door', ['alt' => 'The front door', 'exempt_from_alt' => false, 'title' => 'Front Door']],
    'values WordPress dropped' => ['', '', ['exempt_from_alt' => false, 'title' => '173298436']],
]);

it('replaces the kept details of each image, not only of the last one', function (): void {
    unreadImageKnown('photo.png');
    AssetImporter::clearFileCache();
    unreadImageKnown('other.png', 'Side Entrance', 'The side entrance');
    unreadImageNewRun();
    $importer = new AssetImporter('https://93.184.216.34');
    unreadImageInRichText('photo.png', $importer);
    unreadImageInRichText('other.png', $importer);
    unreadImageKnown('photo.png', 'Front Door', '', $importer);

    expect(UnreadImageDetails::of(AssetFacade::find('images::news/2020-01-photo.png')))->toBe([
        'exempt_from_alt' => false,
        'title' => 'Front Door',
        'wordpress_attachment_page_url' => 'https://93.184.216.34/main-entrance/',
    ])->and(UnreadImageDetails::of(AssetFacade::find('images::news/2020-01-other.png')))->toMatchArray(['alt' => 'The side entrance', 'title' => 'Side Entrance']);
});

it('writes what the import does know of an image found by its address', function (): void {
    unreadImageKnown('photo.png');
    unreadImageNewRun();
    (new AssetImporter('https://93.184.216.34'))->importFile(
        unreadImageUrl('photo.png'),
        'news',
        new BufferedOutput,
        'images',
        SameSitePolicy::ALWAYS_IMPORT,
        null,
        'Front Door',
        null,
        'https://93.184.216.34/front-door/'
    );

    expect(unreadImageDetails())->toBe([
        'alt' => 'The main entrance',
        'exempt_from_alt' => false,
        'title' => 'Front Door',
        'wordpress_attachment_page_url' => 'https://93.184.216.34/front-door/',
    ]);
});

it('gives nothing back where the import read the attachment, or to a file that is no image', function (string $container, ?array $metadata): void {
    $import = static fn (?array $metadata): ?string => (new AssetImporter('https://93.184.216.34'))->importFile(
        unreadImageUrl('photo.png'),
        'news',
        new BufferedOutput,
        $container,
        SameSitePolicy::ALWAYS_IMPORT,
        null,
        null,
        $metadata
    );
    $import(null);
    $asset = unreadImageAsset($container);
    $asset->set('alt', 'The main entrance');
    $asset->save();
    unreadImageNewRun();
    $import($metadata);

    expect(unreadImageAsset($container)->get('alt'))->toBeNull();
})->with([
    'an attachment with no alternative text' => ['images', []],
    'a linked file' => ['files', null],
]);

it('gives an additional file none of the details of the one it stands beside', function (): void {
    unreadImageKnown('photo.png');
    unreadImageNewRun();
    $importer = new AssetImporter('https://93.184.216.34');
    $importer->setAssetOverwriteBehavior('Create an additional file');
    unreadImageInRichText('photo.png', $importer);

    $added = AssetFacade::find('images::news/2020-01-photo-1.png');
    \assert($added instanceof Asset);

    expect(UnreadImageDetails::of($added))->toBe(['title' => '173298436'])
        ->and($added->get('original_wordpress_url'))->toBe(unreadImageUrl('photo.png'));
});

it('gives back and takes back only what differs, saving the image once each time', function (): void {
    unreadImageKnown('photo.png');
    $id = 'images::news/2020-01-photo.png';
    $asset = unreadImageAsset();
    $asset->set('caption', 'From the file');
    $asset->save();
    $before = unreadImageDetails();
    $saves = 0;
    Event::listen(AssetSaved::class, static function () use (&$saves): void {
        $saves++;
    });

    // The first detail is the same, and the one after the last that differs is absent
    $details = new UnreadImageDetails;
    $details->keep($id, ['alt' => 'The main entrance', 'caption' => 'Seen from the street', 'creator' => 'A Photographer']);

    expect(unreadImageDetails())->toMatchArray(['alt' => 'The main entrance', 'caption' => 'Seen from the street', 'creator' => 'A Photographer'])
        ->and($saves)->toBe(1);

    $details->drop($id);

    expect(unreadImageDetails())->toBe($before)
        ->and($saves)->toBe(2);

    // Each detail is taken back once
    $details->drop($id);

    expect($saves)->toBe(2);
});

it('reads and writes nothing for an image that is not there', function (): void {
    $details = new UnreadImageDetails;
    $details->keep('images::news/none.png', ['alt' => 'None']);
    $details->drop('images::news/none.png');

    expect(UnreadImageDetails::of(null))->toBe([])
        ->and(AssetFacade::whereContainer('images'))->toHaveCount(0);
});

it('takes nothing back from an image that was removed since', function (): void {
    unreadImageKnown('photo.png');
    $asset = unreadImageAsset();
    $details = new UnreadImageDetails;
    $details->keep('images::news/2020-01-photo.png', ['alt' => 'Another text']);
    expect(unreadImageAsset()->get('alt'))->toBe('Another text');
    $asset->delete();
    $details->drop('images::news/2020-01-photo.png');

    expect(AssetFacade::whereContainer('images'))->toHaveCount(0);
});
