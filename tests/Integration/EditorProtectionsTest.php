<?php

declare(strict_types=1);

/**
 * Tests `EditorProtections`: the editors-only switch, the page password and the publishing
 * schedule an editor stored are kept over an overwriting import, unless the import hides
 * the person the same way (#1173).
 *
 * @command  php vendor/bin/pest tests/Integration/EditorProtectionsTest.php
 */

use Statamic\Contracts\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EditorProtections;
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
    $entry->data($data);

    return $entry;
}

it('returns the data unchanged when there is no stored entry', function (): void {
    expect(EditorProtections::keep(null, ['title' => 'A']))->toBe(['title' => 'A']);
});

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

it('keeps a stored schedule where the import gives none', function (string $field): void {
    $stored = editorProtectionsEntry([$field => '2027-01-01 09:00']);

    expect(EditorProtections::keep($stored, []))->toBe([$field => '2027-01-01 09:00'])
        ->and(EditorProtections::keep($stored, [$field => '']))->toBe([$field => '2027-01-01 09:00'])
        ->and(EditorProtections::keep($stored, [$field => null]))->toBe([$field => '2027-01-01 09:00'])
        ->and(EditorProtections::keep($stored, [$field => '2027-02-02 09:00']))->toBe([$field => '2027-02-02 09:00'])
        ->and(EditorProtections::keep(editorProtectionsEntry([$field => '']), []))->toBe([]);
})->with(['publish_at', 'unpublish_at']);
