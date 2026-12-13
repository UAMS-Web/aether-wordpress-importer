<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

/**
 * Reads the row indexes of an ACF repeater (wordpress-importer#8).
 *
 * ACF stores a repeater as a row count under its own key and each value under
 * `<repeater>_<row>_<field>`. A blank, absent or zero count reads as no rows. Any other
 * count that is not digits also reads as no rows, and is reported, as its rows go unread
 * (wordpress-importer#780).
 */
final class ProviderRepeaterRows
{
    /**
     * The row indexes of a repeater, by its row count.
     *
     * @param  array<string, string>  $meta  The provider's postmeta, one value per key
     * @param  string  $repeater  The repeater's meta key
     * @param  list<string>  $unreadable  Each value left out, to add to
     * @return list<int> Each row's index, from 0
     */
    public static function indexes(array $meta, string $repeater, array &$unreadable): array
    {
        return self::upTo(self::count($meta, $repeater, $unreadable));
    }

    /**
     * The row count of a repeater.
     *
     * @param  array<string, string>  $meta  The provider's postmeta, one value per key
     * @param  string  $repeater  The repeater's meta key
     * @param  list<string>  $unreadable  Each value left out, to add to
     * @return int The count; 0 for a blank or absent count, and for one that is not digits
     */
    public static function count(array $meta, string $repeater, array &$unreadable): int
    {
        $count = trim($meta[$repeater] ?? '');

        // A blank count reads no rows; any other count that is not digits is reported, as its rows go unread
        if (! ctype_digit($count)) {
            if ($count !== '') {
                $unreadable[] = "{$repeater}: row count '{$count}' is not digits";
            }

            return 0;
        }

        // A string of digits compares and counts as the number it spells
        // @pest-mutate-ignore: RemoveIntegerCast
        return (int) $count;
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
