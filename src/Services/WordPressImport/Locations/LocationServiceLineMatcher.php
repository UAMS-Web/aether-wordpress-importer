<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations;

use Closure;
use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;

/**
 * Matches a WordPress location's service lines to `organizations` entries (wordpress-importer#7).
 *
 * WordPress keeps `location_service_line` as a serialized list of `service_line` term ids,
 * not as term relationships, so each id is resolved through the export's term list. The
 * service lines became `organizations` entries with the `service_line` role
 * (uams-statamic-archive#957), under the term's slug with `-service-line` appended and its
 * name with "Service Line" appended; an entry is matched by either, or by the bare slug or
 * name. A term `PinnedOrganizations` names takes that entry instead. No entry is created. `service_line_query` is turned on when at least one matches,
 * because `service_line` is required once it is on. A term with no match, an id the export
 * does not define, and a value that is not a list of ids are reported.
 */
final class LocationServiceLineMatcher
{
    /**
     * The organization role a service line carries.
     */
    public const string ROLE = 'service_line';

    /**
     * Lists the service-line organizations as id, slug and title.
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
     * @param  ?Closure  $organizations  Lists the service-line organizations; reads `organizations` when null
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
                if (! $entry instanceof Entry || $entry->hasOrigin() === true || $entry->get('organization_role') !== self::ROLE) {
                    continue;
                }

                // The index checks each value
                $organizations[] = ['id' => $entry->id(), 'slug' => $entry->slug(), 'title' => $entry->get('title')];
            }

            return $organizations;
        };
    }

    /**
     * Match a location's service lines.
     *
     * @param  string  $value  The stored `location_service_line` value
     * @param  array<array-key, array{slug: string, name: string}>  $terms  The export's `service_line` terms, by term id
     * @param  string  $key  The meta key the value was read from, for the report
     * @return array{data: array<string, bool|list<string>>, unreadable: list<string>} The fields, and a description of each value left out
     */
    public function map(
        string $value,
        array $terms,
        string $key = 'location_service_line'
    ): array {
        if (trim($value) === '') {
            return ['data' => [], 'unreadable' => []];
        }

        // The value is a serialized list of term ids, or one bare id
        $ids = ctype_digit(trim($value)) ? [trim($value)] : @unserialize($value, ['allowed_classes' => false]);

        if (! \is_array($ids)) {
            return ['data' => [], 'unreadable' => ["{$key}: '{$value}' is not a list of term ids"]];
        }

        $matched = [];
        $unreadable = [];

        foreach ($ids as $id) {
            if (! \is_int($id) && (! \is_string($id) || ! ctype_digit($id))) {
                $unreadable[] = "{$key}: ".var_export($id, true).' is not a term id';

                continue;
            }

            // An integer and a numeric string read the same key
            // @pest-mutate-ignore: RemoveStringCast
            $term = $terms[(string) $id] ?? null;

            if ($term === null) {
                $unreadable[] = "{$key}: term {$id} is not in the export";

                continue;
            }

            $pinned = PinnedOrganizations::SERVICE_LINES[$term['slug']] ?? null;
            $matches = $pinned !== null && ($this->holds)($pinned) === true ? [$pinned] : $this->match($term['slug'], $term['name']);

            if (\count($matches) !== 1) {
                $found = $matches === [] ? 'has no service-line organization' : 'matches more than one service-line organization';
                $unreadable[] = "service_line '{$term['slug']}' ({$term['name']}) {$found}";

                continue;
            }

            if (! \in_array($matches[0], $matched, true)) {
                $matched[] = $matches[0];
            }
        }

        $data = $matched === [] ? [] : ['service_line_query' => true, 'service_line' => $matched];

        return ['data' => $data, 'unreadable' => $unreadable];
    }

    /**
     * Find the organizations a service-line term matches: by slug, then by title.
     *
     * @param  string  $slug  The term slug
     * @param  string  $name  The term name
     * @return list<string> The matching entry ids
     */
    private function match(
        string $slug,
        string $name
    ): array {
        $index = $this->index ??= $this->buildIndex();

        foreach (["{$slug}-service-line", $slug] as $candidate) {
            if (isset($index['slugs'][$candidate])) {
                return [$index['slugs'][$candidate]];
            }
        }

        foreach ([self::normalize("{$name} Service Line"), self::normalize($name)] as $title) {
            if (isset($index['titles'][$title])) {
                return $index['titles'][$title];
            }
        }

        return [];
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
     * @return string The title in lower case, with runs of space made one
     */
    private static function normalize(
        string $title
    ): string {
        // `preg_replace()` returns null only for a malformed pattern, and this one is fixed
        // @pest-mutate-ignore: RemoveStringCast
        return mb_strtolower(trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    }
}
