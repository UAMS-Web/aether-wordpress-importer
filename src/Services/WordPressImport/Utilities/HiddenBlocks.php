<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use SimpleXMLElement;

/**
 * Leaves out the blocks an editor hid in WordPress (#1432).
 *
 * A hidden block stays in the stored content and WordPress prints nothing for it. It is
 * taken out where an export item is handed out, so every reader of the item (pages, forms,
 * reusable blocks, pictures) sees the content without it.
 *
 * The stored forms are those `wp_render_block_visibility_support()` reads in WordPress 7.0
 * and 7.1: `metadata.blockVisibility` is `false`, or holds a `viewport` whose `mobile`,
 * `tablet` and `desktop` are `false` where the block is hidden.
 */
class HiddenBlocks
{
    /**
     * A block's comment: the slash of a closing one, the block's name, and the rest.
     */
    private const string COMMENT = '~<!--\s+(/?)wp:([a-z][a-z0-9_/-]*)\s(.*?)-->~s';

    /**
     * The screen sizes a block can be hidden on.
     */
    private const array SIZES = ['mobile', 'tablet', 'desktop'];

    /**
     * The number of characters a report quotes from a block.
     */
    private const int TEXT_LENGTH = 100;

    /**
     * Takes the hidden blocks out of an export item's content.
     *
     * @param  SimpleXMLElement  $item  The export item, which is changed
     * @param  bool  $report  Whether to name the blocks in the run's summary
     */
    public static function dropFrom(
        SimpleXMLElement $item,
        bool $report
    ): void {
        $content = XpathHelper::getStringValue($item, 'content:encoded');

        // Nearly every item holds no such setting, and is left as it was read
        if (! \str_contains($content, 'blockVisibility')) {
            // Splitting such an item gives back the same content, so this only saves time
            // owner: @joshdaugherty, review: 2027-06-30
            // @pest-mutate-ignore: RemoveEarlyReturn
            return;
        }

        $split = self::split($content);

        // Write the remaining content back into the item
        foreach (XpathHelper::xpathElements($item, 'content:encoded') as $encoded) {
            $encoded[0] = $split['content'];
        }

        // An item that is only counted is reported when it is read
        if (! $report) {
            return;
        }

        foreach ($split['hidden'] as $block) {
            self::report($item, 'hidden_blocks_not_imported', $block, 'The block is hidden in WordPress.');
        }

        foreach ($split['partly_hidden'] as $block) {
            self::report(
                $item,
                'blocks_hidden_on_some_screens',
                $block,
                'WordPress hides the block on some screen sizes. It is imported, and shows on every size.'
            );
        }
    }

