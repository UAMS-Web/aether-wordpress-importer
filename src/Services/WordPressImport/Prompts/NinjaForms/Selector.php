<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\NinjaForms;

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\BaseFormPluginSelector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders\NinjaFormsLoader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\NinjaForms\Validator as NinjaFormsValidator;

/**
 * Supplies Ninja Forms definitions from the migration API.
 */
class Selector extends BaseFormPluginSelector
{
    /**
     * Create a new Selector instance.
     *
     * @param  NinjaFormsValidator  $validator  Service for validating Ninja Forms definitions
     * @param  NinjaFormsLoader  $loader  The sourcing seam, shared with the command
     */
    public function __construct(
        NinjaFormsValidator $validator,
        NinjaFormsLoader $loader
    ) {
        // The loader is injected rather than built here, because the command configures its
        // source once the run's `--source` is known and a locally built one would be a
        // different instance (wordpress-importer-archive#810).
        parent::__construct(
            $validator,
            'NinjaForms',
            $loader
        );
    }
}
