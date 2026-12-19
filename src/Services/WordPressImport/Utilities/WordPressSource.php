<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use InvalidArgumentException;
use SimpleXMLElement;
use Statamic\Stache\Query\EntryQueryBuilder;

/**
 * Builds and reads `wordpress_source`, the key that records which WordPress object an imported entry or term came from.
 *
 * Decided on #914 (2026-12-18): every imported entity, terms included, stores its WordPress id in one structured key
 * that also names the source site, so the same numeric id on two sites cannot collide. The value is
 * `{site, id, type}`, where `site` is the export's `wp:base_blog_url` reduced to host, port and path
 * (`uamshealth.com`, `uamshealth.com/northwest`), `id` is the post or term id, and `type` is `post` or `term`.
 *
 * Callers build and read the value only through this class, so nothing assembles or parses the array by hand.
 * It replaces the bare `wordpress_post_id`, which no import writes any more (#990). An entry written before the key
 * existed holds only the bare id until the backfill command (#930) or another import gives it the key.
 *
 * @phpstan-type Source array{site: string, id: int, type: string}
 */
final class WordPressSource
{
    /**
     * The data key the value is stored under.
     */
    public const string KEY = 'wordpress_source';

    /**
     * The type of a value that names a WordPress post, of any post type.
     */
    public const string POST = 'post';

    /**
     * The type of a value that names a WordPress term, of any taxonomy.
     */
    public const string TERM = 'term';

    /**
     * Build a value.
     *
     * @param  string  $site  The source site key, as {@see self::siteKey()} gives it
     * @param  int  $id  The WordPress post or term id
     * @param  string  $type  {@see self::POST} or {@see self::TERM}
     * @return Source The value
     *
     * @throws InvalidArgumentException When the site is blank, the id is not positive or the type is unknown
     */
    public static function make(
        string $site,
        int $id,
        string $type
    ): array {
        // A value that cannot name one object is refused rather than stored
        if ($site === '') {
            throw new InvalidArgumentException('A WordPress source needs a site.');
        }

        if ($id < 1) {
            throw new InvalidArgumentException("A WordPress source needs a positive id, not {$id}.");
        }

        if ($type !== self::POST && $type !== self::TERM) {
            throw new InvalidArgumentException("A WordPress source is a post or a term, not '{$type}'.");
        }

        return ['site' => $site, 'id' => $id, 'type' => $type];
    }

    /**
     * Read a stored value back.
     *
     * Accepts what a save and a reload give back: an id stored as an integer, or as a string of digits.
     *
     * @param  mixed  $value  The stored value
     * @return ?Source The value, or null when it is not a complete, valid one
     */
    public static function read(
        mixed $value
    ): ?array {
        if (! \is_array($value)) {
            return null;
        }

        $site = $value['site'] ?? null;
        $id = $value['id'] ?? null;
        $type = $value['type'] ?? null;

        // A reload can give the id back as a string of digits
        if (\is_string($id) && \ctype_digit($id)) {
            $id = (int) $id;
        }

        if (! \is_string($site) || ! \is_int($id) || ! \is_string($type)) {
            return null;
        }

        try {
            return self::make($site, $id, $type);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Reduce a WordPress site URL to the key a value names its site by.
     *
     * The key is the lowercased host, the port when there is one, and the path without a trailing
     * slash, so `https://UAMShealth.com/northwest/` becomes `uamshealth.com/northwest`. It is the
     * same key a location already stores as `wordpress_source_site`.
     *
     * @param  string  $url  The site URL, usually the export's `wp:base_blog_url`
     * @return ?string The key, or null when the URL has no host
     */
    public static function siteKey(
        string $url
    ): ?string {
        $parts = \parse_url(\trim($url));

        if (! \is_array($parts) || ! isset($parts['host'])) {
            return null;
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return \strtolower($parts['host']).$port.\rtrim($parts['path'] ?? '', '/');
    }

    /**
     * Read a WordPress id as the export carries it.
     *
     * @param  int|string  $id  The post or term id
     * @return ?int The id, or null when it is not a positive whole number
     */
    public static function id(
        int|string $id
    ): ?int {
        // The export carries ids as text, so take only a string of digits: a cast alone reads `12abc` as 12
        if (\is_string($id)) {
            $id = \trim($id);

            if (! \ctype_digit($id)) {
                return null;
            }

            $id = (int) $id;
        }

        return $id > 0 ? $id : null;
    }

    /**
     * Narrow an entry query to the entries that carry a WordPress object.
     *
     * The value is stored as an array, so the query reaches into it with the `->` path the Stache reads, one
     * clause for each part. The site is left out of the query when the caller does not know the export's site.
     *
     * @param  EntryQueryBuilder  $query  The query to narrow
     * @param  int  $id  The WordPress post or term id
     * @param  string  $type  {@see self::POST} or {@see self::TERM}
     * @param  ?string  $site  The source site key, as {@see self::siteKey()} gives it, or null for any site
     */
    public static function constrain(
        EntryQueryBuilder $query,
        int $id,
        string $type,
        ?string $site = null
    ): void {
        $query->where(self::KEY.'->id', $id);
        $query->where(self::KEY.'->type', $type);

        if ($site !== null) {
            $query->where(self::KEY.'->site', $site);
        }
    }

    /**
     * The data to merge into what is written for an imported object: the key and its value, or nothing.
     *
     * Nothing is returned when the site URL has no host or the id is not a positive whole number, so
     * a value that could collide with another site's, or name nothing, is never written.
     *
     * @param  string  $siteUrl  The export's `wp:base_blog_url`
     * @param  int|string  $id  The WordPress post or term id, as the export carries it
     * @param  string  $type  {@see self::POST} or {@see self::TERM}
     * @return array<string, Source> The key and its value, or an empty array
     */
    public static function stamp(
        string $siteUrl,
        int|string $id,
        string $type
    ): array {
        $site = self::siteKey($siteUrl);
        $id = self::id($id);

        if ($site === null || $id === null) {
            return [];
        }

        return [self::KEY => self::make($site, $id, $type)];
    }

    /**
     * The data to merge into what is written for an imported post: its `wp:post_id`, from the export's site.
     *
     * @param  string  $siteUrl  The export's `wp:base_blog_url`
     * @param  SimpleXMLElement  $item  The WordPress `<item>` element
     * @return array<string, Source> The key and its value, or an empty array
     */
    public static function forItem(
        string $siteUrl,
        SimpleXMLElement $item
    ): array {
        return self::stamp(
            $siteUrl,
            XpathHelper::getStringValue($item, 'wp:post_id'),
            self::POST
        );
    }
}
