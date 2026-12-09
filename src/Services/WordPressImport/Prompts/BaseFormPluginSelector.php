<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders\MigrationApiFormLoader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;

/**
 * Base class for form plugin selectors.
 *
 * A selector supplies one form plugin's definitions to the run. The migration API is the
 * only source (#77): definitions live in plugin tables rather than in the content, so a
 * `--source=wxr` run has none to offer, and the selector says so rather than asking for a
 * file.
 */
abstract class BaseFormPluginSelector
{
    /**
     * Create a new BaseFormPluginSelector instance.
     *
     * @param  BaseFormPluginValidator  $validator  Service for validating form plugin data
     * @param  string  $pluginName  The name of the plugin, for operator-facing text
     * @param  MigrationApiFormLoader  $loader  The plugin's migration API sourcing seam
     */
    public function __construct(
        protected BaseFormPluginValidator $validator,
        protected string $pluginName,
        protected MigrationApiFormLoader $loader
    ) {}

    /**
     * Report whether this selector's run is sourced from the migration API.
     *
     * @return bool True when an API source is configured on this selector's loader
     */
    public function hasMigrationApiSource(): bool
    {
        return $this->loader->hasMigrationApiSource();
    }

    /**
     * Supply this plugin's form definitions for the run.
     *
     * @param  InputInterface  $input  Console input interface
     * @param  OutputInterface  $output  Console output interface
     * @param  Command  $command  Command instance
     * @return array<int|string, mixed>|null The forms data, or null when none can be supplied
     */
    public function select(
        InputInterface $input,
        OutputInterface $output,
        Command $command
    ): ?array {
        // A run that is not sourced from the API has no form definitions: say so on screen
        // and in the run's summary, because the content still references these forms
        if (! $this->hasMigrationApiSource()) {
            $command->warn(
                "{$this->pluginName} form definitions are read from the migration API, so this run imports none. "
                .'Run the import with --source=api to import them.'
            );

            ImportWarningManager::addWarning(
                'forms',
                'definitions_not_sourced',
                ['plugin' => $this->pluginName]
            );

            return null;
        }

        $forms = $this->loader->load($command);

        // The loader has already reported a failed read
        if ($forms === null) {
            return null;
        }

        // A read that holds no usable definition imports no forms, so the run's summary says so
        if (! $this->validator->validate($forms)) {
            $command->error(
                "The migration API returned no usable {$this->pluginName} form definitions."
            );

            Log::error(
                "{$this->pluginName}\\Selector::select: The migration API returned no usable {$this->pluginName} form definitions",
                ['plugin' => $this->pluginName, 'definitions' => \count($forms)]
            );

            ImportWarningManager::addWarning(
                'forms',
                'definitions_unusable',
                ['plugin' => $this->pluginName, 'definitions' => \count($forms)]
            );

            return null;
        }

        return $forms;
    }
}
