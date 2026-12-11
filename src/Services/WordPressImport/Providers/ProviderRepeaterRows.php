<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

/**
 * Reads the row indexes of an ACF repeater (wordpress-importer#8).
 *
 * ACF stores a repeater as a row count under its own key and each value under
 * `<repeater>_<row>_<field>`. A count that is blank, not a whole number, or zero reads as
 * no rows.
 */
final class ProviderRepeaterRows
{
    /**
     * The row indexes of a repeater, by its row count.
     *
     * @param  array<string, string>  $meta  The provider's postmeta, one value per key
     * @param  string  $repeater  The repeater's meta key
     * @return list<int> Each row's index, from 0
     */
    public static function indexes(array $meta, string $repeater): array
    {
        // An unsaved count reads as no rows; a non-empty default would read the same
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $count = trim($meta[$repeater] ?? '');

        // A count below zero has no indexes, as zero does
        // @pest-mutate-ignore: DecrementInteger
        return self::upTo(ctype_digit($count) ? (int) $count : 0);
    }

    /**
     * The indexes below a row count.
     *
     * @param  int  $rows  The row count
     * @return list<int> Each index, from 0
     */
    private static function upTo(int $rows): array
    {
        return $rows > 0 ? range(0, $rows - 1) : [];
    }
}
