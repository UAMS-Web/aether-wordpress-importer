<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\NinjaForms;

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\BaseFormPluginValidator;

/**
 * Validates the Ninja Forms definitions the migration API serves.
 */
class Validator extends BaseFormPluginValidator
{
    /**
     * Create a new Validator instance.
     */
    public function __construct()
    {
        parent::__construct('NinjaForms');
    }

    /**
     * Validate the structure of a single Ninja Forms form.
     *
     * Checks for the `settings` and `fields` keys every Ninja Forms definition carries.
     *
     * @param  mixed  $form  The form data to validate
     * @return bool True if the form structure is valid, false otherwise
     */
    protected function validateFormStructure(
        mixed $form
    ): bool {
        // Must be an array carrying the two keys every definition has.
        if (! \is_array($form) || ! isset($form['settings']) || ! isset($form['fields'])) {
            return false;
        }

        // Both must themselves be arrays; a scalar under either key is not a form.
        return \is_array($form['settings']) && \is_array($form['fields']);
    }
}
