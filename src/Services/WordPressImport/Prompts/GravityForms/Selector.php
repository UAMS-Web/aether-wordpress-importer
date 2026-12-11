<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\GravityForms;

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\BaseFormPluginSelector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\GravityForms\Validator as GravityFormsValidator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders\GravityFormsLoader;

/**
 * Supplies Gravity Forms definitions from the migration API.
 */
class Selector extends BaseFormPluginSelector
{
    /**
     * Create a new Selector instance.
     *
     * The loader is injected rather than constructed here, because the command configures
     * its source once the run's `--source` is known and a locally built one would be a
     * different instance (wordpress-importer-archive#809). That is the same reason `MinervaKbSettings\Selector`
     * receives its loader by injection.
     *
     * @param  GravityFormsValidator  $validator  Service for validating Gravity Forms definitions
     * @param  GravityFormsLoader  $loader  The sourcing seam, shared with the command
     */
    public function __construct(
        GravityFormsValidator $validator,
        GravityFormsLoader $loader
    ) {
        parent::__construct(
            $validator,
            'GravityForms',
            $loader
        );
    }
}
