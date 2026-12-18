<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\Concerns;

/**
 * Maps a TablePress options payload onto the Statamic table's fields.
 *
 * Holds `mapTableOptions()` and the typed readers it uses to take string, boolean
 * and integer values from the raw `_tablepress_table_options` payload.
 *
 * Carved out of `TablePressEntryCreator`, which uses it, so a change to one part is
 * mutated as its own file rather than with the whole class.
 */
trait MapsTablePressTableOptions
{
    /**
     * Maps a `_tablepress_table_options` payload onto the Statamic table fields.
     *
     * Covers the free-tier options (footers, striping, row hover, and the
     * DataTables sort / filter / paginate / info / scroll-x family) plus the
     * Premium "Tier 1" options whose Statamic fields landed in
     * `UAMS-Web/uams-statamic-archive#243`: Column Filter Dropdowns and Responsive
     * Tables stacking.
     *
     * The two Premium families sit on different sides of the DataTables gate.
     * Column Filter Dropdowns is a DataTables widget, so it can only apply when
     * `use_datatables` is on. Responsive Tables is a standalone TablePress
     * module, so stacking is mapped regardless.
     *
     * A companion field is written only when its toggle is on: the host fieldset
     * shows `column_filter_columns` and `responsive_stack_breakpoint` only when
     * their respective toggles equal true, so writing them otherwise stores data
     * the control panel can never reach.
     *
     * Any Premium feature the mapping could not carry is reported here too, once
     * the mapped result is known — see warnUnsupportedPremiumFeatures(), which
     * needs that result to tell a `responsive` mode that reached a field from one
     * that did not (wordpress-importer-archive#21).
     *
     * @param  array<int|string, mixed>  $tableOptions  Raw table options payload
     * @param  string  $entrySlug  The table's entry slug, for reporting context
     * @param  string  $postId  The WordPress post id, for reporting context
     * @return array<string, mixed> Statamic field values keyed by field handle
     */
    public function mapTableOptions(
        array $tableOptions,
        string $entrySlug = '',
        string $postId = ''
    ): array {
        $data = [];

        // Map the options that apply whether or not DataTables is enabled
        $data['last_row_footers'] = $this->getBooleanOption(
            $tableOptions,
            'table_foot',
            false
        );
        $data['striped'] = $this->getBooleanOption(
            $tableOptions,
            'alternating_row_colors',
            false
        );
        $data['row_hover_highlighting'] = $this->getBooleanOption(
            $tableOptions,
            'row_hover',
            false
        );

        $useDatatables = $this->getBooleanOption(
            $tableOptions,
            'use_datatables',
            false
        );

        if ($useDatatables) {
            // Enable DataTables features if applicable
            $data['sorting_enable'] = $this->getBooleanOption(
                $tableOptions,
                'datatables_sort',
                false
            );
            $data['search_enable'] = $this->getBooleanOption(
                $tableOptions,
                'datatables_filter',
                false
            );
            $data['pagination_enable'] = $this->getBooleanOption(
                $tableOptions,
                'datatables_paginate',
                false
            );
            $data['info_enable'] = $this->getBooleanOption(
                $tableOptions,
                'datatables_info',
                false
            );
            $data['horizontal_scroll_enable'] = $this->getBooleanOption(
                $tableOptions,
                'datatables_scrollx',
                false
            );

            // Set pagination options if enabled
            if ($this->getBooleanOption($tableOptions, 'datatables_paginate', false)) {
                $data['pagination_count'] = $this->getIntegerOption(
                    $tableOptions,
                    'datatables_paginate_entries',
                    10
                );
                $data['pagination_change_enable'] = $this->getBooleanOption(
                    $tableOptions,
                    'datatables_lengthchange',
                    false
                );
            }

            // Map the Premium Column Filter Dropdowns widget
            $data['column_filter_enable'] = $this->getBooleanOption(
                $tableOptions,
                'datatables_columnfilterwidgets',
                false
            );

            // Carry the filtered column letters only while the filter is on
            if ($data['column_filter_enable']) {
                $columns = $this->normalizeColumnList(
                    $this->getStringOption(
                        $tableOptions,
                        'datatables_columnfilterwidgets_columns'
                    )
                );

                // Skip a list that holds no usable column letters
                if ($columns !== '') {
                    $data['column_filter_columns'] = $columns;
                }
            }
        } else {
            // Disable DataTables features if not used
            $data['sorting_enable'] = false;
            $data['search_enable'] = false;
            $data['pagination_enable'] = false;
            $data['info_enable'] = false;
            $data['horizontal_scroll_enable'] = false;

            // Column Filter Dropdowns is a DataTables widget, so it cannot apply
            $data['column_filter_enable'] = false;
        }

        // ---
        // Map the Premium Responsive Tables module. Only the stacking modes get a
        // toggle: `scroll` is horizontal scrolling, which already has its own
        // field fed by `datatables_scrollx`, and `flip` transposes rather than
        // stacks. Across the 1392 tables in the export corpus the single
        // `responsive=scroll` table also sets `datatables_scrollx=true`, so
        // leaving `scroll` to that field loses nothing.
        // ---
        $responsive = \strtolower(
            \trim(
                $this->getStringOption(
                    $tableOptions,
                    'responsive'
                )
            )
        );
        // The needles are not numeric, so a loose comparison matches the strict one
        // @pest-mutate-ignore: TrueToFalse
        $data['responsive_stack_enable'] = \in_array(
            $responsive,
            [
                'modal',
                'collapse',
            ],
            true
        );

        // Carry the breakpoint only while stacking is on
        if ($data['responsive_stack_enable']) {
            $breakpoint = \strtolower(
                \trim(
                    $this->getStringOption(
                        $tableOptions,
                        'responsive_breakpoint'
                    )
                )
            );

            // ---
            // The Statamic field offers phone and tablet only, and TablePress
            // defaults this option to phone, so an unrecognized value falls back
            // rather than writing something the select cannot represent.
            // ---
            $data['responsive_stack_breakpoint'] = $breakpoint === 'tablet'
                ? 'tablet'
                : 'phone';
        }

        // Report anything Premium the mapping above could not carry
        $this->warnUnsupportedPremiumFeatures(
            $tableOptions,
            $data,
            $entrySlug,
            $postId
        );

        return $data;
    }

