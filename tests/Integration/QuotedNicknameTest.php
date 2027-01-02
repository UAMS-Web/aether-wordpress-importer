<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People\QuotedNickname;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

/**
 * A nickname goes into the name with the display format that prints it (#1390, #1424).
 *
 * @command  php vendor/bin/pest tests/Integration/QuotedNicknameTest.php
 */
uses(StatamicTestCase::class);

it('names the display format that prints the name as WordPress does', function (string $first, ?string $middle, ?string $suffix, string $format): void {
    $name = ['first_name' => ['text' => $first], 'middle_name' => ['text' => $middle], 'generational_suffix' => $suffix];

    expect(QuotedNickname::add(['person_name' => $name], 'Sam'))->toBe([
        'person_name' => [
            ...$name,
            'no_nickname' => false,
            'nickname' => ['text' => 'Sam', 'phonetic_text' => ''],
            'display_format' => $format,
        ],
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
    $data = QuotedNickname::add(['person_name' => ['first_name' => ['text' => $first], 'middle_name' => ['text' => $middle]]], $given);

    expect(data_get($data, 'person_name.nickname.text'))->toBe($nickname)
        ->and(data_get($data, 'person_name.display_format'))->toBe($format);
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

it('keeps the nickname and the display format the name holds', function (string $given, array $held, ?string $nickname, string $format): void {
    $name = ['first_name' => ['text' => 'James'], 'middle_name' => ['text' => 'David'], 'no_nickname' => true, ...$held];

    $data = QuotedNickname::add(['person_name' => $name], $given);

    expect(data_get($data, 'person_name.nickname.text'))->toBe($nickname)
        ->and(data_get($data, 'person_name.display_format'))->toBe($format);
})->with([
    'both' => ['Sam', ['nickname' => ['text' => 'Al'], 'display_format' => 'nickname_only@ns'], 'Al', 'nickname_only@ns'],
    'a nickname without a format' => ['Sam', ['nickname' => ['text' => 'Al']], 'Al', 'full_first_full_middle_nickname@ns'],
    'a format and an empty nickname' => ['Sam', ['nickname' => ['text' => ''], 'display_format' => 'full_first_only@ns'], 'Sam', 'full_first_only@ns'],
    'a format, and the own initials with periods' => ['J.D.', ['display_format' => 'full_first_only@ns'], null, 'full_first_only@ns'],
    'a format, and the own initials without periods' => ['JD', ['display_format' => 'full_first_only@ns'], 'JD', 'full_first_only@ns'],
    'another nickname than the own initials' => ['JD', ['nickname' => ['text' => 'Jim']], 'Jim', 'full_first_full_middle_nickname@ns'],
]);

it('adds no nickname to an entry without a name', function (): void {
    expect(QuotedNickname::add(['person_name' => null], 'Sam'))->toBe(['person_name' => null]);
});

it('adds nothing for a provider without a nickname', function (): void {
    expect(QuotedNickname::add(['person_name' => ['first_name' => ['text' => 'Ava']]], null))->toBe(['person_name' => ['first_name' => ['text' => 'Ava']]]);
});
