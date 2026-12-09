<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Facades\Collection as CollectionFacade;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\ParkingFacilityImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\ParkingFacilityResult;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client as MigrationApiClient;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MigrationApiException;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;

/**
 * Imports the Find-a-Doc `parking` taxonomy as Parking Facility entries, on an API-sourced run (#56).
 *
 * The terms are read straight from the migration API rather than from the materialized WXR,
 * because the materializer drops a term's `acf` view, the only place the map and the
 * alternate names keep their shape. A WXR export carries no Find-a-Doc taxonomy at all, so a
 * file-sourced run reads nothing and says nothing.
 */
trait ImportsParkingFacilities
{
    /**
     * The API client parking terms are read through, or null on a file-sourced run.
     */
    private ?MigrationApiClient $parkingFacilitiesClient = null;

    /**
     * The network site id the run reads, or null when it reads the network's own root.
     */
    private ?int $parkingFacilitiesSite = null;

    /**
     * Point the parking read at the migration API, or at nothing on a file-sourced run.
     *
     * @param  MigrationApiClient|null  $client  The client, or null when the run reads a WXR file
     * @param  int|null  $site  The network site id
     */
    private function setParkingFacilitiesSource(
        ?MigrationApiClient $client,
        ?int $site = null
    ): void {
        $this->parkingFacilitiesClient = $client;
        $this->parkingFacilitiesSite = $site;
    }

    /**
     * Whether the run can read the parking terms.
     *
     * Protected so a test can stand in for the migration API.
     */
    protected function hasParkingFacilitiesSource(): bool
    {
        return $this->parkingFacilitiesClient instanceof MigrationApiClient;
    }

    /**
     * Read the parking terms and the region names they refer to.
     *
     * Protected so a test can stand in for the migration API.
     *
     * @return array{terms: list<array<array-key, mixed>>, regions: array<int, string>}|null The records, or null when the site does not serve the taxonomy
     *
     * @throws MigrationApiException When an endpoint cannot be read
     */
    protected function readParkingFacilities(): ?array
    {
        // Only called once a source is known, so this only narrows the type for phpstan
        if (! $this->parkingFacilitiesClient instanceof MigrationApiClient) {
            return null;
        }

        $client = $this->parkingFacilitiesClient;
        $site = $this->parkingFacilitiesSite;

        try {
            $terms = [];

            foreach ($client->paginate('terms/parking', $site) as $record) {
                if (\is_array($record)) {
                    $terms[] = $record;
                }
            }
        } catch (MigrationApiException $exception) {
            // Only the Find-a-Doc site serves the taxonomy; every other site 404s it
            if ($exception->apiCode() === 'uamswp_migration_api_unknown_taxonomy') {
                return null;
            }

            throw $exception;
        }

        $regions = [];

        // Region names are read only when a term names a region to match
        if ($terms !== []) {
            foreach ($client->paginate('terms/region', $site) as $record) {
                $id = \is_array($record) ? ($record['id'] ?? null) : null;
                $name = \is_array($record) ? ($record['name'] ?? null) : null;

                if (\is_int($id) && \is_string($name)) {
                    // WordPress stores a term name HTML-escaped, so "&" arrives as "&amp;"
                    $regions[$id] = \html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
        }

        return ['terms' => $terms, 'regions' => $regions];
    }

    /**
     * Import the parking terms into the `facilities` collection.
     *
     * @param  string  $site  The Statamic site the run imports into
     */
    private function importParkingFacilities(string $site): void
    {
        // A WXR export carries no Find-a-Doc taxonomy, so a file-sourced run says nothing
        if (! $this->hasParkingFacilitiesSource()) {
            return;
        }

        try {
            $read = $this->readParkingFacilities();

            // A site that does not serve the taxonomy has no parking to import
            if ($read === null) {
                return;
            }

            $result = new ParkingFacilityImporter()->import(
                $read['terms'],
                $read['regions'],
                $this->parkingFacilitiesSiteFor($site)
            );
        } catch (MigrationApiException $exception) {
            $this->warn("Parking facilities not imported - could not be read from the migration API: {$exception->getMessage()}");

            Log::warning('ImportWordPress::importParkingFacilities failed', [
                'site' => $site,
                'error' => $exception->getMessage(),
            ]);

            ImportWarningManager::addWarning('content', 'parking_facilities_not_imported', [
                'site' => $site,
                'error' => $exception->getMessage(),
            ]);

            return;
        }

        $this->reportParkingFacilities($site, $result);
    }

    /**
     * The Statamic site the facilities are written to.
     *
     * The facilities are a network-wide list, so they go to the run's site when the
     * collection is enabled there, and to the collection's first site otherwise.
     *
     * @param  string  $site  The Statamic site the run imports into
     * @return string The site handle
     */
    private function parkingFacilitiesSiteFor(string $site): string
    {
        $collection = CollectionFacade::findByHandle(ParkingFacilityImporter::COLLECTION);

        if (! $collection instanceof StatamicCollection) {
            return $site;
        }

        // A collection's sites() is a collection of handles; the check only narrows the type
        $handles = $collection->sites();
        $sites = \array_values(\array_filter($handles instanceof Collection ? $handles->all() : [], \is_string(...)));

        if (\in_array($site, $sites, true)) {
            return $site;
        }

        return $sites[0] ?? $site;
    }

    /**
     * Say what the parking import did, and record what needs attention.
     *
     * @param  string  $site  The Statamic site the run imports into
     * @param  ParkingFacilityResult  $result  What was written
     */
    private function reportParkingFacilities(string $site, ParkingFacilityResult $result): void
    {
        if ($result->collectionMissing) {
            $this->warn('The facilities collection was not found - skipping the parking facilities');

            ImportWarningManager::addWarning('content', 'parking_facilities_not_imported', [
                'site' => $site,
                'reason' => 'collection_missing',
            ]);

            return;
        }

        $this->info("Parking facilities: {$result->created} created, {$result->updated} updated, {$result->unchanged} unchanged.");

        if ($result->sentinels > 0) {
            $this->line('Skipped the "None / Building-Adjacent Parking" term, which names no facility.');
        }

        foreach ($result->unmatchedRegions as $unmatched) {
            $this->warn("Parking facility '{$unmatched['slug']}' names the region '{$unmatched['region']}', which matches no regions term - left out");

            ImportWarningManager::addWarning('content', 'parking_region_unmatched', [
                'site' => $site,
                'slug' => $unmatched['slug'],
                'region' => $unmatched['region'],
            ]);
        }

        foreach ($result->photos as $slug) {
            $this->warn("Parking facility '{$slug}' carries a photo, which is not imported - add it by hand");

            ImportWarningManager::addWarning('content', 'parking_photo_not_imported', [
                'site' => $site,
                'slug' => $slug,
            ]);
        }

        foreach ($result->failed as $failure) {
            $this->warn("Parking facility '{$failure['slug']}' not imported - {$failure['error']}");

            ImportWarningManager::addWarning('content', 'parking_facility_not_imported', [
                'site' => $site,
                'slug' => $failure['slug'],
                'error' => $failure['error'],
            ]);
        }
    }
}
