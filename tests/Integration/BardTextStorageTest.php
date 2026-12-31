<?php

declare(strict_types=1);

/**
 * Tests that rich text the importer parses is the same text after Statamic writes the entry's
 * file and reads it back: the YAML library chooses the quotes, so the importer changes nothing
 * first and rewrites no file afterwards (#1344).
 *
 * @command  php vendor/bin/pest tests/Integration/BardTextStorageTest.php
 */

use Illuminate\Support\Facades\File;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\YAML;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\BardParser;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Save an entry with the given data and answer what its file reads back as.
 *
 * @param  array<string, mixed>  $data
 */
function bardStoredData(Entry $entry, array $data): mixed
{
    $entry->data($data);
    $entry->save();
    $path = $entry->path();
    assert(is_string($path));

    return YAML::parse(File::get($path));
}

/**
 * A new, unsaved entry in a new collection.
 */
function bardStoredEntry(): Entry
{
    CollectionFacade::make('pages')->save();
    $entry = EntryFacade::make();
    assert($entry instanceof Entry);
    $entry->collection('pages');
    $entry->slug('sickbay');

    return $entry;
}

it('stores parsed text so that it reads back unchanged', function (string $text): void {
    $html = '<p>'.str_replace("\n", '<br>', $text).'</p><pre><code>'.$text.'</code></pre>';
    $content = new BardParser()->parse($html);
    $data = ['title' => 'Sickbay', 'content' => $content, 'rows' => [['body' => $content]]];

    // The parser keeps the text as it is, so the file is compared with the real characters
    expect(json_encode($content))->toContain((string) json_encode($text))
        ->and(bardStoredData(bardStoredEntry(), $data))->toMatchArray($data);
})->with([
    'a non-breaking space first' => ["\u{00A0}Open daily"],
    'a non-breaking space in the middle' => ["Open\u{00A0}daily"],
    'a non-breaking space last' => ["Open daily:\u{00A0}"],
    'one on each of two lines' => ["Open\u{00A0}daily\nand\u{00A0}nightly"],
    'one beside both kinds of quotes' => ["\"It's\u{00A0}open\""],
    'an ellipsis alone' => ['...'],
    'three hyphens alone' => ['---'],
    'a line of three hyphens' => ["one\n---\ntwo"],
    'an ellipsis last' => ['I just taught myself. So...'],
]);

it('stores a non-breaking space standing alone', function (): void {
    $data = ['title' => 'Sickbay', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => "\u{00A0}"]]]]];

    expect(bardStoredData(bardStoredEntry(), $data))->toMatchArray($data);
});

it('replaces the characters an earlier version stored', function (): void {
    $entry = bardStoredEntry();
    $earlier = ['title' => 'Sickbay', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Open\_daily']]]]];
    // The control: a stored backslash and underscore read back as those two characters
    expect(bardStoredData($entry, $earlier))->toMatchArray($earlier);

    $again = ['title' => 'Sickbay', 'content' => new BardParser()->parse('<p>Open&nbsp;daily</p>')];

    expect(bardStoredData($entry, $again))->toMatchArray($again)
        ->and(json_encode($again))->toContain((string) json_encode("Open\u{00A0}daily"));
});
