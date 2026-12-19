<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries;

use Statamic\Facades\Collection;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns\ConfiguresEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns\CreatesEntries;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns\ExposesImportState;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns\ImportsTables;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns\TracksBlockPages;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\PageEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\TablePressEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Structures\TreeBuilder;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\CollectionStructureManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\SiteManager;

/**
 * Coordinates the creation of Statamic entries from WordPress content.
 *
 * Orchestrates the import process by delegating type-specific entry creation to
 * dedicated creator classes (e.g., PageEntryCreator, TablePressEntryCreator),
 * ensuring adherence to the Single Responsibility Principle (SRP) and
 * scalability. Manages dependencies, Classic block detection, and post-processing
 * tasks like taxonomy validation and reporting unaddressed nodes. Handles table
 * imports for shortcode/block references or direct 'tablepress_table' content.
 * Enables collections (e.g., 'tables', 'people') and taxonomies
 * (e.g., 'people_groups') for the site when specific content types
 * (e.g., TablePress, show-people shortcodes) are detected, using type-specific
 * configuration.
 */
class EntryCreator
{
    use ConfiguresEntryCreator;
    use CreatesEntries;
    use ExposesImportState;
    use ImportsTables;
    use TracksBlockPages;

    /**
     * Constructs the EntryCreator with dependencies.
     *
     * Initializes services for metadata mapping, content processing, site
     * configuration, taxonomy validation, and tree building.
     *
     * @param  MetadataMapper  $metadataMapper  Maps metadata to Statamic fields
     * @param  ContentProcessor  $contentProcessor  Processes content into field arrays
     * @param  SiteManager  $siteManager  Manages site configurations
     * @param  CollectionStructureManager  $collectionStructureManager  Manages collection structures
     * @param  TreeBuilder  $treeBuilder  Builds collection trees
     */
    public function __construct(protected MetadataMapper $metadataMapper, protected ContentProcessor $contentProcessor, protected SiteManager $siteManager, protected CollectionStructureManager $collectionStructureManager, protected TreeBuilder $treeBuilder) {}

}
