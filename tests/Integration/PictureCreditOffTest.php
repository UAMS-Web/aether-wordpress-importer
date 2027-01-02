<?php

declare(strict_types=1);

/**
 * Tests that an imported picture or gallery says its credit is off (#1428), where the
 * site's fieldset has the switch for it.
 *
 * @command  php vendor/bin/pest tests/Integration/PictureCreditOffTest.php
 */

use Illuminate\Support\Facades\Http;
use Statamic\Facades\Fieldset;
use Statamic\Fields\Fieldset as FieldsetContents;
use Symfony\Component\Console\Output\NullOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\GalleryParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Tiptap\Nodes\Set;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImageProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\GalleryShortcodeProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\ImageProcessor\BardSetBuilder;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\ImageProcessor\MediaCreditSwitch;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\TextProcessor;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\FakeAssetImporter;

uses(StatamicTestCase::class);

covers(MediaCreditSwitch::class, BardSetBuilder::class, GalleryParser::class, GalleryShortcodeProcessor::class, ImageProcessor::class, Set::class);

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearEntryData();
    ProcessingContext::clearWordPressPageLink();
});

/**
 * Give the site one fieldset of the page builder.
 *
 * @param  string  $name  Its name, such as `uamsweb_set_image`
 * @param  string  $field  The handle of its one field
 */
function pictureCreditSite(string $name, string $field): void
{
    $fieldset = new FieldsetContents;
    $fieldset->setHandle("aether-page-builder::{$name}");
    $fieldset->setContents(['fields' => [['handle' => $field, 'field' => ['type' => 'toggle']]]]);

    Fieldset::shouldReceive('exists')->andReturnUsing(static fn (string $handle): bool => $handle === "aether-page-builder::{$name}");
    Fieldset::shouldReceive('findOrFail')->with("aether-page-builder::{$name}")->andReturn($fieldset);
}

/**
 * What an import writes for a picture or a gallery.
 *
 * @param  string  $from  Where it comes from in WordPress
 * @return mixed The values of the image set, or the gallery block
 */
function pictureCreditImport(string $from): mixed
{
    Http::fake(['*' => Http::response('', 404)]);

    $importer = new FakeAssetImporter(imported: 'health/pic.png', baseBlogUrl: 'https://example.test');
    $image = '<figure class="wp-block-image"><img src="https://example.test/wp-content/uploads/pic.png" class="wp-image-42"></figure>';
    $output = new NullOutput;

    return match ($from) {
        'a picture' => data_get(new ImageProcessor()->processImage($image, 'default', $importer, $output), 'attrs.values'),
        'a picture in a text' => data_get(TextProcessor::processForBard("<!-- wp:image {\"id\":42} -->{$image}<!-- /wp:image -->", 'default', $importer, $output, true), '0.attrs.values'),
        'a gallery shortcode' => new GalleryShortcodeProcessor()->toPageBuilderBlock(['ids' => '1,2'], 'default', $importer, $output),
        default => new GalleryParser()->parse(['data' => ['gallery_heading' => 'Photos', 'gallery_images' => ['1', '2']]], 'default', $importer, $output),
    };
}

it('writes the credit as off', function (string $from, string $fieldset): void {
    pictureCreditSite($fieldset, 'display_media_credit');

    // Read with an identity check: an empty text would also count as false in `toHaveKey()`
    expect(data_get(pictureCreditImport($from), 'display_media_credit'))->toBeFalse();
})->with([
    ['a picture', 'uamsweb_set_image'],
    ['a picture in a text', 'uamsweb_set_image'],
    ['a gallery shortcode', 'uamsweb_block_gallery'],
    ['a gallery block', 'uamsweb_block_gallery'],
]);

it('writes nothing where the fieldset lacks the switch', function (string $from, string $fieldset, string $field): void {
    pictureCreditSite($fieldset, $field);

    expect(pictureCreditImport($from))->toBeArray()->toHaveKey('type')->not->toHaveKey('display_media_credit');
})->with([
    'a picture, with another field' => ['a picture', 'uamsweb_set_image', 'caption'],
    'a picture, with the switch on galleries only' => ['a picture', 'uamsweb_block_gallery', 'display_media_credit'],
    'a shortcode, with the switch on pictures only' => ['a gallery shortcode', 'uamsweb_set_image', 'display_media_credit'],
    'a gallery block, with the switch on pictures only' => ['a gallery block', 'uamsweb_set_image', 'display_media_credit'],
]);
