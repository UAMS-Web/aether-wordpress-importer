<?php

declare(strict_types=1);

/**
 * Tests that attachment records from the migration API become the WXR items the asset pipeline
 * reads (#692): each array record is one item, found by its id and carrying its URL, alt text,
 * caption and title where the pipeline looks for them, and a record that is not an array is left
 * out.
 *
 * @command  php vendor/bin/pest tests/Unit/ApiAttachmentElementsTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\ApiAttachmentElements;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;

/**
 * An attachment record in the shape `posts/attachment` serves it.
 *
 * @param  int  $id  The attachment id
 * @return array<string, mixed>
 */
function apiAttachmentRecord(int $id): array
{
    return [
        'id' => $id,
        'type' => 'attachment',
        'title' => "Clinic & Lobby {$id}",
        'excerpt' => "Caption {$id}",
        'link' => "https://example.test/clinic-{$id}/",
        'attachment' => ['url' => "https://example.test/wp-content/uploads/2024/05/clinic-{$id}.jpg"],
        'meta' => ['_wp_attachment_image_alt' => ["Lobby {$id}"]],
    ];
}

it('renders each record as an item the asset pipeline finds by its id', function (): void {
    $elements = new ApiAttachmentElements()->elements([apiAttachmentRecord(4521), apiAttachmentRecord(77)]);

    expect($elements)->toHaveCount(2);

    $found = XpathHelper::findAttachmentById($elements, '77');

    expect($found)->toBeInstanceOf(SimpleXMLElement::class);

    /** @var SimpleXMLElement $found */
    $data = XpathHelper::extractAttachmentData($found);

    expect($data['url'])->toBe('https://example.test/wp-content/uploads/2024/05/clinic-77.jpg')
        ->and($data['alt'])->toBe('Lobby 77')
        ->and($data['caption'])->toBe('Caption 77')
        ->and($data['title'])->toBe('Clinic & Lobby 77')
        ->and(trim((string) $found->link))->toBe('https://example.test/clinic-77/');
});

it('leaves out a record that is not an array', function (): void {
    $elements = new ApiAttachmentElements()->elements(['not a record', apiAttachmentRecord(4521), null]);

    expect($elements)->toHaveCount(1)
        ->and(XpathHelper::findAttachmentById($elements, '4521'))->toBeInstanceOf(SimpleXMLElement::class);
});

it('answers no items for no records', function (): void {
    expect(new ApiAttachmentElements()->elements([]))->toBe([]);
});
