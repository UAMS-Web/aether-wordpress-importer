<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns;

use Illuminate\Support\Facades\Log;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\BuildingFacilityImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\BuildingFacilityResult;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client as MigrationApiClient;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MigrationApiException;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;

/**
 * Imports the Find-a-Doc `building` taxonomy as Building and Building Complex entries, on an
 * API-sourced run, after the parking facilities they link to (#55).
 *
 * It reads through the same client and site as the parking import, from
 * `ImportsParkingFacilities`, which the command also uses, so a file-sourced run reads nothing
 * and says nothing here either.
 */
trait ImportsBuildingFacilities
{
    /**
     * Read the building terms and the region names they refer to.
     *
     * Protected so a test can stand in for the migration API.
     *
     * @return array{terms: list<array<array-key, mixed>>, regions: array<int, string>}|null The records, or null when the run has no API source or the site does not serve the taxonomy
     *
     * @throws MigrationApiException When an endpoint cannot be read
     */
    protected function readBuildingFacilities(): ?array
    {
        // A file-sourced run has no client, and a WXR export carries no Find-a-Doc taxonomy
        if (! $this->parkingFacilitiesClient instanceof MigrationApiClient) {
            return null;
        }

        $client = $this->parkingFacilitiesClient;
        $site = $this->parkingFacilitiesSite;

        try {
            $terms = [];

            foreach ($client->paginate('terms/building', $site) as $record) {
                if (\is_array($record)) {
                    $terms[] = $record;
                }
            }
        } catch (MigrationApiException $migrationApiException) {
            // Only the Find-a-Doc site serves the taxonomy; every other site 404s it
            if ($migrationApiException->apiCode() === 'uamswp_migration_api_unknown_taxonomy') {
                return null;
            }

            throw $migrationApiException;
        }

        // Region names are read only when a term names a region to match
        return ['terms' => $terms, 'regions' => $terms === [] ? [] : $this->readFacilityRegionNames($client, $site)];
    }

    /**
     * Import the building terms into the `facilities` collection.
     *
     * Runs after the parking import, whose entries the buildings link to. As there, a read or
     * write that fails with an exception is reported and the run goes on; a PHP error is a
     * defect in this code and is left to stop the run.
     *
     * @param  string  $site  The Statamic site the run imports into
     * @param  list<array<array-key, mixed>>  $parkingTerms  The parking terms the parking import read
     * @param  array<int, string>|null  $parkingEntries  The parking entry ids, keyed by WordPress parking term id, or null when the parking import did not run, so the links are left as they are
     * @param  list<string>  $keptParking  The parking entry ids the parking import left as they were
     */
    private function importBuildingFacilities(string $site, array $parkingTerms, ?array $parkingEntries, array $keptParking = []): void
    {
        try {
            $read = $this->readBuildingFacilities();

            // A file-sourced run, or a site that does not serve the taxonomy, has no buildings to import
            if ($read === null) {
                return;
            }

            $result = new BuildingFacilityImporter()->import(
                $read['terms'],
                $parkingTerms,
                $parkingEntries,
                $read['regions'],
                $this->parkingFacilitiesSiteFor($site),
                $this->overwritesTerms(),
                $keptParking
            );
        } catch (\Exception $exception) {
            $reason = $exception instanceof MigrationApiException
                ? "could not be read from the migration API: {$exception->getMessage()}"
                : "could not be written: {$exception->getMessage()}";

            $this->warn("Building facilities not imported - {$reason}");

            Log::warning('ImportWordPress::importBuildingFacilities failed', [
                'site' => $site,
                'error' => $exception->getMessage(),
            ]);

            ImportWarningManager::addWarning('content', 'building_facilities_not_imported', [
                'site' => $site,
                'error' => $exception->getMessage(),
            ]);

            return;
        }

        $this->reportBuildingFacilities($site, $result);
    }

    /**
     * Say what the building import did, and record what needs attention.
     *
     * @param  string  $site  The Statamic site the run imports into
     * @param  BuildingFacilityResult  $result  What was written
     */
    private function reportBuildingFacilities(string $site, BuildingFacilityResult $result): void
    {
        if ($result->collectionMissing) {
            $this->warn('The facilities collection was not found - skipping the building facilities');

            ImportWarningManager::addWarning('content', 'building_facilities_not_imported', [
                'site' => $site,
                'reason' => 'collection_missing',
            ]);

            return;
        }

        $this->info("Building facilities: {$result->created} created, {$result->updated} updated, {$result->unchanged} unchanged.");

        if ($result->sentinels > 0) {
            $this->line('Skipped the "None" building term, which names no building.');
        }

        if ($result->treeSaved) {
            $this->line('Placed the imported buildings and parking in the facilities tree.');
        }

        foreach ($result->unmatchedRegions as $item) {
            $this->buildingAttention("Building '{$item['slug']}' names the region '{$item['region']}', which matches no regions term - left out", 'building_region_unmatched', ['site' => $site, ...$item]);
        }

        foreach ($result->unmatchedSubtypes as $item) {
            $this->buildingAttention("Building '{$item['slug']}' has the subtype '{$item['subtype']}', which its blueprint does not offer - left out", 'building_subtype_unmatched', ['site' => $site, ...$item]);
        }

        foreach ($result->unlinkedParking as $item) {
            $this->buildingAttention("Building '{$item['slug']}' names parking term {$item['parking_id']}, which has no parking entry - not linked", 'building_parking_unlinked', ['site' => $site, ...$item]);
        }

        foreach ($result->photos as $slug) {
            $this->buildingAttention("Building '{$slug}' carries a photo, which is not imported - add it by hand", 'building_photo_not_imported', ['site' => $site, 'slug' => $slug]);
        }

        foreach ($result->brandOrganizations as $slug) {
            $this->buildingAttention("Building '{$slug}' names a brand organization, which is not imported - set it by hand", 'building_brand_organization_not_imported', ['site' => $site, 'slug' => $slug]);
        }

        foreach ($result->treeCycles as $slug) {
            $this->buildingAttention("Facility '{$slug}' would sit under an entry placed under it - put at the root of the tree", 'building_tree_cycle', ['site' => $site, 'slug' => $slug]);
        }

        foreach ($result->unplacedParents as $item) {
            $this->buildingAttention("Building '{$item['slug']}' names parent term {$item['parent_id']}, which has no entry - left where it was in the facilities tree", 'building_parent_unplaced', ['site' => $site, ...$item]);
        }

        if ($result->treeError !== null) {
            $this->buildingAttention("The facilities tree could not be placed - {$result->treeError}", 'building_tree_not_placed', ['site' => $site, 'error' => $result->treeError]);
        }

        foreach ($result->failed as $item) {
            $term = $item['term_id'] === null ? 'no term id' : "term {$item['term_id']}";
            $this->buildingAttention("Building '{$item['slug']}' ({$term}) not imported - {$item['error']}", 'building_facility_not_imported', ['site' => $site, ...$item]);
        }
    }

    /**
     * Say what needs attention, on screen and in the run's warning summary.
     *
     * @param  string  $message  The line to print
     * @param  string  $key  The warning's key
     * @param  array<string, mixed>  $context  What names the item
     */
    private function buildingAttention(string $message, string $key, array $context): void
    {
        $this->warn($message);

        ImportWarningManager::addWarning('content', $key, $context);
    }
}
