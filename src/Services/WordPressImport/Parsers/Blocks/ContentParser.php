<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks;

use Illuminate\Support\Facades\Log;
use Statamic\Fieldtypes\RowId;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\PageBuilder\BlockHeading;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlStreamParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\AcfFieldNormalizer;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HtmlTagStripper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LogContextHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\TextProcessor;

/**
 * Parses WordPress ACF uams-content blocks into Statamic page_builder replicator
 * sets.
 *
 * Converts the ACF uams-content block attributes (e.g., content_heading,
 * content_content) into a Statamic uamsweb_block_content replicator set for the
 * landing_page blueprint's page_builder field. Uses TextProcessor to process the
 * WYSIWYG content_content field into Bard format, applying WordPress-style
 * wpautop formatting and preprocessing links, shortcodes, and images for file
 * imports and Bard sets. Uses AcfFieldNormalizer for consistent field mapping
 * across different WordPress ACF data structures.
 */
class ContentParser
{
    /**
     * Defines the mapping between field-based ACF field names and standard field
     * names.
     *
     * This method provides the field mappings needed by AcfFieldNormalizer to
     * handle the conversion of WordPress ACF field names like field_content_heading_b
     * to standard names like content_heading.
     *
     * @return array<int|string, mixed> The field mappings for content blocks
     */
    private function getFieldMappings(): array
    {
        return [
            'field_content_heading_b' => 'content_heading',
            'field_content_hide_heading_b' => 'content_hide_heading',
            'field_content_content_b' => 'content_content',
            'field_content_description_b' => 'content_content',
            'field_content_background_color_b' => 'content_background_color',
            'field_content_geo_valid_b' => 'content_geo_valid',
            'field_content_geo_b' => 'content_geo',
            'field_content_geo_region_b' => 'content_geo_region',
        ];
    }

    /**
     * Parses a WordPress ACF uams-content block into a Statamic replicator set.
     *
     * Processes the block attributes to map content_heading, hide_block_heading, and
     * background_color to the uamsweb_block_content set. The content_content WYSIWYG
     * field is JSON-decoded with Unicode support, processed using TextProcessor with
     * WpAutoP formatting enabled, and parsed into Bard format with images converted
     * to image Bard sets. The innerContent parameter is ignored as content is
     * sourced from attributes. Generates a unique ID for the replicator set using
     * RowId. Uses AcfFieldNormalizer for consistent field mapping across different
     * WordPress ACF data structures. Skips the block (returns null) if the body
     * content is empty, regardless of heading. A block whose heading is empty gets
     * the entry's title, hidden.
     *
     * @param  array<int|string, mixed>  $attributes  The block attributes from the wp:acf/uams-content comment
     * @param  array<int|string, mixed>  $innerContent  The parsed inner content (unused)
     * @param  string  $site  The Statamic site handle for asset paths and shortcode processing
     * @param  AssetImporter  $assetImporter  Instance for importing linked files (e.g., PDFs)
     * @param  OutputInterface  $output  Console output for logging import progress and errors
     * @param  array<int|string, mixed>  $attachments  Array of SimpleXMLElement attachment objects (default: [])
     * @param  array<int|string, mixed>  $terms  Array of terms data
     * @return array<int|string, mixed>|null The Statamic uamsweb_block_content replicator set with Bard body content, or null if body is empty
     */
    public function parse(
        array $attributes,
        array $innerContent,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output,
        array $attachments = [],
        array $terms = []
    ): ?array {
        $dataRaw = $attributes['data'] ?? [];

        // Normalize field names using AcfFieldNormalizer
        $normalizedData = AcfFieldNormalizer::normalize(
            \is_array($dataRaw) ? $dataRaw : [],
            $this->getFieldMappings()
        );

        $set = $this->buildSet($normalizedData, $site, $assetImporter, $output, $attachments, $terms);

        // Skip the block if its body is empty, whatever its heading
        if ($set['body'] === []) {
            // Get entry data for post_name access
            $entryData = ProcessingContext::getEntryData();

            // Enhance log context with entry information
            $logData = LogContextHelper::enhanceWithEntryContext(
                [
                    'block_heading' => $set['block_heading'],
                    'heading_is_default' => self::heading($normalizedData) === '',
                    'body_content_empty' => true,
                    'content_content_empty' => self::contentString($normalizedData) === '',
                    'normalized_data_keys' => \array_keys($normalizedData),
                    'content_heading_in_data' => isset($normalizedData['content_heading']),
                    'wordpress_post_id' => ProcessingContext::getWordPressPostId(),
                    'statamic_entry_id' => ProcessingContext::getStatamicEntryId(),
                    'post_name' => $entryData['post_name'] ?? null,
                ]
            );

            // Log warning when content block is skipped due to empty body
            Log::warning(
                LogContextHelper::formatMessageWithEntry(
                    'ContentParser::parse: Returning null - empty body',
                    $logData['page_url']
                ),
                $logData['context']
            );

            return null;
        }

        return $set;
    }

