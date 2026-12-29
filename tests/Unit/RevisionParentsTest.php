<?php

declare(strict_types=1);

use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MigrationApiException;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\RevisionParents;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;

/**
 * Tests that `RevisionParents` reads which post a revision id belongs to from the migration
 * API's `/ids/<id>` route, keeps each answer for the run, and reports a read that fails (#1068).
 * Also that ids which are only posts not imported yet are settled many to a request, and that the
 * run says how many ids it looked up and how long that took (#1240).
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

/**
 * A site whose rows the lookups read, and the requests they send.
 */
final class RevisionParentsSite
{
    /**
     * The ids asked about on their own, in order.
     *
     * @var list<int>
     */
    public array $read = [];

    /**
     * The groups of ids counted, in order.
     *
     * @var list<list<int>>
     */
    public array $counted = [];

    /**
     * Read the lookups from a site where every id is a post, but for those named.
     *
     * @param  list<int>  $revisions  The ids that are revisions of post 1000
     * @param  list<int>  $missing  The ids of no row
     */
    public function __construct(array $revisions = [], array $missing = [])
    {
        RevisionParents::set(
            function (int $id) use ($revisions, $missing): array {
                $this->read[] = $id;

                return match (true) {
                    in_array($id, $revisions, true) => ['id' => $id, 'kind' => 'revision', 'post' => ['id' => 1000, 'type' => 'provider']],
                    in_array($id, $missing, true) => ['id' => $id, 'kind' => 'missing', 'post' => null],
                    default => ['id' => $id, 'kind' => 'post', 'post' => ['id' => $id, 'type' => 'provider']],
                };
            },
            function (string $type, array $ids) use ($revisions, $missing): int {
                expect($type)->toBe('provider');
                $this->counted[] = $ids;

                // Halving a group must end; no case here comes near this many counts
                if (count($this->counted) > 20) {
                    throw new LogicException('The groups are split without end.');
                }

                return count(array_diff($ids, $revisions, $missing));
            }
        );
    }
}

/**
 * What the run prints about its lookups.
 */
function revisionParentsReport(): string
{
    $output = new BufferedOutput;
    RevisionParents::report($output);

    return $output->fetch();
}

it('settles a group of posts with one request, and does not ask about any of them again (#1240)', function (): void {
    $site = new RevisionParentsSite;

    RevisionParents::confirmPosts('provider', [4, 2, 3, 2, 1, 0, -5]);

    expect($site->read)->toBe([1])
        ->and($site->counted)->toBe([[2, 3, 4]])
        ->and(RevisionParents::parentOf('3'))->toBeNull()
        ->and(RevisionParents::hasNoRow('3'))->toBeFalse()
        ->and($site->read)->toBe([1]);
});

it('halves a group that falls short, and leaves what is not a post to be asked about (#1240)', function (): void {
    $site = new RevisionParentsSite([5], [8]);

    RevisionParents::confirmPosts('provider', range(1, 9));

    // The second half of each split is known from the first, so it is not counted
    expect($site->read)->toBe([1])
        ->and($site->counted)->toBe([[2, 3, 4, 5, 6, 7, 8, 9], [2, 3, 4, 5], [2, 3], [4], [6, 7], [8]])
        ->and(RevisionParents::parentOf('5'))->toBe(['id' => 1000, 'type' => 'provider'])
        ->and(RevisionParents::parentOf('8'))->toBeNull()
        ->and(RevisionParents::hasNoRow('8'))->toBeTrue()
        ->and(RevisionParents::parentOf('4'))->toBeNull()
        ->and(RevisionParents::parentOf('9'))->toBeNull()
        ->and($site->read)->toBe([1, 5, 8]);
});

it('splits a group of an odd size with the larger half first (#1240)', function (): void {
    $site = new RevisionParentsSite([4]);

    RevisionParents::confirmPosts('provider', [1, 2, 3, 4]);

    expect($site->counted)->toBe([[2, 3, 4], [2, 3]]);
});

it('counts no more of a group that holds no post of the type (#1240)', function (): void {
    $site = new RevisionParentsSite([], [2, 3, 4]);

    RevisionParents::confirmPosts('provider', [1, 2, 3, 4]);
    array_map(RevisionParents::parentOf(...), ['2', '3', '4']);

    expect($site->counted)->toBe([[2, 3, 4]])
        ->and($site->read)->toBe([1, 2, 3, 4]);
});

it('leaves the ids to be asked about when WordPress changes between two counts (#1240)', function (array $answers, array $groups): void {
    /** @var list<int> $answers */
    $counted = [];
    RevisionParents::set(
        static fn (int $id): array => ['id' => $id, 'kind' => 'post', 'post' => ['id' => $id, 'type' => 'provider']],
        function (string $type, array $ids) use (&$counted, $answers): ?int {
            $counted[] = $ids;

            return $answers[count($counted) - 1] ?? null;
        }
    );

    RevisionParents::confirmPosts('provider', [1, 2, 3, 4, 5]);

    expect($counted)->toBe($groups)
        ->and(ImportWarningManager::getWarnings('migration_api', 'post_ids_check_failed'))->toBe([]);
})->with([
    'more than all of the second half' => [[3, 0, 1], [[2, 3, 4, 5], [2, 3], [4]]],
    'fewer than none of it' => [[1, 2], [[2, 3, 4, 5], [2, 3]]],
]);

it('asks about at most 100 ids in one request (#1240)', function (): void {
    $site = new RevisionParentsSite;

    RevisionParents::confirmPosts('provider', range(1, 102));

    expect($site->counted)->toBe([range(2, 101), [102]]);
});

