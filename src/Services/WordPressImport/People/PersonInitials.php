<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People;

use Illuminate\Support\Str;

/**
 * Recognizes a name part that holds only initials, and writes one without its periods (#1387).
 *
 * The host's `name` rule refuses an initial with a period and no name after it, and the
 * display adds the period. A part that only opens with initials is left as it is.
 */
final class PersonInitials
{
    /**
     * A name part that holds only initials, in the letters the host's `name` rule accepts.
     */
    private const string PATTERN = '/^[a-zA-Z\x{00C0}-\x{017F}](?:[.\s]+[a-zA-Z\x{00C0}-\x{017F}])*\.?$/uD';

    /**
     * Whether a name part holds only initials, with or without periods.
     *
     * @param  string  $part  The name part
     */
    public static function only(string $part): bool
    {
        return \preg_match(self::PATTERN, $part) === 1;
    }

    /**
     * Write a name part that holds only initials without its periods, one space between them.
     *
     * @param  string  $part  The name part
     * @return string The part to store
     */
    public static function withoutPeriods(string $part): string
    {
        return self::only($part) ? Str::squish(\str_replace('.', ' ', $part)) : $part;
    }
}
