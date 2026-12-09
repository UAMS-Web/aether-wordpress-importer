<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals;

use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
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
 *   - **A page designated before is moved back (#683).** When the posts page changes, the
 *     page the site was designated before leaves the hub blueprint. Nothing records the
 *     blueprint it had, so it goes back to the one the page importer would choose:
 *     `landing_page` when it carries a `page_builder`, `basic_page` otherwise. The move is
 *     always reported, because an editor may have chosen another blueprint before the page
 *     became the hub. Only the page the global named is moved; a page an editor put on the
 *     hub blueprint without designating it is left alone.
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
     * The blueprint the page importer chooses for a page built from ACF blocks.
     */
    public const string LANDING_BLUEPRINT = 'landing_page';

    /**
     * The blueprint the page importer chooses for every other page.
     */
    public const string BASIC_BLUEPRINT = 'basic_page';

    /**
     * Apply the designation for one site.
     *
     * @param  string  $site  The Statamic site handle
     * @param  string|null  $wordPressPageId  The WordPress posts page id, or null when the site has none
     * @param  string|null  $importedEntryId  The id of the entry this run wrote for that page, when it wrote one
     * @return DepartmentHubPageDesignation What happened, and what to report
     */
    public function designate(
        string $site,
        ?string $wordPressPageId,
        ?string $importedEntryId = null
    ): DepartmentHubPageDesignation {
        // A site WordPress shows no posts page for has nothing to designate
        if ($wordPressPageId === null) {
            return new DepartmentHubPageDesignation(
                $site,
                DepartmentHubPageOutcome::NoPostsPage
            );
        }

        // Find the pages entry for the WordPress page, on this site
        $page = $this->findPage($site, $wordPressPageId, $importedEntryId);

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
        $earlierPageId = null;
        $earlierPageBlueprint = null;

        if ($designationChanged) {
            // Read the page the site named before, then move it off the hub blueprint
            $earlierPage = $this->earlierHubPage($localized, $site, $pageId);

            if ($earlierPage instanceof Entry) {
                $earlierPageId = $earlierPage->id();
                $earlierPageBlueprint = $this->moveOffHubBlueprint($earlierPage);
            }

            $localized->set(self::FIELD_HANDLE, $pageId);
            $localized->save();
        }

        return new DepartmentHubPageDesignation(
            $site,
            $designationChanged || $blueprintChanged
                ? DepartmentHubPageOutcome::Designated
                : DepartmentHubPageOutcome::AlreadyDesignated,
            $wordPressPageId,
            $blueprintMissing,
            \is_string($earlierPageId) ? $earlierPageId : null,
            $earlierPageBlueprint
        );
    }

    /**
     * Find the pages entry for the posts page, preferring the one this run wrote.
     *
     * More than one entry can carry the WordPress id: "Create an additional file" saves a
     * second copy beside the first, and when the first holds the id the copy gets one that
     * no longer carries the WordPress id at all. A lookup by WordPress id then returns the
     * earlier copy. So the entry the run recorded for the page is used when it is a pages
     * entry on this site, and the lookup by WordPress id only when the run recorded none.
     *
     * @param  string  $site  The Statamic site handle
     * @param  string  $wordPressPageId  The WordPress posts page id
     * @param  string|null  $importedEntryId  The id of the entry this run wrote for the page
     * @return Entry|null The page, or null when none is found
     */
    private function findPage(
        string $site,
        string $wordPressPageId,
        ?string $importedEntryId
    ): ?Entry {
        if ($importedEntryId !== null) {
            $imported = EntryFacade::find($importedEntryId);

            if (
                $imported instanceof Entry
                && $imported->collectionHandle() === self::PAGES_COLLECTION
                && $imported->locale() === $site
            ) {
                return $imported;
            }
        }

        // A fresh read would only drop the Stache's copy first and find the same entry
        // @pest-mutate-ignore: FalseToTrue
        return EntryFinder::findEntryByWordPressId(
            self::PAGES_COLLECTION,
            $wordPressPageId,
            false,
            $site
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
     * The page the site was designated before, when it is still on the hub blueprint.
     *
     * Reads both stored shapes, as {@see alreadyDesignated()} does. A page on another site or
     * in another collection is not this site's hub page, and one already off the hub
     * blueprint, as an overwriting re-import leaves it, needs nothing.
     *
     * @param  StatamicVariables  $localized  The site's localized global
     * @param  string  $site  The Statamic site handle
     * @param  string  $pageId  The entry id being designated now
     * @return Entry|null The earlier page, or null when there is none to move
     */
    private function earlierHubPage(
        StatamicVariables $localized,
        string $site,
        string $pageId
    ): ?Entry {
        $current = $localized->get(self::FIELD_HANDLE);

        if (\is_array($current) && \count($current) === 1) {
            $current = \reset($current);
        }

        if (! \is_string($current) || $current === '' || $current === $pageId) {
            return null;
        }

        $earlier = EntryFacade::find($current);

        if (
            ! $earlier instanceof Entry
            || $earlier->collectionHandle() !== self::PAGES_COLLECTION
            || $earlier->locale() !== $site
        ) {
            return null;
        }

        $blueprint = $earlier->blueprint();

        // An entry's blueprint is a Blueprint or a thrown BlueprintNotFoundException, so the
        // check only narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
        if (! $blueprint instanceof Blueprint || $blueprint->handle() !== self::HUB_BLUEPRINT) {
            return null;
        }

        return $earlier;
    }

    /**
     * Put an earlier hub page back on the blueprint the page importer would choose.
     *
     * The move onto the hub blueprint changed only the blueprint, so the page still carries
     * the fields it was imported with: a `page_builder` means the importer chose
     * `landing_page`, and anything else `basic_page`.
     *
     * @param  Entry  $page  The earlier hub page
     * @return string|null The blueprint the page was moved to, or null when the collection has none
     */
    private function moveOffHubBlueprint(Entry $page): ?string
    {
        $pageBuilder = $page->get('page_builder');
        $target = \is_array($pageBuilder) && $pageBuilder !== []
            ? self::LANDING_BLUEPRINT
            : self::BASIC_BLUEPRINT;

        $collection = $page->collection();

        // A saved entry always has its collection, so the check only narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
        $hasCollection = $collection instanceof Collection;

        // Leave the page where it is when the collection has no blueprint to move it to
        if (! $hasCollection || ! $collection->entryBlueprint($target) instanceof Blueprint) {
            return null;
        }

        // Both are set, as moveOntoHubBlueprint() sets them
        $page->blueprint($target);
        $page->set('blueprint', $target);
        $page->save();

        return $target;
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
