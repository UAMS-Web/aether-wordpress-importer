<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

/**
 * Scopes the host app's publish-time link scan off for a block of work (#1030).
 *
 * The host's `ScanLinksOnPublish` listener dispatches a link scan for each published
 * entry it sees saved. On a `sync` queue the save waits for that scan, so an import
 * paid for one with every entry it wrote. A full `link-health:scan` after the import
 * reports on the same links in one pass.
 *
 * The listener reads the setting each time an entry is saved, so changing it in memory
 * takes effect at once. The listener stays bound and the saves stay evented, so every
 * other listener on them still runs. An application without the setting is left alone.
 */
class OnPublishLinkScan
{
    /**
     * The host app setting its listener reads on each save.
     *
     * `tests/Feature/ImportWordPressCommandTest.php` fails when the host stops reading it.
     */
    public const string CONFIG_KEY = 'link_health.on_publish.enabled';

    /**
     * Run the given callback with the publish-time link scan off.
     *
     * Puts the setting back afterwards, even when the callback throws, so a save made
     * later in the same process is scanned as before.
     *
     * @template T
     *
     * @param  callable(): T  $work  The work to run while the scan is off.
     * @return T The callback's return value.
     */
    public static function withDisabled(callable $work): mixed
    {
        // Leave an application that has no such setting as it is
        if (! config()->has(self::CONFIG_KEY)) {
            return $work();
        }

        $configured = config(self::CONFIG_KEY);
        config([self::CONFIG_KEY => false]);

        try {
            return $work();
        } finally {
            config([self::CONFIG_KEY => $configured]);
        }
    }
}
