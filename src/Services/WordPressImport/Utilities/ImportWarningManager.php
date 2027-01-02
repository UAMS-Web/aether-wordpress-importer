<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

/**
 * Manages import warnings throughout the WordPress import process.
 *
 * This class provides a centralized way to collect and display warnings
 * from various parts of the import process. Warnings are collected during
 * import and displayed at the end to provide a comprehensive summary.
 */
class ImportWarningManager
{
    /**
     * @var array<string, array<string, list<array<int|string, mixed>>>> Collection
     *                                                                   of warnings organized by category
     */
    private static array $warnings = [];

    /**
     * Add a warning to the collection.
     *
     * @param  string  $category  The warning category (e.g., 'forms', 'content', 'assets')
     * @param  string  $type  The warning type (e.g., 'unsupported_attributes', 'missing_files')
     * @param  array<int|string, mixed>  $data  The warning data
     */
    public static function addWarning(
        string $category,
        string $type,
        array $data
    ): void {
        self::$warnings[$category] ??= [];

        self::$warnings[$category][$type] ??= [];

        // Capture existing warnings for duplicate checks
        $existingWarnings = self::$warnings[$category][$type];

        // For unmapped_fieldtypes, check for duplicates before adding
        if ($category === 'forms' && $type === 'unmapped_fieldtypes') {
            $fieldType = $data['field_type'] ?? '';
            $formId = $data['form_id'] ?? null;

            // Check if we already have a warning for this fieldtype and form
            foreach ($existingWarnings as $existingWarning) {
                $existingFieldType = $existingWarning['field_type'] ?? '';
                $existingFormId = $existingWarning['form_id'] ?? null;

                if ($fieldType === $existingFieldType && $formId === $existingFormId) {
                    // Duplicate found, don't add this warning
                    return;
                }
            }
        } elseif ($category === 'forms' && $type === 'unsupported_attributes') {
            // For unsupported_attributes, check for duplicates before adding
            $fieldType = $data['field_type'] ?? '';
            $attributeName = $data['attribute_name'] ?? '';
            $formId = $data['form_id'] ?? null;

            // Check if we already have a warning for this fieldtype, attribute, and form
            foreach ($existingWarnings as $existingWarning) {
                $existingFieldType = $existingWarning['field_type'] ?? '';
                $existingAttributeName = $existingWarning['attribute_name'] ?? '';
                $existingFormId = $existingWarning['form_id'] ?? null;

                if ($fieldType === $existingFieldType && $attributeName === $existingAttributeName && $formId === $existingFormId) {
                    // Duplicate found, don't add this warning
                    return;
                }
            }
        } elseif ($category === 'forms' && $type === 'unmapped_subfields') {
            // For unmapped_subfields, check for duplicates before adding
            $fieldType = $data['field_type'] ?? '';
            $subfieldLabel = $data['subfield_label'] ?? '';
            $attributeName = $data['attribute_name'] ?? null;
            $formId = $data['form_id'] ?? null;

            // Check if we already have a warning for this fieldtype, subfield, attribute, and form
            foreach ($existingWarnings as $existingWarning) {
                $existingFieldType = $existingWarning['field_type'] ?? '';
                $existingSubfieldLabel = $existingWarning['subfield_label'] ?? '';
                $existingAttributeName = $existingWarning['attribute_name'] ?? null;
                $existingFormId = $existingWarning['form_id'] ?? null;

                if ($fieldType === $existingFieldType && $subfieldLabel === $existingSubfieldLabel && $attributeName === $existingAttributeName && $formId === $existingFormId) {
                    // Duplicate found, don't add this warning
                    return;
                }
            }
        } elseif ($category === 'content' && $type === 'malformed_shortcodes') {
            // For malformed_shortcodes, check for duplicates before adding
            $shortcodeName = $data['shortcode_name'] ?? '';
            $attributeName = $data['attribute'] ?? '';
            $original = $data['original'] ?? '';
            $pageUrl = $data['page_url'] ?? null;

            // The same content can be re-parsed by multiple processing passes, so
            // dedupe by entry + shortcode + attribute to avoid inflated occurrence counts.
            foreach ($existingWarnings as $existingWarning) {
                if (
                    ($existingWarning['shortcode_name'] ?? '') === $shortcodeName
                    && ($existingWarning['attribute'] ?? '') === $attributeName
                    && ($existingWarning['original'] ?? '') === $original
                    && ($existingWarning['page_url'] ?? null) === $pageUrl
                ) {
                    // Duplicate found, don't add this warning
                    return;
                }
            }
        } elseif ($category === 'content' && $type === 'unparseable_export_part') {
            // Every link looked up in a run reads the same parts, so a part that cannot
            // be parsed is reported once however many lookups hit it (#895)
            foreach ($existingWarnings as $existingWarning) {
                if (($existingWarning['part'] ?? '') === ($data['part'] ?? '')) {
                    // Duplicate found, don't add this warning
                    return;
                }
            }
        } elseif ($category === 'content' && $type === 'unaddressed_shortcodes') {
            // For unaddressed_shortcodes, check for duplicates before adding
            // Content reaches more than one processing pass, so the same shortcode on
            // the same page is reported once (#120)
            foreach ($existingWarnings as $existingWarning) {
                if (
                    ($existingWarning['shortcode_name'] ?? '') === ($data['shortcode_name'] ?? '')
                    && ($existingWarning['original'] ?? '') === ($data['original'] ?? '')
                    && ($existingWarning['site'] ?? '') === ($data['site'] ?? '')
                    && ($existingWarning['page_slug'] ?? null) === ($data['page_slug'] ?? null)
                    && ($existingWarning['page_link'] ?? '') === ($data['page_link'] ?? '')
                ) {
                    // Duplicate found, don't add this warning
                    return;
                }
            }
        } elseif ($category === 'content' && $type === 'images_beside_shortcodes') {
            // For images_beside_shortcodes, check for duplicates before adding
            // Content reaches more than one processing pass, so the same image on
            // the same page is reported once
            foreach ($existingWarnings as $existingWarning) {
                if (
                    ($existingWarning['content_snippet'] ?? '') === ($data['content_snippet'] ?? '')
                    && ($existingWarning['site'] ?? '') === ($data['site'] ?? '')
                    && ($existingWarning['page_slug'] ?? '') === ($data['page_slug'] ?? '')
                    && ($existingWarning['page_link'] ?? '') === ($data['page_link'] ?? '')
                ) {
                    // Duplicate found, don't add this warning
                    return;
                }
            }
        } elseif ($category === 'content' && $type === 'images_not_imported') {
            // For images_not_imported, check for duplicates before adding
            // Content reaches more than one processing pass, so the same image on
            // the same page is reported once (#492)
            foreach ($existingWarnings as $existingWarning) {
                if (
                    ($existingWarning['content_snippet'] ?? '') === ($data['content_snippet'] ?? '')
                    && ($existingWarning['page_link'] ?? '') === ($data['page_link'] ?? '')
                ) {
                    // Duplicate found, don't add this warning
                    return;
                }
            }
        } elseif ($category === 'content' && $type === 'links_to_dropped_ids') {
            // A link reaches the report once per pass that recorded it, so the same
            // link on the same page is reported once (#502)
            foreach ($existingWarnings as $existingWarning) {
                if (
                    ($existingWarning['link'] ?? '') === ($data['link'] ?? '')
                    && ($existingWarning['page_link'] ?? '') === ($data['page_link'] ?? '')
                ) {
                    // Duplicate found, don't add this warning
                    return;
                }
            }
        } elseif ($category === 'content' && $type === 'missing_reusable_blocks') {
            // Each content type's pass can reference the same absent block, so a block
            // missing from a site's export is reported once per run (#918)
            foreach ($existingWarnings as $existingWarning) {
                if (
                    ($existingWarning['post_id'] ?? '') === ($data['post_id'] ?? '')
                    && ($existingWarning['site'] ?? '') === ($data['site'] ?? '')
                ) {
                    // Duplicate found, don't add this warning
                    return;
                }
            }
        } elseif ($category === 'content' && $type === 'find_a_doc_unresolved_post') {
            // A page's blocks, and each pass over them, can name the same post, so a post
            // no entry carries is reported once per page (#914)
            foreach ($existingWarnings as $existingWarning) {
                if (
                    ($existingWarning['post_type'] ?? '') === ($data['post_type'] ?? '')
                    && ($existingWarning['post_id'] ?? '') === ($data['post_id'] ?? '')
                    && ($existingWarning['site'] ?? '') === ($data['site'] ?? '')
                    && ($existingWarning['page_url'] ?? null) === ($data['page_url'] ?? null)
                ) {
                    // Duplicate found, don't add this warning
                    return;
                }
            }
        } elseif (
            $category === 'content'
            && (
                $type === 'find_a_doc_unresolved_term'
                || $type === 'find_a_doc_revision_resolved'
                || $type === 'picture_links_not_kept'
                || $type === 'picture_links_without_name'
            )
        ) {
            // A page's blocks can name the same region or location type, so a term nothing
            // carries is reported once per page (#931), and so is a revision resolved through its parent (#1068).
            // More than one pass can read the same linked picture (#1406)
            if (\in_array($data, $existingWarnings, true)) {
                return;
            }
        } elseif ($category === 'content' && \str_starts_with($type, 'embedded_form_')) {
            // An embedded form block can be read by more than one pass over the same
            // content, so the same report about the same block is recorded once (#731)
            if (\in_array($data, $existingWarnings, true)) {
                return;
            }
        } elseif ($category === 'content' && $type === 'images_in_table_cells') {
            // For images_in_table_cells, check for duplicates before adding
            // Content reaches more than one processing pass, so the same table on
            // the same page is reported once (#396)
            foreach ($existingWarnings as $existingWarning) {
                if (
                    ($existingWarning['content_snippet'] ?? '') === ($data['content_snippet'] ?? '')
                    && ($existingWarning['page_link'] ?? '') === ($data['page_link'] ?? '')
                ) {
                    // Duplicate found, don't add this warning
                    return;
                }
            }
        }

        // Add the warning data to the appropriate category and type
        self::$warnings[$category][$type][] = $data;

        // Clean up variables to free up memory
        unset(
            $fieldType,
            $formId,
            $attributeName,
            $subfieldLabel,
            $shortcodeName,
            $original,
            $pageUrl,
            $existingWarning,
            $existingFieldType,
            $existingFormId,
            $existingAttributeName,
            $existingSubfieldLabel
        );
    }

