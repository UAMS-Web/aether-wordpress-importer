<?php

declare(strict_types=1);

/**
 * The report of one block kept with its required fields empty (#919).
 *
 * @param  string  $block  The WordPress block name
 * @param  string  $emptyFields  The empty fields, as the warning lists them
 * @param  string  $heading  The block's heading
 * @param  ?string  $pageSlug  The page slug
 * @param  ?string  $pageUrl  The page's WordPress link
 * @return array<string, ?string> The warning data
 */
function incompleteBlockWarning(
    string $block,
    string $emptyFields,
    string $heading = 'Heading',
    ?string $pageSlug = 'page',
    ?string $pageUrl = null
): array {
    return [
        'site' => 'default',
        'page_slug' => $pageSlug,
        'page_url' => $pageUrl,
        'block' => $block,
        'heading' => $heading,
        'empty_fields' => $emptyFields,
        'reason' => 'The WordPress block has no usable value for these fields. It was imported with them empty, '
            .'for an editor to fill in.',
    ];
}
