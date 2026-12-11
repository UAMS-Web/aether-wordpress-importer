<?php

declare(strict_types=1);

/**
 * Tests the edges of how the location service-line matcher reads ids,
 * indexes organizations and compares names (#710).
 *
 * @command  php vendor/bin/pest tests/Unit/Locations/LocationServiceLineMatcherEdgesTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationServiceLineMatcher;

/**
 * A matcher over the given organizations.
 *
 * @param  list<mixed>  $organizations  The organizations as the lookup lists them
 * @return LocationServiceLineMatcher The matcher
 */
function edgeServiceLineMatcher(array $organizations): LocationServiceLineMatcher
{
    return new LocationServiceLineMatcher(static fn (): array => $organizations);
}

/**
 * One export term, `7`, with the given slug and name.
 *
 * @param  string  $slug  The term slug
 * @param  string  $name  The term name
 * @return array<array-key, array{slug: string, name: string}> The terms
 */
function edgeServiceLineTerm(string $slug, string $name): array
{
    return ['7' => ['slug' => $slug, 'name' => $name], '8' => ['slug' => 'other', 'name' => 'Other']];
}

it('reads a padded bare id', function (): void {
    expect(edgeServiceLineMatcher([['id' => 'o-1', 'slug' => 'heart', 'title' => 'Heart']])->map(' 7 ', edgeServiceLineTerm('heart', 'Heart'))['data'])
        ->toBe(['service_line_query' => true, 'service_line' => ['o-1']]);
});

it('reports an object in the list without unserializing it', function (): void {
    $object = var_export(unserialize(serialize(new stdClass), ['allowed_classes' => false]), true);

    expect(edgeServiceLineMatcher([])->map(serialize([new stdClass]), edgeServiceLineTerm('heart', 'Heart'))['unreadable'])
        ->toBe(["location_service_line: {$object} is not a term id"]);
});

it('carries on past an id that is not a term id', function (): void {
    expect(edgeServiceLineMatcher([['id' => 'o-1', 'slug' => 'heart', 'title' => 'Heart']])->map(serialize(['x', '7']), edgeServiceLineTerm('heart', 'Heart')))
        ->toBe(['data' => ['service_line_query' => true, 'service_line' => ['o-1']], 'unreadable' => ["location_service_line: 'x' is not a term id"]]);
});

it('keeps ids that are equal only as numbers apart', function (): void {
    expect(edgeServiceLineMatcher([['id' => '1', 'slug' => 'heart', 'title' => 'Heart'], ['id' => '01', 'slug' => 'other', 'title' => 'Other']])->map(serialize(['7', '8']), edgeServiceLineTerm('heart', 'Heart'))['data'])
        ->toBe(['service_line_query' => true, 'service_line' => ['1', '01']]);
});

it('reads the organizations once', function (): void {
    $reads = 0;
    $matcher = new LocationServiceLineMatcher(static function () use (&$reads): array {
        $reads++;

        return [['id' => 'o-1', 'slug' => 'heart', 'title' => 'Heart']];
    });

    $matcher->map('7', edgeServiceLineTerm('heart', 'Heart'));
    $matcher->map('7', edgeServiceLineTerm('heart', 'Heart'));

    expect($reads)->toBe(1);
});

it('matches by suffixed slug, then bare slug, then suffixed title, then title', function (string $slug, string $name, string $id): void {
    $organizations = [
        ['id' => 'o-suffixed', 'slug' => 'heart-service-line', 'title' => 'Not Matched A'],
        ['id' => 'o-bare', 'slug' => 'lung', 'title' => 'Not Matched B'],
        ['id' => 'o-titled', 'slug' => 'skin-sl', 'title' => 'Skin Service Line'],
        ['id' => 'o-plain', 'slug' => 'eye-sl', 'title' => 'Eye'],
    ];

    expect(edgeServiceLineMatcher($organizations)->map('7', edgeServiceLineTerm($slug, $name))['data'])
        ->toBe(['service_line_query' => true, 'service_line' => [$id]]);
})->with([
    'suffixed slug' => ['heart', 'Something', 'o-suffixed'],
    'bare slug' => ['lung', 'Something', 'o-bare'],
    'suffixed title' => ['skin', 'Skin', 'o-titled'],
    'title' => ['eye', 'Eye', 'o-plain'],
]);

it('skips an organization without a string id or slug, and indexes no blank title', function (mixed $organization, string $name): void {
    expect(edgeServiceLineMatcher(['not an organization', $organization, ['id' => 'o-good', 'slug' => 'good', 'title' => 'Good']])->map(serialize(['7', '8']), [
        '7' => ['slug' => 'x', 'name' => $name],
        '8' => ['slug' => 'good', 'name' => 'Good'],
    ]))->toBe([
        'data' => ['service_line_query' => true, 'service_line' => ['o-good']],
        'unreadable' => ["service_line 'x' ({$name}) has no service-line organization"],
    ]);
})->with([
    'no string id' => [['id' => null, 'slug' => 'y', 'title' => 'Named'], 'Named'],
    'no string slug' => [['id' => 'o-9', 'slug' => null, 'title' => 'Named'], 'Named'],
    'no title' => [['id' => 'o-9', 'slug' => 'y'], ''],
    'an empty title' => [['id' => 'o-9', 'slug' => 'y', 'title' => ''], ''],
    'a blank title' => [['id' => 'o-9', 'slug' => 'y', 'title' => '  '], ''],
]);

it('decodes entities and trims, on both sides', function (string $name): void {
    expect(edgeServiceLineMatcher([['id' => 'o-1', 'slug' => 'x-sl', 'title' => "Women's & Infants' \"Care\""]])->map('7', edgeServiceLineTerm('women', $name))['data'])
        ->toBe(['service_line_query' => true, 'service_line' => ['o-1']]);
})->with([
    'entities' => ['Women&apos;s &amp; Infants&#039; &quot;Care&quot;'],
    'padding' => ["  Women's & Infants' \"Care\"  "],
]);
