<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks;

use Statamic\Fieldtypes\RowId;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HtmlTagStripper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;

/**
 * Parses a `wp:acf/uamswp-fad-facetwp-blocks` block into a Find-a-Doc set, routed by
 * what its facet template lists (#920).
 *
 * A template naming locations becomes an unfiltered `uamsweb_block_fad_locations` set,
 * and one naming providers an unfiltered `uamsweb_block_fad_providers` set. Either is
 * written with `layout` `table` and `table_paginate` from the block's pager, and the locations set with the phone columns, which take
 * effect once `aether-clinical#238` and `#239` add those fields. A template naming neither
 * is reported with the page and its name and not mapped. The search and other facets have
 * no equivalent and are reported once for the page. The block holds no description, which
 * the set requires, so it is left empty and reported.
 */
class FindADocFacetsParser
{
    /**
     * The phone columns a locations table shows, for a "Location Phone Numbers" listing.
     */
    private const array LOCATION_TABLE_COLUMNS = ['general_phone', 'appointment_phone'];

    /**
     * Parse the block.
     *
     * @param  array<int|string, mixed>  $attributes  The ACF block attributes from the comment
     * @param  string  $site  Statamic site handle
     * @param  ?string  $pageSlug  The page's slug, for the warnings
     * @return array<int|string, mixed> The replicator set, or an empty array when the template is not mapped
     */
    public function parse(array $attributes, string $site, ?string $pageSlug = null): array
    {
        $data = $attributes['data'] ?? $attributes;
        $data = \is_array($data) ? $data : [];

        $template = $this->text($data, 'facetwp_block_facet_template');
        $lowered = \strtolower($template);

        // Route by what the template lists
        $set = match (true) {
            \str_contains($lowered, 'location') => 'uamsweb_block_fad_locations',
            \str_contains($lowered, 'provider') => 'uamsweb_block_fad_providers',
            default => null,
        };

        if ($set === null) {
            ImportWarningManager::addWarning('content', 'fad_facets_template_unmapped', [
                'site' => $site,
                'page_slug' => $pageSlug,
                'page_url' => ProcessingContext::getWordPressPageLink(),
                'template' => $template,
            ]);

            return [];
        }

        // Report the facets the set cannot hold, once for the page
        $lost = [];
        foreach ($data as $key => $value) {
            if (\is_string($key) && \preg_match('/^facetwp_block_(?:pre|post)_template_facets_\d+_facet_name$/', $key) === 1 && \is_scalar($value)) {
                $lost[] = $value;
            }
        }

        if ($lost !== []) {
            ImportWarningManager::addWarning('content', 'fad_facets_features_lost', [
                'site' => $site,
                'page_slug' => $pageSlug,
                'page_url' => ProcessingContext::getWordPressPageLink(),
                'lost' => \implode(', ', \array_map(static fn (bool|float|int|string $facet): string => 'facet '.$facet, $lost)),
            ]);
        }

        // The set requires a description the block does not carry, so say it is empty
        ImportWarningManager::addWarning('content', 'fad_block_missing_description', [
            'site' => $site,
            'page_slug' => $pageSlug,
            'page_url' => ProcessingContext::getWordPressPageLink(),
            'block' => 'acf/uamswp-fad-facetwp-blocks',
        ]);

        $background = $this->text($data, 'facetwp_block_background_color');
        $result = [
            'id' => (new RowId)->generate(),
            'type' => $set,
            'enabled' => true,
            'block_heading' => HtmlTagStripper::strip($this->text($data, 'facetwp_block_heading')),
            'hide_block_heading' => $this->text($data, 'facetwp_block_hide_heading') === '1',
            'block_description' => '',
            'background_color' => $background === '' ? 'bg-white' : $background,
            'more_query' => false,
            'layout' => 'table',
            'table_paginate' => $this->text($data, 'facetwp_block_include_pager') === '1',
        ];

        if ($set === 'uamsweb_block_fad_locations') {
            $result['table_columns'] = self::LOCATION_TABLE_COLUMNS;
        }

        return $result;
    }

    /**
     * A block field as trimmed text.
     *
     * @param  array<int|string, mixed>  $data  The block data
     * @param  string  $key  The field
     * @return string The field's text, or an empty string when it is absent or not scalar
     */
    private function text(array $data, string $key): string
    {
        return \is_scalar($data[$key] ?? null) ? \trim((string) $data[$key]) : '';
    }
}
