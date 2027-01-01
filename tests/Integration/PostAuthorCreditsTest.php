<?php

declare(strict_types=1);

/**
 * Tests `PostAuthorCredits`: which author a post credits, which posts hide their creators,
 * and how an author with no match is reported (#1382).
 *
 * @command  php vendor/bin/pest tests/Integration/PostAuthorCreditsTest.php
 */

use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\PostAuthorCredits;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\TemporaryFileRegistry;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Write an export part that lists the given authors.
 *
 * @param  list<array{string, string, string, string}>  $authors  Each author's id, login, email and display name
 * @param  string  $items  The items after them
 * @return string The part's path
 */
function authorCreditsPart(array $authors, string $items = ''): string
{
    $xml = '';

    foreach ($authors as [$id, $login, $email, $name]) {
        $xml .= "<wp:author><wp:author_id> {$id} </wp:author_id><wp:author_login><![CDATA[ {$login} ]]></wp:author_login>"
            ."<wp:author_email><![CDATA[ {$email} ]]></wp:author_email>"
            ."<wp:author_display_name><![CDATA[ {$name} ]]></wp:author_display_name></wp:author>\n";
    }

    $path = TemporaryFileRegistry::create('author-credits');
    \file_put_contents($path, <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/">
<channel>
<title>News</title>
{$xml}{$items}</channel>
</rss>
XML);

    return $path;
}

/**
 * Save a `people` entry.
 *
 * @param  string  $id  The entry id
 * @param  mixed  $email  The `uams_email` value
 * @param  string  $collection  The collection
 * @param  string  $site  The site
 */
function authorCreditsPerson(string $id, mixed $email, string $collection = 'people', string $site = 'default'): void
{
    $entry = EntryFacade::make();
    \assert($entry instanceof Entry);
    $entry->collection($collection);
    $entry->locale($site);
    $entry->id($id);
    $entry->slug($id);
    $entry->data(['title' => $id, 'uams_email' => $email]);
    $entry->save();
}

/**
 * A stored post holding the given creator value.
 *
 * @param  mixed  $creator  The creator group
 * @return Entry The entry
 */
function authorCreditsPost(mixed $creator): Entry
{
    $entry = EntryFacade::make();
    \assert($entry instanceof Entry);
    $entry->collection('posts');
    $entry->data(['creator' => $creator]);

    return $entry;
}

beforeEach(function (): void {
    config(['statamic.search.indexes' => []]);
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'news' => ['name' => 'News', 'locale' => 'en_US', 'url' => '/news/'],
    ]);

    foreach (['people', 'posts'] as $handle) {
        $collection = CollectionFacade::make($handle);
        $collection->sites(['default', 'news']);
        $collection->save();
    }

    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    TemporaryFileRegistry::sweep();
});

it("credits the one person with the author's email as the writer, whatever its case and spaces", function (string $site): void {
    authorCreditsPerson('jane', ' JANE@example.test ');
    authorCreditsPerson('sam', 'sam@example.test');
    $credits = PostAuthorCredits::forExport([authorCreditsPart([['7', 'jdoe', 'Jane@Example.test', 'Jane Doe']])], $site);

    expect($credits->credit(' jdoe ', ['title' => 'A', 'hide_creator_query' => true]))
        ->toBe(['title' => 'A', 'hide_creator_query' => true, 'creator' => ['writer' => ['jane']]]);

    $credits->report();
    expect(ImportWarningManager::getAllWarnings())->toBe([]);
})->with(['default', 'news']);

it('reads the authors of every export part, and keeps the first of two with one login', function (): void {
    authorCreditsPerson('jane', 'jane@example.test');
    authorCreditsPerson('sam', 'sam@example.test');
    $credits = PostAuthorCredits::forExport([
        authorCreditsPart([['7', 'jdoe', 'jane@example.test', 'Jane']]),
        authorCreditsPart([['7', 'jdoe', 'sam@example.test', 'Jane'], ['8', 'sam', 'sam@example.test', 'Sam']]),
    ], 'default');

    expect($credits->credit('jdoe', []))->toBe(['creator' => ['writer' => ['jane']]])
        ->and($credits->credit('sam', []))->toBe(['creator' => ['writer' => ['sam']]]);
});

