<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use DateTime;
use DateTimeZone;
use Exception;

/**
 * Reads a WordPress local time as the moment it names (#1177).
 *
 * `wp:post_date` and `wp:post_modified` are the site's local time, which is what WordPress
 * shows. The UAMS sites keep Central time, and the corpus shows `_gmt` fields 5 or 6 hours
 * later wherever an editor saved the post. The `_gmt` fields cannot be used instead: posts a
 * plugin or a migration wrote often carry a `_gmt` equal to the local time, or an unrelated
 * one. The host app runs in UTC, so a local time parsed without a zone lands 5 or 6 hours early.
 */
final class WordPressTime
{
    /**
     * The zone the WordPress sites keep their local times in.
     */
    public const string SITE_TIMEZONE = 'America/Chicago';

    /**
     * Parse a WordPress local time, returning the same moment in UTC.
     *
     * @param  string  $local  The local time, such as `2012-07-25 10:16:29`
     * @return DateTime The moment, in UTC
     *
     * @throws Exception When the string cannot be parsed
     */
    public static function fromLocal(string $local): DateTime
    {
        $date = new DateTime($local, new DateTimeZone(self::SITE_TIMEZONE));

        return $date->setTimezone(new DateTimeZone('UTC'));
    }
}
