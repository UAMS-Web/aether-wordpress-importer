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
     * The id of the entry the run's page pass wrote for each WordPress page id.
     *
     * @var array<string, string>
     */
    private array $importedPageEntryIds = [];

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
     * Remember the entries the run's page pass wrote, keyed by WordPress page id.
     *
     * Read from the creator's page data right after the page pass, because the next content
     * type's pass replaces that data. The designation then names the entry this run wrote
     * rather than whichever entry carrying the WordPress id a lookup returns first.
     *
     * @param  array<int|string, mixed>  $pageData  The page pass's data, keyed by WordPress post id
     */
    private function rememberImportedPageEntries(array $pageData): void
    {
        foreach ($pageData as $wordPressId => $page) {
            $entryId = \is_array($page) ? ($page['entry'] ?? null) : null;

            if (\is_string($entryId) && $entryId !== '') {
                $this->importedPageEntryIds[(string) $wordPressId] = $entryId;
            }
        }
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
        // @pest-mutate-ignore: RemoveEarlyReturn, InstanceOfToTrue
        if (! $this->postsPageClient instanceof MigrationApiClient) {
            return null;
        }

        return PostsPageOption::read(
            $this->postsPageClient,
            $this->postsPageSite
        );
    }

    /**
     * Designate the site's news page after a run, when the run selected pages.
     *
     * The gate is the run's selected content types: a run of another type would report every
     * posts page as not found. A run that selected pages and then skipped them at a gate still
     * designates, and reports the posts page as not found when it has no entry yet.
     *
     * @param  string  $site  The Statamic site handle
     * @param  list<string>  $importedContentTypes  The content types the run selected
     */
    private function designateDepartmentHubPageAfter(
        string $site,
        array $importedContentTypes
    ): void {
        // The types are strings, so in_array()'s strict flag, which phpstan-strict-rules
        // requires, changes no result
        // @pest-mutate-ignore: TrueToFalse
        if (! \in_array('page', $importedContentTypes, true)) {
            return;
        }

        $this->designateDepartmentHubPage($site);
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

        // The import itself has succeeded by now, so a failure here is reported and the run
        // goes on to its summary and exit code rather than ending on an exception. Anything is
        // caught, as the department_organization designation does: a missing blueprint or a
        // failed save is as much a reason to report as an unreadable options endpoint.
        try {
            $postsPageId = $this->readPostsPageId();
            $designation = new DepartmentHubPageDesignator()->designate(
                $site,
                $postsPageId,
                $postsPageId === null ? null : ($this->importedPageEntryIds[$postsPageId] ?? null)
            );
        } catch (\Exception $exception) {
            $reason = $exception instanceof MigrationApiException
                ? "could not read the posts page from the migration API: {$exception->getMessage()}"
                : "failed: {$exception->getMessage()}";

            $this->warn("department_hub_page for site '$site' not set - $reason");

            Log::warning(
                'ImportWordPress::designateDepartmentHubPage failed',
                [
                    'site' => $site,
                    'error' => $exception->getMessage(),
                ]
            );

            $this->recordDepartmentHubPageWarning($site, null, 'error', $exception->getMessage());

            return;
        }

        // Only the outcome with no posts page has no id, and its message names none
        // @pest-mutate-ignore: EmptyStringToNotEmpty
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
                $this->warn("WordPress names page '$pageId' as site '$site''s posts page, but no pages entry was found for it - department_hub_page not set. Import the page and re-run to designate it.");
                break;

            case DepartmentHubPageOutcome::GlobalMissing:
                $this->warn('uams_multisite_settings Global not found - skipping department_hub_page designation');
                break;

            case DepartmentHubPageOutcome::SiteUnavailable:
                $this->warn("uams_multisite_settings Global not available for site '$site' - skipping department_hub_page designation");

                // The last case, so a continue would leave the switch at the same point
                // @pest-mutate-ignore: BreakToContinue
                break;
        }

        // Each outcome that leaves the site undesignated for a reason to act on goes into the
        // run's warning summary too, where an unattended run reports it
        if ($designation->outcome->isReportable()) {
            $this->recordDepartmentHubPageWarning($site, $designation->wordPressPageId, $designation->outcome->value);
        }

        // The designation stands without the blueprint, but the page renders as a plain page
        if ($designation->blueprintMissing) {
            $this->warn("The pages collection has no '".DepartmentHubPageDesignator::HUB_BLUEPRINT."' blueprint, so WordPress page '$pageId' keeps its own blueprint.");

            $this->recordDepartmentHubPageWarning($site, $designation->wordPressPageId, 'hub_blueprint_missing');
        }

        // The page the site named before left the hub blueprint, or could not; either way an
        // editor confirms its blueprint, since nothing recorded the one it had (#683)
        if ($designation->earlierPageId !== null) {
            $this->reportEarlierHubPage($site, $designation->earlierPageId, $designation->earlierPageBlueprint);
        }
    }

    /**
     * Report the page the site was designated before, now that the news page has changed.
     *
     * @param  string  $site  The Statamic site handle
     * @param  string  $entryId  The earlier page's entry id
     * @param  string|null  $blueprint  The blueprint it was moved back to, or null when it stayed
     */
    private function reportEarlierHubPage(
        string $site,
        string $entryId,
        ?string $blueprint
    ): void {
        if ($blueprint === null) {
            $this->warn("Entry '$entryId' was site '$site''s news page before and stays on the '".DepartmentHubPageDesignator::HUB_BLUEPRINT."' blueprint, because the pages collection has no blueprint to move it back to. Choose its blueprint in the Control Panel.");
        } else {
            $this->warn("Entry '$entryId' was site '$site''s news page before and has been moved from the '".DepartmentHubPageDesignator::HUB_BLUEPRINT."' blueprint to '$blueprint'. Check that blueprint in the Control Panel.");
        }

        ImportWarningManager::addWarning(
            'content',
            'department_hub_page_moved_back',
            [
                'site' => $site,
                'entry_id' => $entryId,
                'blueprint' => $blueprint ?? 'unchanged',
            ]
        );
    }

    /**
     * Record a department_hub_page outcome in the run's warning summary.
     *
     * @param  string  $site  The Statamic site handle
     * @param  string|null  $wordPressPageId  The WordPress posts page id, when one was read
     * @param  string  $reason  What happened, as an outcome value
     * @param  string|null  $error  The error message, when the designation failed
     */
    private function recordDepartmentHubPageWarning(
        string $site,
        ?string $wordPressPageId,
        string $reason,
        ?string $error = null
    ): void {
        ImportWarningManager::addWarning(
            'content',
            'department_hub_page_not_set',
            \array_filter(
                [
                    'site' => $site,
                    'wordpress_page_id' => $wordPressPageId,
                    'reason' => $reason,
                    'error' => $error,
                ],
                static fn (?string $value): bool => $value !== null
            )
        );
    }
}
