<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi;

use Closure;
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
 */
final class RevisionParents
{
    /**
     * Reads `/ids/<id>` for an id, or null when the run does not read the migration API.
     *
     * @var (Closure(int): array<int|string, mixed>)|null
     */
    private static ?Closure $read = null;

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
        self::set(static fn (int $id): array => $client->get("ids/{$id}", $site));
    }

    /**
     * Set how an id is read, or turn the lookup off with null. Clears the answers kept.
     *
     * @param  (Closure(int): array<int|string, mixed>)|null  $read  Reads `/ids/<id>` for an id
     */
    public static function set(
        ?Closure $read
    ): void {
        self::$read = $read;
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

        // A run that does not read the API has no rows to ask about, and no id is zero or less
        if (! self::$read instanceof Closure || $id <= 0) {
            return null;
        }

        if (\array_key_exists($id, self::$answers)) {
            return self::$answers[$id];
        }

        try {
            $payload = (self::$read)($id);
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
