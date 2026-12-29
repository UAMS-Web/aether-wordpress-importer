<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators;

use Carbon\Carbon;
use DateTime;
use Illuminate\Support\Facades\File as LaravelFileFacade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Symfony\Component\Console\Output\OutputInterface;
use Tiptap\Core\DOMParser;
use Tiptap\Core\Schema;
use Tiptap\Nodes\Document;
use Tiptap\Nodes\Paragraph;
use Tiptap\Nodes\Text;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\Concerns\CountsTablePressEntries;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\Concerns\FiltersTablePressVisibility;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\Concerns\MapsTablePressTableOptions;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\Concerns\WarnsOfUnsupportedTablePressFeatures;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\EntryOverwriter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\ContentStreamFactory;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlStreamParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\BardParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentRoot;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EditorProtections;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HtmlTagStripper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportProgress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LogContextHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\TablePressTableDataRepairer;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressTime;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;

/**
 * Converts WordPress 'tablepress_table' content into Statamic entries.
 *
 * This class processes WordPress XML export data for the 'tablepress_table' post
 * type, mapping it to entries in the Statamic 'tables' collection based on the
 * 'table.yaml' blueprint. It handles JSON-encoded table data from
 * `<content:encoded>`, table options from `_tablepress_table_options`, and
 * Bard-formatted descriptions from `<excerpt:encoded>`. Slugs are generated as
 * `{site}_tablepress-{tableExportId}`, and IDs are unique as
 * `{site}_tablepress-{tableExportId}-{postId}`.
 *
 * The class also processes the '_tablepress_table_visibility' meta key to filter
 * out hidden rows and columns from the table data. Rows and columns marked as
 * hidden (0) in the visibility arrays are removed from the final table entry.
 */
class TablePressEntryCreator extends BaseEntryCreator
{
    use CountsTablePressEntries;
    use FiltersTablePressVisibility;
    use MapsTablePressTableOptions;
    use WarnsOfUnsupportedTablePressFeatures;

    /**
     * The fields a table's export may leave without a value (#1197).
     *
     * An overwriting import keeps every stored field it does not write (#1176), so each
     * of these is written on every import, `null` where the table has no value, and a
     * value removed in WordPress is cleared rather than kept.
     *
     * @var list<string>
     */
    private const array OPTIONAL_FIELDS = [
        'description',
        'table_data',
        'last_row_footers',
        'striped',
        'row_hover_highlighting',
        'pagination_count',
        'pagination_change_enable',
        'column_filter_enable',
        'column_filter_columns',
        'responsive_stack_enable',
        'responsive_stack_breakpoint',
    ];

    /**
     * Overwrite behavior for table entries.
     *
     * @var string
     */
    protected $overwriteBehavior = 'Overwrite matching files';

    /**
     * Sets the overwrite behavior for table entry imports.
     *
     * Configures how existing entries with matching IDs are handled: overwrite,
     * skip, or create additional entries with modified slugs.
     *
     * @param  string  $behavior  The behavior: 'Overwrite matching files', 'Skip matching files', or
     *                            'Create an additional file'
     */
    public function setOverwriteBehavior(
        string $behavior
    ): void {
        $this->overwriteBehavior = $behavior;
    }

