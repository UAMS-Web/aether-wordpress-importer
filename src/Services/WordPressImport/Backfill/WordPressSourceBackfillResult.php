<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Backfill;

/**
 * What the `wordpress_source` backfill did to one imported entry (#930).
 */
final readonly class WordPressSourceBackfillResult
{
    /**
     * Create a result.
     *
     * @param  bool  $stamped  Whether the entry was given `wordpress_source`, or would be in a dry run
     * @param  bool  $dropped  Whether `wordpress_post_id` was removed, or would be in a dry run
     * @param  ?string  $problem  Why the entry was not stamped or its bare id was kept, or null
     * @param  bool  $failed  Whether the problem is a write that failed, rather than an entry with nothing to write
     */
    private function __construct(
        public bool $stamped,
        public bool $dropped,
        public ?string $problem,
        public bool $failed
    ) {}

    /**
     * An entry with no problem.
     *
     * @param  bool  $stamped  Whether the entry was given `wordpress_source`, or would be in a dry run
     * @param  bool  $dropped  Whether `wordpress_post_id` was removed, or would be in a dry run
     * @return self The result
     */
    public static function done(
        bool $stamped,
        bool $dropped
    ): self {
        return new self($stamped, $dropped, null, false);
    }

    /**
     * An entry left as it is, for a person to look at.
     *
     * @param  string  $problem  Why nothing was written
     * @return self The result
     */
    public static function reported(
        string $problem
    ): self {
        return new self(false, false, $problem, false);
    }

    /**
     * An entry a write failed on.
     *
     * @param  bool  $stamped  Whether `wordpress_source` was written before the failure
     * @param  string  $problem  What failed
     * @return self The result
     */
    public static function failed(
        bool $stamped,
        string $problem
    ): self {
        return new self($stamped, false, $problem, true);
    }
}
