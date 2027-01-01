<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\PageBuilder;

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;

/**
 * Gives a page builder block its heading, and says whether visitors see it.
 *
 * The host's templates leave out a block without a heading, so one that has none in
 * WordPress carries the title of its entry, hidden: the block shows as it did in
 * WordPress, and only screen readers get the title (#1034, #1364).
 */
final class BlockHeading
{
    /**
     * The heading when the entry has neither a title nor a slug.
     */
    private const string UNTITLED = 'Untitled';

    /**
     * The heading fields of a block.
     *
     * @param  string  $heading  The block's own heading in WordPress, without tags; blank when it has none
     * @param  bool  $hidden  Whether WordPress hides the block's own heading
     * @return array{block_heading: string, hide_block_heading: bool} The fields
     */
    public static function fields(
        string $heading,
        bool $hidden = false
    ): array {
        // Keep the block's own heading and its hide setting
        if (\trim($heading) !== '') {
            return ['block_heading' => $heading, 'hide_block_heading' => $hidden];
        }

        // Head the block with the entry it belongs to
        $entryData = ProcessingContext::getEntryData() ?? [];
        $title = $entryData['title'] ?? null;
        $postName = $entryData['post_name'] ?? null;

        return [
            'block_heading' => self::firstOf(
                \is_string($title) ? $title : '',
                \is_string($postName) ? $postName : ''
            ),
            'hide_block_heading' => true,
        ];
    }

    /**
     * The first name that is not blank.
     *
     * @param  string  ...$names  What the entry is called, best first
     * @return string The name, never blank
     */
    public static function firstOf(
        string ...$names
    ): string {
        foreach ($names as $name) {
            if (\trim($name) !== '') {
                return $name;
            }
        }

        return self::UNTITLED;
    }
}
