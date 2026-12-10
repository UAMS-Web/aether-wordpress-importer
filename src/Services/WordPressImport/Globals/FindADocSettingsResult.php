<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals;

/**
 * The result of writing the Find-a-Doc removal rules (#71): the outcome, and what was left out.
 */
final readonly class FindADocSettingsResult
{
    /**
     * An unresolved value the WordPress taxonomy has no term for.
     */
    public const string NOT_A_TERM = 'not_a_term';

    /**
     * An unresolved term no host record is titled with.
     */
    public const string NO_MATCH = 'no_match';

    /**
     * An unresolved term two or more host records are titled with.
     */
    public const string AMBIGUOUS = 'ambiguous';

    /**
     * Record the result.
     *
     * @param  FindADocSettingsOutcome  $outcome  What happened to the global
     * @param  int  $rows  The number of rows the global holds for the rules
     * @param  list<array{taxonomy: string, term_id: string, name: string|null, reason: string}>  $unresolved  The WordPress values no single host record was found for, with why
     * @param  int  $emptyRules  The WordPress rules with neither a service line nor a region, which match nothing
     * @param  int  $previousRows  The number of rows the replicator held before this write
     */
    public function __construct(
        public FindADocSettingsOutcome $outcome,
        public int $rows = 0,
        public array $unresolved = [],
        public int $emptyRules = 0,
        public int $previousRows = 0
    ) {}
}
