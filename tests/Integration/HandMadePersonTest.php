<?php

declare(strict_types=1);

use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People\HandMadePerson;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderMembershipRows;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * What a provider's import writes to an entry a person made by hand (#1303).
 *
 * @command  php vendor/bin/pest tests/Integration/HandMadePersonTest.php
 */
beforeEach(fn () => Collection::make('people')->save());

it('keeps each value the entry holds and fills in each empty one', function (mixed $held, mixed $expected): void {
    expect(handMadeMerge(['field' => $held], ['field' => 'imported']))->toBe(['field' => $expected]);
})->with([
    'text' => ['own', 'own'],
    'a switch set to no' => [false, false],
    'a zero' => [0, 0],
    'a list' => [['own'], ['own']],
    'null' => [null, 'imported'],
    'an empty text' => ['', 'imported'],
    'an empty list' => [[], 'imported'],
]);

it('keeps a value the import has none for, and fills in a field the entry does not name', function (): void {
    expect(handMadeMerge(['email' => 'own'], ['email' => null, 'fax' => 'imported', 'npi' => null]))
        ->toBe(['email' => 'own', 'fax' => 'imported', 'npi' => null]);
});

it('turns memberships an earlier import stored as slugs into rows, whatever the import has (#1331)', function (?array $imported): void {
    $row = ['id' => 'own', 'organization' => 'acs', 'membership_level' => 'fellow'];

    expect(handMadeMerge(['member_of' => ['ama', $row]], ['member_of' => $imported]))
        ->toBe(['member_of' => [...ProviderMembershipRows::make(['ama'], null), $row]]);
})->with([
    'a row' => [[['id' => 'new', 'organization' => 'aap', 'membership_level' => 'member']]],
    'nothing' => [null],
]);

it('always writes which WordPress post the entry is, and what that post names', function (string $key): void {
    expect(handMadeMerge([$key => ['old']], [$key => ['new']]))->toBe([$key => ['new']]);
})->with(['wordpress_source', 'wordpress_relationships']);

it('adds each imported job title the entry does not hold, after its own', function (array $held, array $imported, array $ids): void {
    $rows = handMadeMerge(['job_title' => $held], ['job_title' => $imported])['job_title'];

    expect(\is_array($rows) ? array_column($rows, 'id') : $rows)->toBe($ids)
        ->and(\is_array($rows) && array_is_list($rows))->toBeTrue();
})->with([
    'another title' => [[handMadeTitle('own', 'dean')], [handMadeTitle('new', 'chair')], ['own', 'new']],
    'the same title, saved by the Control Panel' => [
        [['id' => 'own', 'enabled' => true, 'department' => null, 'title' => ['object' => null, 'options' => [], 'co' => false, 'value' => 'dean', 'joiner' => ''], 'type' => 'role']],
        [handMadeTitle('new', 'dean')],
        ['own'],
    ],
    'the parts in another order' => [
        [['id' => 'own', 'type' => 'role', 'title' => ['role' => 'chair', 'object' => 'department']]],
        [['id' => 'new', 'type' => 'role', 'title' => ['object' => 'department', 'role' => 'chair']]],
        ['own'],
    ],
    'the same title in another set' => [[handMadeTitle('own', 'dean')], [handMadeTitle('new', 'dean', null, 'other')], ['own', 'new']],
    'the same department' => [[handMadeTitle('own', 'chair', 'org-a')], [handMadeTitle('new', 'chair', 'org-a')], ['own']],
    'another department' => [[handMadeTitle('own', 'chair', 'org-a')], [handMadeTitle('new', 'chair', 'org-b')], ['own', 'new']],
    'a department the entry does not give' => [[handMadeTitle('own', 'chair')], [handMadeTitle('new', 'chair', 'org-b')], ['own']],
    'a department the import does not give' => [[handMadeTitle('own', 'chair', 'org-a')], [handMadeTitle('new', 'chair')], ['own']],
    'one of two is new' => [[handMadeTitle('own', 'dean')], [handMadeTitle('new', 'dean'), handMadeTitle('new-2', 'chair')], ['own', 'new-2']],
    'the import gives one twice' => [[handMadeTitle('own', 'dean')], [handMadeTitle('new', 'chair'), handMadeTitle('new-2', 'chair')], ['own', 'new']],
    'rows with keys' => [['a' => handMadeTitle('own', 'dean')], [handMadeTitle('new', 'chair')], ['own', 'new']],
    'a zero in a title' => [[handMadeTitle('own', '0')], [['id' => 'new', 'type' => 'role', 'title' => ['value' => null]]], ['own', 'new']],
    'an imported row without a title' => [[handMadeTitle('own', 'chair', 'org-a')], [['id' => 'new', 'type' => 'role', 'department' => 'org-a']], ['own', 'new']],
]);

