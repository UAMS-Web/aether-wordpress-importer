<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns;

use DateTime;
use Exception;
use Illuminate\Support\Facades\File as LaravelFileFacade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Statamic\Facades\Collection;
use Statamic\Stache\Stores\Store;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\TablePressEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\EntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentRoot;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportProgress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LogContextHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\TablePressShortcodeProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\SlugGenerator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;

/**
 * Imports the TablePress tables a page or block references, or a `tablepress_table` item is (#902).
 *
 * The table import, with the path to a table's TablePress export id.
 * Used by {@see EntryCreator}, whose name and contract are unchanged.
 */
trait ImportsTables
{
    /**
     * The path to a table's TablePress export ID, within its item.
     */
    private const string EXPORT_ID_PATH = 'wp:postmeta[wp:meta_key="_tablepress_export_table_id"]/wp:meta_value';

    /**
     * Imports table entries for TablePress content.
     *
     * For content types like 'page' or 'post', imports 'tablepress_table' items
     * matching IDs from TablePressShortcodeProcessor, triggered when shortcodes/
     * blocks are detected. For 'tablepress_table' content, imports all items
     * directly. Applies configured overwrite behavior and clears table IDs after
     * import to prevent reuse. Deduplicates table IDs for import but preserves
     * order for linking. Resets the XML parser's item list to null after all
     * imports to ensure subsequent operations access all table items via XPath.
     * Ensures entry files are written with correct slugs
     * ({site}_tablepress-{exportId}) and deletes any incorrect slug files. Adds
     * delay between imports to ensure filesystem writes are complete.
     *
     * @param  string  $site  The site handle (e.g., 'default')
     * @param  OutputInterface  $output  Console output for logging
     * @param  ?string  $contentType  The content type being imported (optional)
     *
     * @throws Exception If XML parser or asset importer is not set
     */
    public function importTables(
        string $site,
        OutputInterface $output,
        ?string $contentType = null
    ): void {
        // Ensure dependencies are set
        if ($this->xmlParser === null || $this->assetImporter === null) {
            throw new Exception('XML parser or asset importer not set for table imports.');
        }

        // Initialize dependencies
        $xmlParser = $this->xmlParser;
        $assetImporter = $this->assetImporter;
        $tables = $xmlParser->getItems('tablepress_table');
        // ---
        // Tables map their meta through a mapper of their own, so their keys stay out
        // of the content type's unaddressed-key report. They convert no content, so
        // they take this creator's converter, which they never call.
        // ---
        $creator = new TablePressEntryCreator;
        $creator->setOverwriteBehavior($this->tableOverwriteBehavior);

        // Determine import mode based on content type
        if ($contentType === 'tablepress_table') {
            // Direct import for tablepress_table content
            if ($tables === []) {
                $output->writeln('<comment>No tablepress_table items found in XML; skipping table imports.</comment>');

                return;
            }

            // Import all tablepress_table items
            $creator->createEntries(
                $site,
                'tables',
                $xmlParser,
                $assetImporter,
                $output,
                new MetadataMapper,
                $this->contentProcessor
            );

            // Log completion
            $output->writeln('<info>Imported '.\count($tables).' table(s).</info>');
        } else {
            // Import tables referenced by shortcodes/blocks
            $tableIds = TablePressShortcodeProcessor::getTableIds(); // Preserve order for linking

            // Skip if no table IDs are found
            if ($tableIds === []) {
                return;
            }

            // Initialize array to store tables grouped by export ID
            $tablesByExportId = [];

            // Loop through all available tables to collect those that match our criteria
            foreach ($tables as $table) {
                // Read the table's export ID from its meta
                $exportId = XpathHelper::getStringValue(
                    $table,
                    self::EXPORT_ID_PATH
                );

                // Check if this table's export ID is in our target list
                if (\in_array(
                    $exportId,
                    $tableIds,
                    true
                )) {
                    // Add this table to the collection for this export ID
                    $tablesByExportId[$exportId][] = $table;
                }
            }

            // Initialize array to store tables that need to be processed
            $tablesToProcess = [];

            // ---
            // For each export ID, select the table with the most recent post_date
            // ---

            // Loop through tables grouped by export ID
            foreach ($tablesByExportId as $matchingTables) {
                // ---
                // Track the most recent table and its date
                // ---

                // Initialize variable to track the most recent table found
                $mostRecentTable = null;

                // Initialize variable to track the most recent date found
                $mostRecentDate = null;

                // Loop through all tables with this export ID to find the most recent
                foreach ($matchingTables as $table) {
                    // Extract the post date from the table item
                    $postDateStr = XpathHelper::getStringValue(
                        $table,
                        'wp:post_date'
                    );

                    // ---
                    // Skip if post date is empty
                    // ---

                    // Check if post date string is empty
                    if ($postDateStr === '') {
                        // Skip to next iteration if post date is empty
                        continue;
                    }

                    // Parse the post date string to a DateTime object
                    try {
                        $postDate = new DateTime($postDateStr);

                        // Check if this is the most recent date found so far; any date is
                        // later than none
                        if ($postDate > $mostRecentDate) {
                            // ---
                            // Update the most recent table and date
                            // ---

                            // Assign current table as the most recent table
                            $mostRecentTable = $table;

                            // Assign current date as the most recent date
                            $mostRecentDate = $postDate;
                        }
                    } catch (Exception) {
                        // Skip tables with invalid date format
                        continue;
                    }
                }

                // ---
                // If we found a table with a valid date, add it to processing queue
                // ---

                // Check if a table with valid date was found
                if ($mostRecentTable !== null) {
                    // Add the most recent table to processing queue
                    $tablesToProcess[] = $mostRecentTable;
                } else {
                    // ---
                    // If no table had a valid date, use the first one as fallback; an
                    // export ID is grouped only once a table is added to it
                    // ---
                    $tablesToProcess[] = $matchingTables[0];
                }
            }

            // Process each table individually
            foreach (ImportProgress::track($output, 'tablepress_table', $tablesToProcess) as $table) {
                // Extract the WordPress post ID from the table item
                $postId = XpathHelper::getStringValue(
                    $table,
                    'wp:post_id'
                );

                // Read the table's export ID from its meta
                $exportId = XpathHelper::getStringValue(
                    $table,
                    self::EXPORT_ID_PATH
                );

                // Create a new XML parser instance for this specific table to avoid state conflicts
                $tableXmlParser = new XmlParser;

                // ---
                // Skip a table the parser has no file for. Every table shares the
                // parser's path, so a missing one skips them all either way.
                // ---
                // @pest-mutate-ignore: ContinueToBreak
                if ($xmlParser->getFilePath() === null) {
                    continue;
                }

                // ---
                // Point the isolated parser at every export part. The table's metadata
                // mapping records the parser's path as the run's XML path, which the
                // deferred link pass reads later; it needs no parse of its own, since
                // the table import reads only the items set below.
                // ---
                $tableXmlParser->setFilePaths($xmlParser->getFilePaths());

                // The table is stamped with the export's site (#928), which the isolated parser cannot read
                // from the items alone
                $tableXmlParser->setBaseBlogUrl($xmlParser->getBaseBlogUrl());

                // Override the parser's items to only include this specific table
                $tableXmlParser->setItems([$table]);

                // Create the table entry using the isolated parser instance
                $creator->createEntries(
                    $site,
                    'tables',
                    $tableXmlParser,
                    $assetImporter,
                    $output,
                    new MetadataMapper,
                    $this->contentProcessor
                );

                // Generate an entry ID in the TablePressEntryCreator format, for the report.
                // Index the pair rather than destructuring it: a mutant that removes the
                // one list item becomes `[,] = ...`, which PHP refuses to compile (#577).
                $entryId = SlugGenerator::generateSlugAndId(
                    "{$site}_tablepress-{$exportId}",
                    $postId
                )[1];

                // Define the expected entry file path, on the tree this run writes to
                $entryPath = ContentRoot::collectionEntry(
                    'tables',
                    $site,
                    "{$site}_tablepress-{$exportId}"
                );

                // The file at the old slug ({site}_tablepress-{exportId}-{postId}) is
                // removed by TablePressEntryCreator::deleteOldSlugFile(), which takes
                // both IDs and so handles an export ID with a hyphen (#286, #577).
                $retryCount = 5;
                $retryDelay = 300000; // 300ms
                $fileExists = false;

                // Iterate a fixed range rather than a counter: a mutant that reverses
                // the counter's step (`$i--`) loops forever under `Sleep::fake()` (#577).
                foreach (\range(1, $retryCount) as $_) {
                    // ---
                    // Check if entry file exists with retry mechanism. A file found
                    // stays found, and the loop waits only after a miss.
                    // ---
                    // @pest-mutate-ignore: BreakToContinue
                    if (LaravelFileFacade::exists($entryPath)) {
                        $fileExists = true;
                        break;
                    }

                    Sleep::usleep($retryDelay);
                }

                if ($fileExists) {
                    // Report the outcome the run actually had
                    $output->writeln('  - <info>Table entry imported successfully.</info>');
                } else {
                    // Enhance log context with entry information
                    $logData = LogContextHelper::enhanceWithEntryContext(
                        [
                            'site' => $site,
                            'entryId' => $entryId,
                            'path' => $entryPath,
                        ]
                    );

                    // Log warning for entry file not found
                    Log::warning(
                        LogContextHelper::formatMessageWithEntry(
                            'EntryCreator::importTables: Entry file not found after retries',
                            $logData['page_url']
                        ),
                        $logData['context']
                    );

                    // ---
                    // Say so on the console too. The entry itself was saved through
                    // Statamic before this poll ran, so the import did not fail — what
                    // this reports is that the file is not at the canonical path, which
                    // is a naming discrepancy worth an operator's attention rather than
                    // a reason to stop.
                    // ---
                    $output->writeln(
                        '  - <comment>Table entry saved, but no file appeared at '
                        .$entryPath.' after '.$retryCount.' attempts.</comment>'
                    );

                    // Surface it in the end-of-run warning report, which is this
                    // importer's established channel for "finished, but not cleanly"
                    ImportWarningManager::addWarning(
                        'content',
                        'table_entry_file_missing',
                        [
                            'site' => $site,
                            'entry_id' => $entryId,
                            'path' => $entryPath,
                            'attempts' => $retryCount,
                            'reason' => 'The table entry was saved through Statamic, but no file '
                                .'appeared at the canonical path. The entry most likely landed under '
                                .'a different slug.',
                        ]
                    );
                }

                // Add delay to ensure filesystem writes are complete
                Sleep::usleep(300000); // 300ms delay

                // Clean up variables to free up memory
                unset($tableXmlParser);
            }
        }
    }
}
