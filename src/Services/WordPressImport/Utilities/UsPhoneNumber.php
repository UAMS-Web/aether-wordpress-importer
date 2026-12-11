<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

/**
 * Converts a U.S. phone number as an editor typed it to E.164, the form the host's
 * `phone` fieldtype stores (`+15016868000`).
 */
final class UsPhoneNumber
{
    /**
     * Convert a number to E.164.
     *
     * @param  string  $value  The number as written, in any punctuation
     * @return ?string The number, or null when it is not ten digits or eleven starting with 1
     */
    public static function toE164(string $value): ?string
    {
        $digits = preg_replace('/\D/', '', $value);
        // `preg_replace()` returns null only for a malformed pattern, and this one is fixed
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $digits ??= '';

        // A leading country code is dropped, so it is not counted twice
        if (\strlen($digits) === 11 && str_starts_with($digits, '1')) {
            $digits = substr($digits, 1);
        }

        return \strlen($digits) === 10 ? "+1{$digits}" : null;
    }
}
