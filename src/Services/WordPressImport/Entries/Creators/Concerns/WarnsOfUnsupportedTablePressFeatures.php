<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\Concerns;

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;

/**
 * Reports the TablePress Premium features that have no destination on the Statamic table.
 *
 * Holds the list of those features, the check for whether one is switched on, and
 * the warning raised for each one that is. It reads options through
 * `getStringOption()`, which `MapsTablePressTableOptions` provides.
 *
 * Carved out of `TablePressEntryCreator`, which uses it, so a change to one part is
 * mutated as its own file rather than with the whole class.
 */
trait WarnsOfUnsupportedTablePressFeatures
{
    /**
     * TablePress Premium feature gates with no destination on the Statamic table.
     *
     * Keyed by the `_tablepress_table_options` key that switches the feature on,
     * valued by the name TablePress gives it in its own UI so a warning reads the
     * way an editor's TablePress screen does.
     *
     * The two Premium modules that DO have destinations — Column Filter Dropdowns
     * (`datatables_columnfilterwidgets`) and Responsive Tables stacking
     * (`responsive`) — are deliberately absent: mapTableOptions() imports both.
     * `responsive` is still checked separately, because only two of its four modes
     * reach a Statamic field.
     *
     * Corpus state (1,392 tables carrying an options payload, measured 2026-08-03):
     * every gate below is off everywhere except `datatables_column_filter`, set to
     * `input` on one table, and `datatables_columnfilterwidgets_group_terms` on
     * another. Premium options appear on 24 tables across 3 sites at all (wordpress-importer-archive#21).
     *
     * @var array<string, string>
     */
    private const array UNSUPPORTED_PREMIUM_FEATURES = [
        'datatables_auto_filter' => 'Automatic Filtering',
        'datatables_buttons' => 'Export Buttons',
        'datatables_column_filter' => 'Individual Column Filtering',
        'datatables_columnfilterwidgets_group_terms' => 'Column Filter Dropdowns (grouped terms)',
        'datatables_custom_commands' => 'Custom DataTables Commands',
        'datatables_fixedcolumns' => 'Fixed Columns',
        'datatables_fixedheader' => 'Fixed Header',
        'datatables_fuzzysearch' => 'Fuzzy Search',
        'datatables_inverted_filter' => 'Inverted Filtering',
        'datatables_pagination_loadmore_button' => 'Load More Button',
        'datatables_scrollx_buttons' => 'Horizontal Scrolling Buttons',
        'datatables_searchbuilder' => 'Search Builder',
        'datatables_searchhighlight' => 'Search Highlighting',
        'datatables_serverside_processing' => 'Server-side Processing',
        'filter' => 'Row Filtering',
        'responsive_scroll_buttons' => 'Responsive Scrolling Buttons',
        'row_highlight' => 'Cell Highlighting',
    ];