    /**
     * Creates Statamic entries from WordPress 'tablepress_table' content.
     *
     * Iterates through 'tablepress_table' items in the XML, extracting relevant
     * fields (e.g., title, status, JSON table data) and mapping them to the
     * 'tables' collection blueprint. Generates slugs as
     * `{site}_tablepress-{tableExportId}` and IDs as
     * `{site}_tablepress-{tableExportId}-{postId}`, processes table options, and
     * formats descriptions as Bard content. Skips trashed items and logs warnings
     * for missing '_tablepress_export_table_id'. Ensures no duplicate entries are
     * created with incorrect slugs by enforcing correct slug format.
     *
     * @param  string  $site  Site handle (e.g., 'default') for entry localization
     * @param  string  $collectionHandle  Collection handle ('tables')
     * @param  XmlParser  $xmlParser  Parses WordPress XML export data
     * @param  AssetImporter  $assetImporter  Handles asset imports (unused here)
     * @param  OutputInterface  $output  Console output for logging progress
     * @param  MetadataMapper  $metadataMapper  Maps additional metadata to entries
     * @param  ContentProcessor  $contentProcessor  Processes content (unused here)
     * @param  array<int|string, mixed>|null  $minervaKbSettings  Optional MinervaKB settings from JSON file
     * @return array<int|string, mixed> Page data for tree building, mapping post IDs to entry IDs
     */
    public function createEntries(
        string $site,
        string $collectionHandle,
        XmlParser $xmlParser,
        AssetImporter $assetImporter,
        OutputInterface $output,
        MetadataMapper $metadataMapper,
        ContentProcessor $contentProcessor,
        ?array $minervaKbSettings = null
    ): array {
        // Check if XML parser has specific items set (for individual table processing)
        $tablesToProcess = $xmlParser->getItems('tablepress_table');

        // Initialize streaming parser variable for potential use
        $xmlStreamParser = null;

        // Check if no specific items are set, indicating we should process all tables
        if ($tablesToProcess === []) {
            // Open a streaming parser spanning every part. A source that can serve
            // none raises rather than importing nothing and reporting success (wordpress-importer-archive#662).
            $xmlStreamParser = ContentStreamFactory::open(
                $xmlParser,
                'TablePressEntryCreator::createEntries'
            );

            // Get all tablepress_table items using the streaming parser
            $tablesToProcess = $xmlStreamParser->streamItems('tablepress_table');
        }

        // A stream is counted only if its progress will print
        $tableCount = $xmlStreamParser instanceof XmlStreamParser
            ? static fn (): int => $xmlStreamParser->countItems('tablepress_table')
            : null;

        // Loop through each table item to process and create entries
        foreach (ImportProgress::track($output, 'tablepress_table', $tablesToProcess, $tableCount) as $table) {
            // Decode HTML entities and strip HTML tags from title
            $title = HtmlTagStripper::strip(
                html_entity_decode(
                    (string) $table->title,
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                )
            );

            // Extract the table status from WordPress XML
            $status = XpathHelper::getStringValue(
                $table,
                'wp:status'
            );

            // Extract the table password from WordPress XML
            $postPassword = XpathHelper::getStringValue(
                $table,
                'wp:post_password'
            );

            // Extract the WordPress post ID from XML
            $postId = XpathHelper::getStringValue(
                $table,
                'wp:post_id'
            );

            // Extract the encoded content from WordPress XML
            $contentEncoded = XpathHelper::getStringValue(
                $table,
                'content:encoded'
            );

            // Extract the encoded excerpt from WordPress XML
            $excerptEncoded = XpathHelper::getStringValue(
                $table,
                'excerpt:encoded'
            );

            // Extract post date with fallback to pubDate
            $postDate = $this->extractPostDateString($table);

            // Get the original WordPress permalink URL
            $originalWordPressUrl = (string) $table->link;

            // Set the WordPress page link in processing context for accurate logging
            ProcessingContext::setWordPressPageLink($originalWordPressUrl);

            // Check if status should be skipped
            if (XpathHelper::shouldSkipStatus($status)) {
                // Skip to next item in loop
                continue;
            }

            // Initialize table export ID for TablePress table identification
            $tableExportId = '';

            // Loop through postmeta to find TablePress export table ID
            foreach (XpathHelper::xpathElements($table, 'wp:postmeta') as $meta) {
                // Extract the meta key from WordPress postmeta
                $key = XpathHelper::getStringValue(
                    $meta,
                    'wp:meta_key'
                );

                // Check if this is the TablePress export table ID meta key
                if ($key === '_tablepress_export_table_id') {
                    // Extract the table export ID from the meta value
                    $tableExportId = XpathHelper::getStringValue(
                        $meta,
                        'wp:meta_value'
                    );

                    // Break out of the loop once we find the table ID
                    break;
                }
            }

            // Log and skip if export ID is missing
            if ($tableExportId === '') {
                // Enhance log context with entry information
                $logData = LogContextHelper::enhanceWithEntryContext(
                    [
                        'site' => $site,
                        'title' => $title !== '' ? $title : 'Untitled Table',
                    ],
                    $originalWordPressUrl
                );

                // Log warning for missing export table ID
                Log::warning(
                    LogContextHelper::formatMessageWithEntry(
                        "TablePressEntryCreator::createEntries: Missing _tablepress_export_table_id for table ID '$postId', skipping.",
                        $logData['page_url']
                    ),
                    $logData['context']
                );

                continue;
            }

            // Create base slug combining site and export ID
            $baseSlug = "{$site}_tablepress-{$tableExportId}";

            // Set default entry data based on 'table.yaml' blueprint
            $data = [
                'blueprint' => 'table',
                'title' => $title !== '' ? $title : 'Untitled Table',
                'caption' => $title !== '' ? $title : 'Untitled Table',
                'first_row_headers' => true,
                'first_column_headers' => false,
                'fixed_width_table_cells' => false,
                'sorting_enable' => false,
                'search_enable' => false,
                'pagination_enable' => false,
                'info_enable' => false,
                'horizontal_scroll_enable' => true,
                'original_wordpress_url' => $originalWordPressUrl,
            ];

            // Map WordPress status and visibility to Statamic fields
            $isScheduledPost = $this->mapStatusAndVisibility(
                $status,
                $postPassword,
                $postDate,
                $data,
                $collectionHandle,
                $output,
                wpmemBlock: $this->readWpMembersBlock($table)
            );

            // ---
            // The status mapping writes the published flag wherever the collection has a
            // blueprint (#744), and saveEntry() reads it. Without one, publish from
            // wp:status alone, unless WP-Members gates the table, as knowledge-base
            // articles, adverts and reusable blocks do (wordpress-importer-archive#1241, #747).
            // A collection with no blueprint file still has Statamic's default one, so the
            // fallback runs only when the collection is missing, and then the save throws
            // in Statamic's Entry whatever it decides, so no test can see the comparison.
            // ---
            // @pest-mutate-ignore: IdenticalToNotIdentical
            $published = isset($data['published'])
                ? null
                : $this->publishUnlessWpMembersGated(
                    $status === 'publish',
                    $this->readWpMembersBlock($table),
                    'TablePressEntryCreator::createEntries',
                    $output
                );

            // Generate unique slug and ID for the entry
            [$entrySlug, $entryId] = $this->generateSlugAndId(
                $baseSlug,
                $postId,
                $title
            );
            $entryDate = $this->createEntryDate(
                $postDate,
                $isScheduledPost
            );
            $data['id'] = $entryId;

            // Log progress for the current table
            $output->writeln("Processing table '$entrySlug' with content length: ".\strlen($contentEncoded));

            // ---
            // Convert excerpt to Bard format for 'description' field. A blank one
            // converts to nothing either way, so the check only saves the parse.
            // ---
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            if ($excerptEncoded !== '') {
                $schema = new Schema([
                    new Document,
                    new Paragraph,
                    new Text,
                ]);
                $html = html_entity_decode(
                    $excerptEncoded,
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                );
                // ---
                // An excerpt is always HTML, so it goes to the parser directly:
                // `Editor::setContent()` reads text that decodes as JSON, such as `42`
                // or a quoted caption, as a document (#267).
                //
                // The Tiptap parser finds no document body in an excerpt with no body
                // content (whitespace, comments, or head-only markup such as a title or
                // a script), and throws a TypeError from its DOM reader. That is an
                // excerpt with no description, so it must not end the import.
                // ---
                try {
                    $document = $schema->apply(new DOMParser($schema)->process($html));
                } catch (\TypeError $error) {
                    if (! \str_contains($error->getMessage(), 'DOMParser::getDocumentBody()')) {
                        throw $error;
                    }

                    $document = null;
                }

                $content = \is_array($document) ? ($document['content'] ?? null) : null;

                // ---
                // A Bard document's root holds blocks, and a TablePress excerpt is
                // normally bare text. Whether the parser wraps that text depends on
                // the libxml2 PHP is built with: 2.11 adds a paragraph and 2.15 does
                // not, so the wrap is done here to store one shape on every build (#288).
                // ---
                $description = \is_array($content) ? BardParser::wrapRootText($content) : [];

                // Store the description only when it converted to some content
                if ($description !== []) {
                    $data['description'] = $description;
                }
            }

            // Parse JSON table data from content:encoded
            $tableData = [];
            if ($contentEncoded !== '') {
                // Decode the payload, repairing unescaped HTML-attribute quotes when needed
                $decodeResult = TablePressTableDataRepairer::decode($contentEncoded);
                $decoded = $decodeResult['data'];

                // Note when a repair pass recovered an otherwise-dropped table
                if ($decodeResult['repaired']) {
                    $output->writeln(
                        "Repaired unescaped HTML-attribute quotes in table '$entrySlug' (ID: $postId)"
                    );
                }

                if (\is_array($decoded) && $decoded !== []) {
                    $rows = $decoded;
                    // Map each row to the blueprint's table_data structure
                    foreach ($rows as $row) {
                        if (! \is_array($row)) {
                            // Enhance log context with entry information
                            $logData = LogContextHelper::enhanceWithEntryContext(
                                [
                                    'row' => $row,
                                    'table_id' => $postId,
                                    'slug' => $entrySlug,
                                ],
                                $originalWordPressUrl
                            );

                            // Log warning for invalid row data
                            Log::warning(
                                LogContextHelper::formatMessageWithEntry(
                                    'TablePressEntryCreator::createEntries: Invalid row data, expected array of cells',
                                    $logData['page_url']
                                ),
                                $logData['context']
                            );

                            continue;
                        }

                        $tableData[] = [
                            'cells' => \array_values(
                                \array_map(
                                    fn ($cell): mixed => $cell === '' ? null : $cell,
                                    $row
                                )
                            ),
                        ];
                    }
                } else {
                    // Enhance log context with entry information and parse diagnostics
                    $logData = LogContextHelper::enhanceWithEntryContext(
                        [
                            'content' => \substr(
                                $contentEncoded,
                                0,
                                100
                            ).'...',
                            'decoded' => $decoded,
                            'json_error' => $decodeResult['error'],
                            'json_error_offset' => $decodeResult['offset'],
                        ],
                        $originalWordPressUrl
                    );

                    // Start from the base warning for an empty or unparseable table
                    $warningMessage = "TablePressEntryCreator::createEntries: Invalid table data JSON for table '$entrySlug' (ID: $postId)";

                    // Append the parse error (and offset) when the payload failed to decode
                    if ($decodeResult['error'] !== null) {
                        $warningMessage .= ": {$decodeResult['error']}";

                        // Include the failure offset so the next defect class can be located
                        if ($decodeResult['offset'] !== null) {
                            $warningMessage .= " at byte offset {$decodeResult['offset']}";
                        }
                    }

                    // Log warning for invalid JSON data
                    Log::warning(
                        LogContextHelper::formatMessageWithEntry(
                            $warningMessage,
                            $logData['page_url']
                        ),
                        $logData['context']
                    );
                }
            }

            // Initialize table options array for TablePress configuration
            $tableOptions = [];

            // Initialize table visibility array for filtering hidden rows/columns
            $tableVisibility = [];

            // Loop through postmeta to find TablePress table options and visibility
            foreach (XpathHelper::xpathElements($table, 'wp:postmeta') as $meta) {
                // Extract the meta key from WordPress postmeta
                $key = XpathHelper::getStringValue(
                    $meta,
                    'wp:meta_key'
                );

                // Check if this is the TablePress table options meta key
                if ($key === '_tablepress_table_options') {
                    // Extract the table options JSON from the meta value
                    $optionsJson = XpathHelper::getStringValue(
                        $meta,
                        'wp:meta_value'
                    );

                    // Decode the JSON options with fallback to empty array
                    $decodedTableOptions = \json_decode(
                        $optionsJson,
                        true
                    );
                    $tableOptions = \is_array($decodedTableOptions) ? $decodedTableOptions : [];
                }

                // Check if this is the TablePress table visibility meta key
                if ($key === '_tablepress_table_visibility') {
                    // Extract the table visibility JSON from the meta value
                    $visibilityJson = XpathHelper::getStringValue(
                        $meta,
                        'wp:meta_value'
                    );

                    // Decode the JSON visibility data with fallback to empty array
                    $decodedTableVisibility = \json_decode(
                        $visibilityJson,
                        true
                    );
                    $tableVisibility = \is_array($decodedTableVisibility) ? $decodedTableVisibility : [];
                }
            }

            // Track if we added a header row for visibility filtering
            $addedHeaderRow = false;

            // Add empty header row if table_head is false
            if (
                $tableData !== []
                && ! $this->getBooleanOption(
                    $tableOptions,
                    'table_head',
                    true
                )
            ) {
                // Get column count from first row
                $columnCount = \count($tableData[0]['cells']);

                // Add empty header row at beginning of table data
                array_unshift(
                    $tableData,
                    [
                        'cells' => \array_fill(
                            0,
                            $columnCount,
                            null
                        ),
                    ]
                );

                // Mark that header row was added
                $addedHeaderRow = true;
            }

            // Check if table data and visibility data are both available for filtering
            if (
                $tableData !== []
                && $this->isTableVisibilityArray($tableVisibility)
            ) {
                // Apply visibility filtering to remove hidden rows and columns
                $tableData = $this->filterHiddenRowsAndColumns(
                    $tableData,
                    $tableVisibility,
                    $entrySlug,
                    $postId,
                    $addedHeaderRow
                );
            }

            // Assign table_data if valid
            if ($tableData !== []) {
                $data['table_data'] = $tableData;
            }

            // Map table options to blueprint fields, reporting anything Premium
            // this table switched on that the Statamic table cannot carry. wordpress-importer-archive#21
            if ($tableOptions !== []) {
                $data = \array_merge(
                    $data,
                    $this->mapTableOptions(
                        $tableOptions,
                        $entrySlug,
                        $postId
                    )
                );
            }

            // Map additional metadata (currently none)
            $metadataMapper->mapMetadata(
                $table,
                $data,
                $xmlParser,
                $assetImporter,
                [],
                $output
            );

            // The WordPress post this entry came from, named with its site (#928)
            $data = \array_replace($data, WordPressSource::forItem($xmlParser->getBaseBlogUrl(), $table));

            // Add updated_at field from post modified date
            $this->addUpdatedAtField(
                $data,
                $table,
                'TablePressEntryCreator::createEntries'
            );

            // Write every optional field that has no value as null, so an overwrite clears a removed one (#1197)
            foreach (self::OPTIONAL_FIELDS as $field) {
                $data[$field] ??= null;
            }

            // Remove any file left at the old slug format
            $this->deleteOldSlugFile(
                $site,
                $tableExportId,
                $postId
            );

            // Save the entry with the generated data
            $entry = $this->saveEntry(
                $collectionHandle,
                $site,
                $entrySlug,
                $data,
                $output,
                $entryDate,
                $published,
                $postDate
            );
            if ($entry instanceof Entry) {
                // Store page data for tree building
                $this->addPageData(
                    $postId,
                    $entryId,
                    '0',
                    0,
                    $title !== '' ? $title : 'Untitled Table',
                    null,
                    $entry
                );
            }
        }

        // Return collected page data for tree building
        return $this->pageData;
    }

