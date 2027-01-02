<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Expertise\FormerPageRows;

it('leaves out loose text under a hidden title, and a row like an imported one', function (array $row): void {
    $kept = ['type' => 'uamsweb_block_cta', 'block_heading' => 'Give'];

    expect(FormerPageRows::without([$row, $kept], ['Allergy', 'allergy'], [['type' => 'uamsweb_block_cta', 'block_heading' => 'Refer', 'id' => 'x']]))
        ->toBe([$kept]);
})->with([
    'the title' => [['type' => 'uamsweb_block_content', 'block_heading' => 'Allergy', 'hide_block_heading' => true]],
    'the slug' => [['type' => 'uamsweb_block_content', 'block_heading' => 'allergy', 'hide_block_heading' => true]],
    'the type and heading of an imported row' => [['type' => 'uamsweb_block_cta', 'block_heading' => 'Refer', 'id' => 'y']],
]);

it('keeps any other row', function (mixed $row): void {
    expect(FormerPageRows::without([$row], ['Allergy', '7', null], [['type' => 'uamsweb_block_cta', 'block_heading' => '8'], ['type' => 'uamsweb_block_cta', 'block_heading' => 'Refer'], ['type' => 'uamsweb_block_rss'], 'no row']))
        ->toBe([$row]);
})->with([
    'the title, shown' => [['type' => 'uamsweb_block_content', 'block_heading' => 'Allergy', 'hide_block_heading' => false]],
    'another title, hidden' => [['type' => 'uamsweb_block_content', 'block_heading' => 'Asthma', 'hide_block_heading' => true]],
    'another type under the hidden title' => [['type' => 'uamsweb_block_cta', 'block_heading' => 'Allergy', 'hide_block_heading' => true]],
    'the heading of an imported row on another type' => [['type' => 'uamsweb_block_content', 'block_heading' => 'Refer']],
    'the heading of an imported row, hidden' => [['type' => 'uamsweb_block_cta', 'block_heading' => 'Refer', 'hide_block_heading' => true]],
    'the type of an imported row with no heading' => [['type' => 'uamsweb_block_rss']],
    'a heading that only equals the title as a number' => [['type' => 'uamsweb_block_content', 'block_heading' => '07', 'hide_block_heading' => true]],
    'a heading that only equals an imported one as a number' => [['type' => 'uamsweb_block_cta', 'block_heading' => '08']],
    'no heading, hidden, for an area saved without a title' => [['type' => 'uamsweb_block_content', 'hide_block_heading' => true]],
    'a value that is no row' => ['text'],
]);

it('leaves out loose text with no heading for an area whose title is empty', function (): void {
    expect(FormerPageRows::without([['type' => 'uamsweb_block_content', 'hide_block_heading' => true]], [''], []))->toBe([]);
});

it('has no rows to keep without a list', function (): void {
    expect(FormerPageRows::without(null, ['Allergy'], []))->toBe([]);
});

it('names a kept row by its type and heading', function (array $rows, string $names): void {
    expect(FormerPageRows::names($rows))->toBe($names);
})->with([
    'one row' => [[['type' => 'uamsweb_block_cta', 'block_heading' => 'Give']], 'uamsweb_block_cta "Give"'],
    'several rows, in order' => [
        [['type' => 'uamsweb_block_cta', 'block_heading' => 'Give'], ['type' => 'uamsweb_block_content', 'block_heading' => 'About']],
        'uamsweb_block_cta "Give", uamsweb_block_content "About"',
    ],
    'no heading' => [[['type' => 'uamsweb_block_cta']], 'uamsweb_block_cta with no heading'],
    'an empty heading' => [[['type' => 'uamsweb_block_cta', 'block_heading' => '']], 'uamsweb_block_cta with no heading'],
    'no type' => [[['id' => 'x'], 'text'], 'a row with no type, a row with no type'],
]);
