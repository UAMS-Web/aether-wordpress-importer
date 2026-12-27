<?php

declare(strict_types=1);

/**
 * Tests `EditorProtections`: the editors-only switch, the page password and the publishing
 * unpublish date an editor stored are kept over an overwriting import, unless the import hides
 * the person the same way (#1173).
 *
 * @command  php vendor/bin/pest tests/Integration/EditorProtectionsTest.php
 */

use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EditorProtections;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * An unsaved entry holding the given data.
 *
 * @param  array<string, mixed>  $data  The stored data
 * @return Entry The entry
 */
function editorProtectionsEntry(array $data): Entry
{
    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $entry->data($data);

    return $entry;
}

it('returns the data unchanged when there is no stored entry', function (): void {
    expect(EditorProtections::keep(null, ['title' => 'A']))->toBe(['title' => 'A']);
});

/**
 * @param  array<string, mixed>  $data  The data the import writes
 * @param  array<string, mixed>  $expected  The data after the stored protections are added
 */
it('keeps a stored editors-only switch over the import\'s false, and leaves a stored false alone', function (mixed $stored, array $data, array $expected): void {
    expect(EditorProtections::keep(editorProtectionsEntry(['editors_only' => $stored]), $data))->toBe($expected);
})->with([
    'stored true, import false' => [true, ['editors_only' => false], ['editors_only' => true]],
    'stored true, import none' => [true, [], ['editors_only' => true]],
    'stored false, import none' => [false, [], []],
    'stored false, import true' => [false, ['editors_only' => true], ['editors_only' => true]],
    // A truthy value that is not the switch's true is not an editor's choice
    'stored a string' => ['1', [], []],
]);

it('keeps a stored password as a set, unless the import writes one', function (): void {
    $stored = editorProtectionsEntry(['password_protected' => true, 'visibility_password' => 'hash', 'is_password_hashed' => true]);

    expect(EditorProtections::keep($stored, []))->toBe(['password_protected' => true, 'visibility_password' => 'hash', 'is_password_hashed' => true])
        ->and(EditorProtections::keep($stored, ['password_protected' => true, 'visibility_password' => 'wp', 'is_password_hashed' => true]))
        ->toBe(['password_protected' => true, 'visibility_password' => 'wp', 'is_password_hashed' => true])
        ->and(EditorProtections::keep(editorProtectionsEntry(['password_protected' => false, 'visibility_password' => 'old']), []))->toBe([])
        // Only the password fields the entry holds are carried
        ->and(EditorProtections::keep(editorProtectionsEntry(['password_protected' => true]), []))->toBe(['password_protected' => true]);
});

it('keeps a stored unpublish date where the import gives none', function (): void {
    $stored = editorProtectionsEntry(['unpublish_at' => '2027-01-01 09:00']);

    expect(EditorProtections::keep($stored, []))->toBe(['unpublish_at' => '2027-01-01 09:00'])
        ->and(EditorProtections::keep($stored, ['unpublish_at' => '']))->toBe(['unpublish_at' => '2027-01-01 09:00'])
        ->and(EditorProtections::keep($stored, ['unpublish_at' => null]))->toBe(['unpublish_at' => '2027-01-01 09:00'])
        ->and(EditorProtections::keep($stored, ['unpublish_at' => '2027-02-02 09:00']))->toBe(['unpublish_at' => '2027-02-02 09:00'])
        ->and(EditorProtections::keep(editorProtectionsEntry(['unpublish_at' => '']), []))->toBe([]);
});

it('never keeps a stored publish date, which would publish an entry WordPress withdrew', function (): void {
    expect(EditorProtections::keep(editorProtectionsEntry(['publish_at' => '2030-01-02 03:04']), []))->toBe([]);
});

it('notes a switch kept over the import\'s false and a publish date the import dropped, and nothing else', function (): void {
    $stored = editorProtectionsEntry(['editors_only' => true, 'password_protected' => true, 'publish_at' => '2030-01-02 03:04']);

    expect(EditorProtections::notes($stored, ['editors_only' => false, 'password_protected' => false]))->toBe([
        'editors_only: kept true although WordPress no longer sets it; an earlier import may have set it, so check whether the entry should stay hidden',
        'password_protected: kept true although WordPress no longer sets it; an earlier import may have set it, so check whether the entry should stay hidden',
        "publish_at: dropped the stored date 2030-01-02 03:04, because WordPress no longer schedules it; set it again if it was an editor's",
    ])
        // The import writing the same protections, or leaving a switch unset, is nothing to check
        ->and(EditorProtections::notes($stored, ['editors_only' => true, 'password_protected' => true, 'publish_at' => '2030-01-02 03:04']))->toBe([])
        ->and(EditorProtections::notes(editorProtectionsEntry(['editors_only' => true]), []))->toBe([])
        ->and(EditorProtections::notes(null, ['editors_only' => false]))->toBe([]);
});

it('notes a dropped publish date stored as something other than a string, naming no value it cannot print', function (mixed $stored, string $shown): void {
    expect(EditorProtections::notes(editorProtectionsEntry(['publish_at' => $stored]), []))->toBe([
        "publish_at: dropped the stored date {$shown}, because WordPress no longer schedules it; set it again if it was an editor's",
    ]);
})->with([
    'a timestamp' => [1893553440, '1893553440'],
    'a list' => [['2030-01-02 03:04'], ''],
]);

it('reads the WordPress post ID out of an import\'s entry ID, or nothing', function (string $entryId, string $postId): void {
    expect(EditorProtections::postIdFromEntryId($entryId))->toBe($postId);
})->with([
    'slug, post and random part' => ['a-page-508-AAAAAAAAAAAAAAAA', '508'],
    'the shortest' => ['x-7-A', '7'],
    'too few parts' => ['page-508', ''],
    'a number and one part' => ['508-A', ''],
    'no number' => ['a-page-AAAAAAAAAAAAAAAA', ''],
    'a signed number' => ['a-+5-A', ''],
]);

it('reports the notes in the run\'s summary, naming the entry, and reports nothing without notes', function (): void {
    ImportWarningManager::clearWarnings();

    EditorProtections::report([], 'people', 'default', 'quiet-person', '7');
    EditorProtections::report(['editors_only: note'], 'people', 'default', 'hidden-person', '8');

    expect(ImportWarningManager::getWarnings('content', 'editor_protections_to_check'))->toBe([[
        'collection' => 'people',
        'site' => 'default',
        'slug' => 'hidden-person',
        'post_id' => '8',
        'notes' => ['editors_only: note'],
    ]]);
});
