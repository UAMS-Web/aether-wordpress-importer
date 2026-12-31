<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns;

use Illuminate\Console\Command;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\ImportWordPress;

/**
 * Reports how the content directory size changed.
 *
 * Part of the `statamic:import:wordpress` command, split out of
 * {@see ImportWordPress} so that each file's
 * mutation run fits the CI limit (#546). The methods run on the command and use its
 * properties and output.
 */
trait ReportsImportResults
{
    /**
     * Calculate the total filesize of a directory recursively.
     *
     * Recursively traverses the specified directory and calculates the total
     * size of all files within it. Uses decimal conversion (1 MB = 1000 KB)
     * as per project standards.
     *
     * @param  string  $directory  The directory path to calculate filesize for
     * @return int Total filesize in bytes
     */
    private function calculateDirectoryFilesize(
        string $directory
    ): int {
        // Initialize total size counter to zero
        $totalSize = 0;

        // Check if the directory exists and is accessible
        if (! \is_dir($directory)) {
            // Return zero if directory doesn't exist or isn't accessible
            return 0;
        }

        // Create recursive iterator to traverse directory and all subdirectories
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(
                $directory,
                \RecursiveDirectoryIterator::SKIP_DOTS
            )
        );

        // Loop through all files and directories recursively
        foreach ($iterator as $file) {
            // Check if current item is a file (not a directory). The iterator yields
            // only SplFileInfo, so the instanceof check only types it.
            // @pest-mutate-ignore: InstanceOfToTrue
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                // Add file size to total size counter
                $totalSize += $file->getSize();
            }
        }

        // Clean up variables to free up memory
        unset(
            $iterator
        );

        // Return the total calculated size in bytes
        return $totalSize;
    }

    /**
     * Format filesize in multiple units for display.
     *
     * Converts bytes to kilobytes, megabytes, and gigabytes using decimal
     * conversion (1 MB = 1000 KB) as per project standards.
     *
     * @param  int  $bytes  The filesize in bytes
     * @return array{bytes: int, kb: float, mb: float, gb: float} Filesize in multiple units
     */
    private function formatFilesize(
        int $bytes
    ): array {
        // Return array with filesize converted to multiple units using decimal conversion
        return [
            'bytes' => $bytes,
            'kb' => round(
                $bytes / 1000,
                2
            ),
            'mb' => round(
                $bytes / (1000 * 1000),
                2
            ),
            'gb' => round(
                $bytes / (1000 * 1000 * 1000),
                2
            ),
        ];
    }

    /**
     * Display filesize difference between initial and final measurements.
     *
     * Calculates the difference between the initial and final filesize
     * measurements and displays the result in bytes, kilobytes, megabytes,
     * and gigabytes.
     *
     * @param  int  $finalFilesize  The final filesize in bytes
     */
    private function displayFilesizeDifference(
        int $finalFilesize
    ): void {
        // Calculate the difference between final and initial filesize measurements
        $difference = $finalFilesize - $this->initialFilesize;

        // Format the difference for display in multiple units
        $formatted = $this->formatFilesize($difference);

        // Display the filesize difference to the user in all units
        $this->line('');
        $this->info('Filesize difference after import:');
        $this->line("  Bytes: {$formatted['bytes']}");
        $this->line("  Kilobytes: {$formatted['kb']} KB");
        $this->line("  Megabytes: {$formatted['mb']} MB");
        $this->line("  Gigabytes: {$formatted['gb']} GB");
        $this->line('');

        // Clean up variables to free up memory
        unset(
            $formatted
        );
    }
}
