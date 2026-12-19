<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns;

use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Statamic\Facades\Collection;
use Statamic\Facades\Stache as StacheFacade;
use Statamic\Stache\Stores\Store;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\AudioSeries\AudioSeriesManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\FindADocSiteGuard;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\DeferredProcessingCoordinator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\AdvertEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ClinicalResourceEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ConditionEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ExpertiseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\LocationEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\LogoListItemEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\PageEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\PeopleEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\PostEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ProviderEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ReusableBlockEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\TablePressEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\TreatmentEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\EntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\ReusableBlocks\ReusableBlockCoordinator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\DefaultSiteCollections;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LogContextHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\TablePressShortcodeProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\StacheRebuildGuard;

/**
 * Creates the entries of each content type through its dedicated creator (#902).
 *
 * The entry creation loop, the creator selection, and the collection and structure enabling a content type needs.
 * Used by {@see EntryCreator}, whose name and contract are unchanged.
 */
trait CreatesEntries
{
    /**
     * Creates entries for a specific WordPress content type.
     *
     * Delegates entry creation to the appropriate creator class based on content
     * type, applying the configured overwrite behavior and collecting page data
     * for tree building. Processes content to generate Bard or page_builder sets,
     * imports referenced tables, and links table entries to table sets to ensure
     * accurate table_entry IDs. Enables collections (e.g., 'tables') and
     * taxonomies (e.g., 'people_groups') for the site based on detected content
     * type ('tablepress' or 'show-people'). Manages taxonomy validation and tree
     * building for structured collections. Warms the Stache cache after entry
     * creation and re-warms if entries are not found during table linking to
     * handle indexing delays. Verifies entry file existence using the correct
     * slug, checks for TablePress shortcodes using processor data, and retries
     * queries to handle filesystem and indexing delays.
     *
     * @param  string  $site  The site handle
     * @param  string  $contentType  The WordPress content type (e.g., 'page', 'post')
     * @param  string  $collectionHandle  The Statamic collection handle (e.g., 'pages')
     * @param  XmlParser  $xmlParser  The XML parser instance
     * @param  AssetImporter  $assetImporter  The asset importer instance
     * @param  OutputInterface  $output  Console output interface
     * @param  ?string  $baseBlogUrl  The base blog URL from XML (optional)
     * @param  array<int|string, mixed>|null  $minervaKbSettings  Optional MinervaKB settings from JSON file
     */
    public function createEntries(
        string $site,
        string $contentType,
        string $collectionHandle,
        XmlParser $xmlParser,
        AssetImporter $assetImporter,
        OutputInterface $output,
        ?string $baseBlogUrl = null,
        ?array $minervaKbSettings = null
    ): void {
        // Set dependencies for table imports
        $this->setXmlParser($xmlParser);
        $this->setAssetImporter($assetImporter);

        // ---
        // Clear tracked wp_block post IDs at the start of processing
        // ---

        // Check if reusable block coordinator is available
        if ($this->reusableBlockCoordinator instanceof ReusableBlockCoordinator) {
            // Set XML parser on coordinator
            $this->reusableBlockCoordinator->setXmlParser($xmlParser);

            // Set asset importer on coordinator
            $this->reusableBlockCoordinator->setAssetImporter($assetImporter);

            // Handle existing blocks as the run handles its other entries
            $this->reusableBlockCoordinator->setEntryOverwriteBehavior($this->entryOverwriteBehavior);

            // Clear tracked wp_block post IDs
            $this->reusableBlockCoordinator->clearWpBlockPostIds();
        }

        // Import no Find-a-Doc post from a subsite, reporting each one (wordpress-importer#813)
        if (FindADocSiteGuard::skips($contentType, $site, $xmlParser, $output)) {
            $this->pageData = [];

            return;
        }

        // Enable collection and initialize structure based on content type
        $this->enableCollectionAndStructureForContentType(
            $site,
            $output,
            $contentType,
            $collectionHandle
        );

        // Get the appropriate creator (getCreator() throws for unsupported types)
        $creator = $this->getCreator($contentType);

        // Configure entry overwrite behavior for the creator
        $creator->setEntryOverwriteBehavior($this->entryOverwriteBehavior);

        // Configure taxonomy overwrite behavior for the creator
        $creator->setTaxonomyOverwriteBehavior($this->taxonomyOverwriteBehavior);

        // Tell the creator the site the run targets, which can differ from the one written to (#891)
        $creator->setRunSite($this->runSite);

        // Create entries and collect page data
        // Pass MinervaKB settings to PageEntryCreator for kb_page blueprint detection
        $this->pageData = $creator->createEntries(
            $site,
            $collectionHandle,
            $xmlParser,
            $assetImporter,
            $output,
            $this->metadataMapper,
            $this->contentProcessor,
            $minervaKbSettings
        );

        // Warm the Stache cache for the collection to ensure entries are indexed
        $store = StacheFacade::store('entries');
        if ($store instanceof Store) {
            // Rebuild the store, skipping the rebuild if a cache write is refused twice (#325)
            StacheRebuildGuard::run(
                "after creating the '{$collectionHandle}' entries",
                'entries',
                static function () use ($store): void {
                    $store->clear();
                    $store->warm();
                },
                $store
            );
            $collection = Collection::findByHandle($collectionHandle);
            if ($collection === null) {
                // Enhance log context with entry information
                $logData = LogContextHelper::enhanceWithEntryContext(
                    [
                        'site' => $site,
                        'collection_handle' => $collectionHandle,
                    ]
                );

                // Log warning for missing collection
                Log::warning(
                    LogContextHelper::formatMessageWithEntry(
                        "EntryCreator::createEntries: Could not find '$collectionHandle' collection for cache warming",
                        $logData['page_url']
                    ),
                    $logData['context']
                );
            }

            // Add delay to ensure filesystem writes and indexing are complete
            Sleep::usleep(1500000); // 1500ms delay
        } else {
            // Enhance log context with entry information
            $logData = LogContextHelper::enhanceWithEntryContext(
                [
                    'site' => $site,
                ]
            );

            // Log warning for Stache store access failure
            Log::warning(
                LogContextHelper::formatMessageWithEntry(
                    'EntryCreator::createEntries: Could not access Stache store for cache warming',
                    $logData['page_url']
                ),
                $logData['context']
            );
        }

        // ---
        // Build and save tree for structured collections immediately after entries are created
        // and cache is warmed, before other operations that might query entries. This ensures
        // the tree is complete and saved before validateTree() is called during queries,
        // preventing stub entries from being created for entries that exist but aren't in the tree.
        //
        // IMPORTANT: buildAndSaveTree() must be called BEFORE any Collection::findByHandle()
        // calls, as accessing the collection triggers tree validation which creates stub entries
        // for entries that exist in the filesystem but aren't in the tree yet.
        // ---
        $this->treeBuilder->buildAndSaveTree(
            $site,
            $contentType,
            $collectionHandle,
            $this->pageData,
            $output,
            $baseBlogUrl
        );

        // ---
        // The parser term registry is deliberately NOT reset here. `ImportWordPress`
        // reads it immediately after this method returns, to hand the recorded terms
        // to `LogosItemCategoriesValidator` — so a reset at this point emptied the
        // registry before its only consumer ran, and the validator received `[]` on
        // every import (wordpress-importer-archive#529). Labels no longer pass through it (wordpress-importer-archive#1220). The import cycle owns
        // that lifecycle and already resets all four parsers at the end of its
        // content-type loop, which is after the read.
        // ---

        // Enable collections/taxonomies for pages with show-people shortcodes
        if (
            $contentType === 'page'
            && $creator->hasShowPeople()
        ) {
            $this->enableCollectionAndStructureForContentType(
                $site,
                $output,
                'people',
                'people'
            );
        }

        // Create any taxonomy terms queued on-demand during content processing
        // (people/team and logo shortcodes, etc.) in one batched pass per taxonomy
        // before validation runs. Queuing + batching here avoids the cold Stache
        // index rebuild that per-term inline creation triggered (~7–9s per term
        // when the taxonomy is attached to a collection). Runs before
        // validateTaxonomies so validators see the freshly created terms.
        $creator->flushDeferredTaxonomyTerms(
            $site,
            $output
        );

        // Validate taxonomies specific to this content type
        $creator->validateTaxonomies(
            $collectionHandle,
            $site,
            $output
        );

        // Call importTables for non-tablepress_table content after content processing
        if ($contentType !== 'tablepress_table') {
            // Cache table IDs before import
            $cachedTableIds = TablePressShortcodeProcessor::getTableIds();
            $this->importTables(
                $site,
                $output,
                $contentType
            );

            // Enable 'tables' collection if TablePress content is detected
            if ($cachedTableIds !== []) {
                // Enable the tables collection for the site
                $this->siteManager->enableCollectionForSite(
                    $site,
                    'tables',
                    $output
                );

                // Initialize structure for the tables collection
                $this->collectionStructureManager->initializeStructureForSite(
                    'tables',
                    $site,
                    $output
                );
            }

            // ---
            // Process reusable block imports if coordinator is available
            // ---

            // Check if reusable block coordinator is available
            if ($this->reusableBlockCoordinator instanceof ReusableBlockCoordinator) {
                // Process reusable block imports for the site
                $this->reusableBlockCoordinator->processReusableBlockImports(
                    $site,
                    $output
                );
            }

            // ---
            // Process deferred operations for this content type
            // ---

            // Check if deferred processing coordinator is available
            if ($this->deferredProcessingCoordinator instanceof DeferredProcessingCoordinator) {
                // ---
                // Set dependencies on deferred processing coordinator
                // ---

                // Set content processor on deferred processing coordinator
                $this->deferredProcessingCoordinator->setContentProcessor(
                    $this->contentProcessor
                );

                // Set form plugin coordinator on deferred processing coordinator
                $this->deferredProcessingCoordinator->setFormPluginCoordinator(
                    $this->formPluginCoordinator
                );

                // Set XML parser on deferred processing coordinator
                $this->deferredProcessingCoordinator->setXmlParser(
                    $xmlParser
                );

                // Set asset importer on deferred processing coordinator
                $this->deferredProcessingCoordinator->setAssetImporter(
                    $assetImporter
                );

                // Set page data mapping on deferred processing coordinator
                $this->deferredProcessingCoordinator->setPageData(
                    $this->pageData
                );

                // Process deferred operations (wp_block references, forms, table linking)
                $this->deferredProcessingCoordinator->processPerContentType(
                    $site,
                    $collectionHandle,
                    $output
                );
            }
        }

        // Report unaddressed XML keys
        if ($this->metadataMapper->getUnaddressedKeys() !== []) {
            $output->writeln('<comment>Unaddressed XML keys found:</comment>');
            $unaddressedKeys = array_filter(
                $this->metadataMapper->getUnaddressedKeys(),
                is_string(...)
            );
            foreach (array_unique($unaddressedKeys) as $key) {
                $output->writeln("- $key");
            }
        }

        // Report unaddressed nodes
        $unaddressedNodes = $this->contentProcessor->getUnaddressedNodes();
        if ($unaddressedNodes !== []) {
            $collection = Collection::findByHandle($collectionHandle);
            $collectionTitle = $collection?->title();
            $collectionName = is_string($collectionTitle) && $collectionTitle !== ''
                ? $collectionTitle
                : $collectionHandle;
            $output->writeln('<comment>Unaddressed nodes found in <content:encoded>:</comment>');
            foreach ($unaddressedNodes as $nodeType => $pages) {
                $uniquePages = [];
                foreach ($pages as $page) {
                    $key = $page['id'];
                    $uniquePages[$key] ??= $page;
                }

                $output->writeln("- $nodeType");
                foreach ($uniquePages as $page) {
                    $slug = $page['slug'] ?? basename($page['link']);
                    $output->writeln("    - $collectionName entry '$slug'");
                    if (
                        isset($page['original'])
                        && str_starts_with($nodeType, 'shortcode:')
                    ) {
                        $output->writeln("        - {$page['original']}");
                    }
                }
            }
        }
    }

