<?php

declare(strict_types=1);

/**
 * Tests that a gallery which cannot satisfy the block's required-field contract
 * is reported at import time rather than failing silently at render.
 *
 * `uamsweb_block_gallery` renders only when every required field has a value, so
 * a gallery carrying an image count outside 2-6 imports "successfully" and then
 * displays nothing. The decision on wordpress-importer-archive#512 is to import it anyway and report it:
 * skipping would delete content the source site displayed. The block shows without
 * a description, so a gallery that has none is not reported (#1269).
 *
 * @command  php vendor/bin/pest tests/Integration/GalleryContractReportingTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\GalleryParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

/**
 * It sits in the Integration band because the assembly step generates a Statamic
 * `RowId` and reports through `LogContextHelper`, both of which need the booted
 * container.
 */
uses(StatamicTestCase::class);

/**
 * Build the assembled replicator set for a gallery and return the warnings raised.
 *
 * Drives the private assembly step through reflection so the assertion sees the
 * FINAL set — `block_description` present or absent, `images` counted — which is
 * exactly what the block's contract is evaluated against.
 *
 * @param  array<int|string, mixed>|null  $description  Bard description payload, or null when absent
 * @param  int  $imageCount  How many imported images the gallery carries
 * @return array<int|string, mixed> The assembled replicator set
 */
function galleryContractSet(?array $description, int $imageCount): array
{
    $parser = new GalleryParser;
    $method = (new ReflectionClass($parser))->getMethod('buildReplicatorSet');

    $fields = [
        'heading' => 'A Gallery',
        'hideHeading' => false,
        'description' => $description,
        'columns' => '3',
        'crop' => '1',
        'backgroundColor' => 'bg-auto',
        'modal' => true,
        'moreQuery' => false,
        'moreHeading' => '',
        'moreButtonText' => '',
        'moreButtonUrl' => '',
        'moreButtonTarget' => false,
        'moreButtonDescription' => '',
    ];

    $images = [];

    for ($i = 0; $i < $imageCount; $i++) {
        $images[] = "site::images/photo-{$i}.jpg";
    }

    $result = $method->invoke(
        $parser,
        $fields,
        $images,
        'supply_chain',
        'https://example.uams.edu/a-page/'
    );

    // A non-array result is a broken fixture; fail loudly (and narrow for PHPStan)
    if (! \is_array($result)) {
        throw new RuntimeException('Expected buildReplicatorSet() to return an array.');
    }

    return $result;
}

/**
 * Build a gallery replicator set and return the warnings it raised.
 *
 * @param  array<int|string, mixed>|null  $description
 * @return list<array<int|string, mixed>>
 */
function galleryContractWarnings(?array $description, int $imageCount): array
{
    galleryContractSet($description, $imageCount);

    $warnings = ImportWarningManager::getWarnings('content', 'unrenderable_gallery_blocks');

    $rows = [];

    foreach ($warnings as $warning) {
        if (\is_array($warning)) {
            $rows[] = $warning;
        }
    }

    return $rows;
}

/**
 * A minimal Bard description payload, as processWysiwyg() produces.
 *
 * @return array<int|string, mixed>
 */
function galleryDescription(): array
{
    return [
        [
            'type' => 'paragraph',
            'content' => [['type' => 'text', 'text' => 'About this gallery.']],
        ],
    ];
}

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
});

it('stays silent for a gallery that satisfies the contract', function (int $imageCount): void {
    expect(galleryContractWarnings(galleryDescription(), $imageCount))->toBeEmpty();
})->with([
    'two images' => [2],
    'three images' => [3],
    'six images' => [6],
]);

it('stays silent for a gallery without a description, and writes none', function (?array $description): void {
    // 198 of the 307 corpus galleries (64%) have no `gallery_description`, and the
    // block shows without one (#1269)
    $result = galleryContractSet($description, 3);

    expect(ImportWarningManager::getWarnings('content', 'unrenderable_gallery_blocks'))->toBe([]);
    expect($result['block_description'] ?? [])->toBe([]);
    expect($result['images'] ?? null)->toHaveCount(3);
})->with([
    'none' => [null],
    'an empty payload' => [[]],
]);

it('reports a single-image gallery without dropping it', function (): void {
    // wordpress-importer-archive#291 keeps the importer's one-image floor; the block still wants 2-6, so the
    // disagreement is reported rather than resolved by deleting the gallery. wordpress-importer-archive#512
    $warnings = galleryContractWarnings(galleryDescription(), 1);

    expect($warnings)->toHaveCount(1);
    expect($warnings[0]['missing_fields'] ?? null)->toBe(['images']);
    expect($warnings[0]['block_type'] ?? null)->toBe('uamsweb_block_gallery');
    expect($warnings[0]['heading'] ?? null)->toBe('A Gallery');
    expect($warnings[0]['image_count'] ?? null)->toBe(1);
    expect($warnings[0]['reason'] ?? null)->toContain('imports but displays nothing');
});

it('leaves a missing description out of the report of another problem', function (): void {
    $warnings = galleryContractWarnings(null, 1);

    expect($warnings)->toHaveCount(1);
    expect($warnings[0]['missing_fields'] ?? null)->toBe(['images']);
});

it('reports a gallery carrying more images than the block renders', function (): void {
    $warnings = galleryContractWarnings(galleryDescription(), 7);

    expect($warnings)->toHaveCount(1);
    expect($warnings[0]['missing_fields'] ?? null)->toBe(['images']);
    expect($warnings[0]['image_count'] ?? null)->toBe(7);
});

it('still builds the gallery it reports', function (): void {
    // The decision is warn-and-import: the block has to survive so an editor can
    // finish it. Skipping would silently delete content the source site showed.
    $result = galleryContractSet(null, 1);

    expect($result['type'] ?? null)->toBe('uamsweb_block_gallery');
    expect($result['block_heading'] ?? null)->toBe('A Gallery');
    expect($result['images'] ?? null)->toBe(['site::images/photo-0.jpg']);
    expect($result['enabled'] ?? null)->toBeTrue();

    // The warning is the signal; the block is not silently completed
    expect($result)->not->toHaveKey('block_description');
    expect(ImportWarningManager::getWarnings('content', 'unrenderable_gallery_blocks'))->toHaveCount(1);
});
