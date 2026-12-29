<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi;

use Closure;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;

/**
 * Tells which post a WordPress revision id belongs to, through the migration API's `/ids/<id>` route (#1068).
 *
 * Find-a-Doc settings on some pages name a provider, location or expertise post by the id of one
 * of its revisions. No entry carries a revision id, so the reference is resolved through the
 * revision's parent post, which only the source site can name. The route answers `kind`
 * `revision` with the parent's id and type, `post` for an id that is a post already, and
 * `missing` for an id with no row ({@see self::fromPayload()}).
 *
 * The lookup is set for a run that reads the migration API and cleared for every other, since a
 * WXR file carries no revision rows and a previous run's client would otherwise answer for the
 * wrong network. Answers are kept for the run, so an id named on many pages is asked once.
 *
 * Nearly every id asked about is a post that is only not imported yet. {@see self::confirmPosts()}
 * settles those many to a request, before {@see self::parentOf()} asks about the rest one at a
 * time (#1240).
 */
final class RevisionParents
{
    /**
     * The most ids one request asks about, which keeps its address under 3,000 characters.
     */
    // PCOV records no line for a constant; the test of 101 ids fails on either change.
    // owner: @joshdaugherty, review: 2027-03-27
    // @pest-mutate-ignore: IncrementInteger, DecrementInteger
    private const int GROUP_SIZE = 100;

    /**
     * Reads `/ids/<id>` for an id, or null when the run does not read the migration API.
     *
     * @var (Closure(int): array<int|string, mixed>)|null
     */
    private static ?Closure $read = null;

    /**
     * Counts how many of some ids are posts of a type, or null when the run cannot ask.
     *
     * @var (Closure(string, non-empty-list<int>): ?int)|null
     */
    private static ?Closure $count = null;

    /**
     * Reads the current time in seconds, or null for the system's monotonic clock.
     *
     * @var (Closure(): float)|null
     */
    private static ?Closure $clock = null;

    /**
     * How many requests the lookup has sent.
     */
    private static int $requests = 0;

    /**
     * How long those requests took, in seconds.
     */
    private static float $seconds = 0.0;

    /**
     * The parent each id asked about resolved to, or null for an id that is not a revision.
     *
     * @var array<int, array{id: int, type: string}|null>
     */
    private static array $answers = [];

    /**
     * The ids the route answered `missing` for: no post or revision row has the id (#1091).
     *
     * @var array<int, bool>
     */
    private static array $noRow = [];

    /**
     * Point the lookup at a run's migration API client.
     *
     * @param  Client  $client  The run's client
     * @param  int|null  $site  The network site id the run reads, or null for the API's default site
     */
    public static function useClient(
        Client $client,
        ?int $site
    ): void {
        self::set(
            static fn (int $id): array => $client->get("ids/{$id}", $site),
            // Only the total is read, so ask for a page past the end, which holds no record to build
            static fn (string $type, array $ids): ?int => $client->total("posts/{$type}", $site, ['include' => $ids, 'page' => \count($ids) + 1])
        );
    }

    /**
     * Set how an id is read, or turn the lookup off with null. Clears the answers and the count kept.
     *
     * @param  (Closure(int): array<int|string, mixed>)|null  $read  Reads `/ids/<id>` for an id
     * @param  (Closure(string, non-empty-list<int>): ?int)|null  $count  Counts how many of some ids are posts of a type, or null to ask about every id on its own
     * @param  (Closure(): float)|null  $clock  Reads the current time in seconds; a monotonic clock by default
     */
    public static function set(
        ?Closure $read,
        ?Closure $count = null,
        ?Closure $clock = null
    ): void {
        self::$read = $read;
        self::$count = $count;
        self::$clock = $clock;
        self::$requests = 0;
        self::$seconds = 0.0;
        self::$answers = [];
        self::$noRow = [];
    }

    /**
     * Turn the lookup off, as on a run that reads a WXR file.
     */
    public static function clear(): void
    {
        self::set(null);
    }

    /**
     * Whether ids can be asked about many to a request ({@see self::confirmPosts()}).
     *
     * @return bool True on a run that reads the migration API, until the site turns out not to serve `/ids/<id>`
     */
    public static function canConfirm(): bool
    {
        return self::$read instanceof Closure && self::$count instanceof Closure;
    }

