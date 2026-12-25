<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities;

/**
 * What one import of the Find-a-Doc `building` terms wrote, for the run's summary (#55).
 */
final readonly class BuildingFacilityResult
{
    /**
     * Record the outcome.
     *
     * @param  bool  $collectionMissing  Whether the `points_of_interest` collection is missing, so nothing was written
     * @param  bool  $treeSaved  Whether the `points_of_interest` tree changed and was saved
     * @param  int  $created  Entries created
     * @param  int  $updated  Entries changed
     * @param  int  $unchanged  Entries already holding every value
     * @param  int  $sentinels  Terms skipped as the "None" sentinel
     * @param  list<array{slug: string, region: string}>  $unmatchedRegions  Terms whose region no `regions` term carries
     * @param  list<array{slug: string, subtype: string}>  $unmatchedSubtypes  Terms whose subtype the entry's blueprint does not offer
     * @param  list<array{slug: string, parking_id: int}>  $unlinkedParking  Terms naming a parking term no entry was written for
     * @param  list<string>  $photos  Slugs of written entries whose term has a photo the run did not import, to be added by hand
     * @param  list<string>  $brandOrganizations  Slugs of written entries whose term names a brand organization, to be set by hand
     * @param  list<array{slug: string, term_id: int|null, error: string}>  $failed  Terms that could not be written, with their WordPress term id, and why
     * @param  list<string>  $treeCycles  Slugs of entries put at the root because their parent sits under them
     * @param  list<array{slug: string, parent_id: int}>  $unplacedParents  Terms whose parent term has no entry, so the entry kept its place in the tree
     * @param  string|null  $treeError  Why the tree could not be placed, or null when it was
     * @param  list<string>  $importedPhotos  Slugs of written entries whose photo was imported
     */
    public function __construct(
        public bool $collectionMissing,
        public bool $treeSaved,
        public int $created = 0,
        public int $updated = 0,
        public int $unchanged = 0,
        public int $sentinels = 0,
        public array $unmatchedRegions = [],
        public array $unmatchedSubtypes = [],
        public array $unlinkedParking = [],
        public array $photos = [],
        public array $brandOrganizations = [],
        public array $failed = [],
        public array $treeCycles = [],
        public array $unplacedParents = [],
        public ?string $treeError = null,
        public array $importedPhotos = [],
    ) {}
}
