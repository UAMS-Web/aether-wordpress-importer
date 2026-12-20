<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations;

use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;

/**
 * The `organizations` entries chosen for WordPress values that matching cannot reach (wordpress-importer#1037).
 *
 * A college is not a service line, and the two brands are slugged in WordPress unlike any
 * title they could be matched by, so each value names its entry's id. An id is used only
 * while the site holds that entry, so a value whose entry is absent is still reported.
 */
final class PinnedOrganizations
{
    /**
     * The entry each `service_line` term slug names, whatever role the entry holds.
     *
     * @var array<string, string>
     */
    public const array SERVICE_LINES = [
        'college-of-medicine' => 'f26c8fc0-1674-5eb9-ba0c-818c78c6297b',
    ];

    /**
     * The entry each `brand_organization` term slug names.
     *
     * @var array<string, string>
     */
    public const array BRANDS = [
        'baptist-health' => 'da29bc86-b61a-4d0b-8f29-7d74aca834df',
        'dhs' => 'ae6d806b-00b3-4d00-99e9-94659b6a3221',
    ];

    /**
     * Whether the site holds the organization an id names.
     *
     * @param  string  $id  The entry id
     * @return bool True when the id is an `organizations` entry
     */
    public static function holds(
        string $id
    ): bool {
        $entry = EntryFacade::find($id);

        return $entry instanceof Entry && $entry->collectionHandle() === 'organizations';
    }
}
