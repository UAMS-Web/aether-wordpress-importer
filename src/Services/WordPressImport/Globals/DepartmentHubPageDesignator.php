<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals;

use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Fields\Blueprint;
use Statamic\Globals\Variables as StatamicVariables;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryFinder;

/**
 * Designates a site's news page from the WordPress posts page (#68).
 *
 * WordPress records the page a site shows its posts on in the `page_for_posts` option, and the
 * host app records the same thing per site as `uams_multisite_settings.department_hub_page`,
 * rendered through the `department_hub` blueprint. This class resolves the WordPress page id
 * to the `pages` entry the import created for it, sets that entry as the designation, and
 * moves the entry onto the hub blueprint.
 *
 * It is the sibling of {@see DepartmentOrganizationDesignator}, which writes the other half of
 * the same hub, and follows its write path and stored shape:
 *
 *   - **The stored value is a bare entry id.** `department_hub_page` is an `entries` field
 *     with `max_items: 1`, so `Relationship::process()` stores `$data[0]`, which is what the
 *     Control Panel writes. A single-element array is still recognized as the same designation.
 *   - **A re-run writes nothing it already wrote.** An identical designation on the hub
 *     blueprint is reported as {@see DepartmentHubPageOutcome::AlreadyDesignated}. A re-run
 *     that overwrites the page recreates it on the blueprint the page importer chooses, so
 *     the page is moved and saved again and reported as designated; the global is not
 *     rewritten.
 *   - **A page designated before is not moved back.** When the posts page changes, the
 *     earlier page keeps the hub blueprint until it is re-imported, which puts it back on
 *     the blueprint the page importer chooses.
 *   - **A site with no posts page is left alone.** Nothing is written or cleared, so a
 *     designation an editor set by hand survives a re-import.
 */
final class DepartmentHubPageDesignator
{
    /**
     * The field naming the site's news page.
     */
    public const string FIELD_HANDLE = 'department_hub_page';

    /**
     * The collection the designated page lives in.
     */
    public const string PAGES_COLLECTION = 'pages';

    /**
     * The blueprint that renders a page as the site's news surface.
     */
    public const string HUB_BLUEPRINT = 'department_hub';

    /**
     * Apply the designation for one site.
     *
     * @param  string  $site  The Statamic site handle
     * @param  string|null  $wordPressPageId  The WordPress posts page id, or null when the site has none
     * @return DepartmentHubPageDesignation What happened, and what to report
     */
    public function designate(
        string $site,
        ?string $wordPressPageId
    ): DepartmentHubPageDesignation {
        // A site WordPress shows no posts page for has nothing to designate
        if ($wordPressPageId === null) {
            return new DepartmentHubPageDesignation(
                $site,
                DepartmentHubPageOutcome::NoPostsPage
            );
        }

        // Find the pages entry the import created for the WordPress page, on this site. A fresh
        // read would only drop the Stache's copy first and find the same entry.
        // @pest-mutate-ignore: FalseToTrue
        $page = EntryFinder::findEntryByWordPressId(
            self::PAGES_COLLECTION,
            $wordPressPageId,
            false,
            $site
        );

        // A posts page that did not import is reported rather than skipped
        if (! $page instanceof Entry) {
            return new DepartmentHubPageDesignation(
                $site,
                DepartmentHubPageOutcome::DanglingReference,
                $wordPressPageId
            );
        }

        // Take the global set the designation lives on
        $global = GlobalSet::findByHandle(DepartmentOrganizationDesignator::GLOBAL_HANDLE);

        if ($global === null) {
            return new DepartmentHubPageDesignation(
                $site,
                DepartmentHubPageOutcome::GlobalMissing,
                $wordPressPageId
            );
        }

        // Take its localization for this site
        $localized = $global->in($site);

        if (! $localized instanceof StatamicVariables) {
            return new DepartmentHubPageDesignation(
                $site,
                DepartmentHubPageOutcome::SiteUnavailable,
                $wordPressPageId
            );
        }

        $pageId = $page->id();

        // A saved entry always has an id, so this only narrows the type for phpstan
        if (! \is_string($pageId)) {
            // @pest-mutate-ignore: RemoveEarlyReturn
            return new DepartmentHubPageDesignation(
                $site,
                DepartmentHubPageOutcome::DanglingReference,
                $wordPressPageId
            );
        }

        // Move the page onto the hub blueprint, where the pages collection has one
        $collection = $page->collection();

        // A saved entry always has its collection, so the check only narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
        $hasCollection = $collection instanceof Collection;

        $blueprintMissing = ! $hasCollection
            || ! $collection->entryBlueprint(self::HUB_BLUEPRINT) instanceof Blueprint;
        $blueprintChanged = ! $blueprintMissing && $this->moveOntoHubBlueprint($page);

        // Write the designation unless the site already carries it
        $designationChanged = ! $this->alreadyDesignated($localized, $pageId);

        if ($designationChanged) {
            $localized->set(self::FIELD_HANDLE, $pageId);
            $localized->save();
        }

        return new DepartmentHubPageDesignation(
            $site,
            $designationChanged || $blueprintChanged
                ? DepartmentHubPageOutcome::Designated
                : DepartmentHubPageOutcome::AlreadyDesignated,
            $wordPressPageId,
            $blueprintMissing
        );
    }

    /**
     * Put a page on the hub blueprint, saving it only when it was on another.
     *
     * @param  Entry  $page  The designated page
     * @return bool Whether the page changed
     */
    private function moveOntoHubBlueprint(Entry $page): bool
    {
        $current = $page->blueprint();

        // An entry's blueprint is a Blueprint or a thrown BlueprintNotFoundException, so the
        // check only narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
        if ($current instanceof Blueprint && $current->handle() === self::HUB_BLUEPRINT) {
            return false;
        }

        // The importer also writes the blueprint into the entry's data, and Statamic writes the
        // data over the blueprint property when it saves the file, so both are set
        $page->blueprint(self::HUB_BLUEPRINT);
        $page->set('blueprint', self::HUB_BLUEPRINT);
        $page->save();

        return true;
    }

    /**
     * Whether the site already carries this exact designation.
     *
     * Tolerates both stored shapes, as {@see DepartmentOrganizationDesignator} does: the
     * Control Panel writes a bare id, and a value authored as a single-element array is the
     * same designation rather than one to overwrite.
     *
     * @param  StatamicVariables  $localized  The site's localized global
     * @param  string  $pageId  The entry id that would be written
     */
    private function alreadyDesignated(
        StatamicVariables $localized,
        string $pageId
    ): bool {
        $current = $localized->get(self::FIELD_HANDLE);

        return $current === $pageId || $current === [$pageId];
    }
}