it('gives the name a middle name only when it has none', function (?string $held, string $imported, ?string $expected, bool $none): void {
    $name = static fn (?string $first, ?string $middle): array => [
        'first_name' => ['text' => $first],
        'no_middle_name' => $middle === null || $middle === '',
        'middle_name' => ['text' => $middle, 'phonetic_text' => null],
        'generational_suffix' => null,
    ];

    expect(handMadeMerge(['person_name' => $name('Own', $held)], ['person_name' => $name('Imported', $imported)]))->toBe(['person_name' => [
        'first_name' => ['text' => 'Own'],
        'no_middle_name' => $none,
        'middle_name' => ['text' => $expected, 'phonetic_text' => null],
        'generational_suffix' => null,
    ]]);
})->with([
    'none' => [null, 'Horatio', 'Horatio', false],
    'an initial' => ['H.', 'Horatio', 'H.', false],
    'none on either side' => [null, '', null, true],
]);

it('adds each imported link to another Find-a-Doc entry that the entry does not hold', function (string $field): void {
    expect(handMadeMerge([$field => ['own', 'both']], [$field => ['both', 'new']]))->toBe([$field => ['own', 'both', 'new']]);
})->with(['clinical_locations', 'expertise', 'conditions', 'treatments', 'clinical_resources']);

it('does not take two IDs that are the same number for one entry', function (): void {
    expect(handMadeMerge(['expertise' => ['10']], ['expertise' => ['1e1']]))->toBe(['expertise' => ['10', '1e1']]);
});

it('keeps a value of another shape than the import has', function (string $field): void {
    expect(handMadeMerge([$field => 'own'], [$field => ['new']]))->toBe([$field => 'own']);
})->with(['job_title', 'person_name', 'expertise']);

it('keeps job titles, a name and links the import has none for', function (string $field): void {
    expect(handMadeMerge([$field => ['own']], [$field => null]))->toBe([$field => ['own']]);
})->with(['job_title', 'person_name', 'expertise']);

/**
 * A job title row as the import writes one.
 *
 * @param  string  $id  The row ID
 * @param  string  $title  The title
 * @param  ?string  $department  The department, if any
 * @param  string  $type  The set
 * @return array<string, mixed> The row
 */
function handMadeTitle(string $id, string $title, ?string $department = null, string $type = 'role'): array
{
    $row = ['id' => $id, 'type' => $type, 'enabled' => true, 'title' => ['value' => $title]];

    return $department === null ? $row : [...$row, 'department' => $department];
}

/**
 * Merge imported values into an entry holding the given ones.
 *
 * @param  array<string, mixed>  $held  What the entry holds
 * @param  array<string, mixed>  $imported  What the import has
 * @return array<int|string, mixed> What is written
 */
function handMadeMerge(array $held, array $imported): array
{
    $entry = EntryFacade::make();
    \assert($entry instanceof Entry);
    $entry->collection('people');
    $entry->data($held);

    return HandMadePerson::merge($entry, $imported);
}