    /**
     * Splits content into what WordPress shows and the blocks it hides.
     *
     * @param  string  $content  The content of a post
     * @return array{content: string, hidden: list<array{block: string, text: string, hidden_on: string}>, partly_hidden: list<array{block: string, text: string, hidden_on: string}>} The content without its hidden blocks, those blocks, and the ones hidden on some sizes only
     */
    public static function split(
        string $content
    ): array {
        \preg_match_all(self::COMMENT, $content, $comments, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $kept = '';
        $position = 0;
        $hidden = [];
        $partlyHidden = [];

        foreach ($comments as $index => $comment) {
            $start = $comment[0][1];

            // Pass over a closing comment, and one inside a block that is already left out
            if ($comment[1][0] === '/') {
                continue;
            }

            if ($start < $position) {
                continue;
            }

            $attributes = self::attributes($comment[3][0]);
            $sizes = self::hiddenSizes($attributes);

            // A block every visitor sees stays
            if ($sizes === []) {
                continue;
            }

            $end = self::end($content, \array_slice($comments, $index));
            $block = [
                'block' => $comment[2][0],
                'text' => self::text(\substr($content, $start, $end - $start), $attributes),
                'hidden_on' => \implode(', ', $sizes),
            ];

            // A block some visitors see stays, and so do the blocks inside it
            if ($sizes !== self::SIZES) {
                $partlyHidden[] = $block;

                continue;
            }

            // Leave the block out, with the white space that separates it from the next
            $hidden[] = $block;
            $kept .= \substr($content, $position, $start - $position);
            $position = $end + \strspn($content, " \t\r\n", $end);
        }

        return [
            'content' => $kept.\substr($content, $position),
            'hidden' => $hidden,
            'partly_hidden' => $partlyHidden,
        ];
    }

    /**
     * Finds where a block ends, pairing the comments as WordPress does.
     *
     * @param  string  $content  The content of a post
     * @param  list<array<array-key, array{string, int}>>  $comments  The block's opening comment and every later one
     * @return int The offset after the block, or the end of the content for a block that is never closed
     */
    private static function end(
        string $content,
        array $comments
    ): int {
        $depth = 0;

        foreach ($comments as $comment) {
            // A closing comment ends the innermost block. A block without content closes itself
            if ($comment[1][0] === '/') {
                $depth--;
            } elseif (! \str_ends_with($comment[3][0], '/')) {
                $depth++;
            }

            if ($depth === 0) {
                return $comment[0][1] + \strlen($comment[0][0]);
            }
        }

        return \strlen($content);
    }

    /**
     * Reads the attributes of a block's comment.
     *
     * @param  string  $json  The comment after the block's name
     * @return mixed The decoded attributes, or null when there are none
     */
    private static function attributes(
        string $json
    ): mixed {
        return \json_decode(\rtrim($json, " \t\r\n/"), true);
    }

    /**
     * Names the screen sizes a block is hidden on.
     *
     * @param  mixed  $attributes  The block's attributes
     * @return array<int, string> Every size for a block hidden everywhere, and none for a visible one
     */
    private static function hiddenSizes(
        mixed $attributes
    ): array {
        $visibility = data_get($attributes, 'metadata.blockVisibility');

        // Only a boolean hides a block, as in WordPress
        if ($visibility === false) {
            return self::SIZES;
        }

        return \array_filter(
            self::SIZES,
            static fn (string $size): bool => data_get($visibility, 'viewport.'.$size) === false
        );
    }

    /**
     * Quotes the start of a block's text.
     *
     * @param  string  $markup  The whole block
     * @param  mixed  $attributes  The block's attributes, which hold the text of an ACF block
     * @return string The text, or an empty string for a block without any
     */
    private static function text(
        string $markup,
        mixed $attributes
    ): string {
        $texts = [\strip_tags($markup)];

        // A phrase among the block's fields is text. A single word is a setting or a key
        $fields = data_get($attributes, 'data');

        foreach (\is_array($fields) ? $fields : [] as $field) {
            if (\is_string($field) && \str_contains($field, ' ')) {
                $texts[] = \strip_tags($field);
            }
        }

        // One line of plain text, cut to a length that names the block
        $text = \html_entity_decode(\implode(' ', $texts), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return \mb_substr(\trim((string) \preg_replace('/\s+/u', ' ', $text)), 0, self::TEXT_LENGTH);
    }

    /**
     * Names a block in the run's summary, once.
     *
     * @param  SimpleXMLElement  $item  The export item that holds the block
     * @param  string  $type  The warning type
     * @param  array{block: string, text: string, hidden_on: string}  $block  The block
     * @param  string  $reason  What happened to the block
     */
    private static function report(
        SimpleXMLElement $item,
        string $type,
        array $block,
        string $reason
    ): void {
        $warning = [
            'page_link' => (string) $item->link,
            'post_id' => XpathHelper::getStringValue($item, 'wp:post_id'),
            ...$block,
            'reason' => $reason,
        ];

        // A run reads an item more than once
        if (! \in_array($warning, ImportWarningManager::getWarnings('content', $type), true)) {
            ImportWarningManager::addWarning('content', $type, $warning);
        }
    }
}
