<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals;

/**
 * What happened when a site's `department_hub_page` designation was applied (#68).
 *
 * Three cases leave the site with no designation, and only one of them is a defect:
 * {@see self::NoPostsPage} is a site WordPress shows no posts page for, while
 * {@see self::DanglingReference} names a page that did not import, which the ticket requires
 * be reported rather than silently skipped.
 */
enum DepartmentHubPageOutcome: string
{
    /**
     * The designation was written, and the page moved onto the hub blueprint.
     */
    case Designated = 'designated';

    /**
     * The site already carried this designation on the hub blueprint; nothing was written.
     */
    case AlreadyDesignated = 'already_designated';

    /**
     * WordPress records no posts page for the site, so there is nothing to designate.
     */
    case NoPostsPage = 'no_posts_page';

    /**
     * WordPress names a posts page that has no imported `pages` entry on this site.
     */
    case DanglingReference = 'dangling_reference';

    /**
     * The `uams_multisite_settings` global set does not exist.
     */
    case GlobalMissing = 'global_missing';

    /**
     * The global set exists but is not localized for this site.
     */
    case SiteUnavailable = 'site_unavailable';

    /**
     * Whether this outcome should be surfaced to whoever ran the import.
     */
    public function isReportable(): bool
    {
        return match ($this) {
            self::Designated,
            self::AlreadyDesignated,
            self::NoPostsPage => false,
            self::DanglingReference,
            self::GlobalMissing,
            self::SiteUnavailable => true,
        };
    }
}
