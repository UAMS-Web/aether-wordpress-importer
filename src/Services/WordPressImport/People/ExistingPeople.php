<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People;

use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\HandMadeSlugHolder;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;

/**
 * Finds the entry a person made in the Control Panel for someone WordPress has as a provider (#1303).
 *
 * The entry an earlier import matched is found again by the WordPress post it then stored. Otherwise the
 * same NPI decides, then a `clinical_profile_url` equal to the provider's address. A name or a slug never
 * does. A value that more than one entry holds decides nothing, and is described for the run's summary.
 *
 * Only an entry made by hand is ever taken. One that an import wrote belongs to the post it came from.
 *
 * The entries are read once for each collection and site. An entry matched since then is read again
 * before it is taken, so two providers with the same NPI cannot both take it.
 *
 * @phpstan-import-type Source from WordPressSource
 *
 * @phpstan-type Index array{hand_made: array<string, string>, source: array<string, list<string>>, npi: array<string, list<string>>, address: array<string, list<string>>}
 */
final class ExistingPeople
{
    /**
     * The field holding the address of a person's clinical profile.
     */
    public const string ADDRESS_FIELD = 'clinical_profile_url';

    /**
     * What each collection's entries hold on each site: the entry IDs, by value.
     *
     * @var array<string, array<string, Index>>
     */
    private array $indexes = [];

    /**
     * Find the entry made by hand for a provider.
     *
     * @param  string  $collection  The collection handle
     * @param  string  $site  The site handle
     * @param  ?Source  $source  The WordPress post, or null when it cannot be named
     * @param  mixed  $npi  The provider's NPI, or null when there is none
     * @param  string  $address  The provider's WordPress address
     * @return array{entry: ?Entry, conflict: ?string} The entry, or null with what stood in the way, if anything
     */
    public function find(
        string $collection,
        string $site,
        ?array $source,
        mixed $npi,
        string $address
    ): array {
        $index = $this->indexes[$collection][$site] ??= self::read($collection, $site);
        $matched = $source === null ? null : self::entry($index['source'][self::sourceKey($source)][0] ?? null);

        if ($matched instanceof Entry) {
            return ['entry' => $matched, 'conflict' => null];
        }

        $npi = self::text($npi);
        $address = self::address($address);

        foreach ([['npi', $npi, "npi '{$npi}'"], ['address', $address, self::ADDRESS_FIELD." '{$address}'"]] as [$key, $value, $description]) {
            $holders = $index[$key][$value] ?? [];
            $entry = self::entry(\array_find($holders, static fn (string $id): bool => isset($index['hand_made'][$id])));

            // No entry made by hand holds it, so there is nobody to recognize by it
            if (! $entry instanceof Entry) {
                continue;
            }

            $problem = match (true) {
                \count($holders) > 1 => 'is held by entries '.\implode(' and ', $holders).', so none was taken as this provider',
                WordPressSource::read($entry->get(WordPressSource::KEY)) !== null => "is held by entry {$holders[0]}, which is another WordPress post's",
                self::differ($npi, self::text($entry->get('npi'))) => "is held by entry {$holders[0]}, which has another npi",
                default => null,
            };

            return $problem === null
                ? ['entry' => $entry, 'conflict' => null]
                : ['entry' => null, 'conflict' => "{$description} {$problem}"];
        }

        return ['entry' => null, 'conflict' => null];
    }

    /**
     * Read what the entries of a collection hold on a site.
     *
     * @param  string  $collection  The collection handle
     * @param  string  $site  The site handle
     * @return Index The entry IDs, by value
     */
    private static function read(string $collection, string $site): array
    {
        $handMade = [];
        $sources = [];
        $npis = [];
        $addresses = [];

        $query = EntryQueryHelper::query();
        $query->where('collection', $collection);
        $query->where('site', $site);
        $entries = $query->get();

        // A query answers a collection of entries with string IDs; the checks only narrow the types
        // owner: @joshdaugherty, review: 2027-03-30
        // @pest-mutate-ignore: InstanceOfToTrue
        $entries = $entries instanceof Collection ? $entries->all() : [];

        foreach ($entries as $entry) {
            // owner: @joshdaugherty, review: 2027-03-30
            // @pest-mutate-ignore: InstanceOfToTrue
            $id = $entry instanceof Entry ? $entry->id() : null;

            // owner: @joshdaugherty, review: 2027-03-30
            // @pest-mutate-ignore: InstanceOfToTrue, BooleanOrToBooleanAnd, ContinueToBreak
            if (! $entry instanceof Entry || ! \is_string($id)) {
                continue;
            }

            if (! HandMadeSlugHolder::hasImportedId($entry)) {
                $handMade[$id] = $id;
                $source = WordPressSource::read($entry->get(WordPressSource::KEY));

                if ($source !== null) {
                    $sources[self::sourceKey($source)][] = $id;
                }
            }

            $npi = self::text($entry->get('npi'));
            $address = self::address(self::text($entry->get(self::ADDRESS_FIELD)));

            // An empty value names nobody
            if ($npi !== '') {
                $npis[$npi][] = $id;
            }

            if ($address !== '') {
                $addresses[$address][] = $id;
            }
        }

        return ['hand_made' => $handMade, 'source' => $sources, 'npi' => $npis, 'address' => $addresses];
    }

    /**
     * Read an entry as it is now.
     *
     * @param  ?string  $id  The entry ID, if any
     */
    private static function entry(?string $id): ?Entry
    {
        $entry = $id === null ? null : EntryFacade::find($id);

        // The check only narrows the type
        // owner: @joshdaugherty, review: 2027-03-30
        // @pest-mutate-ignore: InstanceOfToTrue
        return $entry instanceof Entry ? $entry : null;
    }

    /**
     * Name a WordPress object as one string.
     *
     * @param  Source  $source  The object
     */
    private static function sourceKey(array $source): string
    {
        return "{$source['type']} {$source['id']} {$source['site']}";
    }

    /**
     * The form two addresses are compared in: without the scheme and a final slash.
     *
     * @param  string  $url  The address
     */
    private static function address(string $url): string
    {
        return \rtrim(\str_ireplace(['https://', 'http://'], '', $url), '/');
    }

    /**
     * Whether two NPIs are both given and not the same.
     *
     * @param  string  $one  An NPI, or ''
     * @param  string  $other  An NPI, or ''
     */
    private static function differ(string $one, string $other): bool
    {
        return $one !== '' && $other !== '' && $one !== $other;
    }

    /**
     * Read a stored value as text. An NPI typed without quotes is read from its file as a number.
     *
     * @param  mixed  $value  The value
     */
    private static function text(mixed $value): string
    {
        return \is_string($value) || \is_int($value) ? \trim((string) $value) : '';
    }
}
