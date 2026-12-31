<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Statamic\Fields\Field;
use Statamic\Fieldtypes\Replicator;
use Symfony\Component\Console\Output\NullOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\SideBySideParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\StackedParser;
use UAMSWeb\Aether\WordPressImporter\Tests\Feature\HostTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\FakeAssetImporter;

uses(HostTestCase::class);

/**
 * Tests that a section imported without its image leaves the page rendering
 * (#1304), through the page builder's own partials.
 *
 * Both templates need an image. The side-by-side partial prints nothing without
 * one, and the stacked partial prints nothing at all when one shown item has
 * none, which is why the parser switches such an item off.
 *
 * An imported image is a path here, so each one is replaced by a plain array
 * holding its address, and no asset container is needed.
 *
 * @command  php artisan test vendor/uams-web/aether-wordpress-importer/tests/Feature/SectionWithoutImageRenderTest.php
 */

/**
 * Render a block set through its partial.
 *
 * @param  string  $partial  The partial's name
 * @param  array<int|string, mixed>  $set  The set, its images replaced
 */
function renderSectionPartial(string $partial, array $set): string
{
    $html = (string) Antlers::parse("{{ partial:page_builder/{$partial} }}", $set + ['block' => $set], true);

    return str_replace('&nbsp;', ' ', $html);
}

/**
 * Import and render a stacked block whose second item has no image.
 *
 * @param  bool  $switchedOn  Whether to switch every item on, as the parser does not
 */
function renderStackedWithoutOneImage(bool $switchedOn): string
{
    $set = (new StackedParser)->parse([
        'stacked_heading' => 'Our services',
        'stacked_section' => 2,
        'stacked_section_0_stacked_section_heading' => 'With picture',
        'stacked_section_0_stacked_section_body' => 'First text',
        'stacked_section_0_stacked_section_image' => '5',
        'stacked_section_1_stacked_section_heading' => 'Without picture',
        'stacked_section_1_stacked_section_body' => 'Second text',
    ], 'site', new FakeAssetImporter(true, 'site/one.jpg'), new NullOutput);

    $items = [];

    foreach (is_array($set['items'] ?? null) ? $set['items'] : [] as $item) {
        expect($item)->toBeArray();

        if (is_array($item)) {
            $image = $item['image'] ?? null;
            $items[] = [
                ...$item,
                'image' => is_string($image) ? ['url' => '/assets/'.$image] : null,
                'enabled' => $switchedOn ? true : $item['enabled'] ?? null,
            ];
        }
    }

    // The replicator fieldtype leaves out the items that are switched off
    $replicator = new Replicator;
    $replicator->setField(new Field('items', ['type' => 'replicator', 'sets' => []]));

    return renderSectionPartial('_uamsweb_block_stacked', [...$set, 'items' => $replicator->augment($items)]);
}

it('shows the other items of a stacked block beside one without an image', function (): void {
    $html = renderStackedWithoutOneImage(false);

    expect($html)->toContain('With picture')
        ->toContain('First text')
        ->not->toContain('Without picture');
});

it('would show no item of the block if the one without an image were switched on', function (): void {
    expect(renderStackedWithoutOneImage(true))->not->toContain('With picture');
});

it('renders a side-by-side block without an image as nothing, without an error', function (): void {
    $set = (new SideBySideParser)->parse([
        'side_heading' => 'Beside a picture',
        'side_layout_body_text' => 'Some text',
    ], 'site', new FakeAssetImporter(true), new NullOutput);

    expect($set['block_heading'] ?? null)->toBe('Beside a picture')
        ->and(renderSectionPartial('_uamsweb_block_image_side_by_side', $set))->not->toContain('Beside a picture');
});