    /**
     * Deletes a file left at the old slug format, to prevent a duplicate.
     *
     * The old slug is {site}_tablepress-{tableExportId}-{postId}. A TablePress ID
     * can hold a hyphen, so the caller passes both IDs rather than this reading
     * them back out of a slug or entry ID (#286).
     *
     * @param  string  $site  The site handle
     * @param  string  $tableExportId  The table's TablePress export ID
     * @param  string  $postId  The table's WordPress post ID
     */
    private function deleteOldSlugFile(
        string $site,
        string $tableExportId,
        string $postId
    ): void {
        // Resolve on the tree this run writes to, not the live submodule
        $oldSlugPath = ContentRoot::collectionEntry(
            'tables',
            $site,
            "{$site}_tablepress-{$tableExportId}-{$postId}"
        );

        // Delete the file if one is there
        if (LaravelFileFacade::exists($oldSlugPath)) {
            LaravelFileFacade::delete($oldSlugPath);
        }
    }

    /**
     * Saves a Statamic entry with overwrite behavior handling.
     *
     * Checks for existing entries with matching IDs or slugs and applies the
     * configured overwrite behavior: update in place, skip, or create additional entries
     * with modified slugs. Determines the published status from
     * `$data['published']` if $published is null; an absent value reads as
     * unpublished. The value is the entry's own state, so it is not saved as data.
     *
     * Checks the collection configuration to determine if dates are enabled
     * (`date: true`). If the collection is dated, sets the entry date to ensure
     * entries are created with dated filenames (e.g., `2025-11-05.foo.md`). If the
     * collection is not dated, entries are created with non-dated filenames (e.g.,
     * `foo.md`).
     *
     * @param  string  $collectionHandle  The collection handle ('tables')
     * @param  string  $site  The site handle
     * @param  string  $entrySlug  The entry slug ({site}_tablepress-{tableExportId})
     * @param  array<int|string, mixed>  $data  The entry data
     * @param  OutputInterface  $output  Console output for logging
     * @param  ?DateTime  $entryDate  The entry date object or null
     * @param  ?bool  $published  Whether the entry is published, or null to infer
     * @param  ?string  $postDateStr  Optional WordPress post date string to use if collection is dated but
     *                                $entryDate is null
     * @return ?Entry The saved entry object, or null if it was skipped or the site
     *                refused its save
     */
    protected function saveEntry(
        string $collectionHandle,
        string $site,
        string $entrySlug,
        array $data,
        OutputInterface $output,
        ?DateTime $entryDate = null,
        ?bool $published = null,
        ?string $postDateStr = null
    ): ?Entry {
        // Validate and normalize the entry ID before saving
        if (! isset($data['id']) || ! \is_string($data['id'])) {
            Log::warning(
                'TablePressEntryCreator::saveEntry: Missing or invalid entry ID in data payload.'
            );

            return null;
        }

        $entryId = $data['id'];

        // The post the report names, read before an overwrite adopts the stored ID (#1175)
        $wordPressPostId = EditorProtections::postIdFromEntryId($entryId);

        $collection = CollectionFacade::findByHandle($collectionHandle);

        // Without an explicit status, read the one the status mapping wrote; the caller
        // leaves it null only when that value is set
        $published ??= ($data['published'] ?? false) === true;
        unset($data['published']);

        // ---
        // Check for existing entry with matching ID or slug. Statamic keeps entry ids
        // unique across collections, so the collection criterion on the id query
        // changes nothing it can find.
        // ---
        $existingByIdQuery = $this->makeEntryQuery();

        // @pest-mutate-ignore: RemoveMethodCall
        $existingByIdQuery->where(
            'collection',
            $collectionHandle
        );
        $existingByIdQuery->where(
            'id',
            $entryId
        );
        $existingById = $existingByIdQuery->first();

        $existingBySlugQuery = $this->makeEntryQuery();
        $existingBySlugQuery->where(
            'collection',
            $collectionHandle
        );
        $existingBySlugQuery->where(
            'slug',
            $entrySlug
        );
        // ---
        // Leave out the entry the id query already found. An overwrite takes that one
        // first anyway, so the clause changes no outcome.
        // ---
        // @pest-mutate-ignore: RemoveMethodCall
        $existingBySlugQuery->where(
            'id',
            '!=',
            $entryId
        );
        $existingBySlug = $existingBySlugQuery->first();

        // Handle overwrite behavior
        $savedSlug = $entrySlug;
        $entry = null;
        $overwrittenEntry = null;
        $protectedEntry = null;

        if ($existingById !== null || $existingBySlug !== null) {
            switch ($this->overwriteBehavior) {
                case 'Skip matching files':
                    $output->writeln("<comment>Skipped entry '$entrySlug' as it already exists.</comment>");

                    return null;
                case 'Create an additional file':
                    // ---
                    // Statamic drops a dot from a slug, so `12.1` would land on table 121.
                    // An underscore stays, and no export id reads as a copy of another.
                    // ---
                    // A collection of N entries holds at most N slugs. The search checks
                    // N names and moves to a new one after each taken name, so if all N
                    // are taken the name it ends on is free; bounding it by them means
                    // no changed condition can search forever
                    $taken = $this->countEntriesInCollection($collectionHandle);

                    foreach (range(1, $taken) as $counter) {
                        // A free name stays free, and checking it again on the later passes
                        // keeps it, so carrying on to the end of the bound ends on the same name
                        // @pest-mutate-ignore: BreakToContinue
                        if ($this->countEntriesBySlug($collectionHandle, $savedSlug) === 0) {
                            break;
                        }

                        $savedSlug = "{$entrySlug}_copy-$counter";
                    }

                    $entryId = $this->generateUniqueId(
                        $savedSlug,
                        $entryId
                    );
                    $data['id'] = $entryId;
                    break;
                case 'Overwrite matching files':
                    // Update the matched entry under the ID it already has, so a
                    // reference to the table still resolves
                    $overwrittenEntry = $existingById ?? $existingBySlug;

                    // A query for entries returns entries; this only narrows the type
                    // @pest-mutate-ignore: InstanceOfToTrue
                    if ($overwrittenEntry instanceof Entry) {
                        $entry = $this->prepareEntryForOverwrite($overwrittenEntry);
                        $existingEntryId = $overwrittenEntry->id();
                        // A saved entry always has a string ID; the fallback only narrows the type
                        $entryId = \is_string($existingEntryId) ? $existingEntryId : $entryId;
                        $data['id'] = $entryId;
                        $protectedEntry = $overwrittenEntry;
                    }

                    break;
            }
        }

        $entry ??= EntryFacade::make();

        // The facade always builds an Entry; the guard narrows the type it returns
        // @pest-mutate-ignore: InstanceOfToTrue
        if (! $entry instanceof Entry) {
            throw new \RuntimeException(
                'TablePressEntryCreator::saveEntry: Failed to instantiate Statamic entry.'
            );
        }

        $entry->collection($collection);
        $entry->locale($site);
        $entry->slug($savedSlug);
        $entry->id($entryId);
        $entry->published($published);

        // Check if the collection is dated based on configuration
        $isCollectionDated = $collection !== null && $collection->dated() === true;

        // Determine the date to use for the entry
        $finalEntryDate = $entryDate;

        // If collection is dated but no entry date is provided, create one
        if (
            $isCollectionDated
            && ! $finalEntryDate instanceof DateTime
        ) {
            // ---
            // Create the date from the post date string, which reads as now when it is
            // absent or blank
            // ---
            try {
                $finalEntryDate = WordPressTime::fromLocal($postDateStr ?? 'now');
            } catch (\Exception $e) {
                // Enhance log context with entry information
                $logData = LogContextHelper::enhanceWithEntryContext(
                    [
                        'collection_handle' => $collectionHandle,
                        'post_date_str' => $postDateStr,
                        'error' => $e->getMessage(),
                    ]
                );

                // Log warning for failed date parsing
                Log::warning(
                    LogContextHelper::formatMessageWithEntry(
                        'TablePressEntryCreator::saveEntry: Failed to parse post date string',
                        $logData['page_url']
                    ),
                    $logData['context']
                );
            }

            $finalEntryDate ??= new DateTime;
        }

        // Set the date on the entry if we have one
        if ($finalEntryDate instanceof DateTime) {
            // Only set date if the collection is dated
            if ($isCollectionDated) {
                // Statamic reads a date that is not a Carbon as a string, so wrap it
                $entry->date(Carbon::instance($finalEntryDate));
            } else {
                // Enhance log context with entry information
                $logData = LogContextHelper::enhanceWithEntryContext(
                    [
                        'collection_handle' => $collectionHandle,
                        'collection_dated' => $isCollectionDated,
                    ]
                );

                // Log warning for skipping date setting
                Log::warning(
                    LogContextHelper::formatMessageWithEntry(
                        'TablePressEntryCreator::saveEntry: Skipping date setting - collection not dated',
                        $logData['page_url']
                    ),
                    $logData['context']
                );
            }
        }

        // Keep the editors-only switch, page password and unpublish date an editor set on the table (#1175)
        $protectionNotes = EditorProtections::notes($protectedEntry, $data);
        $data = EditorProtections::keep($protectedEntry, $data);

        // Keep every other stored field the import does not write (#1176)
        if ($protectedEntry instanceof Entry) {
            $data = EntryOverwriter::merge($protectedEntry, $data);
        }

        // Save the entry
        $entry->data($data);
        $saved = $this->persistImportedEntry($entry);

        // A listener refused the overwrite, so the existing table stands
        if (! $saved && $overwrittenEntry !== null) {
            $this->reportRefusedOverwrite($collectionHandle, $savedSlug, $entryId, $output);

            return null;
        }

        // A listener refused the new table, so nothing was created
        if (! $saved) {
            $this->reportRefusedNewEntry($collectionHandle, $savedSlug, $entryId, $output);

            return null;
        }

        // Report what the overwrite kept or dropped, now that it has happened
        EditorProtections::report($protectionNotes, $collectionHandle, $site, $savedSlug, $wordPressPostId);

        $output->writeln("  - <info>Saving entry with slug '$savedSlug' for collection '$collectionHandle'</info>");

        return $entry;
    }

