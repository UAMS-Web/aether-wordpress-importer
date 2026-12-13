<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRepeaterRows;

it('reads a repeater row count as the indexes from 0, without a report', function (string $count, array $indexes): void {
    $unreadable = [];

    expect(ProviderRepeaterRows::indexes(['physician_awards' => $count], 'physician_awards', $unreadable))->toBe($indexes)
        ->and($unreadable)->toBe([]);
})->with([
    'one row' => ['1', [0]],
    'three rows' => ['3', [0, 1, 2]],
    'a padded count' => [' 2 ', [0, 1]],
    'zero' => ['0', []],
    'blank' => ['', []],
    'only spaces' => ['  ', []],
]);

it('reads an unsaved repeater as no rows, without a report', function (): void {
    $unreadable = [];

    expect(ProviderRepeaterRows::indexes([], 'physician_awards', $unreadable))->toBe([])
        ->and($unreadable)->toBe([]);
});

it('reads a count that is not digits as no rows, and reports it (#780)', function (string $count, string $shown): void {
    $unreadable = ['an earlier value'];

    expect(ProviderRepeaterRows::indexes(['physician_awards' => $count], 'physician_awards', $unreadable))->toBe([])
        ->and($unreadable)->toBe(['an earlier value', "physician_awards: row count '{$shown}' is not digits"]);
})->with([
    'not a number' => ['x', 'x'],
    'a number and more' => ['2a', '2a'],
    'negative' => ['-1', '-1'],
    'a decimal' => ['2.5', '2.5'],
    'padded' => [' x ', 'x'],
]);

it('returns the row count itself', function (): void {
    $unreadable = [];

    expect(ProviderRepeaterRows::count(['physician_education' => '4'], 'physician_education', $unreadable))->toBe(4)
        ->and(ProviderRepeaterRows::count(['physician_education' => 'four'], 'physician_education', $unreadable))->toBe(0)
        ->and($unreadable)->toBe(["physician_education: row count 'four' is not digits"]);
});
