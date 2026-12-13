<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns;

use Closure;
use Illuminate\Support\Facades\Log;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators\FindADocBrandOrganizationMatcher;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators\FindADocSettingsGlobalCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators\FindADocSettingsImages;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators\FindADocSettingsTabsWriter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\FindADocSettingsOutcome;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\FindADocSettingsResult;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\FindADocSettingsTabsResult;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client as MigrationApiClient;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\FindADocRemovalRules;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\FindADocSettingsPages;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MigrationApiException;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;

/**
 * Imports the Find-a-Doc settings into `uams_fad_settings`: the medical ontology removal rules
 * (#71) and the other tabs' options pages (#692).
 *
 * The rules live on an ACF options page, which a WXR export does not carry, so only an
 * API-sourced run reads them. They are network-wide in the host app and kept by one WordPress
 * site, so every API-sourced run asks for them. A site that never saved the options page, which
 * is every site where the plugin is active but the rules are kept elsewhere, leaves the global as
 * it is; a site that saved it with no rules clears the global, and says so in a warning. The other
 * tabs are read from the same `/options` response, and a tab whose page the site does not serve
 * is left as it is. An image those pages name is read from the API by its attachment id and
 * imported through the run's asset importer, since the run read its attachments for its content
 * before this step and an image used only here is not among them.
 */
trait ImportsFindADocSettings
{
    /**
     * The migration API client the rules are read through, on an API-sourced run.
     */
    private ?MigrationApiClient $findADocSettingsClient = null;

    /**
     * The network site id the rules are read for, or null for the API's default site.
     */
    private ?int $findADocSettingsSite = null;

    /**
     * Point the rules read at the migration API, or at nothing on a file-sourced run.
     *
     * @param  MigrationApiClient|null  $client  The client, or null when the run reads a WXR file
     * @param  int|null  $site  The network site id
     */
    private function setFindADocSettingsSource(
        ?MigrationApiClient $client,
        ?int $site = null
    ): void {
        $this->findADocSettingsClient = $client;
        $this->findADocSettingsSite = $site;
    }

    /**
     * Whether the run can read the rules.
     *
     * Protected so a test can stand in for the migration API.
     */
    protected function hasFindADocSettingsSource(): bool
    {
        return $this->findADocSettingsClient instanceof MigrationApiClient;
    }

    /**
     * Read the rules, the term names they are resolved by, and the other tabs' pages.
     *
     * Protected so a test can stand in for the migration API. The rules and the pages come from
     * one options read; the taxonomy terms are read only when a rule names one, and the brand
     * organization terms only when a default brand organization is saved.
     *
     * @return array{rules: list<array{service_lines: list<string>, regions: list<string>}>|null, service_lines: array<int|string, string>, regions: array<int|string, string>, pages: array<string, array<string, mixed>>, brand_terms: array<string, string>}
     *
     * @throws MigrationApiException When an endpoint cannot be read
     */
    protected function readFindADocSettings(): array
    {
        // A file-sourced run has nothing to read
        if (! $this->findADocSettingsClient instanceof MigrationApiClient) {
            return ['rules' => null, 'service_lines' => [], 'regions' => [], 'pages' => [], 'brand_terms' => []];
        }

        $client = $this->findADocSettingsClient;
        $site = $this->findADocSettingsSite;
        $payload = $client->get('options', $site);
        $rules = FindADocRemovalRules::fromPayload($payload);

        // The names matter only when a rule names a term
        $named = $rules !== null && \array_filter(
            $rules,
            static fn (array $rule): bool => $rule['service_lines'] !== [] || $rule['regions'] !== []
        ) !== [];

        $pages = FindADocSettingsPages::fromPayload($payload);
        $main = $pages[FindADocSettingsPages::tabPages()['main']] ?? [];

        // The brand terms matter only when a default brand organization is saved
        $branded = \array_filter(
            FindADocSettingsTabsWriter::NAME_ALIASES,
            static fn (string $name): bool => ! \in_array($main[$name] ?? null, [null, '', []], true)
        ) !== [];

        return [
            'rules' => $rules,
            'service_lines' => $named ? FindADocRemovalRules::termNames($client, 'service_line', $site) : [],
            'regions' => $named ? FindADocRemovalRules::termNames($client, 'region', $site) : [],
            'pages' => $pages,
            'brand_terms' => $branded
                ? FindADocBrandOrganizationMatcher::termsFromRecords($client->paginate('terms/'.FindADocBrandOrganizationMatcher::TAXONOMY, $site))
                : [],
        ];
    }