it('does not ask again about an id it has an answer for (#1240)', function (): void {
    $site = new RevisionParentsSite;
    RevisionParents::parentOf('2');

    RevisionParents::confirmPosts('provider', [1, 2, 3]);
    RevisionParents::confirmPosts('provider', [1, 2, 3]);

    expect($site->read)->toBe([2])
        ->and($site->counted)->toBe([[1, 3]]);
});

it('counts nothing on a run that cannot ask about many ids at once (#1240)', function (): void {
    RevisionParents::confirmPosts('provider', [1, 2]);

    expect(RevisionParents::canConfirm())->toBeFalse()
        ->and(revisionParentsReport())->toBe('');

    $asked = [];
    RevisionParents::set(function (int $id) use (&$asked): array {
        $asked[] = $id;

        return ['id' => $id, 'kind' => 'missing', 'post' => null];
    });
    RevisionParents::confirmPosts('provider', [1, 2]);

    expect(RevisionParents::canConfirm())->toBeFalse()
        ->and($asked)->toBe([]);
});

it('counts nothing on a site that does not serve the route, after one request (#1240)', function (): void {
    $counted = 0;
    RevisionParents::set(
        static fn (int $id): array => throw MigrationApiException::fromErrorResponse('No route was found', 'rest_no_route'),
        function () use (&$counted): int {
            $counted++;

            return 0;
        }
    );

    expect(RevisionParents::canConfirm())->toBeTrue();

    RevisionParents::confirmPosts('provider', [1, 2, 3]);

    expect($counted)->toBe(0)
        ->and(RevisionParents::canConfirm())->toBeFalse()
        ->and(ImportWarningManager::getWarnings('migration_api', 'revision_lookup_failed'))->toHaveCount(1);
});

it('reports a count that cannot be used once, and asks about those ids one at a time (#1240)', function (?int $answer, int $failing, array $sizes, int $reported): void {
    $read = [];
    $counted = [];
    RevisionParents::set(
        function (int $id) use (&$read): array {
            $read[] = $id;

            return $id === 3
                ? ['id' => 3, 'kind' => 'revision', 'post' => ['id' => 1000, 'type' => 'provider']]
                : ['id' => $id, 'kind' => 'post', 'post' => ['id' => $id, 'type' => 'provider']];
        },
        function (string $type, array $ids) use (&$counted, $answer, $failing): ?int {
            $counted[] = count($ids);

            // The requests before the failing one say one id is not a post
            return count($counted) < $failing ? count($ids) - 1 : $answer;
        }
    );

    RevisionParents::confirmPosts('provider', range(1, 150));

    expect($counted)->toBe($sizes)
        ->and(RevisionParents::parentOf('3'))->toBe(['id' => 1000, 'type' => 'provider'])
        ->and(RevisionParents::parentOf('4'))->toBeNull()
        ->and($read)->toBe([1, 3, 4])
        ->and(ImportWarningManager::getWarnings('migration_api', 'post_ids_check_failed'))->toBe([[
            'post_type' => 'provider',
            'ids' => $reported,
            'error' => 'the site gave no count of the ids that fits the ids asked about',
            'consequence' => 'the `provider` ids not checked yet are looked up one at a time, which is slower; no reference is lost',
        ]]);
})->with([
    'no count' => [null, 1, [100], 100],
    'more than the ids asked about' => [101, 1, [100], 100],
    'less than none' => [-1, 1, [100], 100],
    'no count of a half' => [null, 2, [100, 50], 50],
]);

it('reports the error of a count that fails, and checks the next type all the same (#1240)', function (): void {
    $counted = [];
    RevisionParents::set(
        static fn (int $id): array => ['id' => $id, 'kind' => 'post', 'post' => ['id' => $id, 'type' => 'provider']],
        function (string $type, array $ids) use (&$counted): int {
            $counted[] = $type;

            return $type === 'provider'
                ? throw MigrationApiException::fromErrorResponse('posts/provider answered 500', 'internal_server_error')
                : count($ids);
        }
    );

    RevisionParents::confirmPosts('provider', [1, 2]);
    RevisionParents::confirmPosts('location', [3]);

    $warnings = ImportWarningManager::getWarnings('migration_api', 'post_ids_check_failed');

    expect($counted)->toBe(['provider', 'location'])
        ->and($warnings)->toHaveCount(1)
        ->and(is_array($warnings[0] ?? null) ? $warnings[0]['error'] ?? null : null)->toBe('posts/provider answered 500');
});

it('says how many ids it looked up, in how many requests, and how long they took (#1240)', function (): void {
    $now = 10.0;
    RevisionParents::set(
        function (int $id) use (&$now): array {
            $now += 0.5;

            if ($id === 9) {
                throw MigrationApiException::fromErrorResponse('ids/9 answered 500', 'internal_server_error');
            }

            return ['id' => $id, 'kind' => 'post', 'post' => ['id' => $id, 'type' => 'provider']];
        },
        function (string $type, array $ids) use (&$now): int {
            $now += 0.7;

            return count($ids);
        },
        function () use (&$now): float {
            return $now;
        }
    );

    expect(revisionParentsReport())->toBe('');

    RevisionParents::confirmPosts('provider', [1, 2, 3, 4]);
    RevisionParents::parentOf('9');
    RevisionParents::parentOf('9');

    // One id alone, three in one request, and one that failed, which took time as well
    expect(revisionParentsReport())->toBe('Looked up 5 WordPress id(s) that no entry carries: 3 request(s) to the migration API, 1.7 s.'.PHP_EOL);

    RevisionParents::set(static fn (int $id): array => []);

    expect(revisionParentsReport())->toBe('');

    RevisionParents::parentOf('1');

    expect(revisionParentsReport())->toBe('Looked up 1 WordPress id(s) that no entry carries: 1 request(s) to the migration API, 0.0 s.'.PHP_EOL);
});
