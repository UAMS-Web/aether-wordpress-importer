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
    public function __construct(
        public bool $stamped = false,
        public bool $dropped = false,
        public ?string $problem = null,
        public bool $failed = false
    ) {}
}
