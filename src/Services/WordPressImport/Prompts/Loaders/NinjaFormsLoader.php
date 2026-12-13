<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders;

/**
 * The Ninja Forms sourcing seam (wordpress-importer-archive#810).
 *
 * The endpoint serves each form in the shape a `.nff` export holds, plus the `id` the
 * export lacks, so nothing is translated; content references `[ninja_form id=N]`, and the
 * handler binds each reference to the served form with that id.
 */
class NinjaFormsLoader extends MigrationApiFormLoader
{
    /**
     * Create the Ninja Forms loader.
     */
    public function __construct()
    {
        parent::__construct(
            'NinjaForms',
            'ninja'
        );
    }
}