    /**
     * Parses WordPress modules template uams_content data into Statamic page_builder
     * format.
     *
     * This method handles the conversion of modules template data (from
     * uamswp_modules) to Statamic page_builder format, as opposed to the parse()
     * method which handles ACF block data. The modules template uses a different data
     * structure with prefixed field names. Uses AcfFieldNormalizer for consistent
     * field mapping. Processes content_content WYSIWYG field if present, otherwise
     * returns block with empty body content.
     *
     * @param  array<int|string, mixed>  $moduleData  The module data from uamswp_modules
     * @param  string  $site  The site handle for asset processing
     * @param  AssetImporter  $assetImporter  The asset importer instance
     * @param  OutputInterface  $output  The console output interface
     * @param  array<int|string, mixed>  $attachments  Array of attachment data for image processing
     * @param  ?XmlStreamParser  $xmlParser  The XML stream parser for additional data access
     * @param  array<int|string, mixed>  $terms  Array of terms data
     * @return array<int|string, mixed> The page_builder block with processed or empty body content
     */
    public function parseModule(
        array $moduleData,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output,
        array $attachments = [],
        ?XmlStreamParser $xmlParser = null,
        array $terms = []
    ): ?array {
        return $this->buildSet(
            AcfFieldNormalizer::normalize($moduleData, $this->getFieldMappings()),
            $site,
            $assetImporter,
            $output,
            $attachments,
            $terms
        );
    }

    /**
     * Builds the uamsweb_block_content set both entry points share.
     *
     * Strips tags from the heading, reads the hide flag and background color, and
     * runs the content_content WYSIWYG through TextProcessor with WpAutoP after
     * decoding its Unicode escapes.
     *
     * @param  array<int|string, mixed>  $normalizedData  The normalized block or module data
     * @param  string  $site  The Statamic site handle
     * @param  AssetImporter  $assetImporter  Instance for importing linked files
     * @param  OutputInterface  $output  Console output
     * @param  array<int|string, mixed>  $attachments  Array of attachment data
     * @param  array<int|string, mixed>  $terms  Array of terms data
     * @return array{id: mixed, type: string, block_heading: string, hide_block_heading: bool, background_color: string, body: array<int|string, mixed>, enabled: bool} The replicator set
     */
    private function buildSet(
        array $normalizedData,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output,
        array $attachments,
        array $terms
    ): array {
        $backgroundColor = $normalizedData['content_background_color'] ?? null;
        $contentContent = self::contentString($normalizedData);

        // Process content_content (WYSIWYG) into Bard format
        $bodyContent = [];
        if ($contentContent !== '') {
            // Process content using TextProcessor with WpAutoP enabled
            $bodyContent = TextProcessor::processForBard(
                self::decodeContentString($contentContent),
                $site,
                $assetImporter,
                $output,
                true, // Apply WpAutoP for uams-content WYSIWYG
                false,
                $attachments,
                $terms,
                null,
                ProcessingContext::getStatamicEntryId(),
                ProcessingContext::getCollectionHandle()
            );
        }

        return [
            'id' => (new RowId)->generate(),
            'type' => 'uamsweb_block_content',
            ...BlockHeading::fields(
                self::heading($normalizedData),
                ($normalizedData['content_hide_heading'] ?? null) === '1'
            ),
            'background_color' => \is_string($backgroundColor) ? $backgroundColor : 'bg-auto',
            'body' => $bodyContent,
            'enabled' => true,
        ];
    }

    /**
     * Reads the heading without its tags, or an empty string when there is none.
     *
     * @param  array<int|string, mixed>  $normalizedData  The normalized block or module data
     * @return string The heading
     */
    private static function heading(
        array $normalizedData
    ): string {
        $heading = $normalizedData['content_heading'] ?? null;

        return \is_string($heading) ? HtmlTagStripper::strip($heading) : '';
    }

    /**
     * Reads the content_content WYSIWYG value, or an empty string when it is not one.
     *
     * @param  array<int|string, mixed>  $normalizedData  The normalized block or module data
     * @return string The raw content
     */
    private static function contentString(
        array $normalizedData
    ): string {
        $content = $normalizedData['content_content'] ?? null;

        return \is_string($content) ? $content : '';
    }

    /**
     * Decode JSON-encoded Unicode content strings from ACF WYSIWYG fields.
     *
     * @param  string  $contentContent  The raw content string from WordPress
     * @return string The decoded content string, or the raw string when it does not decode
     */
    private static function decodeContentString(
        string $contentContent
    ): string {
        $decodedContent = \json_decode(
            '"'.\str_replace('"', '\"', $contentContent).'"'
        );

        return \is_string($decodedContent) ? $decodedContent : $contentContent;
    }
}
