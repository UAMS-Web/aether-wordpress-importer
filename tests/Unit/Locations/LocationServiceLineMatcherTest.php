<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationServiceLineMatcher;

/**
 * A matcher over fixed service-line organizations, shaped like the host's.
 *
 * @return LocationServiceLineMatcher The matcher
 */
function serviceLineMatcher(): LocationServiceLineMatcher
{
    return new LocationServiceLineMatcher(static fn (): array => [
        ['id' => 'o-msk', 'slug' => 'musculoskeletal-service-line', 'title' => 'Musculoskeletal Service Line'],
        ['id' => 'o-cv', 'slug' => 'cardio-sl', 'title' => 'Cardiovascular Diseases Service Line'],
        ['id' => 'o-core', 'slug' => 'core', 'title' => 'Core'],
    ], static fn (): bool => false);
}

/**
 * The export's service-line terms, by id.
 *
 * @return array<array-key, array{slug: string, name: string}> The terms
 */
function serviceLineTerms(): array
{
    return [
        '5286' => ['slug' => 'musculoskeletal', 'name' => 'Musculoskeletal'],
        '5280' => ['slug' => 'cardiovascular', 'name' => 'Cardiovascular Diseases'],
        '5290' => ['slug' => 'core', 'name' => 'Core'],
        '5283' => ['slug' => 'college-of-medicine', 'name' => 'None - College of Medicine'],
    ];
}

it('matches by suffixed slug, by suffixed title, and by the bare slug', function (): void {
    expect(serviceLineMatcher()->map(serialize(['5286', '5280', 5290]), serviceLineTerms()))->toBe([
        'data' => ['service_line_query' => true, 'service_line' => ['o-msk', 'o-cv', 'o-core']],
        'unreadable' => [],
    ]);
});

it('reads one bare id, and drops a repeat', function (): void {
    expect(serviceLineMatcher()->map('5286', serviceLineTerms())['data'])->toBe(['service_line_query' => true, 'service_line' => ['o-msk']])
        ->and(serviceLineMatcher()->map(serialize(['5286', '5286']), serviceLineTerms())['data'])->toBe(['service_line_query' => true, 'service_line' => ['o-msk']]);
});

it('writes nothing for an empty value', function (): void {
    expect(serviceLineMatcher()->map(' ', serviceLineTerms()))->toBe(['data' => [], 'unreadable' => []]);
});

it('reports what it cannot match, and leaves the switch off when nothing matches', function (): void {
    expect(serviceLineMatcher()->map(serialize(['5283', '9999', 'x']), serviceLineTerms()))->toBe([
        'data' => [],
        'unreadable' => [
            "service_line 'college-of-medicine' (None - College of Medicine) has no service-line organization",
            'location_service_line: term 9999 is not in the export',
            "location_service_line: 'x' is not a term id",
        ],
    ]);
});

it('reports a value that is not a list, without unserializing an object', function (): void {
    expect(serviceLineMatcher()->map('O:8:"stdClass":0:{}', serviceLineTerms()))->toBe([
        'data' => [],
        'unreadable' => ["location_service_line: 'O:8:\"stdClass\":0:{}' is not a list of term ids"],
    ]);
});

it('reports a title matching more than one organization', function (): void {
    $matcher = new LocationServiceLineMatcher(static fn (): array => [
        ['id' => 'a', 'slug' => 'a', 'title' => 'Imaging Service Line'],
        ['id' => 'b', 'slug' => 'b', 'title' => 'Imaging Service Line'],
    ]);

    expect($matcher->map('1', ['1' => ['slug' => 'imaging', 'name' => 'Imaging']])['unreadable'])
        ->toBe(["service_line 'imaging' (Imaging) matches more than one service-line organization"]);
});
