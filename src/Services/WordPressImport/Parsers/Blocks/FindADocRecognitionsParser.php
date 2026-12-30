<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks;

use Illuminate\Support\Facades\Log;
use SimpleXMLElement;
use Statamic\Fieldtypes\RowId;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRecognitionMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HtmlTagStripper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;

/**
 * Parses a `wp:acf/fad-recognitions` block into a `uamsweb_block_fad_providers` set
 * filtered to one recognition list, shown as a table (#920).
 *
 * The block carries one field, `select_recognition_list`, the WordPress id of a
 * `recognition` term. The term is matched to an existing `recognition_lists` entry by
 * slug or title through `ProviderRecognitionMapper`, so a list the host does not have is
 * reported in the run's summary and the block is skipped (#1292). The block holds no heading or description. The set
 * requires a heading, so the list's name becomes the heading; it does not require a
 * description, so the description is left empty and nothing is reported for it (#1082).
 */
class FindADocRecognitionsParser
{
    /**
     * Create the parser.
     *
     * @param  ProviderRecognitionMapper  $recognitionMapper  Matches the recognition term to a list entry
     */
    public function __construct(
        private readonly ProviderRecognitionMapper $recognitionMapper = new ProviderRecognitionMapper
    ) {}

    /**
     * Parse the block.
     *
     * @param  array<int|string, mixed>  $attributes  The ACF block attributes from the comment
     * @param  string  $site  Statamic site handle
     * @param  array<int|string, mixed>  $terms  The export's term elements
     * @param  ?string  $pageSlug  The page's slug, for the warnings
     * @return array<int|string, mixed> The replicator set, or an empty array when the block is skipped
     */
    public function parse(array $attributes, string $site, array $terms, ?string $pageSlug = null): array
    {
        $data = $attributes['data'] ?? $attributes;
        $listId = \is_array($data) && \is_scalar($data['select_recognition_list'] ?? null)
            ? \trim((string) $data['select_recognition_list'])
            : '';

        // Find the recognition term the block names, and the list entries it matches
        $name = $this->termName($listId, $terms);
        $mapped = $this->recognitionMapper->map(
            ['physician_recognitions' => $listId],
            fn (string $taxonomy): array => $this->termsById($terms)
        );
        $lists = $mapped['data']['recognition_lists'] ?? [];

        // Skip a block whose list is not one the host holds
        if (! \is_array($lists) || $lists === []) {
            Log::warning("FindADocRecognitionsParser::parse: Skipping wp:acf/fad-recognitions block, recognition list '{$listId}' is not a list the host holds", [
                'site' => $site,
                'page_slug' => $pageSlug,
                'unreadable' => $mapped['unreadable'],
            ]);

            // Name the page and the list in the run's summary (#1292)
            ImportWarningManager::addWarning('content', 'fad_recognition_list_not_found', [
                'site' => $site,
                'page_slug' => $pageSlug,
                'page_url' => ProcessingContext::getWordPressPageLink(),
                'term_id' => $listId,
                'list' => HtmlTagStripper::strip($name),
            ]);

            return [];
        }

        return [
            'id' => (new RowId)->generate(),
            'type' => 'uamsweb_block_fad_providers',
            'enabled' => true,
            'block_heading' => HtmlTagStripper::strip($name),
            'hide_block_heading' => false,
            'block_description' => '',
            'background_color' => 'bg-white',
            'more_query' => false,
            'enable_filtering' => false,
            'layout' => 'table',
            'recognition_lists' => $lists,
        ];
    }

    /**
     * The export's `recognition` terms, by term id.
     *
     * @param  array<int|string, mixed>  $terms  The export's term elements
     * @return array<string, array{slug: string, name: string}> The slug and name of each
     */
    private function termsById(array $terms): array
    {
        $found = [];

        foreach ($terms as $term) {
            if (! $term instanceof SimpleXMLElement || XpathHelper::getStringValue($term, 'wp:term_taxonomy') !== 'recognition') {
                continue;
            }

            $found[XpathHelper::getStringValue($term, 'wp:term_id')] = [
                'slug' => XpathHelper::getStringValue($term, 'wp:term_slug'),
                'name' => XpathHelper::getStringValue($term, 'wp:term_name'),
            ];
        }

        return $found;
    }

    /**
     * The name of the recognition term with the given id.
     *
     * @param  string  $listId  The term id
     * @param  array<int|string, mixed>  $terms  The export's term elements
     * @return string The term's name, or an empty string when the export has no such term
     */
    private function termName(string $listId, array $terms): string
    {
        return $this->termsById($terms)[$listId]['name'] ?? '';
    }
}
