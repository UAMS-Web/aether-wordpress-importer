<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client;

/**
 * Sources a form plugin's definitions from the migration API.
 *
 * **The migration API is the only source of form definitions (#77).** The file path that
 * read a committed export was deleted once every plugin had adopted the API, so every
 * consumer below this seam (`FormPluginCoordinator`, `FormConfigurationManagerTrait`,
 * `FieldtypeMappingTrait`) receives what the endpoint served, after `translateApiForm()`.
 *
 * **It is generic by construction because two more plugins adopt it.** The endpoint slug is
 * a constructor argument, so `wordpress-importer-archive#810` (Ninja) and `wordpress-importer-archive#811` (Formidable) supply `ninja` and
 * `formidable` and inherit the whole seam; what they do NOT inherit is the payload handling,
 * which genuinely differs per plugin and stays in their own mapping code.
 *
 * **It returns a plain list of forms.** The API serves `GFAPI::get_form()` output with no
 * envelope, and the list is filtered to arrays so the shape does not depend on the server
 * never adding a scalar.
 *
 * Mirrors `MinervaKbSettings\Loader`, including its singleton hazard: see
 * `clearMigrationApiSource()`.
 */
class MigrationApiFormLoader
{
    /**
     * The migration API client for this run, when one is configured.
     */
    private ?Client $client = null;

    /**
     * The network site id to read, when scoping is needed.
     */
    private ?int $site = null;

    /**
     * Create a loader for one form plugin.
     *
     * @param  string  $pluginName  The plugin name, for logging and operator-facing text
     * @param  string  $endpointSlug  The migration API forms slug, e.g. `gravity`
     */
    public function __construct(
        private readonly string $pluginName,
        private readonly string $endpointSlug,
    ) {}

    /**
     * Read this plugin's definitions from the migration API for this run.
     *
     * Supplied after construction, because the source is only known once the command has
     * parsed its options — the same idiom the entry creators and coordinators already use.
     *
     * @param  Client  $client  The migration API client
     * @param  int|null  $site  The network site id to read, when scoping is needed
     */
    public function setMigrationApiSource(
        Client $client,
        ?int $site = null
    ): void {
        $this->client = $client;
        $this->site = $site;
    }

    /**
     * Whether this run reads definitions from the migration API.
     *
     * The selector asks first: a run with no source has no definitions to read, and says so.
     *
     * @return bool True when a migration API source has been configured
     */
    public function hasMigrationApiSource(): bool
    {
        return $this->client instanceof Client;
    }

    /**
     * Remove this loader's source, so the run reads no definitions.
     *
     * The loader is a container singleton, so a source it was given outlives the run that
     * set it. One command per process makes that harmless in production; a second import in
     * the same process would otherwise inherit the first run's source and import forms on a
     * `--source=wxr` run. The command sets the source on **both** branches rather than only
     * the API one, so it describes the current run instead of a previous one.
     */
    public function clearMigrationApiSource(): void
    {
        $this->client = null;
        $this->site = null;
    }

    /**
     * Load this plugin's form definitions from the migration API.
     *
     * @param  Command  $command  Command instance for error reporting
     * @return array<int|string, mixed>|null The forms, or null when no source is configured or the read failed
     */
    public function load(
        Command $command
    ): ?array {
        // No source: there is nothing to read, and the selector has already said so
        if (! $this->client instanceof Client) {
            return null;
        }

        return $this->loadFromApi($this->client, $command);
    }

    /**
     * Read every form this plugin serves from the migration API.
     *
     * The client is the one `load()` has just found configured, passed in rather than read
     * again, so no check of it is needed here (#100).
     *
     * @param  Client  $client  The migration API client for this run
     * @param  Command  $command  Command instance for error reporting
     * @return array<int|string, mixed>|null The forms, or null when the read failed
     */
    private function loadFromApi(
        Client $client,
        Command $command
    ): ?array {
        $endpoint = 'forms/'.$this->endpointSlug;

        try {
            // The site is threaded through deliberately. Omitting it reads whatever the
            // addressed root serves by default, so a run scoped to site N would materialize
            // that site's content and then map its forms against another site's definitions
            // — with nothing on screen to distinguish the two.
            //
            // `paginate()` raises rather than returning a short read, so a truncated
            // response cannot be mistaken for a plugin with fewer forms.
            $forms = $client->paginate($endpoint, $this->site);
        } catch (\Throwable $throwable) {
            $command->error(
                "Could not read {$this->pluginName} definitions from the migration API: "
                .$throwable->getMessage()
            );

            Log::error(
                "MigrationApiFormLoader::loadFromApi: {$this->pluginName} read failed",
                [
                    'endpoint' => $endpoint,
                    'site' => $this->site,
                    'message' => $throwable->getMessage(),
                ]
            );

            return null;
        }

        // Keep only the form arrays. The API serves no envelope, so this drops nothing today;
        // it keeps the returned shape a list of forms rather than depending on the server
        // never adding a scalar.
        $definitions = \array_values(\array_filter(
            $forms,
            \is_array(...)
        ));

        // Per-plugin translation of the API payload into the shape the mapping consumes.
        // Identity for Gravity and Ninja, whose payloads already match it; Formidable
        // overrides it, because its endpoint serves a JSON shape the mapping was not written
        // against (wordpress-importer-archive#811). The mapping is never taught to cross this boundary.
        $definitions = \array_map(
            fn (array $form): array => $this->translateApiForm(
                $form,
                $command
            ),
            $definitions
        );

        $command->info(\sprintf(
            '  Read %d %s form definition(s) from the migration API.',
            \count($definitions),
            $this->pluginName
        ));

        return $definitions;
    }

    /**
     * Translate one API-sourced form into the shape the mapping consumes.
     *
     * The default is identity: Gravity and Ninja serve payloads that already match it, so
     * nothing is translated for them. Formidable overrides this because its
     * endpoint serves a genuinely different JSON shape (wordpress-importer-archive#811). Kept a hook rather than a
     * conditional so a plugin that needs no translation carries no Formidable-specific code.
     *
     * The command is passed so a translation can REPORT what the endpoint withheld rather
     * than drop it: the mapping cannot tell a member that was never served from one the
     * translation discarded, so the seam is the only place the difference is visible.
     *
     * @param  array<int|string, mixed>  $form  One form as the endpoint served it
     * @param  Command  $command  Command instance, for reporting what the translation cannot carry
     * @return array<int|string, mixed> The form in the mapping's expected shape
     */
    protected function translateApiForm(
        array $form,
        Command $command
    ): array {
        return $form;
    }
}
