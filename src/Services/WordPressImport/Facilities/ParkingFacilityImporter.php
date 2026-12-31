<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities;

use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Fields\Blueprint;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\BardParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WpAutoP;

/**
 * Writes the Find-a-Doc `parking` terms to Parking Facility entries in `points_of_interest` (#56).
 *
 * A term with no matching parking entry gets a `parking_facility` one. The parking side's
 * `areas_served_for_parking` is computed by `aether-campus` from each building's
 * `parking_facility`, so it is not written here. Matching and writing are
 * `FacilityEntryWriter`'s.
 */
final class ParkingFacilityImporter extends FacilityEntryWriter
{
    /**
     * The blueprint a new parking entry is created on.
     */
    public const string BLUEPRINT = 'parking_facility';

    /**
     * The blueprint of a parking area inside a facility. Its `address` field shows only the
     * street line, and the area inherits the rest of the address.
     */
    public const string DIVISION_BLUEPRINT = 'parking_division';

    /**
     * The field that says whether a parking area has its own street address. The site reads the
     * street only when it is on, and the parent facility's otherwise (#1293).
     */
    public const string OWN_STREET_FIELD = 'streetaddress_query';

    /**
     * The terms being written, in the order they are written.
     *
     * @var list<array{id: int|null, slug: string, title: string, termName: string, regionId: int|null, instructions: string, photo: bool, values: array<string, mixed>}>
     */
    private array $facilities = [];

    /**
     * Import the parking terms.
     *
     * @param  list<array<array-key, mixed>>  $terms  The term records, each with its `acf` view
     * @param  array<int, string>  $regionNames  The WordPress `region` term names, keyed by term id
     * @param  string  $site  The Statamic site the entries belong to
     * @param  bool  $overwrite  Whether a matched entry's data is replaced. False leaves it as it is
     * @param  string  $sourceUrl  The `wp:base_blog_url` of the site the terms were read from, for each entry's `wordpress_source`
     * @return ParkingFacilityResult What was written
     */
    public function import(array $terms, array $regionNames, string $site, bool $overwrite, string $sourceUrl): ParkingFacilityResult
    {
        $collection = CollectionFacade::findByHandle(self::COLLECTION);

        if (! $collection instanceof StatamicCollection) {
            return new ParkingFacilityResult(collectionMissing: true);
        }

        $sentinels = 0;
        $this->facilities = [];

        foreach ($terms as $term) {
            // The building-adjacent sentinel says where parking is, not which facility
            if (ParkingFacilityMapper::isSentinel($term)) {
                $sentinels++;

                continue;
            }

            $this->facilities[] = ParkingFacilityMapper::map($term);
        }

        $result = $this->write($collection, $this->facilities, $regionNames, $site, $overwrite, $sourceUrl);
        $photos = [];
        $entries = [];

        $kept = [];

        foreach ($result['written'] + $result['kept'] as $index => $entry) {
            $facility = $this->facilities[$index];
            $wasKept = isset($result['kept'][$index]);

            // Only a written entry can take the photo by hand
            if ($facility['photo'] && ! $wasKept) {
                $photos[] = $facility['slug'];
            }

            $id = $entry->id();

            // A saved entry's id is always a string, so the check only narrows the type
            // @pest-mutate-ignore: BooleanAndToBooleanOr
            if ($facility['id'] !== null && \is_string($id)) {
                $entries[$facility['id']] = $id;
            }

            // ---
            // An entry an earlier term of this run created is that term's to place. Two entries
            // differ in their ids, so a loose search finds only the same entry, as a strict one does
            // ---
            // @pest-mutate-ignore: TrueToFalse
            if ($wasKept && ! \in_array($entry, $result['written'], true) && \is_string($id)) {
                $kept[] = $id;
            }
        }

        return new ParkingFacilityResult(
            collectionMissing: false,
            created: $result['created'],
            updated: $result['updated'],
            unchanged: $result['unchanged'],
            sentinels: $sentinels,
            unmatchedRegions: $result['unmatchedRegions'],
            photos: $photos,
            failed: $result['failed'],
            entries: $entries,
            kept: $kept,
        );
    }

    /**
     * {@inheritDoc}
     */
    protected function family(): string
    {
        return 'parking';
    }

    /**
     * {@inheritDoc}
     */
    protected function blueprintFor(int $index): string
    {
        return self::BLUEPRINT;
    }

    /**
     * The mapped values, with the parking instructions as Bard, and only the street line of a
     * division's address beside the answer that it has one. A street the entry keeps, because
     * WordPress holds none, keeps its answer too (#1294).
     *
     * {@inheritDoc}
     */
    protected function valuesFor(int $index, Entry $entry, array $values): array
    {
        // The instructions are WYSIWYG HTML, stored in a Bard field; blank ones parse to nothing
        $bard = new BardParser()->parse(new WpAutoP()->process($this->facilities[$index]['instructions']));

        if ($bard !== []) {
            $values['parking_instructions'] = $bard;
        }

        // A city, state or postal code stored on a division would hide the ones it inherits (#1041)
        $blueprint = $entry->blueprint();

        // An entry in a collection with blueprints always resolves one, so the check only narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
        if ($blueprint instanceof Blueprint && $blueprint->handle() === self::DIVISION_BLUEPRINT) {
            $street = \is_array($values['address'] ?? null) ? ($values['address']['street_address'] ?? null) : null;
            unset($values['address']);

            // A street on the entry with no answer beside it is one an earlier import wrote
            $values[self::OWN_STREET_FIELD] = \is_string($street)
                || (self::hasStreet($entry) && $entry->get(self::OWN_STREET_FIELD) !== false);

            if (\is_string($street)) {
                $values['address'] = ['preset' => 'american', 'street_address' => $street];
            }
        }

        return $values;
    }

    /**
     * Whether an entry holds a street address.
     *
     * @param  Entry  $entry  The entry
     */
    private static function hasStreet(Entry $entry): bool
    {
        $address = $entry->get('address');

        return \is_array($address) && AcfValues::string($address['street_address'] ?? null) !== '';
    }
}
