<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderAttachedTerms;

/**
 * Fill postmeta from attached terms, over an export with terms 7 `one` and 8 `two` in every taxonomy (#1333).
 *
 * @command  php vendor/bin/pest tests/Unit/Providers/ProviderAttachedTermsTest.php
 *
 * @param  array<string, string>  $meta  The postmeta
 * @param  list<string>  $attached  Each attached term, as `taxonomy:slug`
 * @return array{meta: array<string, string>, unreadable: list<string>} What the filler returns
 */
function providerAttachedFill(array $meta, array $attached): array
{
    return ProviderAttachedTerms::fill(
        $meta,
        array_map(static function (string $term): array {
            [$taxonomy, $slug] = explode(':', $term);

            return ['taxonomy' => $taxonomy, 'slug' => $slug, 'name' => ucfirst($slug)];
        }, $attached),
        static fn (string $taxonomy): array => [7 => ['slug' => 'one', 'name' => 'One'], 8 => ['slug' => 'two', 'name' => 'Two']]
    );
}

it('gives an empty field the ids of its attached terms, in order', function (string $key, string $taxonomy): void {
    $expected = ['meta' => [$key => serialize(['8', '7'])], 'unreadable' => []];

    expect(providerAttachedFill([], ["{$taxonomy}:two", 'region:one', "{$taxonomy}:one"]))->toBe($expected)
        ->and(providerAttachedFill([$key => ' '], ["{$taxonomy}:two", "{$taxonomy}:one"]))->toBe($expected)
        ->and(providerAttachedFill([$key => 'a:0:{}'], ["{$taxonomy}:two", "{$taxonomy}:one"]))->toBe($expected);
})->with([
    ['physician_title', 'clinical_title'],
    ['physician_boards', 'board'],
    ['physician_associations', 'association'],
    ['physician_recognitions', 'recognition'],
    ['physician_gmb_cat', 'gmb_cat_provider'],
]);

it('keeps a stored value as it is, and still fills the fields after it', function (): void {
    $stored = serialize(['7']);

    expect(providerAttachedFill(['physician_title' => $stored], ['clinical_title:two', 'board:one']))
        ->toBe(['meta' => ['physician_title' => $stored, 'physician_boards' => serialize(['7'])], 'unreadable' => []]);
});

it('does not fill a field WordPress reads from postmeta only', function (string $taxonomy): void {
    expect(providerAttachedFill([], ["{$taxonomy}:one"]))->toBe(['meta' => [], 'unreadable' => []]);
})->with(['affiliation', 'degree', 'language', 'patient_type', 'service_line']);

it('reports an attached term the export does not define, and leaves the field out when it has no other', function (): void {
    $report = ["physician_boards: attached term 'gone' (Gone) is not in the export"];

    expect(providerAttachedFill([], ['board:gone']))->toBe(['meta' => [], 'unreadable' => $report])
        ->and(providerAttachedFill([], ['board:gone', 'board:two']))->toBe(['meta' => ['physician_boards' => serialize(['8'])], 'unreadable' => $report]);
});
