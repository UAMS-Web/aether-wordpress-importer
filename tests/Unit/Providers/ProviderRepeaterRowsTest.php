<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRepeaterRows;

it('reads a repeater row count as the indexes from 0', function (string $count, array $indexes): void {
    expect(ProviderRepeaterRows::indexes(['physician_awards' => $count], 'physician_awards'))->toBe($indexes);
})->with([
    'one row' => ['1', [0]],
    'three rows' => ['3', [0, 1, 2]],
    'a padded count' => [' 2 ', [0, 1]],
    'zero' => ['0', []],
    'blank' => ['', []],
    'not a number' => ['x', []],
    'a number and more' => ['2a', []],
    'negative' => ['-1', []],
]);

it('reads an unsaved repeater as no rows', function (): void {
    expect(ProviderRepeaterRows::indexes([], 'physician_awards'))->toBe([]);
});
