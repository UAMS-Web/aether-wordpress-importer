<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks;

use Illuminate\Support\Facades\Log;
use Statamic\Fieldtypes\RowId;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\StoredValue;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\PageBuilder\BlockHeading;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlStreamParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\AcfFieldNormalizer;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HtmlTagStripper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LogContextHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\TextProcessor;

/**
 * Parses WordPress ACF uams-section blocks into Statamic page_builder replicator
 * sets.
 *
 * Converts the ACF uams-section block attributes (e.g., section_heading or
 * field_section_heading_b) and InnerBlocks into a Statamic uamsweb_block_content
 * replicator set for the landing_page blueprint's page_builder field. Processes
 * InnerBlocks using TextProcessor to generate Bard content, ensuring consistent
 * handling with non-ACF content.
 */
class SectionParser
{
    /**
     * Gets the field mappings for section blocks.
     *
     * Defines the mapping between field-based ACF field names and standard
     * field names for section blocks. A section of the modules template stores
     * the same fields under `modules_uams_section_` names (#1381).
     *
     * @return array<int|string, mixed> Array of field name mappings
     */
    private function getFieldMappings(): array
    {
        return [
            'field_section_heading_b' => 'section_heading',
            'field_section_hide_heading_b' => 'section_hide_heading',
            'field_section_background_color_b' => 'section_background_color',
            'modules_uams_section_heading' => 'section_heading',
            'modules_uams_section_hide_heading' => 'section_hide_heading',
            'modules_uams_section_background_color' => 'section_background_color',
        ];
    }

    /**
     * Gets the nested structure keys for section blocks.
     *
     * Defines which nested structures should be processed for section blocks.
     *
     * @return array<int|string, mixed> Array of nested structure keys
     */
    private function getNestedStructures(): array
    {
        return [];
    }

    /**
     * Reads a section block's heading without parsing the block.
     *
     * @param  array<int|string, mixed>  $attributes  The block attributes from wp:acf/uams-section
     * @return string The heading with its tags stripped, or an empty string when the block has none
     */
    public function headingOf(array $attributes): string
    {
        $data = $attributes['data'] ?? $attributes;
        $normalized = AcfFieldNormalizer::normalize(\is_array($data) ? $data : [], $this->getFieldMappings(), $this->getNestedStructures());

        return self::heading($normalized);
    }

    /**
     * Reads the heading without its tags, or an empty string when there is none.
     *
     * @param  array<int|string, mixed>  $normalizedData  The normalized block or module data
     * @return string The heading
     */
    private static function heading(array $normalizedData): string
    {
        $heading = $normalizedData['section_heading'] ?? null;

        return \is_string($heading) ? HtmlTagStripper::strip($heading) : '';
    }

