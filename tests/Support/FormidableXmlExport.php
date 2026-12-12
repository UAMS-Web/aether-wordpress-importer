<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Tests\Support;

use RuntimeException;
use SimpleXMLElement;

/**
 * Reads a Formidable Forms XML export into the form array the importer's mapping consumes.
 *
 * The importer read these exports itself until #77 made the migration API the only source
 * of form definitions. Tests still read them: the corpus audits replay real exports, and the
 * sourcing tests compare what the API path hands the mapping with what an export carries.
 * This is the parsing that path did, moved here, so those comparisons keep the baseline
 * they were written against.
 *
 * #690 kept it on purpose, when the form-audit fixtures moved to the API shape. Its two
 * readers need the export shape itself: `FormidableFormsSourcingTest` proves an API-sourced
 * form reaches the mapping as the export did, the shape the Formidable mapping was written
 * against, so converting `xml-form3.xml` would remove the side it compares against; and
 * `FormidableRealImportSpotCheckTest` replays the private exports corpus, which holds XML.
 *
 * It throws rather than returning null, because a fixture that does not read is a broken
 * test, not an input to report.
 */
final class FormidableXmlExport
{
    /**
     * Read the export at a path.
     *
     * @param  string  $path  The export to read
     * @return list<array<string, mixed>> The forms, in document order
     */
    public static function read(
        string $path
    ): array {
        $contents = @\file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException("Cannot read the Formidable Forms export at {$path}.");
        }

        return self::parse($contents);
    }

    /**
     * Parse an export's XML.
     *
     * @param  string  $contents  The export's XML
     * @return list<array<string, mixed>> The forms, in document order
     */
    public static function parse(
        string $contents
    ): array {
        $xml = \simplexml_load_string($contents);

        if ($xml === false) {
            throw new RuntimeException('The Formidable Forms export is not well-formed XML.');
        }

        // Collect each action view under its parent form's id, which its menu_order names
        $viewsByFormId = [];

        foreach ($xml->view as $view) {
            if ((string) $view->post_type !== 'frm_form_actions') {
                continue;
            }

            // Capture every child node, so the mapping sees every key the export carries
            $viewData = [];

            foreach ($view->children() as $child) {
                $viewData[$child->getName()] = (string) $child;
            }

            $viewsByFormId[(int) $view->menu_order][] = $viewData;
        }

        return self::parseForms($xml, $viewsByFormId);
    }

    /**
     * Read each `<form>` and its `<field>` children, casting each value to its type, and
     * attach the form's action views.
     *
     * @param  SimpleXMLElement  $xml  The parsed export
     * @param  array<int, list<array<string, string>>>  $viewsByFormId  Each form's action views, by form id
     * @return list<array<string, mixed>> The forms, in document order
     */
    private static function parseForms(
        SimpleXMLElement $xml,
        array $viewsByFormId
    ): array {
        $forms = [];

        foreach ($xml->form as $form) {
            $formId = (int) $form->id;

            $formData = [
                'id' => $formId,
                'name' => (string) $form->name,
                'description' => (string) $form->description,
                'created_at' => (string) $form->created_at,
                'logged_in' => (int) $form->logged_in,
                'is_template' => (int) $form->is_template,
                'editable' => (int) $form->editable,
                'options' => (string) $form->options,
                'status' => (string) $form->status,
                'parent_form_id' => (int) $form->parent_form_id,
                'fields' => [],
            ];

            foreach ($form->field as $field) {
                $formData['fields'][] = [
                    'id' => (int) $field->id,
                    'field_key' => (string) $field->field_key,
                    'name' => (string) $field->name,
                    'description' => (string) $field->description,
                    'type' => (string) $field->type,
                    'default_value' => (string) $field->default_value,
                    'field_order' => (int) $field->field_order,
                    'form_id' => (int) $field->form_id,
                    'required' => (int) $field->required,
                    'options' => (string) $field->options,
                    'field_options' => (string) $field->field_options,
                ];
            }

            // Views come after fields, the key order the importer's file path produced
            $formData['views'] = $viewsByFormId[$formId] ?? [];

            $forms[] = $formData;
        }

        return $forms;
    }
}
