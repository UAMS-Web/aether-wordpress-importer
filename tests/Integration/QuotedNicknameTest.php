<?php

declare(strict_types=1);

use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People\QuotedNickname;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

/**
 * A nickname goes into the field of its own with the display format that prints it (#1390).
 *
 * @command  php vendor/bin/pest tests/Integration/QuotedNicknameTest.php
 */
uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

it('names the display format that prints the name as WordPress does', function (string $first, ?string $middle, ?string $suffix, string $format): void {
    $name = ['first_name' => ['text' => $first], 'middle_name' => ['text' => $middle], 'generational_suffix' => $suffix];

    expect(QuotedNickname::add(['person_name' => $name], 'Sam', null))->toBe([
        'person_name' => $name,
        'nickname' => ['text' => 'Sam', 'phonetic_text' => ''],
        'name_display_format' => $format,
    ]);
})->with([
    'an initial' => ['Ava', 'B', null, 'full_first_middle_initial_nickname@ns'],
    'an initial with its period' => ['Ava', 'B.', null, 'full_first_middle_initial_nickname@ns'],
    'a middle name' => ['Ava', 'Beth', null, 'full_first_full_middle_nickname@ns'],
    'no middle name' => ['Ava', null, null, 'full_first_only_nickname@ns'],
    'no middle name after an initial' => ['A', '', null, 'full_first_only_nickname@ns'],
    'two initials' => ['A', 'B', null, 'first_initial_middle_initial_nickname@ns'],
    'an initial before a middle name' => ['A', 'Beth', null, 'first_initial_full_middle_nickname@ns'],
    'a suffix' => ['Ava', 'B', 'Jr.', 'full_first_middle_initial_nickname@ws'],
]);

it("reads a nickname that is the person's own initials as the way the name is displayed", function (string $first, string $middle, string $given, ?string $nickname, string $format): void {
    $data = QuotedNickname::add(['person_name' => ['first_name' => ['text' => $first], 'middle_name' => ['text' => $middle]]], $given, null);

    expect(data_get($data, 'nickname.text'))->toBe($nickname)
        ->and(\array_key_exists('nickname', $data))->toBe($nickname !== null)
        ->and($data['name_display_format'])->toBe($format);
})->with([
    'periods' => ['James', 'David', 'J.D.', null, 'first_initial_middle_initial@ns'],
    'periods and a space' => ['James', 'David', 'J. D.', null, 'first_initial_middle_initial@ns'],
    'periods, and a middle initial' => ['James', 'D', 'J.D.', null, 'first_initial_middle_initial@ns'],
    'periods, and two initials' => ['J', 'D', 'J.D.', null, 'first_initial_middle_initial@ns'],
    'no periods' => ['James', 'David', 'JD', 'JD', 'nickname_only@ns'],
    'no periods, and a middle initial' => ['James', 'D', 'JD', 'JD', 'nickname_only@ns'],
    'accented letters' => ['Éric', 'Øyvind', 'ÉØ', 'ÉØ', 'nickname_only@ns'],
    'other initials with periods' => ['James', 'David', 'J.R.', 'J.R.', 'full_first_full_middle_nickname@ns'],
    'other initials without periods' => ['James', 'D', 'JR', 'JR', 'full_first_middle_initial_nickname@ns'],
    'initials of a first name in two parts' => ['Mary-Jo', 'Kay', 'M.K.', 'M.K.', 'full_first_full_middle_nickname@ns'],
    'a name that has the same letters' => ['Anna', 'Lee', 'Al', 'Al', 'full_first_full_middle_nickname@ns'],
    'no middle name' => ['James', '', 'J', 'J', 'full_first_only_nickname@ns'],
]);

it("keeps the nickname and display format an editor stored when WordPress has the person's own initials", function (string $given, array $stored, ?string $nickname, string $format): void {
    Collection::make('people')->save();
    $entry = EntryFacade::make();
    \assert($entry instanceof Entry);
    $entry->collection('people');
    $entry->data($stored);

    $data = QuotedNickname::add(['person_name' => ['first_name' => ['text' => 'James'], 'middle_name' => ['text' => 'David']]], $given, $entry);

    expect(data_get($data, 'nickname.text'))->toBe($nickname)
        ->and($data['name_display_format'])->toBe($format);
})->with([
    'a format, with periods' => ['J.D.', ['name_display_format' => 'full_first_only@ns'], null, 'full_first_only@ns'],
    'a format, without periods' => ['JD', ['name_display_format' => 'full_first_only@ns'], 'JD', 'full_first_only@ns'],
    'another nickname' => ['JD', ['nickname' => ['text' => 'Jim']], 'Jim', 'full_first_full_middle_nickname@ns'],
]);

it('names a format for an entry without a name', function (): void {
    expect(QuotedNickname::add([], 'Sam', null)['name_display_format'])->toBe('full_first_only_nickname@ns');
});

it('adds nothing for a provider without a nickname', function (): void {
    expect(QuotedNickname::add(['title' => 'Ava'], null, null))->toBe(['title' => 'Ava']);
});

it('keeps the nickname and the display format the entry holds', function (array $stored, mixed $nickname, string $format): void {
    Collection::make('people')->save();
    $entry = EntryFacade::make();
    \assert($entry instanceof Entry);
    $entry->collection('people');
    $entry->data($stored);

    $data = QuotedNickname::add(['person_name' => ['first_name' => ['text' => 'Ava']]], 'Sam', $entry);

    expect($data['nickname'])->toBe($nickname)
        ->and($data['name_display_format'])->toBe($format);
})->with([
    'both' => [
        ['nickname' => ['text' => 'Al', 'phonetic_text' => 'æl'], 'name_display_format' => 'nickname_only@ns'],
        ['text' => 'Al', 'phonetic_text' => 'æl'],
        'nickname_only@ns',
    ],
    'a nickname without a format' => [
        ['nickname' => ['text' => 'Al']],
        ['text' => 'Al'],
        'full_first_only_nickname@ns',
    ],
    'a format and an empty nickname' => [
        ['nickname' => ['text' => '', 'phonetic_text' => ''], 'name_display_format' => 'full_first_only@ns'],
        ['text' => 'Sam', 'phonetic_text' => ''],
        'full_first_only@ns',
    ],
    'neither' => [[], ['text' => 'Sam', 'phonetic_text' => ''], 'full_first_only_nickname@ns'],
]);
