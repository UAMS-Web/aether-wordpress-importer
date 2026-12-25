<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Statamic\Facades\Site;
use Statamic\Sites\Site as StatamicSite;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\FacilityEntryWriter;

/**
 * The collections whose entries belong to the default Statamic site only (#887).
 *
 * Providers, people showcase and team showcase posts are written to `people`, the
 * building and parking terms to `points_of_interest`, and the lookups the importer only reads
 * (`organizations`, `recognition_lists`, `patient_types`, `geographic_locations`,
 * `lookup_options`) are shared campus data. Each of these lives on the default site,
 * whatever site a run targets: the importer writes and looks entries up there, and never
 * adds the run's site to the collection. Every other collection follows the run's site.
 * Anything that writes to one of these collections, looks an entry up in it, or enables
 * it for a site asks this class which site to use.
 */
final class DefaultSiteCollections
{
    /**
     * The collections whose entries belong to the default site only.
     *
     * @var list<string>
     */
    public const array HANDLES = [
        'people',
        FacilityEntryWriter::COLLECTION,
        'organizations',
        'recognition_lists',
        'patient_types',
        'geographic_locations',
        'lookup_options',
    ];

    /**
     * Whether a collection's entries belong to the default site only.
     *
     * @param  string  $collection  The collection handle
     * @return bool True for a collection listed in `HANDLES`
     */
    public static function contains(string $collection): bool
    {
        // Handles are strings, and a loose comparison of two strings is as case-sensitive
        // as a strict one, so the strict flag, which phpstan-strict-rules requires,
        // changes no answer
        // @pest-mutate-ignore: TrueToFalse
        return \in_array($collection, self::HANDLES, true);
    }

    /**
     * The site to write to, look up in, or enable a collection for, from a run on a site.
     *
     * @param  string  $collection  The collection handle
     * @param  string  $runSite  The site the run targets
     * @return string The default site for a collection listed in `HANDLES`, otherwise the run's site
     */
    public static function for(string $collection, string $runSite): string
    {
        if (! self::contains($collection)) {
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
        // A configured Statamic has a default site with a named handle; the checks type the
        // facade's answer, and answer null for a site list with no site or a blank handle
        $default = Site::default();
        $handle = $default instanceof StatamicSite ? $default->handle() : null;

        return \is_string($handle) && $handle !== '' ? $handle : null;
    }
}