    /**
     * Import the rules for the site this run imported.
     *
     * Runs after the content-type loop. The import itself has succeeded by now, so a read or
     * write that fails with an exception is reported and the run goes on to its summary and exit
     * code. A PHP error (a type error, say) is a defect in this code, not a failed read, and is
     * left to stop the run.
     *
     * @param  string  $site  The Statamic site handle
     */
    private function importFindADocSettings(
        string $site
    ): void {
        // A WXR export carries no options table, so a file-sourced run says nothing about them
        if (! $this->hasFindADocSettingsSource()) {
            return;
        }

        try {
            $read = $this->readFindADocSettings();
            $result = new FindADocSettingsGlobalCreator()->write(
                $read['rules'],
                $read['service_lines'],
                $read['regions']
            );
        } catch (\Exception $exception) {
            $reason = $exception instanceof MigrationApiException
                ? "could not be read from the migration API: {$exception->getMessage()}"
                : "could not be written: {$exception->getMessage()}";

            $this->warn("Find-a-Doc ontology removal rules for site '$site' not imported, uams_fad_settings left as it is - $reason");

            Log::warning(
                'ImportWordPress::importFindADocSettings failed',
                [
                    'site' => $site,
                    'error' => $exception->getMessage(),
                ]
            );

            ImportWarningManager::addWarning(
                'content',
                'fad_removal_rules_not_imported',
                [
                    'site' => $site,
                    'reason' => 'error',
                    'error' => $exception->getMessage(),
                ]
            );

            return;
        }

        $this->reportFindADocSettings($site, $result);
        $this->importFindADocSettingsTabs($site, $read['pages'], $read['brand_terms']);
    }

    /**
     * Write the other tabs' pages, and report what that did.
     *
     * A write that fails with an exception is reported and the run goes on, as the rules are.
     *
     * @param  string  $site  The Statamic site handle
     * @param  array<string, array<string, mixed>>  $pages  The settings pages the site serves
     * @param  array<string, string>  $brandTerms  The `brand_organization_uams` term names, keyed by slug
     */
    private function importFindADocSettingsTabs(
        string $site,
        array $pages,
        array $brandTerms
    ): void {
        try {
            $result = new FindADocSettingsTabsWriter()->write($pages, $brandTerms, $this->findADocSettingsImages($site));
        } catch (\Exception $exception) {
            $this->warn("Find-a-Doc settings for site '$site' not imported, uams_fad_settings left as it is - could not be written: {$exception->getMessage()}");

            ImportWarningManager::addWarning(
                'content',
                'fad_settings_not_imported',
                [
                    'site' => $site,
                    'reason' => 'error',
                    'error' => $exception->getMessage(),
                ]
            );

            return;
        }

        $this->reportFindADocSettingsTabs($site, $result);
    }

    /**
     * The importer the settings pages' images go through, or null on a run without the API.
     *
     * Protected so a test can stand in for the migration API and the asset importer.
     *
     * @param  string  $site  The Statamic site handle
     * @return (Closure(string): ?string)|null Imports an attachment by id and gives its asset path
     */
    protected function findADocSettingsImages(
        string $site
    ): ?Closure {
        if (! $this->findADocSettingsClient instanceof MigrationApiClient) {
            return null;
        }

        $images = new FindADocSettingsImages(
            $this->findADocSettingsClient,
            $this->findADocSettingsSite,
            $this->assetImporter,
            $site,
            $this->output
        );

        return $images->import(...);
    }

    /**
     * Report what writing the other tabs' pages did.
     *
     * @param  string  $site  The Statamic site handle
     * @param  FindADocSettingsTabsResult  $result  The result
     */
    private function reportFindADocSettingsTabs(
        string $site,
        FindADocSettingsTabsResult $result
    ): void {
        // A site without the settings pages is the common case, so it says nothing
        if ($result->outcome === FindADocSettingsOutcome::NoOptionsPage) {
            return;
        }

        if ($result->outcome === FindADocSettingsOutcome::GlobalMissing) {
            $this->warn('uams_fad_settings Global or its blueprint not found - skipping the Find-a-Doc settings tabs');

            ImportWarningManager::addWarning(
                'content',
                'fad_settings_not_imported',
                [
                    'site' => $site,
                    'reason' => $result->outcome->value,
                ]
            );

            return;
        }

        $tabs = \implode(', ', $result->tabs);

        $this->info($result->outcome === FindADocSettingsOutcome::Written
            ? "Wrote {$result->written} Find-a-Doc setting(s) from site '$site' to uams_fad_settings ($tabs); {$result->unchanged} already matched."
            : "uams_fad_settings already holds the {$result->unchanged} Find-a-Doc setting(s) from site '$site' ($tabs).");

        // Each value the host field cannot hold is left out, so an editor sets it by hand
        foreach ($result->unwritable as $field) {
            $this->warn("Find-a-Doc setting '{$field['field']}' on tab '{$field['tab']}' was left out: its WordPress value is not one a {$field['type']} field holds. Set it in the Control Panel if it is still wanted.");

            ImportWarningManager::addWarning(
                'content',
                'fad_setting_unwritable',
                [
                    'site' => $site,
                    'tab' => $field['tab'],
                    'field' => $field['field'],
                    'type' => $field['type'],
                ]
            );
        }

        // Each image that could not be imported is left out, so an editor uploads it by hand
        foreach ($result->unimported as $image) {
            $this->warn("Find-a-Doc setting '{$image['field']}' on tab '{$image['tab']}' was left out: its image, WordPress attachment {$image['attachment']}, could not be imported. Upload it in the Control Panel if it is still wanted.");

            ImportWarningManager::addWarning(
                'content',
                'fad_setting_image_not_imported',
                [
                    'site' => $site,
                    'tab' => $image['tab'],
                    'field' => $image['field'],
                    'attachment' => $image['attachment'],
                ]
            );
        }

        // Each reference with no single match is left out, so an editor picks the entry by hand
        foreach ($result->unmatched as $reference) {
            $label = $reference['name'] === null ? "'{$reference['slug']}'" : "'{$reference['slug']}' ({$reference['name']})";
            $why = $reference['reason'] === FindADocBrandOrganizationMatcher::AMBIGUOUS
                ? 'more than one organization is titled with its name'
                : 'no UAMS brand organization has its slug or its name';

            $this->warn("Find-a-Doc setting '{$reference['field']}' on tab '{$reference['tab']}' left out brand organization {$label}: {$why}. Select it in the Control Panel if it is still wanted.");

            ImportWarningManager::addWarning(
                'content',
                'fad_setting_unmatched',
                [
                    'site' => $site,
                    'tab' => $reference['tab'],
                    'field' => $reference['field'],
                    'slug' => $reference['slug'],
                    'name' => $reference['name'],
                    'reason' => $reference['reason'],
                ]
            );
        }
    }

