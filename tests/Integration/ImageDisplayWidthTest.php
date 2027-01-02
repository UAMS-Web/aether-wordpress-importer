<?php

declare(strict_types=1);

/**
 * Tests that the importer keeps the width WordPress prints an image at (#1420),
 * where the site's image set has a field for it.
 *
 * @command  php vendor/bin/pest tests/Integration/ImageDisplayWidthTest.php
 */

use PHPUnit\Framework\MockObject\Stub;
use Statamic\Facades\Fieldset;
use Statamic\Fields\Fieldset as FieldsetContents;
use Symfony\Component\Console\Output\NullOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImageProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\ImageProcessor\BardSetBuilder;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\ImageProcessor\DisplayWidthExtractor;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

covers(DisplayWidthExtractor::class, BardSetBuilder::class, ImageProcessor::class);

/**
 * Give the site's image set these fields.
 *
 * @param  list<string>  $handles  The handles of its fields
 */
function displayWidthImageSet(array $handles): void
{
    $fieldset = new FieldsetContents;
    $fieldset->setHandle('aether-page-builder::uamsweb_set_image');
    $fieldset->setContents(['fields' => array_map(
        static fn (string $handle): array => ['handle' => $handle, 'field' => ['type' => 'text']],
        $handles
    )]);

    Fieldset::shouldReceive('exists')->with('aether-page-builder::uamsweb_set_image')->andReturn(true);
    Fieldset::shouldReceive('findOrFail')->with('aether-page-builder::uamsweb_set_image')->andReturn($fieldset);
}

/**
 * The values of the image set the importer builds from a piece of HTML.
 *
 * @param  string  $html  The HTML
 * @param  AssetImporter&Stub  $importer  The importer, which stores every image
 * @return mixed The set's values, or null where no set was built
 */
function displayWidthValues(string $html, AssetImporter&Stub $importer): mixed
{
    $importer->method('getUploadImages')->willReturn(true);
    $importer->method('importImage')->willReturn('images/a.jpg');

    return data_get((new ImageProcessor)->processImage($html, 'default', $importer, new NullOutput), 'attrs.values');
}

it('keeps the width WordPress states for an image', function (string $attributes, ?int $width): void {
    displayWidthImageSet(['image', 'width']);

    $src = str_contains($attributes, 'src=') ? '' : 'src="https://example.edu/wp-content/uploads/a.jpg"';

    expect(displayWidthValues("<figure class=\"alignleft\"><img {$src} {$attributes} class=\"wp-image-42\"></figure>", $this::createStub(AssetImporter::class)))
        ->toBe(['type' => 'image', 'image' => 'images/a.jpg', 'align' => 'alignleft', ...($width === null ? [] : ['width' => $width])]);
})->with([
    'a style' => ['style="width:417px;height:auto"', 417],
    'a style after another property' => ['style="height: auto; WIDTH : 209.5PX !important"', 210],
    'a style with a small fraction' => ['style="width:417.4px"', 417],
    'a style before the attribute' => ['width="300" style="width:232px"', 232],
    'an attribute' => ['width="300" height="200"', 300],
    'an attribute with its unit' => ['width=" 300px "', 300],
    'an attribute beside an unrelated style' => ['width="300" style="max-width:90px;border-width:2px"', 300],
    'an attribute before the file name' => ['width="150" src="https://example.edu/wp-content/uploads/a-300x200.jpg"', 150],
    'a smaller copy of the file' => ['src="https://example.edu/wp-content/uploads/a-300x200.jpg"', 300],
    'a size inside the file name' => ['src="https://example.edu/wp-content/uploads/a-300x200-crop.jpg"', null],
    'nothing' => ['', null],
    'a style in percent, which outranks the attribute' => ['width="300" style="width:100%"', null],
    'an attribute in percent' => ['width="50%"', null],
    'a number inside another word' => ['width="calc(300px)"', null],
    'zero' => ['width="0"', null],
    'a single pixel' => ['width="1"', 1],
]);

it("stores no width where the site's image set has no field for it", function (string ...$handles): void {
    // Without a set of its own, the test reads the site as it is, which lacks the add-on
    if ($handles !== []) {
        displayWidthImageSet(array_values($handles));
    }

    expect(displayWidthValues('<img src="https://example.edu/wp-content/uploads/a.jpg" width="300" class="wp-image-42">', $this::createStub(AssetImporter::class)))
        ->toBe(['type' => 'image', 'image' => 'images/a.jpg', 'align' => 'aligncenter']);
})->with([
    'another field' => ['image', 'align'],
    'no image set' => [],
]);

it('leaves the context as it is without an image', function (): void {
    expect((new DisplayWidthExtractor)->process(['html' => 'text'], 'default', $this::createStub(AssetImporter::class), new NullOutput))
        ->toBe(['html' => 'text']);
});
