<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Console\Commands;

use Illuminate\Console\Command;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Backfill\WordPressSourceBackfill;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Backfill\WordPressSourceBackfillResult;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;

/**
 * Writes `wordpress_source` on the entries an import wrote before the key existed (#930).
 *
 * A redirect domain entry gets `wordpress_redirect_rule` instead (#990).
 *
 * Safe to run again: an entry that holds the key is left as it is. Every imported entry that cannot be stamped is
 * listed with its collection, site and id.
 */
class BackfillWordPressSource extends Command
{
    /**
     * The command's name, options and their help.
     *
     * @var string
     */
    protected $signature = 'statamic:import:backfill-wordpress-source
        {--site-url=* : The address of a WordPress site the entries came from; repeat it for every site, subdirectory sites included}
        {--drop-post-id : Also remove wordpress_post_id from each entry once its new key is confirmed in the file}
        {--dry-run : Report what would change and write nothing}';

    /**
     * The command's description.
     *
     * @var string
     */
    protected $description = 'Write wordpress_source on entries imported before the key existed';

    /**
     * Run the backfill over every collection.
     *
     * @return int Success, or failure when an option is unusable or an entry could not be written
     */
    public function handle(): int
    {
        $siteKeys = $this->siteKeys();

        if ($siteKeys === null) {
            return self::FAILURE;
        }

        $dryRun = $this->option('dry-run') === true;
        $backfill = new WordPressSourceBackfill($siteKeys, $this->option('drop-post-id') === true, $dryRun);
        $stamped = 0;
        $dropped = 0;
        $unchanged = 0;
        $reported = 0;
        $failed = 0;

        foreach (Collection::handles() as $handle) {
            $query = EntryQueryHelper::query();
            $query->where('collection', $handle);
            /** @var iterable<Entry> $entries */
            $entries = $query->get();

            foreach ($entries as $entry) {
                $result = $backfill->backfill($entry);

                // An entry no import wrote is not counted
                if (! $result instanceof WordPressSourceBackfillResult) {
                    continue;
                }

                if ($result->stamped) {
                    $stamped++;
                }

                if ($result->dropped) {
                    $dropped++;
                }

                if ($result->problem === null) {
                    if (! $result->stamped && ! $result->dropped) {
                        $unchanged++;
                    }

                    continue;
                }

                if ($result->failed) {
                    $failed++;
                } else {
                    $reported++;
                }

                $this->warn(self::label($entry).": {$result->problem}.");
            }

            // One process reads every collection, so release each before the next. Collecting cycles changes
            // nothing a test can see
            unset($entries, $query);
            // @pest-mutate-ignore: RemoveFunctionCall
            \gc_collect_cycles();
        }

        $this->info(($dryRun ? 'Dry run, nothing written: ' : '')."{$stamped} stamped, {$dropped} wordpress_post_id removed, {$unchanged} unchanged, {$reported} reported, {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Name an entry in a report, so it can be found again.
     *
     * @param  Entry  $entry  The entry
     * @return string Its collection, site and id
     */
    private static function label(
        Entry $entry
    ): string {
        // A saved entry has all three, so the filter only states the types
        // @pest-mutate-ignore: UnwrapArrayFilter
        return \implode(' / ', \array_filter([$entry->collectionHandle(), $entry->locale(), $entry->id()], \is_string(...)));
    }

    /**
     * Read the source sites given.
     *
     * @return ?list<string> Their keys, or null after saying what is wrong with the option
     */
    private function siteKeys(): ?array
    {
        $siteKeys = [];
        $urls = $this->option('site-url');

        foreach (\is_array($urls) ? $urls : [] as $url) {
            $siteKey = \is_string($url) ? WordPressSource::siteKey($url) : null;

            if ($siteKey === null) {
                $this->error('Each --site-url must be a full address, such as https://uamshealth.com/northwest.');

                return null;
            }

            $siteKeys[] = $siteKey;
        }

        if ($siteKeys === []) {
            $this->error('Give the address of every WordPress site the entries came from with --site-url.');

            return null;
        }

        return $siteKeys;
    }
}