    /**
     * Gets the appropriate entry creator instance for the content type.
     *
     * Instantiates the creator class based on the content type, ensuring type-
     * specific logic is encapsulated.
     *
     * @param  string  $contentType  The WordPress content type
     * @return BaseEntryCreator The creator instance
     *
     * @throws Exception If the content type is unsupported
     */
    protected function getCreator(
        string $contentType
    ): BaseEntryCreator {
        // Route content type to appropriate entry creator
        switch ($contentType) {
            // Handle WordPress page content type
            case 'page':
                // Return page entry creator with reference to this entry creator
                return new PageEntryCreator($this);

                // Handle WordPress post content type
            case 'post':
                // Return post entry creator
                return new PostEntryCreator;

                // Handle WordPress uamspeople content type
            case 'uamspeople':
                // Return people entry creator configured for uamspeople post type
                return new PeopleEntryCreator('uamspeople');

                // Handle WordPress tshowcase content type
            case 'tshowcase':
                // Return people entry creator configured for tshowcase post type
                return new PeopleEntryCreator('tshowcase');

                // Handle WordPress tablepress_table content type
            case 'tablepress_table':
                // Return table press entry creator
                return new TablePressEntryCreator;

                // Handle WordPress logo-list-item content type
            case 'logo-list-item':
                // Return logo list item entry creator with required dependencies
                return new LogoListItemEntryCreator(
                    $this->siteManager,
                    $this->collectionStructureManager
                );

                // Handle Find-a-Doc locations, into the `clinical_locations` structure (wordpress-importer#7)
            case 'location':
                // Return the location entry creator
                return new LocationEntryCreator;

                // Handle Find-a-Doc clinical resources, into the `clinical_resources` collection (wordpress-importer#5)
            case 'clinical-resource':
                // Return the clinical resource entry creator
                return new ClinicalResourceEntryCreator;

                // Handle Find-a-Doc conditions, into the `clinical_conditions` collection (wordpress-importer#3)
            case 'condition':
                // Return the condition entry creator
                return new ConditionEntryCreator;

                // Handle Find-a-Doc providers, into the `people` collection (wordpress-importer#8)
            case 'provider':
                // Return the provider entry creator
                return new ProviderEntryCreator;
                // Handle Find-a-Doc treatments, into the `clinical_services` collection (wordpress-importer#4)
            case 'treatment':
                // Return the treatment entry creator
                return new TreatmentEntryCreator;

                // Handle Find-a-Doc areas of expertise, into the `clinical_expertise` structure (wordpress-importer#6)
            case 'expertise':
                // Return the area of expertise entry creator
                return new ExpertiseEntryCreator;

                // Handle WordPress Adverts listings
            case 'advert':
                // Return the classifieds entry creator
                return new AdvertEntryCreator;

                // Handle WordPress wp_block content type
            case 'wp_block':
                // Return reusable block entry creator
                return new ReusableBlockEntryCreator;

                // Handle WordPress kb content type
            case 'kb':
                // Throw exception as kb entries should be created directly
                throw new Exception("KbEntryCreator should be used directly for 'kb' content type, not through EntryCreator::getCreator()");
                // Handle unsupported content types
            default:
                // Throw exception for unsupported content type
                throw new Exception("Unsupported content type: {$contentType}");
        }
    }

