<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations;

use Closure;
use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;

/**
 * Matches a WordPress location's third-party brand to an `organizations` entry (wordpress-importer#52).
 *
 * The schema clone stores the brand as `schema_brandorg`, the slug of a `brand_organization`
 * term, rather than as a term relationship. uams-statamic-archive#956 made those terms
 * `organizations` entries with `third_party` provenance and the `brand` role, which is what
 * the location's `brand_organization` field offers, so an entry is matched among those by
 * the term's slug, then by its name. A slug `PinnedOrganizations` names takes that entry
 * instead. No entry is created. The brand is linked only when
 * `schema_brandorg_query` is on, because the field shows only then. A brand with no match, or
 * with more than one, and a brand set while the switch is off are reported.
 */
final class LocationBrandMatcher
{
    /**
     * The provenance a third-party brand carries.
     */
    public const string PROVENANCE = 'third_party';

    /**
     * The organization role a brand carries.
     */
    public const string ROLE = 'brand';

    /**
     * Lists the third-party brand organizations as id, slug and title.
     */
    private readonly Closure $organizations;

    /**
     * Says whether the site holds a pinned organization.
     */
    private readonly Closure $holds;

    /**
     * The organizations, once read: the ids by slug, and the ids by normalized title.
     *
     * @var ?array{slugs: array<string, string>, titles: array<string, list<string>>}
     */
    private ?array $index = null;

    /**
     * Create the matcher.
     *
     * @param  ?Closure  $organizations  Lists the third-party brand organizations; reads `organizations` when null
     * @param  ?Closure  $holds  Says whether the site holds the entry an id names; `PinnedOrganizations::holds()` when null
     */
    public function __construct(
        ?Closure $organizations = null,
        ?Closure $holds = null
    ) {
        $this->holds = $holds ?? PinnedOrganizations::holds(...);

        $this->organizations = $organizations ?? static function (): array {
            $query = EntryQueryHelper::query();
            $query->where('collection', 'organizations');

            $found = $query->get();
            $organizations = [];

            // `get()` returns a collection; the check is for the analyzer
            // @pest-mutate-ignore: InstanceOfToTrue
            $entries = $found instanceof Collection ? $found->all() : [];

            // A localized copy shares its origin's slug and title, so only origins are read
            foreach ($entries as $entry) {
                // The query yields entries; the check is for the analyzer
                // @pest-mutate-ignore: InstanceOfToTrue
                if (! $entry instanceof Entry || $entry->hasOrigin() === true) {
                    continue;
                }

                if ($entry->get('provenance') !== self::PROVENANCE || $entry->get('organization_role') !== self::ROLE) {
                    continue;
                }

                // The index checks each value
                $organizations[] = ['id' => $entry->id(), 'slug' => $entry->slug(), 'title' => $entry->get('title')];
            }

            return $organizations;
        };
    }

    /**
     * Match a location's third-party brand.
     *
     * @param  array<string, string>  $meta  The location's postmeta, one value per key
     * @param  array<array-key, array{slug: string, name: string}>  $terms  The export's `brand_organization` terms, by term id
     * @return array{data: array<string, string>, unreadable: list<string>} The field, and a description of each value left out
     */
    public function map(
        array $meta,
        array $terms
    ): array {
        $slug = trim($meta['schema_brandorg'] ?? '');

        if ($slug === '') {
            return ['data' => [], 'unreadable' => []];
        }

        // The term's name, from the export, labels the report and is the second key to match on
        $name = '';

        foreach ($terms as $term) {
            if ($term['slug'] === $slug) {
                $name = $term['name'];

                break;
            }
        }

        $label = $name === '' ? "'{$slug}'" : "'{$slug}' ({$name})";

        // Any value but `1` leaves the switch off, a missing one included
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        if (trim($meta['schema_brandorg_query'] ?? '') !== '1') {
            return ['data' => [], 'unreadable' => ["schema_brandorg {$label} is set while schema_brandorg_query is off, so it is not linked"]];
        }

        $pinned = PinnedOrganizations::BRANDS[$slug] ?? null;
        $matches = $pinned !== null && ($this->holds)($pinned) === true ? [$pinned] : $this->match($slug, $name);

        if (\count($matches) !== 1) {
            $found = $matches === [] ? 'has no' : 'matches more than one';

            return ['data' => [], 'unreadable' => ["brand_organization {$label} {$found} third_party brand organization"]];
        }

        return ['data' => ['brand_organization' => $matches[0]], 'unreadable' => []];
    }

    /**
     * Find the organizations a brand matches: by slug, then by title.
     *
     * @param  string  $slug  The term slug
     * @param  string  $name  The term name, or an empty string when the export does not define it
     * @return list<string> The matching entry ids
     */
    private function match(
        string $slug,
        string $name
    ): array {
        $index = $this->index ??= $this->buildIndex();

        if (isset($index['slugs'][$slug])) {
            return [$index['slugs'][$slug]];
        }

        // A blank title is never indexed, so a blank name matches nothing
        return $index['titles'][self::normalize($name)] ?? [];
    }

    /**
     * Index the organizations by slug and by normalized title.
     *
     * @return array{slugs: array<string, string>, titles: array<string, list<string>>} The index
     */
    private function buildIndex(): array
    {
        $index = [];
        $index['slugs'] = [];
        $index['titles'] = [];
        $listed = ($this->organizations)();

        foreach (\is_array($listed) ? $listed : [] as $organization) {
            if (! \is_array($organization) || ! \is_string($organization['id'] ?? null) || ! \is_string($organization['slug'] ?? null)) {
                continue;
            }

            $index['slugs'][$organization['slug']] = $organization['id'];
            $title = $organization['title'] ?? null;

            if (\is_string($title) && trim($title) !== '') {
                $index['titles'][self::normalize($title)][] = $organization['id'];
            }
        }

        return $index;
    }

    /**
     * Normalize a title for comparison.
     *
     * @param  string  $title  The title
     * @return string The title in lower case, with entities decoded, curly quotes straightened and runs of space made one
     */
    private static function normalize(
        string $title
    ): string {
        $decoded = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $straight = str_replace(["\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}"], ["'", "'", '"', '"'], $decoded);

        // `preg_replace()` returns null only for a malformed pattern, and this one is fixed
        // @pest-mutate-ignore: RemoveStringCast
        return mb_strtolower(trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $straight)));
    }
}
