<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Expertise;

/**
 * Finds the page builder rows an earlier import wrote for an area of expertise (#1366).
 *
 * An area's text used to become rows of `page_builder`, and is a field of its own now. A
 * row carries no mark of who wrote it, so a row is the import's when it is loose text under
 * the area's hidden title, which an editor has no reason to write, or when it has the type
 * and heading of a row the same WordPress content gives. Any other row is an editor's.
 */
final class FormerPageRows
{
    /**
     * Leave out the rows an earlier import wrote.
     *
     * @param  mixed  $rows  The saved entry's `page_builder`
     * @param  list<mixed>  $names  The area's titles and slugs, before this import and after it
     * @param  array<array-key, mixed>  $imported  The rows the WordPress content gives
     * @return list<mixed> The rows that are left, in order
     */
    public static function without(
        mixed $rows,
        array $names,
        array $imported
    ): array {
        if (! \is_array($rows)) {
            return [];
        }

        $known = \array_filter(\array_map(self::kind(...), $imported));

        return \array_values(\array_filter(
            $rows,
            static fn (mixed $row): bool => ! self::isLooseText($row, $names)
                && ! \in_array(self::kind($row), $known, true)
        ));
    }

    /**
     * Name each row by its type and heading, so an editor can find it on the page.
     *
     * @param  array<array-key, mixed>  $rows  The rows
     * @return string The rows' names, separated by commas
     */
    public static function names(
        array $rows
    ): string {
        return \implode(', ', \array_map(static function (mixed $row): string {
            $type = \data_get($row, 'type');
            $heading = \data_get($row, 'block_heading');

            if (! \is_string($type)) {
                return 'a row with no type';
            }

            return \is_string($heading) && $heading !== '' ? "{$type} \"{$heading}\"" : "{$type} with no heading";
        }, $rows));
    }

    /**
     * Determine whether a row is loose text under the area's hidden title.
     *
     * @param  mixed  $row  The row
     * @param  list<mixed>  $names  The area's titles and slugs
     * @return bool Whether it is
     */
    private static function isLooseText(
        mixed $row,
        array $names
    ): bool {
        return \is_array($row)
            && ($row['type'] ?? null) === 'uamsweb_block_content'
            && ($row['hide_block_heading'] ?? null) === true
            && \in_array($row['block_heading'] ?? '', $names, true);
    }

    /**
     * What tells one block from another: its type, its heading, and whether that is hidden.
     *
     * @param  mixed  $row  The row
     * @return ?array{mixed, mixed, mixed} The three, or null for a row without a heading
     */
    private static function kind(
        mixed $row
    ): ?array {
        $heading = \data_get($row, 'block_heading') ?? '';

        return $heading === ''
            ? null
            : [\data_get($row, 'type'), $heading, \data_get($row, 'hide_block_heading') ?? false];
    }
}
