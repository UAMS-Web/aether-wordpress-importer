<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns;

use Illuminate\Support\Facades\Log;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\ImportWordPress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\DepartmentHubPageDesignator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\DepartmentHubPageOutcome;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client as MigrationApiClient;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MigrationApiException;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\PostsPageOption;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;

/**
 * Designates the site's news page from the WordPress posts page (#68).
 *
 * Part of the `statamic:import:wordpress` command, as {@see ImportWordPress}'s other
 * concerns are. The posts page is a `wp_options` row, which no WXR export carries, so only an
 * API-sourced run can read it; a file-sourced run says so and leaves the designation as it is.
 */
trait DesignatesDepartmentHubPage
{
    /**
     * The migration API client the posts page is read through, on an API-sourced run.
     */
    private ?MigrationApiClient $postsPageClient = null;

    /**
     * The network site id the posts page is read for, or null for the API's default site.
     */
    private ?int $postsPageSite = null;

    /**
     * Point the posts page read at the migration API, or at nothing on a file-sourced run.
     *
     * @param  MigrationApiClient|null  $client  The client, or null when the run reads a WXR file
     * @param  int|null  $site  The network site id
     */
    private function setPostsPageSource(
        ?MigrationApiClient $client,
        ?int $site = null
    ): void {
        $this->postsPageClient = $client;
        $this->postsPageSite = $site;
    }

    /**
     * Whether the run can read the posts page.
     *
     * Protected so a test can stand in for the migration API.
     */
    protected function hasPostsPageSource(): bool
    {
        return $this->postsPageClient instanceof MigrationApiClient;
    }

    /**
     * Read the WordPress posts page id for the site this run imports.
     *
     * Protected so a test can stand in for the migration API.
     *
     * @return string|null The WordPress post id of the posts page, or null when the site has none
     *
     * @throws MigrationApiException When the options endpoint cannot be read
     */
    protected function readPostsPageId(): ?string
    {
        // Only called once a source is known, so this only narrows the type for phpstan
        // @pest-mutate-ignore: RemoveEarlyReturn
        if (! $this->postsPageClient instanceof MigrationApiClient) {
            return null;
        }

        return PostsPageOption::read(
            $this->postsPageClient,
            $this->postsPageSite
        );
    }

    /**
     * Set the site's `department_hub_page` from its WordPress posts page.
     *
     * Runs after the content-type loop, once the run's pages are saved and findable.
     *
     * @param  string  $site  The Statamic site handle
     */
    private function designateDepartmentHubPage(
        string $site
    ): void {
        // A WXR export carries no options table, so a file-sourced run cannot see the posts page
        if (! $this->hasPostsPageSource()) {
            $this->info("The posts page is read from the migration API, so this run leaves site '$site''s department_hub_page as it is.");

            return;
        }

        try {
            $designation = new DepartmentHubPageDesignator()->designate(
                $site,
                $this->readPostsPageId()
            );
        } catch (MigrationApiException $migrationApiException) {
            // The import itself succeeded; only the designation could not be read
            $this->warn("Could not read the posts page for site '$site' from the migration API - department_hub_page not set: {$migrationApiException->getMessage()}");

            Log::warning(
                'ImportWordPress::designateDepartmentHubPage could not read the posts page',
                [
                    'site' => $site,
                    'error' => $migrationApiException->getMessage(),
                ]
            );

            return;
        }

        $pageId = $designation->wordPressPageId ?? '';

        // Report the outcome
        switch ($designation->outcome) {
            case DepartmentHubPageOutcome::Designated:
                $this->info("Designated WordPress page '$pageId' as site '$site''s news page (department_hub_page).");
                break;

            case DepartmentHubPageOutcome::AlreadyDesignated:
                $this->info("WordPress page '$pageId' is already site '$site''s news page (department_hub_page).");
                break;

            case DepartmentHubPageOutcome::NoPostsPage:
                $this->info("WordPress shows no posts page for site '$site' - department_hub_page left as it is.");
                break;

            case DepartmentHubPageOutcome::DanglingReference:
                $this->warn("WordPress names page '$pageId' as site '$site''s posts page, but it was not imported - department_hub_page not set. Import the page and re-run to designate it.");

                // Into the run's warning summary as well, where an unattended run reports it
                ImportWarningManager::addWarning(
                    'content',
                    'dangling_department_hub_page',
                    [
                        'site' => $site,
                        'wordpress_page_id' => $pageId,
                    ]
                );
                break;

            case DepartmentHubPageOutcome::GlobalMissing:
                $this->warn('uams_multisite_settings Global not found - skipping department_hub_page designation');
                break;

            case DepartmentHubPageOutcome::SiteUnavailable:
                $this->warn("uams_multisite_settings Global not available for site '$site' - skipping department_hub_page designation");
                break;
        }

        // The designation stands without the blueprint, but the page renders as a plain page
        if ($designation->blueprintMissing) {
            $this->warn("The pages collection has no '".DepartmentHubPageDesignator::HUB_BLUEPRINT."' blueprint, so WordPress page '$pageId' keeps its own blueprint.");
        }
    }
}
