<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals;

/**
 * The result of writing the Find-a-Doc settings tabs (#692): the outcome, and what was left out.
 */
final readonly class FindADocSettingsTabsResult
{
    /**
     * Record the result.
     *
     * @param  FindADocSettingsOutcome  $outcome  What happened to the global
     * @param  list<string>  $tabs  The tabs whose options page the site serves
     * @param  int  $written  The fields whose value changed
     * @param  int  $unchanged  The fields already holding the WordPress value
     * @param  list<array{tab: string, field: string, type: string}>  $unwritable  The fields whose WordPress value the host field cannot hold
     * @param  list<array{tab: string, field: string, slug: string, name: string|null, reason: string}>  $unmatched  The references with no single host match, left out
     */
    public function __construct(
        public FindADocSettingsOutcome $outcome,
        public array $tabs = [],
        public int $written = 0,
        public int $unchanged = 0,
        public array $unwritable = [],
        public array $unmatched = []
    ) {}
}
