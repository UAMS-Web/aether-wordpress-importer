<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Console\Commands;

use Illuminate\Console\Command;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks\SavedLinkPass;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks\SavedMenus;

/**
 * Points links that still hold a WordPress address at the entries imported from it (#1282), and corrects the custom
 * links of the saved menus (#1307).
 *
 * It reads and writes saved entries and menus only: nothing is imported and no file is downloaded. Safe to run again.
 */
class LinkImportedEntries extends Command
{
    /**
     * The command's name, options and their help.
     *
     * @var string
     */
    protected $signature = 'statamic:import:link-imported-entries
        {--dry-run : Report what would change and write nothing}';

    /**
     * The command's description.
     *
     * @var string
     */
    protected $description = 'Point links in imported entries and menus at the entries imported from their addresses';

    /**
     * Run the pass over every imported entry and saved menu.
     *
     * @return int Success
     */
    public function handle(): int
    {
        $dryRun = $this->option('dry-run') === true;

        $result = SavedLinkPass::run($dryRun);

        foreach ($result['left'] as $address => $count) {
            $this->line("Left as it is, {$count} time(s): {$address}");
        }

        foreach ($result['rootPages'] as $address => $count) {
            $this->line("Left as it is, {$count} time(s), the root site has a page at it: {$address}");
        }

        $menus = (new SavedMenus)->run($dryRun);

        foreach ($menus['left'] as $address) {
            $this->line("Menu link left as it is, the root site has a page at it: {$address}");
        }

        if ($menus['changed'] > 0) {
            $this->info(($dryRun ? 'Dry run, nothing written: ' : '')."{$menus['changed']} menu link(s) corrected.");
        }

        $left = \array_sum($result['left']);
        $this->info(($dryRun ? 'Dry run, nothing written: ' : '')."{$result['links']} link(s) corrected in {$result['entries']} entries, {$left} left with a WordPress address.");

        return self::SUCCESS;
    }
}
