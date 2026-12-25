<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities;

/**
 * What a parking facility import did, for the command to report (#56).
 */
final class ParkingFacilityResult
{
    /**
     * Build a result.
     *
     * @param  bool  $collectionMissing  Whether the `points_of_interest` collection was not found, so nothing was written
     * @param  int  $created  The entries created
     * @param  int  $updated  The existing entries written
     * @param  int  $unchanged  The entries that already held every value
     * @param  int  $sentinels  The building-adjacent sentinel terms skipped
     * @param  list<array{slug: string, region: string}>  $unmatchedRegions  Terms whose region has no `regions` term of the same title
     * @param  list<string>  $photos  The slugs of written terms carrying a photo, which is not imported
     * @param  list<array{slug: string, term_id: int|null, error: string}>  $failed  Terms that could not be written, with their WordPress term id, and why
     * @param  array<int, string>  $entries  The id of each term's entry, keyed by its WordPress term id
     * @param  list<string>  $kept  The ids of the entries left as they were, because existing items are not overwritten
     */
    public function __construct(
        public readonly bool $collectionMissing,
        public readonly int $created = 0,
        public readonly int $updated = 0,
        public readonly int $unchanged = 0,
        public readonly int $sentinels = 0,
        public readonly array $unmatchedRegions = [],
        public readonly array $photos = [],
        public readonly array $failed = [],
        public readonly array $entries = [],
        public readonly array $kept = [],
    ) {}
}
