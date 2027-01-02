<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\CtaBarRows;

covers(CtaBarRows::class);

/**
 * The headings read from a repeater whose stored rows run from -1 to 4.
 *
 * @param  ?string  $count  The stored row count, or null without one
 * @return list<array<string, string>> The rows read
 */
function ctaBarRowsRead(?string $count): array
{
    $meta = $count === null ? [] : ['bars' => $count];

    foreach (range(-1, 4) as $row) {
        $meta["bars_{$row}_cta_bar_heading"] = "Bar {$row}";
    }

    return CtaBarRows::read($meta, 'bars')['rows'];
}

it('reads as many rows as the repeater counts', function (?string $count, array $headings): void {
    expect(array_column(ctaBarRowsRead($count), 'cta_bar_heading'))->toBe($headings);
})->with([
    'one' => ['1', ['Bar 0']],
    'three' => ['3', ['Bar 0', 'Bar 1', 'Bar 2']],
    'none' => ['0', []],
    'a count that only begins with digits' => ['2x', []],
    'a negative count' => ['-2', []],
    'a blank count' => ['', []],
    'no count' => [null, []],
]);