    /**
     * Generates a unique ID for an entry.
     *
     * Combines the slug and a UUID to ensure uniqueness, preserving the original
     * ID structure for table entries.
     *
     * @param  string  $slug  The entry slug
     * @param  string  $originalId  The original ID
     * @return string The unique ID
     */
    protected function generateUniqueId(
        string $slug,
        string $originalId
    ): string {
        return $slug.'-'.Str::uuid();
    }

    /**
     * Indicates if the content type uses 'show-people' shortcodes.
     *
     * Returns false, as 'tablepress_table' content does not use 'show-people'
     * shortcodes, which are specific to other content types like pages.
     *
     * @return bool Always false for this content type
     */
    public function hasShowPeople(): bool
    {
        return false;
    }

    /**
     * Retrieves post categories for taxonomy validation.
     *
     * Returns an empty array, as 'tablepress_table' content does not use post
     * categories, which are relevant for content types like 'post'.
     *
     * @return array<int|string, mixed> Empty array, as no categories are applicable
     */
    public function getPostCategories(): array
    {
        return [];
    }

    /**
     * Retrieves post tags for taxonomy validation.
     *
     * Returns an empty array, as 'tablepress_table' content does not use post
     * tags, which are relevant for content types like 'post'.
     *
     * @return array<int|string, mixed> Empty array, as no tags are applicable
     */
    public function getPostTags(): array
    {
        return [];
    }

    /**
     * Validates taxonomy terms for TablePress entries.
     *
     * TablePress entries don't use any taxonomies, so this method does nothing.
     * This method is required by the abstract parent class.
     *
     * @param  string  $collectionHandle  The collection handle
     * @param  string  $site  The Statamic site handle
     * @param  OutputInterface  $output  Console output for logging
     */
    public function validateTaxonomies(
        string $collectionHandle,
        string $site,
        OutputInterface $output
    ): void {
        // TablePress entries don't use any taxonomies, so no validation is needed
    }
}
