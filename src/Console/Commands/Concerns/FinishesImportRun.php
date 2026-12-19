<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns;

use Illuminate\Support\Facades\Artisan;
use Statamic\Facades\Stache;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\ContentTypeReads;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\DroppedAnchorTracker;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportFailures;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningDisplayService;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\SearchIndexUpdates;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\SiteResolver;

/**
 * The steps of `ImportWordPress::importParts()` that close a run once its content types are imported.
 *
 * Each method is a step moved here whole, so the command keeps its contract.
 */
trait FinishesImportRun
{
    /**
     * Run the passes that follow the content types, report the run, and say whether it was complete.
     *
     * @param  string  $site  The site the run targets
     * @param  list<string>  $importedContentTypes  The content types this run selected
     * @param  array<int, string>  $availableContentTypes  The supported content types the export carries
     * @param  string|null  $requestedContentType  The type `--content-type` named, when it did
     * @param  list<string>  $skippedAtGate  The types abandoned at a destination gate
     * @return int The command's exit status
     */
    private function finishImport(string $site, array $importedContentTypes, array $availableContentTypes, ?string $requestedContentType, array $skippedAtGate): int
    {
        // ---
        // Clear and refresh Stache cache before navigation import. This ensures all newly
        // created entries are properly indexed and findable.
        // ---
        $this->clearStacheBeforeNavigation();

        // Handle navigation menu import after all content types are imported
        // This ensures all entries are fully processed and cached before navigation import.
        // A run whose imported types none declare the pass skips it, so a redirect run,
        // scoped or picked interactively, neither reads the menus nor changes the site's
        // navigation setting (#109).
        if (ContentTypeReads::runsPass(ContentTypeReads::PASS_NAVIGATION, $importedContentTypes)) {
            $this->handleNavigationMenuImport();
        } else {
            $this->info('Skipping navigation menu import - no imported content type declares it.');
        }

        // ---
        // Process final deferred operations after all content types are imported
        // ---

        // ---
        // Process any remaining deferred internal links after all content types are
        // imported. This handles cross-post-type links that couldn't be resolved during
        // individual post type imports.
        // ---
        $this->deferredProcessingCoordinator->processFinal(
            $site,
            $this->output
        );

        // Designate the site's news page from the WordPress posts page (#68), now that the
        // run's pages are saved and findable
        $this->designateDepartmentHubPageAfter(
            $site,
            $importedContentTypes
        );

        // Import the Find-a-Doc ontology removal rules (#71). They are network-wide and kept by
        // one WordPress site, so every API-sourced run asks, whatever content types it selected.
        // Only the host-bound ImportWordPressCommandTest runs the finalize sequence this call sits in;
        // FindADocSettingsCommandTest covers the method it calls
        // @pest-mutate-ignore: RemoveMethodCall
        $this->importFindADocSettings($site);

        // Measure the final filesize, when enabled
        $this->measureFinalFilesize();

        // Clear the selected site to avoid persistence
        SiteResolver::clearSelectedSite();

        // Clear form creation cache
        $this->formPluginCoordinator->clearAllCaches();

        // A verification run's cache is its own, and is dropped with the workspace
        if (! $this->isVerificationRun()) {
            // Clear Laravel cache
            Artisan::call('cache:clear');

            // Confirm to user that cache was cleared
            $this->info('Laravel cache cleared.');
        }

        // Sanitize Bard content (YAML separators and unquoted nbsp text) in all
        // entries so YAML is formatted properly when the import is completed. The pass
        // rewrites entries whichever run wrote them, so a run whose imported types none
        // declare it, such as a redirect run, leaves them alone (#109).
        if (ContentTypeReads::runsPass(ContentTypeReads::PASS_BARD_SANITIZATION, $importedContentTypes)) {
            $this->runBardContentSanitization();
        } else {
            $this->info('Skipping Bard content sanitization - no imported content type declares it.');
        }

        // Rebuild search indexes once now that all content is imported. Live
        // search-index updates were disabled for the run (see handle()), so this
        // single pass replaces the hundreds of per-save full rebuilds that would
        // otherwise have dominated the import. A verification run skips it: search
        // indexes live outside the workspace, so a rebuild would fill the host's real
        // indexes with content that is about to be deleted (#254). A run whose imported
        // types none declare the pass wrote nothing for reader-facing search, but its
        // redirect domain entries belong in the Control Panel's own index, so only that
        // one is rebuilt (#229).
        if ($this->isVerificationRun()) {
            $this->info('Skipping search index rebuild - a verification run leaves the indexes as they are.');
        } elseif (ContentTypeReads::runsPass(ContentTypeReads::PASS_SEARCH_INDEX, $importedContentTypes)) {
            SearchIndexUpdates::reindexAll($this->output);
        } else {
            $this->info('Rebuilding only the Control Panel search index - no imported content type declares the full rebuild.');
            SearchIndexUpdates::reindexAll($this->output, [SearchIndexUpdates::CP_INDEX]);
        }

        // Remove any dataless entry files this run materialized, before the summary is
        // rendered so the removals appear in it rather than after it (wordpress-importer-archive#1160).
        $this->sweepDatalessEntries();

        // Report each link that names an id the import dropped, now that every page
        // this run imports has recorded its ids (#502)
        DroppedAnchorTracker::reportLinksToDroppedIds();

        // Report the Embedded Form origins the pages need on the destination's allowed list (#732)
        $this->reportEmbeddedFormOrigins();

        // Display all import warnings
        ImportWarningDisplayService::displayAllWarnings($this->output);

        // Name each item that could not be written, so a caller sees what is missing (#909)
        ImportFailures::display($this->output);

        // Notify user that import process is complete
        $this->info('Import process complete.');

        // A run imports one content type. That is the intended unit — the interactive
        // continuation prompt defaults to "no" as well — but an unattended caller that
        // named no type got one picked for it, and used to be told nothing about the
        // rest. Naming them, and failing, is what stops 1-of-7 passing for a whole
        // import (wordpress-importer-archive#706). A caller that *did* name a type asked for exactly this, so it
        // succeeds.
        $untouched = \array_diff(
            $availableContentTypes,
            $importedContentTypes
        );

        if ($requestedContentType === null && $untouched !== []) {
            $this->newLine();
            $this->error('This export contains supported content types that were not imported:');

            foreach ($untouched as $type) {
                $this->line("  - $type");
            }

            $this->info('Re-run with --content-type=<handle> for each, or import them interactively.');

            // Return failure so a partial import cannot be read as a complete one.
            return 1;
        }

        // A gate skip drops every item of its content type, so a run that skipped one
        // imported nothing for it. Reporting that as success is how 39 pages went
        // missing behind an exit 0 (wordpress-importer-archive#704) — name what was dropped and fail.
        if ($skippedAtGate !== []) {
            $this->newLine();
            $this->error('Nothing was imported for the following content types, because a destination was missing:');

            foreach ($skippedAtGate as $skipped) {
                $this->line("  - $skipped");
            }

            $this->warn('Create the missing destinations and re-run; the import is incomplete.');

            // Return failure so a caller, a script or CI cannot read this as a success.
            return 1;
        }

        // An item that could not be written is missing from the result, so the run fails (#909)
        if (ImportFailures::hasFailures()) {
            return 1;
        }

        // Return success status code
        return 0;
    }

    /**
     * Measure the application directory's filesize after the import, and show the difference, when enabled.
     */
    private function measureFinalFilesize(): void
    {
        // ---
        // Measure final filesize and display difference when user is done importing (when enabled)
        // ---

        // An if reads the setting as a boolean, so the cast only types it
        // @pest-mutate-ignore: RemoveBooleanCast
        if (
            (bool) config(
                'wordpress-import.measure_filesize',
                true
            )
        ) {
            // Notify user that final filesize measurement is starting
            $this->info('Measuring final filesize of the codebase...');

            // Get the absolute path to the application root directory
            $applicationDirectory = base_path();

            // Calculate final filesize of the application directory
            $finalFilesize = $this->calculateDirectoryFilesize($applicationDirectory);

            // Display the filesize difference to the user
            $this->displayFilesizeDifference($finalFilesize);

            // Clean up variables to free up memory
            unset(
                $finalFilesize,
                $applicationDirectory
            );
        }
    }
}
