<?php

declare(strict_types=1);

/**
 * The heading of a page builder block, and whether visitors see it (#1364).
 *
 * @command  php vendor/bin/pest tests/Unit/BlockHeadingTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\PageBuilder\BlockHeading;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;

afterEach(function (): void {
    ProcessingContext::clearEntryData();
});

it('keeps a heading WordPress has, and its hide setting', function (bool $hidden): void {
    ProcessingContext::setEntryData(['title' => 'About us']);

    expect(BlockHeading::fields('Our mission', $hidden))
        ->toBe(['block_heading' => 'Our mission', 'hide_block_heading' => $hidden]);
})->with([true, false]);

it('shows a heading when nothing says to hide it', function (): void {
    expect(BlockHeading::fields('Our mission')['hide_block_heading'])->toBeFalse();
});

it('hides the title of the entry for a block without a heading', function (string $heading, ?array $entry, string $expected): void {
    ProcessingContext::setEntryData($entry);

    expect(BlockHeading::fields($heading))->toBe(['block_heading' => $expected, 'hide_block_heading' => true]);
})->with([
    'the title' => ['', ['title' => 'About us', 'post_name' => 'about'], 'About us'],
    'a heading of spaces' => [" \n", ['title' => 'About us'], 'About us'],
    'the slug when the title is blank' => ['', ['title' => ' ', 'post_name' => 'about'], 'about'],
    'the slug when the title is not text' => ['', ['title' => ['About us'], 'post_name' => 'about'], 'about'],
    'neither' => ['', ['post_name' => 5], 'Untitled'],
    'no entry' => ['', null, 'Untitled'],
]);
