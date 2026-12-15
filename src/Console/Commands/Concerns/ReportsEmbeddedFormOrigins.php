<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns;

use UAMSWeb\Aether\WordPressImporter\Console\Commands\ImportWordPress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client as MigrationApiClient;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MigrationApiException;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EmbeddedFormOrigins;

/**
 * Reports the Embedded Form origins a run's pages need on the destination's allowed list (#732).
 *
 * Part of the `statamic:import:wordpress` command, as {@see ImportWordPress}'s other concerns
 * are. The source network's list is a network option, which no WXR export carries, so only an
 * API-sourced run can read it; a file-sourced run, or a migration API older than v0.12.0, says
 * the list was unavailable and still reports the origins and the destination list.
 */
trait ReportsEmbeddedFormOrigins
{
    /**
     * The migration API client the source list is read through, on an API-sourced run.
     */
    private ?MigrationApiClient $embeddedFormOriginsClient = null;

    /**
     * The network site id the source list is read for, or null for the API's default site.
     */
    private ?int $embeddedFormOriginsSite = null;

    /**
     * Point the source list read at the migration API, or at nothing on a file-sourced run.
     *
     * @param  MigrationApiClient|null  $client  The client, or null when the run reads a WXR file
     * @param  int|null  $site  The network site id
     */
    private function setEmbeddedFormOriginsSource(
        ?MigrationApiClient $client,
        ?int $site = null
    ): void {
        $this->embeddedFormOriginsClient = $client;
        $this->embeddedFormOriginsSite = $site;
    }

    /**
     * Read the migration API's `/options` payload for the site this run imports.
     *
     * Protected so a test can stand in for the migration API.
     *
     * @return ?array<int|string, mixed> The payload, or null on a file-sourced run
     *
     * @throws MigrationApiException When the options endpoint cannot be read
     */
    protected function readEmbeddedFormOriginsPayload(): ?array
    {
        if (! $this->embeddedFormOriginsClient instanceof MigrationApiClient) {
            return null;
        }

        return $this->embeddedFormOriginsClient->get('options', $this->embeddedFormOriginsSite);
    }

    /**
     * Read the destination's allowed origins.
     *
     * Protected so a test can stand in for the page builder.
     *
     * @return ?list<string> The origins, or null when the page builder is not installed
     */
    protected function readEmbeddedFormDestinationOrigins(): ?array
    {
        return EmbeddedFormOrigins::destinationOrigins();
    }

    /**
     * Report the origins the run's Embedded Form blocks use, into the run's warning summary.
     *
     * Reads nothing when the run imported no block with a valid address. A source list that
     * cannot be read is reported as unavailable, and the run goes on: the pages are imported
     * by now, and the report is advice for the site owner rather than part of the import.
     */
    private function reportEmbeddedFormOrigins(): void
    {
        // A run with no form origins has nothing to report, so it reads nothing
        if (! EmbeddedFormOrigins::hasOrigins()) {
            return;
        }

        $source = null;
        $reason = "This run read a WXR file, which carries no network options, so the source network's allowed origins are unknown.";

        try {
            $payload = $this->readEmbeddedFormOriginsPayload();

            if ($payload !== null) {
                $source = EmbeddedFormOrigins::sourceOriginsFromPayload($payload);
                $reason = 'The migration API did not serve '.EmbeddedFormOrigins::SOURCE_OPTION." (it is older than v0.12.0), so the source network's allowed origins are unknown.";
            }
        } catch (MigrationApiException $migrationApiException) {
            $reason = "The source network's allowed origins could not be read from the migration API: {$migrationApiException->getMessage()}";
        }

        EmbeddedFormOrigins::report($source, $reason, $this->readEmbeddedFormDestinationOrigins());
    }
}