    /**
     * Normalizes a TablePress column-letter list for the Statamic text field.
     *
     * TablePress writes this list either bare (`A,C,D,E,I`) or spaced
     * (`A, C, D, E, F`) — both forms occur in the export corpus — while the
     * Statamic field expects bare comma-separated spreadsheet letters. Trims each
     * entry, drops the empty ones a stray or doubled separator leaves behind, and
     * rejoins.
     *
     * @param  string  $columns  Raw column list from the options payload
     * @return string Normalized list, or an empty string when nothing usable remains
     */
    private function normalizeColumnList(
        string $columns
    ): string {
        // Split on the separator TablePress writes between column letters
        $parts = \explode(
            ',',
            $columns
        );

        // Trim each entry and drop the empties a stray separator leaves behind
        $parts = \array_filter(
            \array_map(
                '\trim',
                $parts
            ),
            static fn (string $part): bool => $part !== ''
        );

        return \implode(
            ',',
            $parts
        );
    }

    /**
     * Retrieves a string option value from a TablePress options payload.
     *
     * @param  array<int|string, mixed>  $options  Raw table options payload
     * @param  string  $key  Option key to read
     * @param  string  $default  Fallback value when option is missing or invalid
     * @return string Normalized string option value
     */
    private function getStringOption(
        array $options,
        string $key,
        string $default = ''
    ): string {
        // Return default when option key is absent from the payload
        if (! isset($options[$key])) {
            return $default;
        }

        // Return string values as-is
        if (\is_string($options[$key])) {
            return $options[$key];
        }

        // Fallback for unsupported option value types
        return $default;
    }

    /**
     * Retrieves a boolean option value from a TablePress options payload.
     *
     * @param  array<int|string, mixed>  $options  Raw table options payload
     * @param  string  $key  Option key to read
     * @param  bool  $default  Fallback value when option is missing or invalid
     * @return bool Normalized boolean option value
     */
    private function getBooleanOption(
        array $options,
        string $key,
        bool $default
    ): bool {
        // Return default when option key is absent from the payload
        if (! isset($options[$key])) {
            return $default;
        }

        // Normalize scalar values to boolean and fallback for unsupported values
        return \is_scalar($options[$key]) ? (bool) $options[$key] : $default;
    }

    /**
     * Retrieves an integer option value from a TablePress options payload.
     *
     * @param  array<int|string, mixed>  $options  Raw table options payload
     * @param  string  $key  Option key to read
     * @param  int  $default  Fallback value when option is missing or invalid
     * @return int Normalized integer option value
     */
    private function getIntegerOption(
        array $options,
        string $key,
        int $default
    ): int {
        // Return default when option key is absent from the payload
        if (! isset($options[$key])) {
            return $default;
        }

        // Return integer values as-is
        if (\is_int($options[$key])) {
            return $options[$key];
        }

        // Convert digit-only string values to integers
        if (\is_string($options[$key]) && ctype_digit($options[$key])) {
            return (int) $options[$key];
        }

        // Fallback for unsupported option value types
        return $default;
    }
}