    /**
     * Get all warnings for a specific category and type.
     *
     * @param  string  $category  The warning category
     * @param  string  $type  The warning type
     * @return array<int|string, mixed> Array of warnings
     */
    public static function getWarnings(
        string $category,
        string $type
    ): array {
        if (! isset(self::$warnings[$category][$type])) {
            return [];
        }

        return self::$warnings[$category][$type];
    }

    /**
     * Get all warnings for a specific category.
     *
     * @param  string  $category  The warning category
     * @return array<int|string, mixed> Array of warnings organized by type
     */
    public static function getWarningsByCategory(
        string $category
    ): array {
        if (! isset(self::$warnings[$category])) {
            return [];
        }

        return self::$warnings[$category];
    }

    /**
     * Get all warnings.
     *
     * @return array<int|string, mixed> All warnings organized by category and type
     */
    public static function getAllWarnings(): array
    {
        return self::$warnings;
    }

    /**
     * Check if there are any warnings.
     *
     * @return bool True if there are warnings, false otherwise
     */
    public static function hasWarnings(): bool
    {
        return self::$warnings !== [];
    }

    /**
     * Get the total count of all warnings.
     *
     * @return int Total warning count
     */
    public static function getWarningCount(): int
    {
        // Initialize warning count
        $count = 0;

        // Iterate through each warning category
        foreach (self::$warnings as $category) {
            // Iterate through each warning type in the category
            foreach ($category as $type) {
                // Add the number of warnings of this type to the total count
                $count += \count($type);
            }
        }

        // Return the total warning count
        return $count;
    }

    /**
     * Clear all warnings.
     */
    public static function clearWarnings(): void
    {
        self::$warnings = [];
    }

    /**
     * Clear warnings for a specific category.
     *
     * @param  string  $category  The warning category to clear
     */
    public static function clearWarningsByCategory(
        string $category
    ): void {
        unset(self::$warnings[$category]);
    }

    /**
     * Clear warnings for a specific category and type.
     *
     * @param  string  $category  The warning category
     * @param  string  $type  The warning type
     */
    public static function clearWarningsByCategoryAndType(
        string $category,
        string $type
    ): void {
        if (! isset(self::$warnings[$category])) {
            return;
        }

        unset(self::$warnings[$category][$type]);
    }
}
