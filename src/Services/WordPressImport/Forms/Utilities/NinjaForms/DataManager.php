<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\NinjaForms;

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\BaseDataManager;

/**
 * Manages Ninja Forms data storage and retrieval.
 *
 * This class extends BaseDataManager to provide Ninja Forms-specific
 * data management functionality.
 *
 * Follows the Single Responsibility Principle by focusing solely on
 * data management operations.
 *
 * Unlike the Gravity Forms and Formidable Forms stores, which hold the served list, this
 * store is keyed by the referenced form ID each served form is bound to.
 */
class DataManager extends BaseDataManager
{
    /**
     * Create a new DataManager instance.
     */
    public function __construct()
    {
        parent::__construct('NinjaForms');
    }

    /**
     * Set the loaded Ninja Forms data.
     *
     * @param  array<int|string, mixed>|null  $forms  The bound Ninja Forms definitions, keyed by form ID
     */
    public function setNinjaFormsData(
        ?array $forms
    ): void {
        $this->setFormsData($forms);
    }

    /**
     * Get the loaded Ninja Forms data.
     *
     * @return array<int|string, mixed>|null The bound Ninja Forms definitions, keyed by form ID
     */
    public function getNinjaFormsData(): ?array
    {
        return $this->getFormsData();
    }

    /**
     * Clear the Ninja Forms data.
     *
     * Useful for resetting between different import sessions.
     */
    public function clearNinjaFormsData(): void
    {
        $this->clearFormsData();
    }

    /**
     * Store one served form against the referenced form ID it was bound to.
     *
     * The form is normalized on the way in, because the shared creation engine was
     * built around the Gravity Forms and Formidable Forms shape — a flat form array
     * carrying its own `id` and a top-level `title`. A Ninja Forms definition keeps its title
     * under `settings`, and both gaps fail silently rather than loudly:
     *
     * - **No `id`.** The availability filter in FormPluginCoordinator reads exactly that
     *   key off each stored form to decide which referenced IDs it can import, so an
     *   unstamped form filters every Ninja Forms ID out and imports nothing.
     * - **No top-level `title`.** FormCreator::getFormTitle() reads the title attribute
     *   off the top level and returns null when it is missing, and createForm() returns
     *   null on a null title — so the form is skipped with no error.
     *
     * Lifting `settings` to the top level fixes the second and any sibling setting the
     * engine reads the same way. The original `settings` array is left in place, and the
     * form's own keys win the merge, so nothing the form carries is displaced.
     *
     * @param  int|string  $formId  The referenced form ID this form is bound to
     * @param  array<int|string, mixed>  $form  The served form definition
     */
    public function addNinjaForm(
        int|string $formId,
        array $form
    ): void {
        // Preserve any forms already bound in this run.
        $forms = $this->getFormsData() ?? [];

        $settings = $form['settings'] ?? null;

        // Lift the settings envelope so the shared engine can read `title` and friends.
        if (\is_array($settings)) {
            $form = \array_merge($settings, $form);
        }

        // Stamp the binding ID so the form is attributed downstream.
        $form['id'] = $formId;

        $forms[$formId] = $form;

        $this->setFormsData($forms);
    }

    /**
     * Get the form bound to a given form ID.
     *
     * @param  int|string  $formId  The detected form ID
     * @return array<int|string, mixed>|null The form, or null when none was bound
     */
    public function getNinjaForm(
        int|string $formId
    ): ?array {
        // Reads as null both when nothing has been bound yet in this run and when
        // nothing was bound for this form.
        $form = $this->getFormsData()[$formId] ?? null;

        return \is_array($form) ? $form : null;
    }
}