it('reads no author from a part that cannot be opened', function (): void {
    authorCreditsPerson('jane', 'jane@example.test');
    $missing = TemporaryFileRegistry::create('author-credits');
    \unlink($missing);
    \set_error_handler(static fn (): bool => true);

    try {
        $credits = PostAuthorCredits::forExport([
            $missing,
            authorCreditsPart([['7', 'jdoe', 'jane@example.test', 'Jane']]),
        ], 'default');
    } finally {
        \restore_error_handler();
    }

    expect($credits->credit('jdoe', []))->toBe(['creator' => ['writer' => ['jane']]]);
});

it('keeps the authors ahead of the place where a part breaks off', function (): void {
    authorCreditsPerson('jane', 'jane@example.test');
    $part = authorCreditsPart([['7', 'jdoe', 'jane@example.test', 'Jane'], ['8', 'sam', 'sam@example.test', 'Sam']]);
    $xml = (string) \file_get_contents($part);
    \file_put_contents($part, \substr($xml, 0, (int) \strrpos($xml, '<wp:author_email>')));
    \set_error_handler(static fn (): bool => true);

    try {
        $credits = PostAuthorCredits::forExport([$part], 'default');
    } finally {
        \restore_error_handler();
    }

    expect($credits->credit('jdoe', []))->toBe(['creator' => ['writer' => ['jane']]])
        ->and($credits->credit('sam', []))->toBe([]);
});

it('stops at the first item', function (): void {
    authorCreditsPerson('jane', 'jane@example.test');
    $late = '<item><title>One</title></item><wp:author><wp:author_login>late</wp:author_login><wp:author_email>jane@example.test</wp:author_email></wp:author>';
    $credits = PostAuthorCredits::forExport([authorCreditsPart([], $late)], 'default');

    expect($credits->credit('late', []))->toBe([]);
});

it('credits nobody and reports the author once, with the reason and the number of posts', function (string $email, string $reason): void {
    authorCreditsPerson('one', 'twice@example.test');
    authorCreditsPerson('two', 'Twice@example.test');
    authorCreditsPerson('blank', ' ');
    authorCreditsPerson('none', null);
    authorCreditsPerson('elsewhere', 'news@example.test', 'people', 'news');
    authorCreditsPerson('a-post', 'post@example.test', 'posts');
    $credits = PostAuthorCredits::forExport([authorCreditsPart([['7', 'jdoe', $email, 'Jane Doe']])], 'default');

    expect($credits->credit('jdoe', ['title' => 'A']))->toBe(['title' => 'A'])
        ->and($credits->credit('jdoe', ['title' => 'B']))->toBe(['title' => 'B']);

    $credits->report();
    $credits->report();

    expect(ImportWarningManager::getAllWarnings())->toBe(['content' => ['post_authors_not_credited' => [
        ['author' => 'Jane Doe', 'wordpress_user_id' => '7', 'reason' => $reason, 'posts' => 2],
    ]]]);
})->with([
    'no person' => ['nobody@example.test', "No people entry has this author's email address"],
    'two people' => ['twice@example.test', "More than one people entry has this author's email address"],
    'no email in the export' => ['', 'The export has no email address for this author'],
    'a person of another site' => ['news@example.test', "No people entry has this author's email address"],
    'an entry that is not a person' => ['post@example.test', "No people entry has this author's email address"],
]);

it('never reports an email address as a name', function (string $login, string $name, string $expected): void {
    $credits = PostAuthorCredits::forExport([authorCreditsPart([['7', $login, 'jane@example.test', $name]])], 'default');
    $credits->credit($login, []);
    $credits->report();

    expect(ImportWarningManager::getWarnings('content', PostAuthorCredits::WARNING_TYPE))->toHaveCount(1)
        ->and(\json_encode(ImportWarningManager::getAllWarnings()))->toContain('"author":"'.$expected.'"')->not->toContain('@');
})->with([
    'the display name' => ['jane@example.test', 'Jane Doe', 'Jane Doe'],
    'the login, where the display name is an address' => ['jdoe', 'jane@example.test', 'jdoe'],
    'the login, where there is no display name' => ['jdoe', '', 'jdoe'],
    'neither' => ['jane@example.test', 'jane@example.test', 'Name not shown, because it is an email address'],
]);

