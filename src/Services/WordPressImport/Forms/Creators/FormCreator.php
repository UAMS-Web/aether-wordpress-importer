<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Creators;

use Illuminate\Support\Str;
use Statamic\Facades\Form as FormFacade;
use Statamic\Forms\Form;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\FormFieldChanges;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\FormidableForms\FormBlueprintCreator as FormidableFormBlueprintCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\FormidableForms\FormidableFormsCoordinator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\GravityForms\FormBlueprintCreator as GravityFormBlueprintCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\GravityForms\FormConfigurationManager as GravityFormConfigurationManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\GravityForms\GravityFormsCoordinator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\GravityForms\UserRegistrationFeed;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\NinjaForms\FormBlueprintCreator as NinjaFormBlueprintCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\NinjaForms\NinjaFormsCoordinator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HtmlTagStripper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;

/**
 * Creates Statamic forms from WordPress form plugin JSON data.
 *
 * This class is responsible for:
 *   - Creating Statamic forms from any WordPress form plugin data
 *   - Mapping form data to Statamic form handles and titles
 *   - Writing the blueprint of an imported form, and reporting what a repeated import replaced
 *   - Providing a consistent interface for form creation across different plugins
 */
class FormCreator
{
    /**
     * Create a new FormCreator instance.
     *
     * @param  FormidableFormBlueprintCreator|GravityFormBlueprintCreator|NinjaFormBlueprintCreator|null  $blueprintCreator  Plugin-specific blueprint creator
     * @param  FormidableFormsCoordinator|GravityFormsCoordinator|NinjaFormsCoordinator|null  $coordinator  Plugin-specific coordinator
     */
    public function __construct(protected FormidableFormBlueprintCreator|GravityFormBlueprintCreator|NinjaFormBlueprintCreator|null $blueprintCreator = null, protected FormidableFormsCoordinator|GravityFormsCoordinator|NinjaFormsCoordinator|null $coordinator = null) {}

    /**
     * Create a Statamic form from WordPress form plugin JSON data.
     *
     * @param  array<int|string, mixed>  $formData  The WordPress form plugin form array (single form)
     * @param  string  $siteName  The Statamic site name (for display)
     * @param  string  $siteHandle  The Statamic site handle (for handle prefix)
     * @param  string  $pluginName  The form plugin name (e.g., 'gravity-forms', 'formidable-forms')
     * @param  ?list<array<string, mixed>>  $feeds  The form's add-on feeds as the migration
     *                                              API serves them, or null when they were not
     *                                              fetched. A Gravity Forms export carries no
     *                                              feeds, so this is their only source
     * @param  array<int|string, mixed>|null  $sourceForms  Every form in the export, not just this
     *                                                      one. A nested-form field names a sibling
     *                                                      form by id, and that form's fields are
     *                                                      reachable from nowhere else (wordpress-importer-archive#1156).
     *                                                      Null leaves such a reference unresolved
     *                                                      and reported
     * @return ?Form The created Statamic form or null on failure
     */
    public function createForm(
        array $formData,
        string $siteName,
        string $siteHandle,
        string $pluginName,
        ?array $feeds = null,
        ?array $sourceForms = null
    ): ?Form {
        // Get the form title based on the plugin
        $formTitle = $this->getFormTitle(
            $formData
        );

        // Ensure the form has a title
        if (($formTitle === null || $formTitle === '')) {
            return null;
        }

        // Strip HTML tags from form title
        $formTitle = HtmlTagStripper::strip($formTitle);

        // Build the Statamic form name: '{{Site Name}} — {{title}}'
        $name = $siteName.' — '.$formTitle;

        // Build the Statamic form handle: '{{site handle}}_{{form plugin}}_{{source form id}}_{{sluggified title}}'
        $sourceFormId = $formData['id'] ?? '';
        // Concatenation casts a scalar the same way, so dropping the cast changes no
        // handle; it keeps the variable a string for the static analysis.
        // @pest-mutate-ignore: RemoveStringCast
        $sourceFormId = \is_scalar($sourceFormId) ? (string) $sourceFormId : '';

        $handle = $siteHandle.'_'.$pluginName.'_'.$sourceFormId.'_'.Str::slug($formTitle);

        // Create a new Statamic form instance with the generated handle
        $form = FormFacade::make($handle);
        // FormFacade::make() always returns a Form, so the assertion only narrows the
        // facade's return type for the static analysis and cannot change a result.
        // InstanceOfToFalse fails the assertion only where `zend.assertions` is on;
        // where it is off the assertion is not compiled and the mutant cannot be seen.
        // @pest-mutate-ignore: InstanceOfToTrue, InstanceOfToFalse, RemoveFunctionCall
        assert($form instanceof Form);
        $form->title($name); // Set the form's display title

        // Carry the user-registration configuration, when this form has a live feed for it
        $registration = $this->userRegistrationFor($feeds);

        if ($registration !== null) {
            // Statamic's Form uses ContainsData: save() persists arbitrary keys and hydrate()
            // reads them back, so this round-trips without a host-app change. The consumer is
            // UAMS-Web/uams-statamic#208.
            $form->set('user_registration', $registration);
        }

        // Assign the form to the site it was imported for. statamic-multisite-forms reads this
        // key to decide where the form may render, and its own listener leaves a form that
        // already lists sites alone. The form is made fresh on every import, so a re-import
        // writes the same single entry rather than adding a second one.
        $form->set('sites', [$siteHandle]);

        // Save the new form to the Statamic forms repository
        $form->save();

        // Give the form the fields WordPress has now, on a repeated import too
        $this->writeFields($handle, $name, $siteHandle, $pluginName, $formData, $sourceForms);

        // Return the created Statamic form instance
        return $form;
    }