    /**
     * Parses a WordPress ACF uams-section block into a Statamic replicator set.
     *
     * Processes block attributes and InnerBlocks, mapping section_heading or
     * field_section_heading_b to block_heading. Uses TextProcessor to process InnerBlocks
     * into Bard content, ensuring consistent handling with non-ACF content.
     * Skips the block (returns null) if the body content is empty, regardless of
     * heading. A section whose heading is empty gets the entry's title, hidden.
     *
     * @param  array<int|string, mixed>  $attributes  The block attributes from wp:acf/uams-section
     * @param  array<int|string, mixed>  $innerContent  The parsed InnerBlock HTML fragments
     * @param  string  $site  The Statamic site handle
     * @param  AssetImporter  $assetImporter  Instance for importing assets
     * @param  OutputInterface  $output  Console output for logging
     * @param  array<int|string, mixed>  $attachments  Array of SimpleXMLElement attachment objects
     * @param  array<int|string, mixed>  $terms  Array of terms data
     * @param  ?string  $pageSlug  The page slug (optional)
     * @return array<int|string, mixed>|null The Statamic uamsweb_block_content replicator set or null if body is empty
     */
    public function parse(
        array $attributes,
        array $innerContent,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output,
        array $attachments = [],
        array $terms = [],
        ?string $pageSlug = null
    ): ?array {
        // Handle attributes with or without 'data' key
        $data = $attributes['data'] ?? $attributes;

        if (! \is_array($data)) {
            $data = [];
        }

        // Normalize field names using AcfFieldNormalizer
        $normalizedData = AcfFieldNormalizer::normalize(
            $data,
            $this->getFieldMappings(),
            $this->getNestedStructures()
        );

        // Map WordPress ACF fields to Statamic fields (now simplified with normalized data)
        $blockHeading = self::heading($normalizedData);
        $headingFields = BlockHeading::fields(
            $blockHeading,
            isset($normalizedData['section_hide_heading']) && $normalizedData['section_hide_heading'] === '1'
        );
        $backgroundColor = $normalizedData['section_background_color'] ?? 'bg-auto';

        // Process InnerBlocks into Bard format
        $bodyContent = [];
        if ($innerContent !== []) {
            // Concatenate InnerBlocks HTML fragments
            $innerHtml = \implode(
                "\n",
                \array_map(
                    function ($fragment): string {
                        if (! \is_array($fragment)) {
                            return '';
                        }

                        $html = $fragment['html'] ?? '';

                        return \is_string($html) ? $html : '';
                    },
                    $innerContent
                )
            );

            // Initialize array to collect processed nodes
            $processedNodes = [];

            // Loop through each fragment in inner content
            foreach ($innerContent as $fragment) {
                // Check if fragment has a processed node
                if (
                    \is_array($fragment)
                    && isset($fragment['processedNode'])
                ) {
                    // Add processed node to collection
                    $processedNodes[] = $fragment['processedNode'];
                }
            }

            // Process all InnerBlocks content with TextProcessor
            // Stripping the block comments that the InnerBlocks flag turns on changes no output,
            // since the Bard conversion drops comment nodes whether or not they were stripped
            // @pest-mutate-ignore: TrueToFalse
            $bodyContent = TextProcessor::processForBard(
                $innerHtml,
                $site,
                $assetImporter,
                $output,
                false, // Do not apply WpAutoP for uams-section InnerBlocks
                true, // Mark as InnerBlocks
                $attachments,
                $terms,
                $pageSlug,
                ProcessingContext::getStatamicEntryId(),
                ProcessingContext::getCollectionHandle(),
                $processedNodes // Pass processed nodes
            );
        }

        // Check if body content is empty
        $bodyIsEmpty = $bodyContent === [];

        // ---
        // Skip block if body is empty (regardless of heading)
        // ---

        // Check if body is empty to skip the block
        if ($bodyIsEmpty) {
            // Get entry data for post_name access
            $entryData = ProcessingContext::getEntryData();

            // Enhance log context with entry information
            $logData = LogContextHelper::enhanceWithEntryContext(
                [
                    'block_heading' => $headingFields['block_heading'],
                    'heading_is_default' => $blockHeading === '',
                    'body_content_empty' => true,
                    'has_inner_content' => $innerContent !== [],
                    'normalized_data_keys' => \array_keys($normalizedData),
                    'section_heading_in_data' => isset($normalizedData['section_heading']),
                    'wordpress_post_id' => ProcessingContext::getWordPressPostId(),
                    'statamic_entry_id' => ProcessingContext::getStatamicEntryId(),
                    'post_name' => $entryData['post_name'] ?? null,
                ]
            );

            // Log warning when section is skipped due to empty body
            Log::warning(
                LogContextHelper::formatMessageWithEntry(
                    'SectionParser::parse: Returning null - empty body',
                    $logData['page_url']
                ),
                $logData['context']
            );

            // Return null to skip the block
            return null;
        }

        // Return replicator set with processed content
        return [
            'id' => (new RowId)->generate(), // Unique ID for replicator set
            'type' => 'uamsweb_block_content',
            ...$headingFields,
            'background_color' => $backgroundColor,
            'body' => $bodyContent,
            'enabled' => true,
        ];
    }

