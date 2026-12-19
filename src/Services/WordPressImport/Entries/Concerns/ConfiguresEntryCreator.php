<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns;

use Statamic\Stache\Stores\Store;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\DeferredProcessingCoordinator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\EntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\FormPluginCoordinator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\ReusableBlocks\ReusableBlockCoordinator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\SiteManager;

/**
 * Holds the collaborators and the overwrite behaviors an `EntryCreator` run is configured with (#902).
 *
 * The setters the import command calls before `createEntries()` and `importTables()`, and the properties they fill.
 * Used by {@see EntryCreator}, whose name and contract are unchanged.
 */
trait ConfiguresEntryCreator
{
    /**
     * Overwrite behavior for entry imports.
     *
     * @var string
     */
    protected $entryOverwriteBehavior = 'Overwrite matching files';

    /**
     * Overwrite behavior for table imports.
     *
     * @var string
     */
    protected $tableOverwriteBehavior = 'Overwrite matching files';

    /**
     * The overwrite behavior for taxonomy term imports.
     *
     * @var string
     */
    protected $taxonomyOverwriteBehavior = 'Overwrite matching terms';

    /**
     * The site the run targets, or null when it was not set (#891).
     */
    protected ?string $runSite = null;

    /**
     * XML parser instance.
     *
     * Null until set via setXmlParser().
     *
     * @var ?XmlParser
     */
    protected $xmlParser;

    /**
     * Asset importer instance.
     *
     * Null until set via setAssetImporter().
     *
     * @var ?AssetImporter
     */
    protected $assetImporter;

    /**
     * Form Plugin coordinator instance.
     *
     * @var FormPluginCoordinator
     */
    protected $formPluginCoordinator;

    /**
     * Reusable block coordinator instance.
     */
    protected ?ReusableBlockCoordinator $reusableBlockCoordinator = null;

    /**
     * Deferred processing coordinator instance.
     */
    protected ?DeferredProcessingCoordinator $deferredProcessingCoordinator = null;

    /**
     * Sets the overwrite behavior for entry imports.
     *
     * Configures how existing entries with matching IDs are handled: overwrite,
     * skip, or create additional entries.
     *
     * @param  string  $behavior  The behavior: 'Overwrite matching files', 'Skip matching files', or
     *                            'Create an additional file'
     */
    public function setEntryOverwriteBehavior(
        string $behavior
    ): void {
        $this->entryOverwriteBehavior = $behavior;
    }

    /**
     * Sets the overwrite behavior for table imports.
     *
     * Configures how existing table entries with matching IDs are handled:
     * overwrite, skip, or create additional entries.
     *
     * @param  string  $behavior  The behavior: 'Overwrite matching files', 'Skip matching files', or
     *                            'Create an additional file'
     */
    public function setTableOverwriteBehavior(
        string $behavior
    ): void {
        $this->tableOverwriteBehavior = $behavior;
    }

    /**
     * Sets the overwrite behavior for taxonomy term imports.
     *
     * Configures how existing taxonomy terms are handled: overwrite, skip, or
     * create additional terms.
     *
     * @param  string  $behavior  The behavior: 'Overwrite matching terms', 'Skip matching terms', or
     *                            'Create an additional term'
     */
    public function setTaxonomyOverwriteBehavior(
        string $behavior
    ): void {
        $this->taxonomyOverwriteBehavior = $behavior;
    }

    /**
     * Sets the site the run targets.
     *
     * A type whose entries belong to the default site is written there instead, so the site
     * `createEntries()` is given can differ from this one (#891).
     *
     * @param  ?string  $runSite  The site the run targets, or null when it is not known
     */
    public function setRunSite(
        ?string $runSite
    ): void {
        $this->runSite = $runSite;
    }

    /**
     * Sets the XML parser instance.
     *
     * Stores the XML parser for use in table imports.
     *
     * @param  XmlParser  $xmlParser  The XML parser instance
     */
    public function setXmlParser(
        XmlParser $xmlParser
    ): void {
        $this->xmlParser = $xmlParser;
    }

    /**
     * Sets the asset importer instance.
     *
     * Stores the asset importer for use in table imports.
     *
     * @param  AssetImporter  $assetImporter  The asset importer instance
     */
    public function setAssetImporter(
        AssetImporter $assetImporter
    ): void {
        $this->assetImporter = $assetImporter;
    }

    /**
     * Sets the Form Plugin coordinator instance.
     *
     * @param  FormPluginCoordinator  $formPluginCoordinator  The Form Plugin coordinator instance
     */
    public function setFormPluginCoordinator(
        FormPluginCoordinator $formPluginCoordinator
    ): void {
        $this->formPluginCoordinator = $formPluginCoordinator;
    }

    /**
     * Sets the Reusable Block coordinator instance.
     *
     * @param  ReusableBlockCoordinator  $reusableBlockCoordinator  The Reusable Block coordinator instance
     */
    public function setReusableBlockCoordinator(
        ReusableBlockCoordinator $reusableBlockCoordinator
    ): void {
        // Store reusable block coordinator instance
        $this->reusableBlockCoordinator = $reusableBlockCoordinator;
    }

    /**
     * Sets the deferred processing coordinator instance.
     *
     * @param  DeferredProcessingCoordinator  $deferredProcessingCoordinator  The deferred processing coordinator instance
     */
    public function setDeferredProcessingCoordinator(
        DeferredProcessingCoordinator $deferredProcessingCoordinator
    ): void {
        // Store deferred processing coordinator instance
        $this->deferredProcessingCoordinator = $deferredProcessingCoordinator;
    }

    /**
     * Sets the site manager instance.
     *
     * @param  SiteManager  $siteManager  The site manager
     */
    public function setSiteManager(
        SiteManager $siteManager
    ): void {
        $this->siteManager = $siteManager;
    }
}
