<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks;

use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;

/**
 * The WordPress address each imported entry came from, to find the entry an address belongs to (#1282).
 *
 * The addresses are read once, from the entry index, so a lookup reads no entry.
 */
final readonly class ImportedAddresses
{
    /**
     * @param  array<string, string>  $addresses  Each imported entry's address, by its id
     * @param  array<string, string>  $entries  The one entry at each address, by the address as {@see self::split()} gives it
     * @param  array<string, string>  $hosts  The hosts the addresses are on
     * @param  array<int|string, string>  $retired  The old address of each condition and service, by the entry's id
     */
    private function __construct(
        private array $addresses,
        private array $entries,
        private array $hosts,
        private array $retired
    ) {}

    /**
     * Read the addresses of every imported entry.
     *
     * @return self The addresses
     */
    public static function read(): self
    {
        $addresses = [];
        $found = [];
        $hosts = [];
        $retired = self::retiredAddresses();

        /** @var Collection<int|string, mixed> $saved */
        $saved = EntryQueryHelper::query()->pluck('original_wordpress_url', 'id');

        foreach ($saved as $id => $address) {
            // An entry no import wrote has no address. The index renumbers an all-digit id, so which it is cannot be told
            if (! \is_string($id) || ! \is_string($address)) {
                continue;
            }

            $addresses[$id] = $address;
            $parts = self::split($address);

            if ($parts === null) {
                continue;
            }

            [$key, $host, $suffix] = $parts;
            $hosts[$host] = $host;

            // The root of a site, and an address such as `/?p=12`, belong to no one entry. A condition or a service has no page to link to
            if ($key !== $host && $suffix === '' && ! isset($retired[$id])) {
                $found[$key][] = $id;
            }
        }

        $entries = [];

        foreach ($found as $key => $ids) {
            $id = \count($ids) === 1 ? $ids[0] : self::origin($ids);

            // Two entries from one address leave no telling which is meant
            if ($id !== null) {
                $entries[$key] = $id;
            }
        }

        return new self($addresses, $entries, $hosts, $retired);
    }

    /**
     * Split an address into what names the page and what follows it.
     *
     * The scheme and a trailing slash name nothing, so they are left out.
     *
     * @param  string  $address  The address
     * @return ?array{string, string, string} The host with the path, the host, and the query with the fragment; null when it is not a web address
     */
    public static function split(
        string $address
    ): ?array {
        if (\preg_match('~\Ahttps?://([^/?#\s]+)([^?#\s]*)((?:[?#].*)?)\z~is', $address, $matches) !== 1) {
            return null;
        }

        $host = \strtolower($matches[1]);

        return [$host.\rtrim($matches[2], '/'), $host, $matches[3]];
    }

    /**
     * Whether two addresses name the same page, whatever their scheme, trailing slash and fragment.
     *
     * The query counts only at the root of a site, where `/?p=12` names a page.
     *
     * @param  string  $one  An address
     * @param  string  $other  Another address
     * @return bool True when they do
     */
    public static function isSamePage(
        string $one,
        string $other
    ): bool {
        $first = self::split($one);
        $second = self::split($other);

        if ($first === null || $second === null || $first[0] !== $second[0]) {
            return false;
        }

        return $first[0] !== $first[1] || \explode('#', $first[2])[0] === \explode('#', $second[2])[0];
    }

    /**
     * The entry an address belongs to, whatever its query and fragment.
     *
     * @param  string  $address  The address
     * @return ?string The entry's id, or null when no entry, or more than one, came from it
     */
    public function find(
        string $address
    ): ?string {
        $parts = self::split($address);

        return $parts === null ? null : $this->entries[$parts[0]] ?? null;
    }

    /**
     * What a link to a condition or a service, or to the list of either, holds in place of the entry (#1386).
     *
     * @param  string  $link  The link: an address in full, or a link to an entry in the form for text or for a Link field
     * @return ?string The old address on the Statamic site, or null for any other link
     */
    public function retired(
        string $link
    ): ?string {
        $address = \preg_replace_callback(
            '~\A(?:statamic://)?entry::([^?#]+)~',
            fn (array $matches): string => $this->retired[$matches[1]] ?? $matches[0],
            $link
        ) ?? $link;

        return RetiredClinicalAddress::stored($address);
    }

    /**
     * The WordPress address an entry came from.
     *
     * @param  string  $id  The entry's id
     * @return ?string The address, or null for an entry no import wrote
     */
    public function of(
        string $id
    ): ?string {
        return $this->addresses[$id] ?? null;
    }

    /**
     * Whether an address is on a host that entries were imported from.
     *
     * @param  string  $address  The address
     * @return bool True when it is
     */
    public function isOnImportedHost(
        string $address
    ): bool {
        $parts = self::split($address);

        return $parts !== null && isset($this->hosts[$parts[1]]);
    }

    /**
     * Read the old address of each condition and service.
     *
     * The slug is the one in the address the entry came from, or the entry's own when that address names none, which
     * is how the site's redirect finds the entry.
     *
     * @return array<int|string, string> The address, by the entry's id
     */
    private static function retiredAddresses(): array
    {
        $found = [];

        foreach (RetiredClinicalAddress::COLLECTIONS as $type => $collection) {
            $query = EntryQueryHelper::query();
            $query->where('collection', $collection);
            /** @var Collection<int|string, string> $slugs */
            $slugs = $query->pluck('slug', 'id');
            /** @var Collection<int|string, mixed> $origins */
            $origins = $query->pluck('original_wordpress_url', 'id');

            foreach ($slugs as $id => $slug) {
                $origin = $origins->get($id);
                $named = \is_string($origin) && \preg_match("~\Ahttps?://[^/]+/{$type}/([^/?#]+)/?\z~", $origin, $matches) === 1;
                $found[$id] = RetiredClinicalAddress::SITE."/{$type}/".($named ? $matches[1] : $slug).'/';
            }
        }

        return $found;
    }

    /**
     * The entry that entries sharing one address are all localizations of.
     *
     * @param  list<string>  $ids  The ids of the entries
     * @return ?string The id of the origin, or null when they are not one entry
     */
    private static function origin(
        array $ids
    ): ?string {
        $origin = null;

        foreach ($ids as $id) {
            $entry = EntryFacade::find($id);

            // The ids come from the index, which lists no entry that cannot be read, so no test gets another answer
            // owner: @joshdaugherty, review: 2027-06-30
            // @pest-mutate-ignore: InstanceOfToTrue
            if ($entry instanceof Entry) {
                /** @var Entry $root */
                $root = $entry->root();
                /** @var string $rootId */
                $rootId = $root->id();

                if ($origin !== null && $origin !== $rootId) {
                    return null;
                }

                $origin = $rootId;
            }
        }

        return $origin;
    }
}