    /**
     * Report what importing the rules did.
     *
     * @param  string  $site  The Statamic site handle
     * @param  FindADocSettingsResult  $result  The result
     */
    private function reportFindADocSettings(
        string $site,
        FindADocSettingsResult $result
    ): void {
        // A site without the options page is the common case, so it says nothing
        if ($result->outcome === FindADocSettingsOutcome::NoOptionsPage) {
            return;
        }

        if ($result->outcome === FindADocSettingsOutcome::GlobalMissing) {
            $this->warn('uams_fad_settings Global not found - skipping the Find-a-Doc ontology removal rules');

            ImportWarningManager::addWarning(
                'content',
                'fad_removal_rules_not_imported',
                [
                    'site' => $site,
                    'reason' => $result->outcome->value,
                ]
            );

            return;
        }

        // Say what was written, or that the global already held it
        $this->info($result->outcome === FindADocSettingsOutcome::Written
            ? "Wrote {$result->rows} Find-a-Doc ontology removal rule(s) from site '$site' to uams_fad_settings."
            : "uams_fad_settings already holds the {$result->rows} Find-a-Doc ontology removal rule(s) from site '$site'.");

        // A rule naming nothing matches nothing, so leaving it out changes nothing
        if ($result->emptyRules > 0) {
            $this->line("Left out {$result->emptyRules} Find-a-Doc removal rule(s) naming neither a service line nor a region.");
        }

        // Rules the global held are gone, which an editor confirms was meant
        if ($result->outcome === FindADocSettingsOutcome::Written && $result->rows === 0 && $result->previousRows > 0) {
            $this->warn("Site '$site' saves no Find-a-Doc ontology removal rules, so the {$result->previousRows} row(s) uams_fad_settings held were removed. Re-import the site that keeps the rules if they are still wanted.");

            ImportWarningManager::addWarning(
                'content',
                'fad_removal_rules_cleared',
                [
                    'site' => $site,
                    'rows' => $result->previousRows,
                ]
            );
        }

        // Each term with no single counterpart narrowed a rule, so an editor checks it
        foreach ($result->unresolved as $term) {
            $label = $term['name'] === null ? "value '{$term['term_id']}'" : "'{$term['name']}' (term '{$term['term_id']}')";
            $record = $term['taxonomy'] === 'region'
                ? "'".FindADocSettingsGlobalCreator::REGIONS_TAXONOMY."' term"
                : 'service-line organization';
            $why = match ($term['reason']) {
                FindADocSettingsResult::NOT_A_TERM => "WordPress has no {$term['taxonomy']} term with that id",
                FindADocSettingsResult::AMBIGUOUS => "more than one $record has that title",
                default => "no $record has that title",
            };

            $this->warn("Find-a-Doc removal rule {$term['taxonomy']} $label was left out: $why. The removal rows naming it are not imported; add them in the Control Panel if they are still wanted.");

            ImportWarningManager::addWarning(
                'content',
                'fad_removal_rule_term_unresolved',
                [
                    'site' => $site,
                    'taxonomy' => $term['taxonomy'],
                    'term_id' => $term['term_id'],
                    'name' => $term['name'] ?? '',
                    'reason' => $term['reason'],
                ]
            );
        }
    }
}
