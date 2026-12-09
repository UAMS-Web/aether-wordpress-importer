<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals;

/**
 * The result of applying one site's `department_hub_page` designation (#68).
 *
 * Carries the WordPress page id alongside the outcome, so a caller can report a dangling
 * reference by the id an operator will look up in WordPress.
 */
final readonly class DepartmentHubPageDesignation
{
    /**
     * @param  string  $site  The Statamic site handle
     * @param  DepartmentHubPageOutcome  $outcome  What happened
     * @param  string|null  $wordPressPageId  The WordPress posts page id, when the site has one
     * @param  bool  $blueprintMissing  Whether the `pages` collection has no hub blueprint to move the page onto
     */
    public function __construct(
        public string $site,
        public DepartmentHubPageOutcome $outcome,
        public ?string $wordPressPageId = null,
        public bool $blueprintMissing = false
    ) {}

    /**
     * Whether this designation left the site with a hub page.
     */
    public function isDesignated(): bool
    {
        return $this->outcome === DepartmentHubPageOutcome::Designated
            || $this->outcome === DepartmentHubPageOutcome::AlreadyDesignated;
    }
}
