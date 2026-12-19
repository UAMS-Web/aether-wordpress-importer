<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns;

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\FailedAssetCollector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\KbEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\EntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\GlobalCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\FindADocLocationsParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\FindADocProvidersParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\LogoListParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Taxonomies\Validators\LogosItemCategoriesValidator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\PeopleShortcodeProcessor;

use function Laravel\Prompts\select;

/**
 * Writes one content type to its destination, and resets what a pass leaves behind.
 *
 * Each method is a step of `ImportWordPress::importParts()` moved here whole.
 */
trait ImportsContentTypeDestinations
{
    /**
     * Ask how existing entries, assets and tables are handled for a collection destination.
     *
     * @param  string  $contentType  The content type this pass selected
     * @param  string  $destinationHandle  The collection the type is written to
     * @param  bool  $assetsEnabled  Whether the run uploads images or files
     */
    private function promptForCollectionOverwrites(string $contentType, string $destinationHandle, bool $assetsEnabled): void
    {
        // ---
        // Prompt for entry overwrite behavior
        // ---

        // Define options for entry overwrite behavior
        $entryOptions = [
            'Overwrite matching files',
            'Skip matching files',
            'Create an additional file',
        ];

        // Prompt user to select entry overwrite behavior
        $entryOverwriteChoice = $this->isPromptsSupported() && $this->input->isInteractive()
            ? select(
                label: "How should existing entries in the '{$destinationHandle}' collection with matching IDs be handled?",
                options: $entryOptions,
                default: $entryOptions[0]
            )
            : $this->choice(
                "How should existing entries in the '{$destinationHandle}' collection with matching IDs be handled?",
                $entryOptions,
                0
            );

        // Set entry overwrite behavior on EntryCreator. Both prompts answer one of the options,
        // a string, so the assertion only types it.
        // @pest-mutate-ignore: RemoveFunctionCall
        \assert(is_string($entryOverwriteChoice));
        $this->entryCreator->setEntryOverwriteBehavior($entryOverwriteChoice);

        // Set the taxonomy overwrite behavior, asked once per run, for the entry creator
        $this->entryCreator->setTaxonomyOverwriteBehavior($this->taxonomyOverwriteChoice());

        // ---
        // Prompt for asset overwrite behavior
        // ---

        // Check if asset uploads are enabled
        if ($assetsEnabled) {
            // Define options for asset overwrite behavior
            $assetOptions = [
                'Overwrite matching files',
                'Skip matching files',
                'Create an additional file',
            ];

            // Prompt user to select asset overwrite behavior
            $assetOverwriteChoice = $this->isPromptsSupported() && $this->input->isInteractive()
                ? select(
                    label: 'How should existing assets in the relevant container be handled?',
                    options: $assetOptions,
                    default: $assetOptions[0]
                )
                : $this->choice(
                    'How should existing assets in the relevant container be handled?',
                    $assetOptions,
                    0
                );

            // Set asset overwrite behavior on AssetImporter. Both prompts answer one of the options,
            // a string, so the assertion only types it.
            // @pest-mutate-ignore: RemoveFunctionCall
            \assert(is_string($assetOverwriteChoice));
            $this->assetImporter->setAssetOverwriteBehavior($assetOverwriteChoice);
        } else { // Otherwise
            // Inform user that asset uploads are disabled
            $this->info('Asset uploads disabled (images and files off); skipping overwrite prompt.');

            // Set default asset overwrite behavior to skip
            $this->assetImporter->setAssetOverwriteBehavior('Skip matching files');
        }

        // ---
        // Prompt for table overwrite behavior if TablePress content is detected
        // ---

        // Check if TablePress content is present in this content type
        if ($this->hasTablePressContent($contentType)) {
            // Define options for table overwrite behavior
            $tableOptions = [
                'Overwrite matching files',
                'Skip matching files',
                'Create an additional file',
            ];

            // Prompt user to select table overwrite behavior
            $tableOverwriteChoice = $this->isPromptsSupported() && $this->input->isInteractive()
                ? select(
                    label: 'How should existing table entries with matching IDs be handled?',
                    options: $tableOptions,
                    default: $tableOptions[0]
                )
                : $this->choice(
                    "How should existing entries in the 'tables' collection with matching IDs be handled?",
                    $tableOptions,
                    0
                );

            // Set table overwrite behavior on EntryCreator. Both prompts answer one of the options,
            // a string, so the assertion only types it.
            // @pest-mutate-ignore: RemoveFunctionCall
            \assert(is_string($tableOverwriteChoice));
            $this->entryCreator->setTableOverwriteBehavior($tableOverwriteChoice);
        }
    }

