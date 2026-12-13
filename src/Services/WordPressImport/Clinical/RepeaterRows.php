<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical;

/**
 * Reads the row indexes of a WordPress ACF repeater from its row count (wordpress-importer#3, wordpress-importer#6).
 *
 * ACF stores a repeater as a count under the repeater's key and each row's values under
 * `{repeater}_{index}_{field}`, from index 0.
 */
final class RepeaterRows
{
    /**
     * The row indexes a repeater stores, from its row count.
     *
     * @param  array<string, string>  $meta  The post's postmeta, one value per key
     * @param  string  $repeater  The repeater's key
     * @return list<int> The indexes, from 0; none when the count is not digits
     */
    public static function indexes(
        array $meta,
        string $repeater
    ): array {
        $count = $meta[$repeater] ?? '0';

        // A count that is not digits reads no rows
        if (! ctype_digit($count)) {
            return [];
        }

        // A string of digits compares as the number it holds
        // @pest-mutate-ignore: RemoveIntegerCast
        $total = (int) $count;

        // A hand-written loop bound could only be mutated into an endless loop
        return $total > 0 ? range(0, $total - 1) : [];
    }
}
