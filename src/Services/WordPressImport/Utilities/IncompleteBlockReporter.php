<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

/**
 * Reports a block that was imported with a required field left empty.
 *
 * The block is kept, so what it lists is not lost, and an editor fills in the
 * rest (#919).
 */
class IncompleteBlockReporter
{
    /**
     * Report a block's empty required fields, as one warning for the block.
     *
     * Reports nothing for a block whose required fields all hold a value.
     *
     * @param  string  $block  The WordPress block name, such as `acf/fad-locations`
     * @param  string  $site  The site the page is imported into
     * @param  ?string  $pageSlug  The page's slug
     * @param  string  $heading  The block's heading, itself a required field
     * @param  array<string, string|array<int|string, mixed>>  $required  The value of each other required field, by its handle
     */
    public static function report(
        string $block,
        string $site,
        ?string $pageSlug,
        string $heading,
        array $required
    ): void {
        $empty = \array_keys(
            \array_filter(
                ['block_heading' => $heading, ...$required],
                static fn (string|array $value): bool => $value === '' || $value === []
            )
        );

        if ($empty === []) {
            return;
        }

        ImportWarningManager::addWarning(
            'content',
            'block_kept_incomplete',
            [
                'site' => $site,
                'page_slug' => $pageSlug,
                'page_url' => ProcessingContext::getWordPressPageLink(),
                'block' => $block,
                'heading' => $heading,
                'empty_fields' => \implode(', ', $empty),
                'reason' => 'The WordPress block has no usable value for these fields. It was imported with them empty, '
                    .'for an editor to fill in.',
            ]
        );
    }
}
