<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\Concerns;

use Illuminate\Support\Facades\Log;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LogContextHelper;

/**
 * Filters the rows and columns a TablePress table hides from its table data.
 *
 * Reads the `_tablepress_table_visibility` payload, checks its shape, and removes
 * the rows and columns marked hidden (0) from the table data.
 *
 * Carved out of `TablePressEntryCreator`, which uses it, so a change to one part is
 * mutated as its own file rather than with the whole class.
 */
trait FiltersTablePressVisibility
{
    /**
     * Filters hidden rows and columns from table data based on visibility settings.
     *
     * Removes rows and columns marked as hidden (0) in the visibility array.
     * Logs warnings for invalid visibility data and provides detailed information
     * about the filtering process for debugging purposes. Handles cases where
     * a header row was added programmatically by adjusting visibility indices.
     *
     * @param  list<array{cells: list<mixed>}>  $tableData  The table data array with 'cells' structure
     * @param  array{rows: array<int, int>, columns: array<int, int>}  $visibility  The visibility
     *                                                                              data with row and column arrays
     * @param  string  $entrySlug  The entry slug for logging context
     * @param  string  $postId  The WordPress post ID for logging context
     * @param  bool  $addedHeaderRow  Whether a header row was added programmatically
     * @return list<array{cells: list<mixed>}> The filtered table data
     */
    private function filterHiddenRowsAndColumns(
        array $tableData,
        array $visibility,
        string $entrySlug,
        string $postId,
        bool $addedHeaderRow
    ): array {
        // Extract rows visibility array from visibility data
        $rowsVisibility = $visibility['rows'];

        // Extract columns visibility array from visibility data
        $columnsVisibility = $visibility['columns'];

        // Check if visibility arrays contain only valid values (0 or 1)
        if (
            ! $this->isValidVisibilityArray($rowsVisibility)
            || ! $this->isValidVisibilityArray($columnsVisibility)
        ) {
            // Enhance log context with entry information
            $logData = LogContextHelper::enhanceWithEntryContext(
                [
                    'rows_visibility' => $rowsVisibility,
                    'columns_visibility' => $columnsVisibility,
                    'expected_values' => [0, 1],
                ]
            );

            // Log warning about invalid values and return original data
            Log::warning(
                LogContextHelper::formatMessageWithEntry(
                    "TablePressEntryCreator::filterHiddenRowsAndColumns: Invalid visibility values for table '$entrySlug' (ID: $postId)",
                    $logData['page_url']
                ),
                $logData['context']
            );

            // Return original table data unchanged
            return $tableData;
        }

        // Calculate original table dimensions for logging purposes
        $originalRowCount = \count($tableData);

        // Calculate original column count from first row; the caller only passes a table with rows
        $originalColumnCount = \count($tableData[0]['cells']);

        // Initialize array to store filtered table data
        $filteredTableData = [];

        // Loop through each row in the original table data
        foreach ($tableData as $rowIndex => $row) {
            // Calculate the visibility index, accounting for added header row
            $visibilityIndex = $addedHeaderRow ? $rowIndex - 1 : $rowIndex;

            // Check if this is the added header row
            if (
                $addedHeaderRow
                && $rowIndex === 0
            ) {
                // Always include added header row in filtered data
                $filteredTableData[] = $row;

                // Skip visibility check for added header row
                continue;
            }

            // Check if this row should be visible (1) or hidden (0)
            if (
                isset($rowsVisibility[$visibilityIndex])
                && $rowsVisibility[$visibilityIndex] === 1
            ) {
                // Row is visible, keep it
                $filteredTableData[] = $row;
            }
        }

        // Loop through each row in the filtered table data to filter columns
        foreach ($filteredTableData as $rowIndex => $row) {
            // Initialize array to store visible cells for this row
            $filteredCells = [];

            // Loop through each cell in the current row
            foreach ($row['cells'] as $columnIndex => $cell) {
                // Check if this column should be visible (1) or hidden (0)
                if (
                    isset($columnsVisibility[$columnIndex])
                    && $columnsVisibility[$columnIndex] === 1
                ) {
                    // Column is visible, keep the cell
                    $filteredCells[] = $cell;
                }
            }

            // Update the row with only visible cells
            $filteredTableData[$rowIndex]['cells'] = $filteredCells;
        }

        // Calculate filtered table dimensions for logging purposes
        $filteredRowCount = \count($filteredTableData);

        // Calculate filtered column count from first row if table has data
        $filteredColumnCount = $filteredTableData !== [] ? \count($filteredTableData[0]['cells']) : 0;

        // Calculate number of hidden rows for logging
        $hiddenRows = $originalRowCount - $filteredRowCount;

        // Calculate number of hidden columns for logging
        $hiddenColumns = $originalColumnCount - $filteredColumnCount;

        // Check if any rows or columns were filtered out
        if (
            $hiddenRows > 0
            || $hiddenColumns > 0
        ) {
            // Log detailed information about the filtering results
            Log::info(
                "TablePressEntryCreator::filterHiddenRowsAndColumns: Filtered table '$entrySlug' (ID: $postId)",
                [
                    'original_dimensions' => "{$originalRowCount}x{$originalColumnCount}",
                    'filtered_dimensions' => "{$filteredRowCount}x{$filteredColumnCount}",
                    'hidden_rows' => $hiddenRows,
                    'hidden_columns' => $hiddenColumns,
                ]
            );
        }

        // Clean up variables to free up memory
        unset(
            $rowsVisibility,
            $columnsVisibility,
            $originalRowCount,
            $originalColumnCount,
            $filteredRowCount,
            $filteredColumnCount,
            $hiddenRows,
            $hiddenColumns
        );

        // Return the filtered table data
        return $filteredTableData;
    }

    /**
     * Validates that a visibility array contains only 0s and 1s.
     *
     * @param  array<int, int>  $visibilityArray  The visibility array to validate
     * @return bool True if valid, false otherwise
     */
    private function isValidVisibilityArray(array $visibilityArray): bool
    {
        return array_all($visibilityArray, fn (int $value): bool => $value === 0 || $value === 1);
    }

    /**
     * Validates TablePress visibility payload structure.
     *
     * @param  array<int|string, mixed>  $visibility  Raw visibility metadata payload
     *
     * @phpstan-assert-if-true array{rows: array<int, int>, columns: array<int, int>} $visibility
     *
     * @return bool True when rows and columns are arrays
     */
    private function isTableVisibilityArray(
        array $visibility
    ): bool {
        // Verify expected keys and array payloads for rows and columns
        return isset($visibility['rows'], $visibility['columns'])
            && \is_array($visibility['rows'])
            && \is_array($visibility['columns']);
    }
}
