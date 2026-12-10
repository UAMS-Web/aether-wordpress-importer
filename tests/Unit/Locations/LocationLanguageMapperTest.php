<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationLanguageMapper;

it('maps language terms to BCP 47 codes in order, once each, and turns the switch on', function (): void {
    expect((new LocationLanguageMapper)->map([
        ['slug' => 'spanish', 'name' => 'Spanish'],
        ['slug' => 'american-sign-language', 'name' => 'American Sign Language'],
        ['slug' => 'spanish', 'name' => 'Spanish'],
    ]))->toBe([
        'data' => ['interpreter_query' => true, 'interpreter_language' => ['es', 'ase']],
        'unreadable' => [],
    ]);
});

it('reports a term with no code, and leaves the switch alone when nothing maps', function (): void {
    expect((new LocationLanguageMapper)->map([['slug' => 'lulamogi', 'name' => 'Lulamogi']]))->toBe([
        'data' => [],
        'unreadable' => ["language 'lulamogi' (Lulamogi) has no BCP 47 code"],
    ]);
});

it('writes nothing for a location with no languages', function (): void {
    expect((new LocationLanguageMapper)->map([]))->toBe(['data' => [], 'unreadable' => []]);
});

it('maps every slug to a distinct lower-case subtag', function (): void {
    $codes = array_values(LocationLanguageMapper::CODES);

    expect($codes)->toHaveCount(50)
        ->and(array_unique($codes))->toHaveCount(50)
        ->and(array_filter($codes, static fn (string $code): bool => preg_match('/^[a-z]{2,3}$/', $code) !== 1))->toBe([]);
});
