<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\PageBuilder\ContentRow;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

/**
 * Tests the page builder row that holds imported text with no block of its own.
 *
 * Routed to the light Statamic band because the row id comes from Statamic's `RowId`.
 *
 * @command  php vendor/bin/pest tests/Integration/ContentRowTest.php
 */
it('holds the text under a hidden heading', function (): void {
    $body = [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Body']]]];
    $row = ContentRow::build($body, 'About Us', 'about');

    expect($row['id'])->toBeString()->toMatch('/^[A-Za-z0-9]{8}$/');
    unset($row['id']);

    expect($row)->toBe([
        'type' => 'uamsweb_block_content',
        'block_heading' => 'About Us',
        'hide_block_heading' => true,
        'background_color' => 'bg-auto',
        'body' => $body,
        'enabled' => true,
    ]);
});

it('takes the first name that is not blank, so the heading is never blank', function (array $names, string $heading): void {
    $names = array_values(array_filter($names, is_string(...)));

    expect(ContentRow::build([], ...$names)['block_heading'])->toBe($heading);
})->with([
    'the first' => [['About Us', 'about'], 'About Us'],
    'an empty first' => [['', 'about'], 'about'],
    'a first of spaces' => [["  \n", 'about'], 'about'],
    'all blank' => [['', ' '], 'Untitled'],
    'none' => [[], 'Untitled'],
]);