    /**
     * Enable collection and initialize structure based on content type.
     *
     * Handles content-type specific logic for enabling collections and taxonomies,
     * including structure initialization. Replaces the functionality previously
     * provided by SiteConfigurator.
     *
     * @param  string  $site  The site handle
     * @param  OutputInterface  $output  Console output interface for logging
     * @param  string  $contentType  The content type (e.g., 'tables', 'people', 'pages')
     * @param  string  $collectionHandle  The collection handle
     */
    private function enableCollectionAndStructureForContentType(
        string $site,
        OutputInterface $output,
        string $contentType,
        string $collectionHandle
    ): void {
        // Check if we're processing tables content type
        if ($contentType === 'tables') {
            // Enable the tables collection for the specified site
            $this->siteManager->enableCollectionForSite(
                $site,
                'tables',
                $output
            );

            // Initialize the structure for the tables collection
            $this->collectionStructureManager->initializeStructureForSite(
                'tables',
                $site,
                $output
            );
        } elseif ($contentType === 'people') { // Check if we're processing people content type
            // People entries belong to the default site whatever site the run targets, so
            // the collection is enabled, and its structure prepared, there (#887)
            $peopleSite = DefaultSiteCollections::for('people', $site);

            // Enable the people collection for the default site
            $this->siteManager->enableCollectionForSite(
                $peopleSite,
                'people',
                $output
            );

            // Initialize the structure for the people collection
            $this->collectionStructureManager->initializeStructureForSite(
                'people',
                $peopleSite,
                $output
            );

            // Enable the people_groups taxonomy for the specified site
            $this->siteManager->enableTaxonomyForSite(
                $site,
                'people_groups',
                $output
            );
        } elseif (AudioSeriesManager::isAudioSeriesTaxonomy($contentType)) { // Check if we're processing an audio series taxonomy
            // Delegate audio series taxonomy enabling to AudioSeriesManager
            AudioSeriesManager::enableAudioSeriesTaxonomy(
                $contentType,
                $site,
                $output,
                $this->siteManager
            );
        } else { // Handle all other content types (pages, posts, etc.)
            // Enable the specified collection for the site
            $this->siteManager->enableCollectionForSite(
                $site,
                $collectionHandle,
                $output
            );

            // Initialize the structure for the specified collection
            $this->collectionStructureManager->initializeStructureForSite(
                $collectionHandle,
                $site,
                $output
            );
        }
    }
}
