<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Statamic\Facades\Site;
use Statamic\Sites\Site as StatamicSite;

/**
 * The site `people` entries belong to (#887).
 *
 * Providers, people showcase and team showcase posts are written to the `people`
 * collection, and that collection's entries belong to the default Statamic site only,
 * whatever site a run targets. Anything that writes to `people` or looks an entry up
 * in it asks this class which site to use.
 */
final class PeopleSite
{
    /**
     * The collection whose entries belong to the default site only.
     */
    public const string COLLECTION = 'people';

    /**
     * The site to write to, or look up in, a collection from a run on a site.
     *
     * @param  string  $collection  The collection handle
     * @param  string  $runSite  The site the run targets
     * @return string The default site for `people`, otherwise the run's site
     */
    public static function for(string $collection, string $runSite): string
    {
        if ($collection !== self::COLLECTION) {
            return $runSite;
        }

        return self::defaultHandle() ?? $runSite;
    }

    /**
     * The default site's handle.
     *
     * @return string|null The handle, or null when Statamic names no default site
     */
    public static function defaultHandle(): ?string
    {
        // Statamic always has a default site; the checks only type the facade's answer
        $default = Site::default();
        $handle = $default instanceof StatamicSite ? $default->handle() : null;

        return \is_string($handle) && $handle !== '' ? $handle : null;
    }
}
