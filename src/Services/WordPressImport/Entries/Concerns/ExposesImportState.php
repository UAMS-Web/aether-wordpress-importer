<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns;

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\PostEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\EntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\SiteManager;

/**
 * Exposes what an `EntryCreator` run collected, for tree building and reporting (#902).
 *
 * The page data and the accessors the import command reads after a run.
 * Used by {@see EntryCreator}, whose name and contract are unchanged.
 */
trait ExposesImportState
{
    /**
     * Collected page data for tree building.
     *
     * @var array<int|string, mixed>
     */
    protected $pageData = [];

    /**
     * Gets the collected page data for tree building.
     *
     * Returns the page data array, including links for front-page detection.
     *
     * @return array<int|string, mixed> The page data array
     */
    public function getPageData(): array
    {
        return $this->pageData;
    }

    /**
     * Gets the content processor instance.
     *
     * @return ContentProcessor The content processor instance
     */
    public function getContentProcessor(): ContentProcessor
    {
        return $this->contentProcessor;
    }

    /**
     * Gets the people groups used by uamspeople content.
     *
     * Retrieves people_group terms associated with uamspeople entries.
     *
     * @return array<int|string, mixed> Associative array of people_group terms and page slugs
     */
    public function getPeopleGroups(): array
    {
        $creator = $this->getCreator('uamspeople');

        return $creator->getPeopleGroups();
    }

    /**
     * Gets the post categories used by post content.
     *
     * Retrieves post_category terms associated with post entries.
     *
     * @return array<int|string, mixed> Associative array of post_category terms and page slugs
     */
    public function getPostCategories(): array
    {
        // Get the PostEntryCreator instance for post content type
        $creator = $this->getCreator('post');

        // Return the post categories data collected during entry creation
        return $creator->getPostCategories();
    }

    /**
     * Gets the post tags used by post content.
     *
     * Retrieves post_tag terms associated with post entries.
     *
     * @return array<int|string, mixed> Associative array of post_tag terms and page slugs
     */
    public function getPostTags(): array
    {
        // Get the PostEntryCreator instance for post content type
        $creator = $this->getCreator('post');

        // Return the post tags data collected during entry creation
        return $creator->getPostTags();
    }

    /**
     * Gets the SiteManager instance.
     *
     * @return SiteManager The SiteManager instance
     */
    public function getSiteManager(): SiteManager
    {
        return $this->siteManager;
    }
}
