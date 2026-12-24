<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MigrationApiException;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\RevisionParents;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;

/**
 * Tests that `RevisionParents` reads which post a revision id belongs to from the migration
 * API's `/ids/<id>` route, keeps each answer for the run, and reports a read that fails (#1068).
 *
 * @command  php vendor/bin/pest tests/Unit/RevisionParentsTest.php
 */
beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
    RevisionParents::clear();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    RevisionParents::clear();
});

it('names the parent of a revision, and nothing for any other answer', function (array $payload, ?array $parent): void {
    expect(RevisionParents::fromPayload($payload))->toBe($parent);
})->with([
    'a revision' => [['id' => 9876, 'kind' => 'revision', 'post' => ['id' => 1234, 'type' => 'provider']], ['id' => 1234, 'type' => 'provider']],
    'a post' => [['id' => 1234, 'kind' => 'post', 'post' => ['id' => 1234, 'type' => 'provider']], null],
    'no row' => [['id' => 5555, 'kind' => 'missing', 'post' => null], null],
    'a revision with no parent' => [['id' => 9876, 'kind' => 'revision', 'post' => null], null],
    'a parent id of zero' => [['kind' => 'revision', 'post' => ['id' => 0, 'type' => 'provider']], null],
    'a parent id as a string' => [['kind' => 'revision', 'post' => ['id' => '1234', 'type' => 'provider']], null],
    'an empty parent type' => [['kind' => 'revision', 'post' => ['id' => 1234, 'type' => '']], null],
    'no parent type' => [['kind' => 'revision', 'post' => ['id' => 1234]], null],
    'no kind' => [['post' => ['id' => 1234, 'type' => 'provider']], null],
]);

it('asks nothing when the run does not read the migration API', function (): void {
    expect(RevisionParents::parentOf('9876'))->toBeNull();
});

it('asks once per id and keeps the answer for the run, a miss included', function (): void {
    $asked = [];
    RevisionParents::set(function (int $id) use (&$asked): array {
        $asked[] = $id;

        return $id === 9876
            ? ['id' => $id, 'kind' => 'revision', 'post' => ['id' => 1234, 'type' => 'provider']]
            : ['id' => $id, 'kind' => 'missing', 'post' => null];
    });

    expect(RevisionParents::parentOf('9876'))->toBe(['id' => 1234, 'type' => 'provider'])
        ->and(RevisionParents::parentOf('9876'))->toBe(['id' => 1234, 'type' => 'provider'])
        ->and(RevisionParents::parentOf('5555'))->toBeNull()
        ->and(RevisionParents::parentOf('5555'))->toBeNull()
        ->and($asked)->toBe([9876, 5555]);
});

it('does not ask about an id that is not positive', function (string $postId): void {
    $asked = [];
    RevisionParents::set(function (int $id) use (&$asked): array {
        $asked[] = $id;

        return [];
    });

    expect(RevisionParents::parentOf($postId))->toBeNull()
        ->and($asked)->toBe([]);
})->with(['zero' => ['0'], 'negative' => ['-4'], 'a word' => ['abc']]);

it('forgets every answer when the lookup is set again', function (): void {
    RevisionParents::set(static fn (int $id): array => ['kind' => 'revision', 'post' => ['id' => 1, 'type' => 'provider']]);
    RevisionParents::parentOf('9');
    RevisionParents::set(static fn (int $id): array => ['kind' => 'revision', 'post' => ['id' => 2, 'type' => 'location']]);

    expect(RevisionParents::parentOf('9'))->toBe(['id' => 2, 'type' => 'location']);
});

it('reports a failed read and drops that id, and asks about the next one', function (): void {
    $asked = [];
    RevisionParents::set(function (int $id) use (&$asked): array {
        $asked[] = $id;

        if ($id === 9) {
            throw MigrationApiException::fromErrorResponse('ids/9 answered 500', 'internal_server_error');
        }

        return ['kind' => 'revision', 'post' => ['id' => 1, 'type' => 'provider']];
    });

    expect(RevisionParents::parentOf('9'))->toBeNull()
        ->and(RevisionParents::parentOf('9'))->toBeNull()
        ->and(RevisionParents::parentOf('10'))->toBe(['id' => 1, 'type' => 'provider'])
        ->and($asked)->toBe([9, 10])
        ->and(ImportWarningManager::getWarnings('migration_api', 'revision_lookup_failed'))->toBe([[
            'post_id' => '9',
            'error' => 'ids/9 answered 500',
            'consequence' => 'this id is dropped as unresolved; a re-run may resolve it',
        ]]);
});

it('stops asking for the rest of the run when the site does not serve the route', function (): void {
    $asked = [];
    RevisionParents::set(function (int $id) use (&$asked): array {
        $asked[] = $id;

        throw MigrationApiException::fromErrorResponse('No route was found', 'rest_no_route');
    });

    expect(RevisionParents::parentOf('9'))->toBeNull()
        ->and(RevisionParents::parentOf('10'))->toBeNull()
        ->and($asked)->toBe([9]);

    $warnings = ImportWarningManager::getWarnings('migration_api', 'revision_lookup_failed');

    expect($warnings)->toHaveCount(1)
        ->and(\is_array($warnings[0] ?? null) ? ($warnings[0]['consequence'] ?? null) : null)->toContain('does not serve `/ids/<id>`');
});

it('asks about the lowest positive id', function (): void {
    $asked = [];
    RevisionParents::set(function (int $id) use (&$asked): array {
        $asked[] = $id;

        return ['id' => $id, 'kind' => 'revision', 'post' => ['id' => 2, 'type' => 'location']];
    });

    expect(RevisionParents::parentOf('1'))->toBe(['id' => 2, 'type' => 'location'])
        ->and($asked)->toBe([1]);
});
