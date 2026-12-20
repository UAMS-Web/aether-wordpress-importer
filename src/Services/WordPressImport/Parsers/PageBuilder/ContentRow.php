<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\PageBuilder;

use Statamic\Fieldtypes\RowId;

/**
 * Builds the `uamsweb_block_content` row that holds imported text with no block of its own.
 *
 * WordPress gives such text no heading, but the host's template renders the row
 * only when it has one. The row therefore carries the entry's title, hidden, which
 * the template gives to screen readers only (wordpress-importer#1034).
 */
final class ContentRow
{
    /**
     * The heading of a row whose entry has neither a title nor a slug.
     */
    private const string UNTITLED = 'Untitled';

    /**
     * Build the row.
     *
     * @param  array<int|string, mixed>  $body  The converted text, with its headings already demoted below the row's own
     * @param  string  ...$names  What the entry is called, best first: the first that is not blank is the heading
     * @return array<string, mixed> The row
     */
    public static function build(
        array $body,
        string ...$names
    ): array {
        $heading = self::UNTITLED;

        // A blank heading would drop the text from the page, so pass over a blank name
        foreach ($names as $name) {
            if (trim($name) !== '') {
                $heading = $name;

                break;
            }
        }

        return [
            'id' => (new RowId)->generate(),
            'type' => 'uamsweb_block_content',
            'block_heading' => $heading,
            'hide_block_heading' => true,
            'background_color' => 'bg-auto',
            'body' => $body,
            'enabled' => true,
        ];
    }
}
