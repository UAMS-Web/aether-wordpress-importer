<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Symfony\Component\Console\Output\NullOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\SideBySideParser;
use UAMSWeb\Aether\WordPressImporter\Tests\Feature\HostTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\FakeAssetImporter;

uses(HostTestCase::class);

/**
 * Tests that the set `SideBySideParser` builds from a paragraph with a button shows the
 * button through the real Side-by-Side partial, and that one without a button renders its
 * paragraph (#1316).
 *
 * The parser emits the image as an asset path, which Statamic turns into an asset when a
 * page is served. A plain array stands in for it, so no asset container is needed.
 *
 * @command  php artisan test vendor/uams-web/aether-wordpress-importer/tests/Feature/SideBySideBlockImportRenderTest.php
 */

/**
 * Import a WordPress block and render the set through the real partial.
 *
 * @param  array<string, mixed>  $button  The block's button fields
 * @return string The HTML
 */
function sideBySideImportHtml(array $button): string
{
    $set = (new SideBySideParser)->parse(
        ['data' => [
            'side_text_layout' => 'body-only',
            'side_heading' => 'Family Doctors',
            'side_layout_body_text' => 'Find care close to home.',
            'side_image_side_image_image' => '7',
            ...$button,
        ]],
        'default',
        new FakeAssetImporter(true, 'default/photo.jpg'),
        new NullOutput
    );

    $fields = [...$set, 'image' => ['url' => '/assets/default/photo.jpg', 'alt' => 'A family']];

    $html = (string) Antlers::parse(
        '{{ partial:page_builder/_uamsweb_block_image_side_by_side }}',
        $fields + ['block' => $fields],
        true,
    );

    // `widont` puts a non-breaking space before the last word
    return str_replace('&nbsp;', ' ', $html);
}

it('shows the button of an imported paragraph with a button', function (): void {
    $html = sideBySideImportHtml([
        'side_cta_side_cta_text' => 'Find a Doctor',
        'side_cta_side_cta_url' => ['title' => '', 'url' => 'https://example.com/doctors/', 'target' => ''],
    ]);

    expect($html)->toContain('Find care close to home.')
        ->toContain('Find a Doctor')
        ->toContain('href="https://example.com/doctors/"');
});

it('shows an imported paragraph whose button has no address, without the button', function (): void {
    $html = sideBySideImportHtml(['side_cta_side_cta_text' => 'Find a Doctor']);

    expect($html)->toContain('Find care close to home.')
        ->not->toContain('Find a Doctor');
});
