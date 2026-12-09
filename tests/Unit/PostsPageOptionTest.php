<?php

declare(strict_types=1);

/**
 * Tests reading the WordPress posts page out of an `/options` payload (#68).
 *
 * WordPress honors `page_for_posts` only when `show_on_front` is `page`, and stores an unset
 * posts page as `'0'`, so each of those is a case where a row is present and names no posts
 * page.
 *
 * @command  php vendor/bin/pest tests/Unit/PostsPageOptionTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\PostsPageOption;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

/**
 * An `/options` payload serving the given rows in the fixture's envelope.
 *
 * @param  array<string, mixed>  $options  The rows
 * @return array<mixed> The payload
 */
function postsPagePayload(array $options): array
{
    return array_replace(MigrationApiFixtures::options('posts-page'), ['options' => $options]);
}

it('reads the posts page from the fixture that serves one', function (): void {
    expect(PostsPageOption::fromPayload(MigrationApiFixtures::options('posts-page')))->toBe('9101');
});

it('reads no posts page from a site that records none', function (): void {
    expect(PostsPageOption::fromPayload(MigrationApiFixtures::options('no-knowledge-base')))->toBeNull();
});

it('reads no posts page when the front page shows posts, whatever page_for_posts holds', function (): void {
    expect(PostsPageOption::fromPayload(postsPagePayload(['show_on_front' => 'posts', 'page_for_posts' => '9101'])))->toBeNull()
        ->and(PostsPageOption::fromPayload(postsPagePayload(['page_for_posts' => '9101'])))->toBeNull();
});

it('reads no posts page from a value that is not a page id', function (mixed $value): void {
    expect(PostsPageOption::fromPayload(postsPagePayload(['show_on_front' => 'page', 'page_for_posts' => $value])))->toBeNull();
})->with([
    'unset, as WordPress stores it' => ['0'],
    'empty' => [''],
    'zero' => [0],
    'negative' => ['-4'],
    'leading zero' => ['09101'],
    'not a number' => ['news'],
    'a list' => [['9101']],
    'absent' => [null],
]);

it('reads an integer page id as the same id', function (): void {
    expect(PostsPageOption::fromPayload(postsPagePayload(['show_on_front' => 'page', 'page_for_posts' => 9101])))->toBe('9101');
});

it('reads no posts page from a payload with no options map', function (): void {
    expect(PostsPageOption::fromPayload([]))->toBeNull()
        ->and(PostsPageOption::fromPayload(['options' => 'x']))->toBeNull();
});

it('reads the options endpoint for the site it is given', function (): void {
    $client = new class('https://example.test', 'shhh') extends Client
    {
        /** @var list<array{string, int|null}> */
        public array $calls = [];

        public function get(string $path, ?int $site = null, array $query = []): array
        {
            $this->calls[] = [$path, $site];

            return MigrationApiFixtures::options('posts-page');
        }
    };

    expect(PostsPageOption::read($client, 50))->toBe('9101')
        ->and($client->calls)->toBe([['options', 50]]);
});
