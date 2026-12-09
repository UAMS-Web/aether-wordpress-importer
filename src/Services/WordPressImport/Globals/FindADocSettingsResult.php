<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals;

/**
 * The result of writing the Find-a-Doc removal rules (#71): the outcome, and what was left out.
 */
final readonly class FindADocSettingsResult
{
    /**
     * Record the result.
     *
     * @param  FindADocSettingsOutcome  $outcome  What happened to the global
     * @param  int  $rows  The number of rows the global holds for the rules
     * @param  list<array{taxonomy: string, term_id: string, name: string|null}>  $unresolved  The WordPress terms no host record was found for
     * @param  int  $emptyRules  The WordPress rules with neither a service line nor a region, which match nothing
     */
    public function __construct(
        public FindADocSettingsOutcome $outcome,
        public int $rows = 0,
        public array $unresolved = [],
        public int $emptyRules = 0
    ) {}
}
