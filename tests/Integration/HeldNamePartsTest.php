<?php

declare(strict_types=1);

use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People\HeldNameParts;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

/**
 * An import keeps what an entry holds about a name that WordPress has no field for (#1424).
 *
 * @command  php vendor/bin/pest tests/Integration/HeldNamePartsTest.php
 */
uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * The data kept for a name the import writes over an entry.
 *
 * @param  array<string, mixed>  $stored  The entry's data
 * @param  array<string, mixed>  $name  Parts the imported name has besides the first and last name
 * @return array<int|string, mixed> The data
 */
function heldNameKeep(array $stored, array $name = []): array
{
    Collection::make('people')->save();
    $entry = EntryFacade::make();
    \assert($entry instanceof Entry);
    $entry->collection('people');
    $entry->data($stored);

    return HeldNameParts::keep(['person_name' => heldNameImported($name)], $entry);
}

/**
 * A name as the import writes it.
 *
 * @param  array<string, mixed>  $parts  Parts to add or replace
 * @return array<string, mixed> The name
 */
function heldNameImported(array $parts = []): array
{
    return [
        'first_name' => ['text' => 'Ava', 'phonetic_text' => ''],
        'middle_name' => ['text' => '', 'phonetic_text' => ''],
        'no_nickname' => true,
        'nickname' => ['text' => '', 'phonetic_text' => ''],
        'last_name' => ['text' => 'Stone', 'phonetic_text' => ''],
        ...$parts,
    ];
}

it('keeps the nickname, the pronunciations and the display format inside the name', function (): void {
    $held = [
        'first_name' => ['text' => 'Eva', 'phonetic_text' => 'AY-vuh'],
        'middle_name' => ['text' => 'Beth', 'phonetic_text' => 'behth'],
        'no_nickname' => false,
        'nickname' => ['text' => 'Sam', 'phonetic_text' => 'sam'],
        'last_name' => ['text' => 'Stone', 'phonetic_text' => 'stohn'],
        'display_format' => 'nickname_only@ns',
    ];

    expect(heldNameKeep(['person_name' => $held], ['middle_name' => ['text' => 'Bea', 'phonetic_text' => '']]))->toBe([
        'person_name' => heldNameImported([
            'first_name' => ['text' => 'Ava', 'phonetic_text' => 'AY-vuh'],
            'middle_name' => ['text' => 'Bea', 'phonetic_text' => 'behth'],
            'no_nickname' => false,
            'nickname' => ['text' => 'Sam', 'phonetic_text' => 'sam'],
            'last_name' => ['text' => 'Stone', 'phonetic_text' => 'stohn'],
            'display_format' => 'nickname_only@ns',
        ]),
    ]);
});

it('moves the parts an entry holds in fields of their own into the name, and empties those', function (): void {
    $stored = [
        'person_name' => ['first_name' => ['text' => 'Ava', 'phonetic_text' => 'old'], 'nickname' => ['text' => 'Old'], 'display_format' => 'old'],
        'nickname' => ['text' => 'Sam', 'phonetic_text' => null],
        'name_pronunciation' => ['first_name' => 'AY-vuh', 'last_name' => 'stohn'],
        'name_display_format' => 'nickname_only@ns',
    ];

    expect(heldNameKeep($stored))->toBe([
        'person_name' => heldNameImported([
            'first_name' => ['text' => 'Ava', 'phonetic_text' => 'AY-vuh'],
            'no_nickname' => false,
            'nickname' => ['text' => 'Sam', 'phonetic_text' => null],
            'last_name' => ['text' => 'Stone', 'phonetic_text' => 'stohn'],
            'display_format' => 'nickname_only@ns',
        ]),
        'nickname' => null,
        'name_pronunciation' => null,
        'name_display_format' => null,
    ]);
});

it('leaves the imported name as it is where the entry holds nothing more', function (array $stored): void {
    /** @var array<string, mixed> $stored */
    expect(heldNameKeep($stored))->toBe(['person_name' => heldNameImported()]);
})->with([
    'no name' => [[]],
    'a name without them' => [['person_name' => ['first_name' => ['text' => 'Ava']]]],
    'empty ones' => [['person_name' => heldNameImported(['display_format' => null])]],
    'ones stored as null' => [['person_name' => ['first_name' => ['text' => 'Ava', 'phonetic_text' => null], 'no_nickname' => true, 'nickname' => ['text' => null, 'phonetic_text' => null]]]],
    'the pronunciation of a part that is gone' => [['person_name' => ['middle_name' => ['text' => 'Beth', 'phonetic_text' => 'behth']]]],
]);

it('reads an empty nickname field as none, as the site does', function (): void {
    expect(heldNameKeep(['nickname' => ['text' => ''], 'person_name' => ['nickname' => ['text' => 'Sam']]]))
        ->toBe(['person_name' => heldNameImported(), 'nickname' => null]);
});

it('changes nothing for a new entry', function (): void {
    expect(HeldNameParts::keep(['person_name' => ['first_name' => ['text' => 'Ava']]], null))->toBe(['person_name' => ['first_name' => ['text' => 'Ava']]]);
});

it('changes nothing for a provider without a name', function (): void {
    $entry = EntryFacade::make();
    \assert($entry instanceof Entry);
    $entry->collection(Collection::make('people')->save());
    $entry->data(['nickname' => ['text' => 'Sam']]);

    expect(HeldNameParts::keep(['person_name' => null], $entry))->toBe(['person_name' => null]);
});