it('reports a login the export does not list, and one made of digits', function (): void {
    $credits = PostAuthorCredits::forExport([authorCreditsPart([])], 'default');
    $credits->credit('1234', []);
    $credits->report();

    expect(ImportWarningManager::getWarnings('content', PostAuthorCredits::WARNING_TYPE))->toBe([[
        'author' => '1234',
        'wordpress_user_id' => '',
        'reason' => 'The export has no email address for this author',
        'posts' => 1,
    ]]);
});

it('says nothing about a post without an author', function (): void {
    $credits = PostAuthorCredits::forExport([authorCreditsPart([])], 'default');

    expect($credits->credit(' ', ['title' => 'A']))->toBe(['title' => 'A']);

    $credits->report();
    expect(ImportWarningManager::getAllWarnings())->toBe([]);
});

it('hides the creators of a post by a shared account, and credits no one', function (mixed $configured): void {
    config([PostAuthorCredits::SHARED_KEY => $configured]);
    authorCreditsPerson('office', 'office@example.test');
    $credits = PostAuthorCredits::forExport([authorCreditsPart([['7', 'office', 'Office@example.test', 'Office']])], 'default');

    expect($credits->credit('office', ['hide_creator_query' => false]))->toBe(['hide_creator_query' => true]);

    $credits->report();
    expect(ImportWarningManager::getAllWarnings())->toBe([])
        ->and($credits->sharedAccountCount())->toBe(2);
})->with([
    'a list' => [[7, 'other@example.test', ' OFFICE@example.test ', 'office@example.test']],
    'a comma-separated string' => ['other@example.test, OFFICE@example.test,'],
]);

it('hides no creators where the configuration names no account', function (mixed $configured): void {
    config([PostAuthorCredits::SHARED_KEY => $configured]);
    $credits = PostAuthorCredits::forExport([authorCreditsPart([['7', 'jdoe', '', 'Jane']])], 'default');

    expect($credits->credit('jdoe', ['hide_creator_query' => false]))->toBe(['hide_creator_query' => false])
        ->and($credits->sharedAccountCount())->toBe(0);
})->with(['not set' => [null], 'an empty string' => [''], 'blank entries' => [[' ', '']], 'not a list' => [true]]);

it('leaves a creator the stored post holds, and its visibility, as they are', function (string $login): void {
    config([PostAuthorCredits::SHARED_KEY => ['office@example.test']]);
    authorCreditsPerson('jane', 'jane@example.test');
    $credits = PostAuthorCredits::forExport([authorCreditsPart([
        ['7', 'jdoe', 'jane@example.test', 'Jane'],
        ['8', 'office', 'office@example.test', 'Office'],
        ['9', 'sam', 'sam@example.test', 'Sam'],
    ])], 'default');
    $data = ['hide_creator_query' => false];

    expect($credits->credit($login, $data, authorCreditsPost(['host' => null, 'editor' => ['someone']])))->toBe($data);

    $credits->report();
    expect(ImportWarningManager::getAllWarnings())->toBe([]);
})->with(['jdoe', 'office', 'sam']);

it('credits the author of a stored post whose creator roles are empty', function (mixed $creator): void {
    authorCreditsPerson('jane', 'jane@example.test');
    $credits = PostAuthorCredits::forExport([authorCreditsPart([['7', 'jdoe', 'jane@example.test', 'Jane']])], 'default');

    expect($credits->credit('jdoe', [], authorCreditsPost($creator)))->toBe(['creator' => ['writer' => ['jane']]]);
})->with(['no creator' => [null], 'empty roles' => [['host' => null, 'writer' => [], 'editor' => '']]]);