    /**
     * Write the form's blueprint from its WordPress fields, and report what that replaced.
     *
     * WordPress is where a form is maintained until a site's last import, so the blueprint an
     * earlier import wrote is replaced (#1361). The run's summary names each form whose fields
     * that changed. A form that has no fields in the source keeps the ones it has, since an
     * incomplete read looks the same as a form somebody emptied.
     *
     * @param  string  $handle  The form handle
     * @param  string  $name  The form's display title
     * @param  string  $siteHandle  The Statamic site handle
     * @param  string  $pluginName  The form plugin name
     * @param  array<int|string, mixed>  $formData  The WordPress form
     * @param  array<int|string, mixed>|null  $sourceForms  Every form in the export
     */
    private function writeFields(
        string $handle,
        string $name,
        string $siteHandle,
        string $pluginName,
        array $formData,
        ?array $sourceForms
    ): void {
        if ($this->blueprintCreator === null) {
            return;
        }

        // Read what an earlier import or an editor left, before it is replaced
        $existing = $this->blueprintCreator->getBlueprint($handle)?->contents();

        // Get the form fields if available
        $formFields = $formData['fields'] ?? [];

        if (! \is_array($formFields)) {
            $formFields = [];
        }

        $formId = $formData['id'] ?? null;
        $formId = \is_scalar($formId) ? (string) $formId : null;

        $form = [
            'plugin' => $pluginName,
            'form_id' => $formId,
            'form_handle' => $handle,
            'form_title' => $name,
        ];

        if ($formFields === []) {
            if ($existing === null) {
                $this->blueprintCreator->createBasicBlueprint($handle, $name);
            } elseif ((FormFieldChanges::between([], $existing)->added ?? []) !== []) {
                // Nothing to replace the fields with, so keep them and say so
                ImportWarningManager::addWarning('forms', 'form_fields_kept', $form + [
                    'reason' => 'The form has no fields in the source, so the site keeps the fields it has.',
                ]);
            }

            return;
        }

        $written = $this->blueprintCreator->createBlueprintWithFields(
            $handle,
            $name,
            $formFields,
            $pluginName,
            $formId,
            $siteHandle,
            $sourceForms,
            // Gravity Forms attaches uploads per notification, so a form with one
            // that attaches flags its file upload fields; Formidable flags per field
            $this->blueprintCreator instanceof GravityFormBlueprintCreator
                && GravityFormConfigurationManager::uploadsAttachToEmail($formData)
        );

        // A form's first import replaces nothing
        if ($existing === null) {
            return;
        }

        if (! $written) {
            ImportWarningManager::addWarning('forms', 'form_fields_kept', $form + [
                'reason' => 'The new fields could not be written, so the site keeps the fields it has. The log has the error.',
            ]);

            return;
        }

        // Compare what is stored now, so both sides went through the same file format
        $changes = FormFieldChanges::between($existing, $this->blueprintCreator->getBlueprint($handle)->contents());

        if ($changes instanceof FormFieldChanges) {
            ImportWarningManager::addWarning('forms', 'form_fields_replaced', $form + [
                'added' => $changes->added,
                'removed' => $changes->removed,
                'changed' => $changes->changed,
                'rearranged' => $changes->rearranged,
            ]);
        }
    }

    /**
     * Get the form title based on the plugin coordinator.
     *
     * Uses the coordinator's getFormTitleAttributeName() method to determine
     * which field contains the form title.
     *
     * @param  array<int|string, mixed>  $formData  The WordPress form plugin form array
     * @return ?string The form title or null if not found
     */
    private function getFormTitle(
        array $formData
    ): ?string {
        // Use coordinator if available
        if ($this->coordinator !== null) {
            $titleAttribute = $this->coordinator->getFormTitleAttributeName();
            $title = $formData[$titleAttribute] ?? null;

            return \is_string($title) ? $title : null;
        }

        // Return null if no coordinator or method available
        return null;
    }

    /**
     * The user-registration configuration for a form, or null when it registers nobody.
     *
     * Takes the migration API's feed payload for one form, because a Gravity Forms export
     * carries no feeds at all — the configuration is unreachable from the corpus. A form
     * with no feeds, or with only other add-ons' feeds, or with a disabled registration
     * feed, all resolve to null and import as ordinary forms.
     *
     * @param  ?list<array<string, mixed>>  $feeds  The form's feeds as the API serves them
     * @return ?array<string, mixed> The configuration to write, or null
     */
    private function userRegistrationFor(?array $feeds): ?array
    {
        if ($feeds === null) {
            return null;
        }

        foreach ($feeds as $feed) {
            $registration = UserRegistrationFeed::fromPayload($feed);

            if ($registration instanceof UserRegistrationFeed) {
                return $registration->toFormData();
            }
        }

        return null;
    }
}