    /**
     * Create the entries of a collection destination and the structures that depend on them.
     *
     * @param  string  $site  The site the type is written to
     * @param  string  $contentType  The content type this pass selected
     * @param  string  $destinationHandle  The collection the type is written to
     * @param  string  $baseBlogUrl  The WordPress site's base URL
     * @param  array<int|string, mixed>|null  $minervaKbSettings  The MinervaKB settings, when the export carries `kb`
     */
    private function importCollectionContent(string $site, string $contentType, string $destinationHandle, string $baseBlogUrl, ?array $minervaKbSettings): void
    {
        // ---
        // Set dependencies and create entries
        // ---

        // Set XML parser on EntryCreator
        $this->entryCreator->setXmlParser($this->xmlParser);

        // Set asset importer on EntryCreator
        $this->entryCreator->setAssetImporter($this->assetImporter);

        // Check if content type is not knowledge base
        if ($contentType !== 'kb') {
            // Create entries for this content type
            $this->entryCreator->createEntries(
                $site,
                $contentType,
                $destinationHandle,
                $this->xmlParser,
                $this->assetImporter,
                $this->output,
                $baseBlogUrl,
                $minervaKbSettings
            );

            // The next pass replaces the page data, so keep the page pass's entries
            // for the news page designation (#683). Only a full import reaches this, and
            // only the host-app suite runs one; DepartmentHubPageCommandTest tests the map.
            // @pest-mutate-ignore: IfNegated, IdenticalToNotIdentical, RemoveMethodCall
            if ($contentType === 'page') {
                $this->rememberImportedPageEntries($this->entryCreator->getPageData());
            }
        }

        // ---
        // Validate taxonomy terms after entry creation
        // ---

        // Check if content type is page
        if ($contentType === 'page') {
            // Check if logo-list ACF blocks are present
            if (
                $this->hasAcfBlockType(
                    $contentType,
                    'logo-list'
                )
            ) {
                // ---
                // Validate logos_item_categories terms
                // ---

                // Create validator instance for logos item categories
                $categoriesValidator = new LogosItemCategoriesValidator;

                // Validate logos item categories terms
                $categoriesValidator->validateTerms(
                    LogoListParser::getTermsUsed()['logos_item_categories'] ?? [],
                    $destinationHandle,
                    $site,
                    $this->output
                );

                // ---
                // Labels are not validated: `logos_item_labels` is a
                // site-scoped collection whose entries the term pass
                // creates, and the block records only resolved entry
                // ids (wordpress-importer-archive#1220).
                // ---
            }

            // Note: Region and LocationType validators not yet implemented
            // These will need to be created as specific validators in the future

            // Check if fad-providers or fad-locations ACF blocks are present
            if (
                $this->hasAcfBlockType(
                    $contentType,
                    'fad-providers'
                )
                || $this->hasAcfBlockType(
                    $contentType,
                    'fad-locations'
                )
            ) {
                // Warn user that Region taxonomy validation is not yet implemented
                $this->output->writeln('<comment>Warning: Region taxonomy validation not yet implemented with new validator system.</comment>');
            }

            // Check if fad-locations ACF blocks are present
            if (
                $this->hasAcfBlockType(
                    $contentType,
                    'fad-locations'
                )
            ) {
                // Warn user that LocationType taxonomy validation is not yet implemented
                $this->output->writeln('<comment>Warning: LocationType taxonomy validation not yet implemented with new validator system.</comment>');
            }
        } elseif ($contentType === 'post') { // Posts reference no taxonomy terms left to validate
            // ---
            // Post CATEGORIES are not validated here. `post_categories`
            // stopped being a taxonomy in `UAMS-Web/uams-statamic-archive#1433`
            // and is now a structured collection, so the validator that
            // ran here scanned an absent `content/taxonomies/post_categories`,
            // judged every category missing, and tried to create terms in
            // a taxonomy that does not exist (wordpress-importer-archive#422). The entries the field
            // references are created by the term pass instead.
            // ---

            // ---
            // Post TAGS are not validated either, for the same reason:
            // `UAMS-Web/uams-statamic-archive#2532` made `post_tags` a
            // site-scoped structured collection, and the term pass
            // creates the entries a post references (wordpress-importer-archive#1220).
            // ---
        } elseif ($contentType === 'kb') { // Process knowledge base content with specialized KbEntryCreator
            // Set taxonomy overwrite behavior for KbEntryCreator
            $this->kbEntryCreator->setTaxonomyOverwriteBehavior($this->taxonomyOverwriteChoice());

            // Process KbEntry content
            $this->kbEntryCreator->process(
                $this->xmlParser,
                $this->assetImporter,
                $this->output,
                $baseBlogUrl,
                $site,
                $this->entryCreator->getSiteManager(),
                $this->collectionStructureManager,
                $minervaKbSettings
            );
        }

        // ---
        // Only build tree for non-KbEntry content types
        // ---

        // Check if content type is not knowledge base
        if ($contentType !== 'kb') {
            // Build and save collection tree structure
            $this->treeBuilder->buildAndSaveTree(
                $site,
                $contentType,
                $destinationHandle,
                $this->entryCreator->getPageData(),
                $this->output,
                $baseBlogUrl
            );
        }
    }