    /**
     * Reports TablePress Premium features a table enables that Statamic cannot express.
     *
     * `UAMS-Web/uams-statamic-archive#243` shipped destinations for two Premium modules —
     * Column Filter Dropdowns and Responsive Tables stacking — both mapped by
     * mapTableOptions(). Every other Premium module is a feature the imported table
     * silently loses, so an enabled one is named here rather than disappearing.
     *
     * Only the feature *gates* are listed. Premium writes a great many companion
     * options that carry a non-empty default whether or not their feature is on
     * (`datatables_column_filter_position` is `table_head` on all 14 corpus tables
     * that have it, `responsive_breakpoint` on all 14, and the fuzzy-search
     * threshold on all 10) — warning on those would report every Premium table as
     * broken while telling an editor nothing.
     *
     * Measured over the 1,392 corpus tables carrying an options payload, this fires
     * twice: one table sets `datatables_column_filter` to `input`, and one groups
     * its column-filter terms.
     *
     * @param  array<int|string, mixed>  $tableOptions  Raw table options payload
     * @param  array<string, mixed>  $mapped  The Statamic field values mapTableOptions() produced
     * @param  string  $entrySlug  The table's entry slug, for identifying the table
     * @param  string  $postId  The WordPress post id, for identifying the table
     */
    public function warnUnsupportedPremiumFeatures(
        array $tableOptions,
        array $mapped,
        string $entrySlug,
        string $postId
    ): void {
        // Report each unsupported Premium feature this table switched on
        foreach (self::UNSUPPORTED_PREMIUM_FEATURES as $option => $feature) {
            if (! $this->isPremiumFeatureEnabled($tableOptions, $option)) {
                continue;
            }

            ImportWarningManager::addWarning(
                'content',
                'unsupported_table_features',
                [
                    'table_slug' => $entrySlug,
                    'post_id' => $postId,
                    'option' => $option,
                    'feature' => $feature,
                    'reason' => \sprintf(
                        'The TablePress Premium "%s" feature has no field on the Statamic '
                            .'table, so it was not imported and needs a manual port.',
                        $feature
                    ),
                ]
            );
        }

        // ---
        // Report a responsive mode that reached no Statamic field. `modal` and
        // `collapse` become the stacking toggle and `scroll` is meant to be carried
        // by `horizontal_scroll_enable`, while `flip` transposes the table into a
        // column-per-row layout that nothing here can express.
        //
        // `scroll` is only ACTUALLY carried when the table separately enables the
        // DataTables horizontal scroll, because that is the only thing feeding
        // `horizontal_scroll_enable` — a table that sets `responsive=scroll` with
        // `use_datatables` off, or with `datatables_scrollx` off, declares
        // horizontal scrolling and gets none. So the test is what the mapping
        // PRODUCED, not which mode was requested.
        // ---
        $responsive = \strtolower(
            \trim(
                $this->getStringOption(
                    $tableOptions,
                    'responsive'
                )
            )
        );

        $responsiveCarried = match ($responsive) {
            'modal', 'collapse' => ($mapped['responsive_stack_enable'] ?? false) === true,
            'scroll' => ($mapped['horizontal_scroll_enable'] ?? false) === true,
            default => false,
        };

        // An empty value is the module being off, which loses nothing
        if (
            $responsive !== ''
            && ! $responsiveCarried
        ) {
            ImportWarningManager::addWarning(
                'content',
                'unsupported_table_features',
                [
                    'table_slug' => $entrySlug,
                    'post_id' => $postId,
                    'option' => 'responsive',
                    'feature' => \sprintf(
                        'Responsive Tables (%s mode)',
                        $responsive
                    ),
                    'reason' => 'The Statamic table offers stacking and horizontal '
                        .'scrolling only, so this responsive mode was not imported and '
                        .'needs a manual port.',
                ]
            );
        }
    }

    /**
     * Determines whether a TablePress Premium feature gate is switched on.
     *
     * TablePress serializes these gates inconsistently — a real boolean for the
     * DataTables extensions (`datatables_searchhighlight`), an empty string for the
     * off state of the string-valued ones (`datatables_column_filter` is `''` when
     * off and `input` when on), and occasionally `'0'`. Everything that is not one
     * of those off-states counts as on.
     *
     * @param  array<int|string, mixed>  $tableOptions  Raw table options payload
     * @param  string  $option  The option key to test
     * @return bool True when the feature is switched on
     */
    private function isPremiumFeatureEnabled(
        array $tableOptions,
        string $option
    ): bool {
        // An absent option is the feature not being present at all
        if (! \array_key_exists($option, $tableOptions)) {
            return false;
        }

        $value = $tableOptions[$option];

        // A non-scalar payload is not a gate value; treat it as off
        if (! \is_scalar($value)) {
            return false;
        }

        // Normalize the string and numeric off-states TablePress writes
        return ! \in_array(
            \strtolower(\trim((string) $value)),
            [
                '',
                '0',
                'false',
            ],
            true
        );
    }
}
