<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns;

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\EntryCreator;

/**
 * Records which pages carry the block kinds the report names, and finds a page by its WordPress id (#902).
 *
 * The Classic, Row, Details and Freeform block pages, the Knowledge Base entries without topics, and the lookups the table import uses.
 * Used by {@see EntryCreator}, whose name and contract are unchanged.
 */
trait TracksBlockPages
{
    /**
     * Pages with Classic block content.
     *
     * @var array<int|string, mixed>
     */
    protected $classicBlockPages = [];

    /**
     * Pages with Row block content.
     *
     * @var array<int|string, mixed>
     */
    protected $rowBlockPages = [];

    /**
     * Pages with Details block content.
     *
     * @var array<int|string, mixed>
     */
    protected $detailsBlockPages = [];

    /**
     * Pages with Freeform block content.
     *
     * @var array<int|string, mixed>
     */
    protected $freeformBlockPages = [];

    /**
     * Knowledge Base entries without associated topics.
     *
     * @var array<int|string, mixed>
     */
    protected $kbWithoutTopics = [];

    /**
     * Sets the list of pages with Classic blocks for note addition.
     *
     * Stores pages identified as containing Classic block content for adding notes
     * during entry creation.
     *
     * @param  array<int|string, mixed>  $classicBlockPages  Array of pages with 'title', 'id', and 'link'
     */
    public function setClassicBlockPages(
        array $classicBlockPages
    ): void {
        $this->classicBlockPages = $classicBlockPages;
    }

    /**
     * Sets the list of pages with Row blocks for note addition.
     *
     * Stores pages identified as containing Row block content for adding notes
     * during entry creation.
     *
     * @param  array<int|string, mixed>  $rowBlockPages  Array of pages with 'title', 'id', and 'link'
     */
    public function setRowBlockPages(
        array $rowBlockPages
    ): void {
        $this->rowBlockPages = $rowBlockPages;
    }

    /**
     * Set pages with Details block content.
     *
     * @param  array<int|string, mixed>  $detailsBlockPages  Array of pages with Details blocks
     */
    public function setDetailsBlockPages(
        array $detailsBlockPages
    ): void {
        $this->detailsBlockPages = $detailsBlockPages;
    }

    /**
     * Set pages with Freeform block content.
     *
     * @param  array<int|string, mixed>  $freeformBlockPages  Array of pages with Freeform blocks
     */
    public function setFreeformBlockPages(
        array $freeformBlockPages
    ): void {
        $this->freeformBlockPages = $freeformBlockPages;
    }

    /**
     * Sets the list of Knowledge Base entries without associated topics.
     *
     * Stores entries identified as missing topic associations for adding notes
     * during entry creation.
     *
     * @param  array<int|string, mixed>  $kbWithoutTopics  Array of entries with 'title', 'id', and 'link'
     */
    public function setKbWithoutTopics(
        array $kbWithoutTopics
    ): void {
        $this->kbWithoutTopics = $kbWithoutTopics;
    }

    /**
     * Checks if a page has Classic block content.
     *
     * Determines if a page with the given post ID contains Classic block content.
     *
     * @param  string  $postId  The WordPress post ID
     * @return array<int|string, mixed>|null Page details if it has Classic block content, null otherwise
     */
    public function hasClassicBlock(
        string $postId
    ): ?array {
        return self::findPage(
            $this->classicBlockPages,
            $postId
        );
    }

    /**
     * Check if a post has Row block content.
     *
     * @param  string  $postId  The WordPress post ID
     * @return array<int|string, mixed>|null Array with page details if found, null otherwise
     */
    public function hasRowBlock(
        string $postId
    ): ?array {
        return self::findPage(
            $this->rowBlockPages,
            $postId
        );
    }

    /**
     * Check if a post has Details block content.
     *
     * @param  string  $postId  The WordPress post ID
     * @return array<int|string, mixed>|null Array with page details if found, null otherwise
     */
    public function hasDetailsBlock(
        string $postId
    ): ?array {
        return self::findPage(
            $this->detailsBlockPages,
            $postId
        );
    }

    /**
     * Check if a post has Freeform block content.
     *
     * @param  string  $postId  The WordPress post ID
     * @return array<int|string, mixed>|null Array with page details if found, null otherwise
     */
    public function hasFreeformBlock(
        string $postId
    ): ?array {
        return self::findPage(
            $this->freeformBlockPages,
            $postId
        );
    }

    /**
     * Find the page with a post ID in a list of block pages.
     *
     * @param  array<int|string, mixed>  $pages  Pages with 'title', 'id', and 'link'
     * @param  string  $postId  The WordPress post ID
     * @return array<int|string, mixed>|null The page, or null when none has the ID
     */
    private static function findPage(
        array $pages,
        string $postId
    ): ?array {
        foreach ($pages as $page) {
            if (\is_array($page) && ($page['id'] ?? null) === $postId) {
                return $page;
            }
        }

        return null;
    }
}