    /**
     * Create the globals of a global-set destination.
     *
     * @param  string  $site  The site the type is written to
     * @param  string  $contentType  The content type this pass selected
     * @param  string  $destinationHandle  The global set the type is written to
     */
    private function importGlobalContent(string $site, string $contentType, string $destinationHandle): void
    {
        // ---
        // Prompt for redirect overwrite behavior
        // ---

        // Check if content type is redirect rule
        if ($contentType === 'redirect_rule') {
            // Define options for redirect overwrite behavior
            $redirectOptions = [
                'Overwrite matching sets',
                'Skip matching sets',
                'Create an additional set',
            ];

            // Prompt user to select redirect overwrite behavior
            $redirectOverwriteChoice = $this->isPromptsSupported() && $this->input->isInteractive()
                ? select(
                    label: 'How should existing redirect sets with matching source URLs be handled?',
                    options: $redirectOptions,
                    default: $redirectOptions[0]
                )
                : $this->choice(
                    'How should existing redirect sets with matching source URLs be handled?',
                    $redirectOptions,
                    0
                );

            // Set redirect overwrite behavior on GlobalCreator. Both prompts answer one of the options,
            // a string, so the assertion only types it.
            // @pest-mutate-ignore: RemoveFunctionCall
            \assert(is_string($redirectOverwriteChoice));
            $this->globalCreator->setGlobalOverwriteBehavior($redirectOverwriteChoice);
        }

        // Create global sets for this content type
        $this->globalCreator->createGlobals(
            $site,
            $contentType,
            $destinationHandle,
            $this->xmlParser,
            $this->assetImporter,
            $this->output
        );
    }

    /**
     * Forget what the pass for one content type recorded, and report the assets it failed to fetch.
     */
    private function finishContentTypePass(): void
    {
        // ---
        // Reset term usage for next cycle
        // ---

        // Reset terms used by PeopleShortcodeProcessor
        PeopleShortcodeProcessor::resetTermsUsed();

        // Reset terms used by LogoListParser
        LogoListParser::resetTermsUsed();

        // Reset terms used by FindADocProvidersParser
        FindADocProvidersParser::resetTermsUsed();

        // Reset terms used by FindADocLocationsParser
        FindADocLocationsParser::resetTermsUsed();

        // Clear any deferred taxonomy terms queued during this cycle. The flush
        // before validation already drains the queue per site; this guards
        // against leakage across content-type cycles and test runs.
        BaseEntryCreator::clearDeferredTermQueue();

        // ---
        // Display failed asset downloads for this content type
        // ---

        // Check if there were any failed asset downloads
        if (FailedAssetCollector::hasFailedDownloads()) {
            // Add blank line for readability
            $this->line('');

            // Display formatted list of failed asset URLs
            $this->warn(FailedAssetCollector::formatFailedUrlsForDisplay());

            // Add blank line for readability
            $this->line('');
        }

        // Clear failed assets for next cycle
        FailedAssetCollector::clearFailedUrls();
    }
}
