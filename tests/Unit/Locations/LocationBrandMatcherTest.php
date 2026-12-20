<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationBrandMatcher;

/**
 * A matcher over fixed third-party brand organizations, shaped like the host's.
 *
 * @return LocationBrandMatcher The matcher
 */
function brandMatcher(): LocationBrandMatcher
{
    return new LocationBrandMatcher(static fn (): array => [
        ['id' => 'o-ach', 'slug' => 'arkansas-childrens-hospital', 'title' => 'Arkansas  Children’s'],
        ['id' => 'o-va', 'slug' => 'va', 'title' => 'Veterans Affairs'],
        ['id' => 'o-cavhs', 'slug' => 'va_cavhs', 'title' => 'Central Arkansas Veterans Healthcare System'],
        ['id' => 'o-twin-1', 'slug' => 'twin-one', 'title' => 'Twin'],
        ['id' => 'o-twin-2', 'slug' => 'twin-two', 'title' => 'Twin'],
    ], static fn (): bool => false);
}

/**
 * The export's `brand_organization` terms, by id.
 *
 * @return array<array-key, array{slug: string, name: string}> The terms
 */
function brandTerms(): array
{
    return [
        '10' => ['slug' => 'arkansas-childrens', 'name' => 'Arkansas Children&#039;s'],
        '11' => ['slug' => '_va_cavhs', 'name' => 'Central Arkansas Veterans Healthcare System'],
        '12' => ['slug' => 'baptist-health', 'name' => 'Baptist Health'],
        '13' => ['slug' => 'twin', 'name' => 'Twin'],
        '14' => ['slug' => 'va', 'name' => 'United States Department of Veterans Affairs'],
    ];
}

it('matches the brand by slug, and by its name when the slug differs', function (): void {
    expect(brandMatcher()->map(['schema_brandorg_query' => '1', 'schema_brandorg' => 'va'], brandTerms()))
        ->toBe(['data' => ['brand_organization' => 'o-va'], 'unreadable' => []])
        ->and(brandMatcher()->map(['schema_brandorg_query' => '1', 'schema_brandorg' => 'arkansas-childrens'], brandTerms()))
        ->toBe(['data' => ['brand_organization' => 'o-ach'], 'unreadable' => []])
        ->and(brandMatcher()->map(['schema_brandorg_query' => ' 1 ', 'schema_brandorg' => ' _va_cavhs '], brandTerms()))
        ->toBe(['data' => ['brand_organization' => 'o-cavhs'], 'unreadable' => []]);
});

it('writes nothing when no brand is set', function (): void {
    expect(brandMatcher()->map(['schema_brandorg_query' => '1', 'schema_brandorg' => ' '], brandTerms()))->toBe(['data' => [], 'unreadable' => []])
        ->and(brandMatcher()->map(['schema_brandorg_query' => '0'], brandTerms()))->toBe(['data' => [], 'unreadable' => []]);
});

it('reports a brand set while the switch is off, without linking it', function (): void {
    expect(brandMatcher()->map(['schema_brandorg_query' => '0', 'schema_brandorg' => 'arkansas-childrens'], brandTerms()))->toBe([
        'data' => [],
        'unreadable' => ["schema_brandorg 'arkansas-childrens' (Arkansas Children&#039;s) is set while schema_brandorg_query is off, so it is not linked"],
    ])
        ->and(brandMatcher()->map(['schema_brandorg' => 'arkansas-childrens'], brandTerms())['data'])->toBe([]);
});

it('reports a brand with no organization, with more than one, and one the export does not define', function (): void {
    $map = static fn (string $slug): array => brandMatcher()->map(['schema_brandorg_query' => '1', 'schema_brandorg' => $slug], brandTerms());

    expect($map('baptist-health'))->toBe(['data' => [], 'unreadable' => ["brand_organization 'baptist-health' (Baptist Health) has no third_party brand organization"]])
        ->and($map('twin'))->toBe(['data' => [], 'unreadable' => ["brand_organization 'twin' (Twin) matches more than one third_party brand organization"]])
        ->and($map('gone'))->toBe(['data' => [], 'unreadable' => ["brand_organization 'gone' has no third_party brand organization"]]);
});

it('reads the organizations once', function (): void {
    $reads = 0;
    $matcher = new LocationBrandMatcher(static function () use (&$reads): array {
        $reads++;

        return [['id' => 'o-ach', 'slug' => 'arkansas-childrens', 'title' => 'Arkansas Children’s']];
    }, static fn (): bool => false);

    $matcher->map(['schema_brandorg_query' => '1', 'schema_brandorg' => 'arkansas-childrens'], brandTerms());
    $matcher->map(['schema_brandorg_query' => '1', 'schema_brandorg' => 'baptist-health'], brandTerms());

    expect($reads)->toBe(1);
});
