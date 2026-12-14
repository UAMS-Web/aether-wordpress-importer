<?php

declare(strict_types=1);

/**
 * Tests that the import command's `ReportsEmbeddedFormOrigins` concern reads the source
 * network's allowed origins only when the run imported a form with an origin, reports the
 * list as unavailable for a file-sourced run, an older migration API and a failed read, and
 * passes the destination list through to the report (#732).
 *
 * @command  php vendor/bin/pest tests/Unit/ReportsEmbeddedFormOriginsTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns\ReportsEmbeddedFormOrigins;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MigrationApiException;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EmbeddedFormOrigins;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;

/**
 * Stands in for the import command, with the migration API and the page builder replaced.
 */
final class ReportsEmbeddedFormOriginsTestCommand
{
    use ReportsEmbeddedFormOrigins;

    /**
     * How many times the options payload was read.
     */
    public int $reads = 0;

    /**
     * Configure the stand-ins.
     *
     * @param  array<int|string, mixed>|MigrationApiException|null  $payload  The payload, a failure, or null for a file-sourced run
     * @param  ?list<string>  $destination  The destination's origins, or null when unavailable
     */
    public function __construct(
        private readonly array|MigrationApiException|null $payload,
        private readonly ?array $destination
    ) {}

    /**
     * Run the report.
     */
    public function run(): void
    {
        $this->reportEmbeddedFormOrigins();
    }

    /**
     * Read the configured payload, or throw the configured failure.
     *
     * @return ?array<int|string, mixed> The payload, or null for a file-sourced run
     *
     * @throws MigrationApiException When the stand-in is configured to fail
     */
    protected function readEmbeddedFormOriginsPayload(): ?array
    {
        $this->reads++;

        if ($this->payload instanceof MigrationApiException) {
            throw $this->payload;
        }

        return $this->payload;
    }

    /**
     * The configured destination origins.
     *
     * @return ?list<string> The origins, or null when unavailable
     */
    protected function readEmbeddedFormDestinationOrigins(): ?array
    {
        return $this->destination;
    }
}

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
    EmbeddedFormOrigins::clear();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    EmbeddedFormOrigins::clear();
});

/**
 * The source list warning the report wrote.
 *
 * @return list<mixed> The warnings
 */
function embeddedFormSourceWarnings(): array
{
    return array_values(ImportWarningManager::getWarnings('content', 'embedded_form_source_origins'));
}

it('reads nothing and reports nothing when the run imported no form with an origin', function (): void {
    $command = new ReportsEmbeddedFormOriginsTestCommand(['network_options' => []], []);
    $command->run();

    expect($command->reads)->toBe(0)
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
});

it('reports the source list a network serves', function (): void {
    EmbeddedFormOrigins::record('https://forms.example.org/x', 'about', null);

    $command = new ReportsEmbeddedFormOriginsTestCommand(
        ['network_options' => [EmbeddedFormOrigins::SOURCE_OPTION => ['forms.example.org']]],
        []
    );
    $command->run();

    expect($command->reads)->toBe(1)
        ->and(embeddedFormSourceWarnings())->toBe([['available' => true, 'origins' => ['https://forms.example.org']]])
        ->and(array_values(ImportWarningManager::getWarnings('content', 'embedded_form_origins_missing_from_destination')))->toHaveCount(1);
});

it('reports the source list as unavailable and why', function (array|MigrationApiException|null $payload, string $reason): void {
    EmbeddedFormOrigins::record('https://forms.example.org/x', 'about', null);

    new ReportsEmbeddedFormOriginsTestCommand($payload, ['https://forms.example.org'])->run();

    expect(embeddedFormSourceWarnings())->toBe([['available' => false, 'reason' => $reason]])
        ->and(array_values(ImportWarningManager::getWarnings('content', 'embedded_form_origins')))->toBe([
            ['origin' => 'https://forms.example.org', 'pages' => 1, 'on_source_list' => null, 'on_destination_list' => true],
        ]);
})->with([
    'file-sourced run' => [null, "This run read a WXR file, which carries no network options, so the source network's allowed origins are unknown."],
    'older migration API' => [['options' => []], "The migration API did not serve uamswp_embedded_forms_allowed_origins (it is older than v0.12.0), so the source network's allowed origins are unknown."],
    'failed read' => [new MigrationApiException('HTTP 503'), "The source network's allowed origins could not be read from the migration API: HTTP 503"],
]);