    /**
     * Settle which of some ids are posts of a type, many to a request (#1240).
     *
     * The site is asked how many of a group are posts of the type. When all of them are, none is a
     * revision or deleted, and {@see self::parentOf()} answers for each without asking again. A group
     * that falls short is halved until the ids that are something else are found, and those are left
     * for {@see self::parentOf()} to ask about, so what each of them is still comes from `/ids/<id>`.
     *
     * @param  string  $type  The WordPress post type the ids are named as
     * @param  list<int>  $ids  The ids, none of which an entry carries
     */
    public static function confirmPosts(
        string $type,
        array $ids
    ): void {
        $ids = \array_filter(
            \array_unique($ids),
            static fn (int $id): bool => $id > 0 && ! \array_key_exists($id, self::$answers)
        );

        // The ids that are not posts are often close together, so neighbors go in one group
        \sort($ids);

        // The first id of the run goes on its own, so a site without the route is found out by one request
        if (self::canConfirm() && self::$answers === [] && $ids !== []) {
            self::parentOf((string) \array_shift($ids));
        }

        $count = self::$count;

        if (! $count instanceof Closure || ! self::$read instanceof Closure) {
            return;
        }

        foreach (\array_chunk($ids, self::GROUP_SIZE) as $group) {
            $posts = self::countPosts($count, $type, $group);

            // The site cannot answer for this type, so its ids are asked about one at a time
            if ($posts === null || ! self::settle($count, $type, $group, $posts)) {
                return;
            }
        }
    }

    /**
     * Settle the posts of a group, given how many of it are posts of the type.
     *
     * @param  Closure(string, non-empty-list<int>): ?int  $count  Counts how many of some ids are posts of a type
     * @param  string  $type  The WordPress post type
     * @param  non-empty-list<int>  $ids  The group
     * @param  int  $posts  How many of the group are posts of the type
     * @return bool False when the site could not be asked, so no more groups of the type are worth asking about
     */
    private static function settle(
        Closure $count,
        string $type,
        array $ids,
        int $posts
    ): bool {
        $size = \count($ids);

        if ($posts === $size) {
            foreach ($ids as $id) {
                self::$answers[$id] = null;
            }

            return true;
        }

        // Nothing here is a post of the type, or one id is left: `parentOf()` asks what it is. WordPress
        // can change between two counts, which leaves a second half with fewer than none or more than all
        if ($posts <= 0 || $size === 1) {
            return true;
        }

        [$first, $second] = \array_chunk($ids, \intdiv($size + 1, 2));
        $inFirst = self::countPosts($count, $type, $first);

        // The second half's count is what the first half's leaves, so it costs no request
        return $inFirst !== null
            && self::settle($count, $type, $first, $inFirst)
            && self::settle($count, $type, $second, $posts - $inFirst);
    }

    /**
     * Ask the site how many of some ids are posts of a type, reporting an answer that cannot be used.
     *
     * @param  Closure(string, non-empty-list<int>): ?int  $count  Counts how many of some ids are posts of a type
     * @param  string  $type  The WordPress post type
     * @param  non-empty-list<int>  $ids  The ids
     * @return int|null The count, or null when the site gave none that fits the ids
     */
    private static function countPosts(
        Closure $count,
        string $type,
        array $ids
    ): ?int {
        try {
            $posts = self::timed(static fn (): ?int => $count($type, $ids));
            $error = 'the site gave no count of the ids that fits the ids asked about';
        } catch (MigrationApiException $exception) {
            $posts = null;
            $error = $exception->getMessage();
        }

        // A count above the number of ids is a site that ignored them
        if ($posts !== null && $posts >= 0 && $posts <= \count($ids)) {
            return $posts;
        }

        ImportWarningManager::addWarning(
            'migration_api',
            'post_ids_check_failed',
            [
                'post_type' => $type,
                'ids' => \count($ids),
                'error' => $error,
                'consequence' => "the `{$type}` ids not checked yet are looked up one at a time, which is slower; no reference is lost",
            ]
        );

        return null;
    }

