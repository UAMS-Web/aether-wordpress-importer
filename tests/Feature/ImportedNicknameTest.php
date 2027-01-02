<?php

declare(strict_types=1);

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Validator;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People\QuotedNickname;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderFieldMapper;
use UAMSWeb\Aether\WordPressImporter\Tests\Feature\HostTestCase;

/**
 * The host accepts and prints a nickname the import took out of a middle name (#1390).
 *
 * @command  php artisan test vendor/uams-web/aether-wordpress-importer/tests/Feature/ImportedNicknameTest.php
 */
uses(HostTestCase::class);

it('prints the name as WordPress does, in parts the host accepts', function (string $first, string $middle, string $suffix, string $printed): void {
    $mapped = (new ProviderFieldMapper)->map([
        'physician_first_name' => $first,
        'physician_middle_name' => $middle,
        'physician_last_name' => 'McCoy',
        'physician_pedigree' => $suffix,
    ]);
    $data = QuotedNickname::add($mapped['data'], $mapped['nickname'], null);

    // The rule is the host's, so its class is named by a string
    $rule = app('App\Rules\Name');
    \assert($rule instanceof ValidationRule);
    $nickname = data_get($data, 'nickname.text');
    $parts = ['middle' => data_get($data, 'person_name.middle_name.text'), 'nickname' => $nickname];
    $rules = ['middle' => ['nullable', $rule], 'nickname' => ['required', $rule]];

    // A nickname of initials needs the rule of UAMS-Web/uams-statamic#2915, which tests it; only its
    // printed name is compared here until the host has that rule
    if (\is_string($nickname) && str_contains($nickname, '.')) {
        unset($rules['nickname']);
    }

    expect(Validator::make($parts, $rules)->passes())->toBeTrue();

    // `display_name_full` is the value the pages, lists and structured data print
    $entry = EntryFacade::make();
    \assert($entry instanceof Entry);
    $entry->collection('people');
    $entry->data($data);

    expect(data_get($entry->value('display_name_full'), 'text'))->toBe($printed);
})->with([
    'an initial' => ['Leonard', 'H. "Bones"', '', 'Leonard H. "Bones" McCoy'],
    'only a nickname' => ['Leonard', '"Bones"', '', 'Leonard "Bones" McCoy'],
    'a middle name' => ['Leonard', 'Horatio "Bones"', '', 'Leonard Horatio "Bones" McCoy'],
    'two initials' => ['L.', 'H. “Bones”', '', 'L. H. "Bones" McCoy'],
    'a nickname of initials' => ['Leonard', 'H. "B.J."', '', 'Leonard H. "B.J." McCoy'],
    'the own initials without periods' => ['James', 'David "JD"', '', 'JD McCoy'],
    'a suffix' => ['Leonard', 'H. "Bones"', 'Jr.', 'Leonard H. "Bones" McCoy Jr.'],
]);
