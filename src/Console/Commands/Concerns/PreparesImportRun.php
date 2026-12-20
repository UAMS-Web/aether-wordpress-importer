<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns;

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetDownloader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\FailedAssetCollector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\UnresolvedFindADocLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People\WorkdayIds;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Taxonomies\BaseTaxonomyValidator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\DroppedAnchorTracker;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EmbeddedFormOrigins;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportFailures;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\SiteResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\UnresolvedReferenceMarkers;

/**
 * The steps of `ImportWordPress::importParts()` that ready a run before its content types are chosen.
 *
 * Each method is a step moved here whole, so the command keeps its contract.
 */
trait PreparesImportRun
{
    /**
     * Measure the application directory's filesize before the import, when enabled.
     */
    private function measureInitialFilesize(): void
    {
        // ---
        // Measure initial filesize of the entire application directory (when enabled)
        // ---

        // An if reads the setting as a boolean, so the cast only types it
        // @pest-mutate-ignore: RemoveBooleanCast
        if (
            (bool) config(
                'wordpress-import.measure_filesize',
                true
            )
        ) {
            // Display informational message to user about filesize measurement
            $this->info('Measuring initial filesize of the codebase...');

            // Get the absolute path to the application root directory for filesize calculation
            $applicationDirectory = base_path();

            // Calculate and store the initial filesize of the application directory
            $this->initialFilesize = $this->calculateDirectoryFilesize($applicationDirectory);

            // Format the initial filesize for display in multiple units
            $initialFormatted = $this->formatFilesize($this->initialFilesize);

            // Display the initial filesize to the user in megabytes
            $this->info("Initial application directory filesize: {$initialFormatted['mb']} MB");

            // Clean up variables to free up memory
            unset(
                $initialFormatted,
                $applicationDirectory
            );
        }
    }

    /**
     * Forget what a previous run in this process recorded.
     *
     * @param  bool  $warningsStarted  Whether the run already cleared its warnings before reading its parts
     */
    private function forgetPreviousRunState(bool $warningsStarted): void
    {
        // Clear all import warnings at the start of import, unless the run already did so
        // before materializing its parts, whose warnings must reach the summary
        if (! $warningsStarted) {
            ImportWarningManager::clearWarnings();
        }

        // Start the run's failed-item list empty (#909)
        ImportFailures::clear();

        // Forget the ids and fragment links a previous run recorded (#502)
        DroppedAnchorTracker::clear();

        // Forget the Embedded Form origins a previous run recorded (#732)
        EmbeddedFormOrigins::clear();

        // ---
        // Forget the Workday ids a previous run held, so this one reads them afresh (#78).
        // A run is one process outside the host-app suite, so only a second run in the same
        // process could observe a missing clear, and the standalone suite never runs one.
        // ---
        // @pest-mutate-ignore: RemoveMethodCall
        WorkdayIds::clear();

        // Clear failed asset URLs from any previous import sessions
        FailedAssetCollector::clearFailedUrls();

        // Forget the Find-a-Doc posts and unresolved links a previous run held (#816).
        // Only the host app's command test runs importParts(); the reset itself is
        // covered by UnresolvedFindADocLinksTest's "forgets the posts read when cleared"
        // @pest-mutate-ignore: RemoveMethodCall
        UnresolvedFindADocLinks::clear();

        // Forget the block references a previous run held (#998). Only the host app's command
        // test runs importParts()
        // @pest-mutate-ignore: RemoveMethodCall
        UnresolvedReferenceMarkers::clear();

        // Forget the assets a previous run wrote, so this run replaces their details (#820).
        // Only the host app's command test runs importParts()
        // @pest-mutate-ignore: RemoveMethodCall
        AssetDownloader::forgetWrittenAssets();

        // Clear processed terms cache for a fresh import session
        BaseTaxonomyValidator::clearCaches();

        // Clear taxonomy term caches for a fresh import session
        BaseEntryCreator::clearTaxonomyCaches();
    }

    /**
     * Check the memory the parts need, then parse them.
     *
     * @param  list<string>  $parts  The WXR parts to read
     * @return bool Whether the parts were read; false when one could not be
     */
    private function readParts(array $parts): bool
    {
        // Check memory requirements across every part and prompt user if needed. The check
        // is the first step to read the parts, so a part the reader cannot open or parse
        // fails here, as the reader's warning raised as an `ErrorException`, and is reported
        // the way the parse below reports it (#289). Only that exception is caught, so an
        // aborted prompt still ends the run as it did.
        try {
            $this->checkMemoryRequirements($parts);
        } catch (\ErrorException $errorException) {
            // Show error for the part the reader could not read
            $this->error("Failed to parse XML file: {$errorException->getMessage()}");

            // Exit with error status code
            return false;
        }

        // Parse the XML part(s)
        try {
            // Parse XML part(s) using streaming parser
            $this->parseXmlFile($parts);
        } catch (\Exception $exception) {
            // Show error for failed XML parsing
            $this->error("Failed to parse XML file: {$exception->getMessage()}");

            // Exit with error status code
            return false;
        }

        // Every part was read
        return true;
    }

    /**
     * Take the site the command named, or prompt for one, and check it exists.
     *
     * @return string|null The site handle, or null when it is not in the configuration
     */
    private function selectImportSite(): ?string
    {
        // Take the site the command named, or prompt for one (#887). The option was
        // validated before the run started, so false is not answered here.
        $requestedSite = $this->requestedStatamicSite();
        $site = \is_string($requestedSite)
            ? $requestedSite
            : $this->siteSelector->select(
                $this->input,
                $this->output,
                $this
            );

        // Store selected site in resolver for later use
        SiteResolver::setSelectedSite($site);

        // Check if the selected site is valid
        if (! $this->siteSelector->validate($site)) {
            // Show error for invalid site
            $this->error("The site '$site' does not exist in the configuration.");

            // Exit with error status code
            return null;
        }

        // Confirm to user that the selected site is valid
        $this->info("Selected site '$site' is valid.");

        // The site is valid
        return $site;
    }
}