    /**
     * Send a request, adding it to the count and the time {@see self::report()} gives.
     *
     * @template T
     *
     * @param  Closure(): T  $ask  Sends the request
     * @return T What it answered
     */
    private static function timed(
        Closure $ask
    ): mixed {
        // Nanoseconds to seconds; one more or less in a billion changes no reading a test could tell apart
        // owner: @joshdaugherty, review: 2027-03-27
        // @pest-mutate-ignore: IncrementFloat, DecrementFloat
        $clock = self::$clock ?? static fn (): float => \hrtime(true) / 1e9;
        $since = $clock();
        self::$requests++;

        try {
            return $ask();
        } finally {
            self::$seconds += $clock() - $since;
        }
    }

    /**
     * Print how many ids the run looked up and how long that took, when it looked up any (#1240).
     *
     * @param  OutputInterface  $output  Console output
     */
    public static function report(
        OutputInterface $output
    ): void {
        if (self::$requests === 0) {
            return;
        }

        $output->writeln(\sprintf(
            'Looked up %d WordPress id(s) that no entry carries: %d request(s) to the migration API, %.1f s.',
            \count(self::$answers),
            self::$requests,
            self::$seconds
        ));
    }

    /**
     * The post a revision id belongs to.
     *
     * A read that fails is reported and answers null, so the reference is dropped and reported
     * as it was before the lookup existed. A deployment without the route answers `404`
     * `rest_no_route`; that turns the lookup off for the rest of the run, since every later id
     * would fail the same way.
     *
     * @param  string  $postId  The id a Find-a-Doc setting names, as a positive integer string
     * @return array{id: int, type: string}|null The parent's id and type, or null when the id is a post, has no row, or cannot be read
     */
    public static function parentOf(
        string $postId
    ): ?array {
        $id = (int) $postId;

        $read = self::$read;

        // A run that does not read the API has no rows to ask about, and no id is zero or less
        if (! $read instanceof Closure || $id <= 0) {
            return null;
        }

        if (\array_key_exists($id, self::$answers)) {
            return self::$answers[$id];
        }

        try {
            $payload = self::timed(static fn (): array => $read($id));
        } catch (MigrationApiException $exception) {
            $noRoute = $exception->apiCode() === 'rest_no_route';

            ImportWarningManager::addWarning(
                'migration_api',
                'revision_lookup_failed',
                [
                    'post_id' => $postId,
                    'error' => $exception->getMessage(),
                    'consequence' => $noRoute
                        ? 'the site does not serve `/ids/<id>`, so no revision id is resolved for the rest of this run; update the migration API plugin and re-run'
                        : 'this id is dropped as unresolved; a re-run may resolve it',
                ]
            );

            // Every later id would meet the same missing route
            if ($noRoute) {
                self::$read = null;
            }

            return self::$answers[$id] = null;
        }

        // An id with no row at all is a post deleted since the setting was saved (#1091)
        if (($payload['kind'] ?? null) === 'missing') {
            self::$noRow[$id] = true;
        }

        return self::$answers[$id] = self::fromPayload($payload);
    }

    /**
     * Whether the route said an id has no row, from an answer already read by {@see self::parentOf()}.
     *
     * Asks nothing: an id not looked up, or one whose read failed, is not known to be deleted.
     *
     * @param  string  $postId  The id a Find-a-Doc setting names
     * @return bool True when the site has no post or revision with the id
     */
    public static function hasNoRow(
        string $postId
    ): bool {
        // A numeric string key reads the same entry as the int one, so no cast is needed
        return self::$noRow[$postId] ?? false;
    }

    /**
     * The parent an `/ids/<id>` answer names, when the id is a revision.
     *
     * `kind` `post` and `missing` name no parent, and neither does a revision whose `post` is
     * null (one whose parent row is gone, or is itself a revision).
     *
     * @param  array<int|string, mixed>  $payload  The decoded response
     * @return array{id: int, type: string}|null The parent's id and type, or null
     */
    public static function fromPayload(
        array $payload
    ): ?array {
        $post = $payload['post'] ?? null;

        if (($payload['kind'] ?? null) !== 'revision' || ! \is_array($post)) {
            return null;
        }

        $id = $post['id'] ?? null;
        $type = $post['type'] ?? null;

        if (! \is_int($id) || $id <= 0 || ! \is_string($type) || $type === '') {
            return null;
        }

        return ['id' => $id, 'type' => $type];
    }
}