    /**
     * Parses WordPress modules template uams_section data into Statamic page_builder
     * format.
     *
     * This method handles the conversion of modules template data (from
     * uamswp_modules) to Statamic page_builder format, as opposed to the parse()
     * method which handles ACF block data. The modules template uses a different data
     * structure with prefixed field names, and its body is a list of rows instead
     * of InnerBlocks.
     *
     * @param  array<int|string, mixed>  $moduleData  The module data from uamswp_modules
     * @param  string  $site  The site handle for asset processing
     * @param  AssetImporter  $assetImporter  The asset importer instance
     * @param  OutputInterface  $output  The console output interface
     * @param  array<int|string, mixed>  $attachments  Array of attachment data for image processing
     * @param  ?XmlStreamParser  $xmlParser  The XML stream parser for additional data access
     * @param  array<int|string, mixed>  $terms  Array of terms data
     * @return array<int|string, mixed> The page_builder block
     */
    public function parseModule(
        array $moduleData,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output,
        array $attachments = [],
        ?XmlStreamParser $xmlParser = null,
        array $terms = []
    ): array {
        // Normalize field names using AcfFieldNormalizer
        $normalizedData = AcfFieldNormalizer::normalize(
            $moduleData,
            $this->getFieldMappings(),
            $this->getNestedStructures()
        );

        // Map WordPress ACF fields to Statamic fields (now simplified with normalized data)
        $blockHeading = self::heading($normalizedData);
        $headingFields = BlockHeading::fields(
            $blockHeading,
            isset($normalizedData['section_hide_heading']) && $normalizedData['section_hide_heading'] === '1'
        );
        $backgroundColor = $normalizedData['section_background_color'] ?? 'bg-auto';

        return [
            'id' => (new RowId)->generate(),
            'type' => 'uamsweb_block_content',
            ...$headingFields,
            'background_color' => $backgroundColor,
            'body' => self::moduleBody($moduleData, $site, $assetImporter, $output, $attachments, $terms),
            'enabled' => true,
        ];
    }

    /**
     * Builds the body of a modules template section from its rows, in order.
     *
     * The theme prints two kinds of row, text and video, and nothing for any other
     * (#1381). A video row goes through the import of a raw `<iframe>`, which names an
     * address that is no YouTube or Vimeo video in the run's summary.
     *
     * @param  array<int|string, mixed>  $moduleData  The module data from uamswp_modules
     * @param  string  $site  The site handle
     * @param  AssetImporter  $assetImporter  The asset importer instance
     * @param  OutputInterface  $output  The console output interface
     * @param  array<int|string, mixed>  $attachments  Array of attachment data
     * @param  array<int|string, mixed>  $terms  Array of terms data
     * @return array<int|string, mixed> The Bard content
     */
    private static function moduleBody(
        array $moduleData,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output,
        array $attachments,
        array $terms
    ): array {
        $prefix = 'modules_uams_section_flexible_layout';
        $stored = $moduleData[$prefix] ?? null;
        $layouts = \is_string($stored) ? StoredValue::unserialize($stored) : null;
        $body = [];

        foreach (\is_array($layouts) ? $layouts : [] as $row => $layout) {
            // Find the one field that holds what the row shows
            $field = match ($layout) {
                'uams_section_wysiwyg' => 'section_wysiwyg_html',
                'modules_uams_section_youtube' => 'section_youtube_url',
                default => null,
            };

            if ($field === null) {
                continue;
            }

            $value = $moduleData["{$prefix}_{$row}_{$field}"] ?? null;

            if (! \is_string($value) || \trim($value) === '') {
                continue;
            }

            $isVideo = $field === 'section_youtube_url';

            if ($isVideo) {
                $width = $moduleData["{$prefix}_{$row}_section_youtube_width"] ?? null;

                // The classes of the `<div>` right around an `<iframe>` align its video
                $value = \sprintf(
                    '<div class="%s"><iframe src="%s"></iframe></div>',
                    // Any text that names no alignment centers the video, as none does
                    // owner: @joshdaugherty, review: 2027-06-30
                    // @pest-mutate-ignore: EmptyStringToNotEmpty
                    \is_string($width) ? \htmlspecialchars($width) : '',
                    \htmlspecialchars($value)
                );
            }

            $body = [
                ...$body,
                ...TextProcessor::processForBard(
                    $value,
                    $site,
                    $assetImporter,
                    $output,
                    applyWpAutoP: ! $isVideo, // WordPress applies `wpautop` to a WYSIWYG field
                    attachments: $attachments,
                    terms: $terms,
                    statamicEntryId: ProcessingContext::getStatamicEntryId(),
                    collectionHandle: ProcessingContext::getCollectionHandle()
                ),
            ];
        }

        return $body;
    }
}
