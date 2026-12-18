<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks;

use Statamic\Fieldtypes\RowId;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HtmlTagStripper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;

/**
 * Parses a `wp:acf/uamswp-fad-facetwp-blocks` block into a `uamsweb_block_fad_locations`
 * set (#920).
 *
 * The block is a FacetWP search over a facet template. Only the `location_list` template
 * maps, onto the unfiltered locations set, which lists every location. The search and
 * other facets, the pager and the full-width alignment have no field on that set, so each
 * one the block uses is reported once for the page. A template other than `location_list`
 * is not mapped. The block holds no description, which the set requires, so it is left
 * empty and reported.
 */
class FindADocFacetsParser
{
    /**
     * The facet template the locations set stands in for.
     */
    private const string LOCATION_TEMPLATE = 'location_list';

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

        // Only the locations template has a set to stand in for it
        if ($template !== self::LOCATION_TEMPLATE) {
            ImportWarningManager::addWarning('content', 'fad_facets_template_unmapped', [
                'site' => $site,
                'page_slug' => $pageSlug,
                'page_url' => ProcessingContext::getWordPressPageLink(),
                'template' => $template,
            ]);

            return [];
        }

        // Report what the locations set cannot hold, once for the page
        $lost = [];
        foreach ($data as $key => $value) {
            if (\is_string($key) && \preg_match('/^facetwp_block_(?:pre|post)_template_facets_\d+_facet_name$/', $key) === 1 && \is_scalar($value)) {
                $lost[] = 'facet '.$value;
            }
        }

        if ($this->text($data, 'facetwp_block_include_pager') === '1') {
            $lost[] = 'pager';
        }

        if (($attributes['align'] ?? '') === 'full') {
            $lost[] = 'full width';
        }

        ImportWarningManager::addWarning('content', 'fad_facets_features_lost', [
            'site' => $site,
            'page_slug' => $pageSlug,
            'page_url' => ProcessingContext::getWordPressPageLink(),
            'lost' => \implode(', ', $lost),
        ]);

        // The set requires a description the block does not carry, so say it is empty
        ImportWarningManager::addWarning('content', 'fad_block_missing_description', [
            'site' => $site,
            'page_slug' => $pageSlug,
            'page_url' => ProcessingContext::getWordPressPageLink(),
            'block' => 'acf/uamswp-fad-facetwp-blocks',
        ]);

        return [
            'id' => (new RowId)->generate(),
            'type' => 'uamsweb_block_fad_locations',
            'enabled' => true,
            'block_heading' => HtmlTagStripper::strip($this->text($data, 'facetwp_block_heading')),
            'hide_block_heading' => $this->text($data, 'facetwp_block_hide_heading') === '1',
            'block_description' => '',
            'background_color' => $this->text($data, 'facetwp_block_background_color') === '' ? 'bg-white' : $this->text($data, 'facetwp_block_background_color'),
            'more_query' => false,
        ];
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
