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
     * @param  string|null  $earlierPageId  The entry id of the page the site was designated before, when it was on the hub blueprint (#683)
     * @param  string|null  $earlierPageBlueprint  The blueprint that page was moved back to, or null when the collection has none to move it to
     */
    public function __construct(
        public string $site,
        public DepartmentHubPageOutcome $outcome,
        public ?string $wordPressPageId = null,
        // PCOV records no line for a parameter default, so the mutation plugin never runs a
        // mutant of it; changing it by hand fails tests in DepartmentHubPageCommandTest (#68)
        // @pest-mutate-ignore: FalseToTrue
        public bool $blueprintMissing = false,
        public ?string $earlierPageId = null,
        public ?string $earlierPageBlueprint = null
    ) {}
}
