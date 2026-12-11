<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations;

use Closure;
use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use Statamic\Fields\Blueprint;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;

/**
 * Matches a WordPress location's `building` term to its `facilities` entry (wordpress-importer#7).
 *
 * The building terms are imported as `facilities` entries by the building import (#55),
 * which keeps each term's slug, or matches an existing entry by slug and then by title.
 * This looks the entry up the same way, among the building family only, and writes its id
 * to `facility`. No entry is created. An explicit `_none` term clears the saved facility
 * on a rerun. A term with no entry is reported; so is a match on a building complex,
 * which is imported but which the field's choices in the control panel do not offer.
 */
final class LocationFacilityMatcher
{
    /**
     * The WordPress term that means the location is in no building.
     */
    public const string NONE = '_none';

    /**
     * The blueprints a building term can land on.
     *
     * @var list<string>
     */
    public const array BLUEPRINTS = ['building', 'building_division', 'building_complex'];

    /**
     * The blueprints the `facility` field offers.
     *
     * @var list<string>
     */
    public const array OFFERED = ['building', 'building_division'];

    /**
     * Lists the building-family entries as id, slug, title and blueprint.
     */
    private readonly Closure $entries;

    /**
     * The entries, once read: by slug, and the ids by normalized title.
     *
     * @var ?array{slugs: array<string, array{id: string, blueprint: string}>, titles: array<string, list<array{id: string, blueprint: string}>>}
     */
    private ?array $index = null;

    /**
     * Create the matcher.
     *
     * @param  ?Closure  $entries  Lists the building-family entries; reads `facilities` when null
     */
    public function __construct(
        ?Closure $entries = null
    ) {
        $this->entries = $entries ?? static function (): array {
            $query = EntryQueryHelper::query();
            $query->where('collection', 'facilities');

            $found = $query->get();
            $listed = [];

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

                // An entry always resolves a blueprint; the check is for the analyzer
                $blueprint = $entry->blueprint();
                // @pest-mutate-ignore: InstanceOfToTrue
                $handle = $blueprint instanceof Blueprint ? $blueprint->handle() : null;

                // The index checks each value
                $listed[] = ['id' => $entry->id(), 'slug' => $entry->slug(), 'title' => $entry->get('title'), 'blueprint' => $handle];
            }

            return $listed;
        };
    }

    /**
     * Match a location's building terms.
     *
     * @param  list<array{taxonomy: string, slug: string, name: string}>  $categories  The location's `<category>` elements
     * @return array{data: array<string, ?string>, unreadable: list<string>, notes: list<string>} The facility id (null when explicitly deselected), with unmatched terms and notes
     */
    public function map(
        array $categories
    ): array {
        $buildings = array_values(array_filter($categories, static fn (array $category): bool => $category['taxonomy'] === 'building'));
        if (\count($buildings) === 1 && $buildings[0]['slug'] === self::NONE) {
            return ['data' => ['facility' => null], 'unreadable' => [], 'notes' => []];
        }

        $data = [];
        $unreadable = [];
        $notes = [];

        foreach ($buildings as $category) {
            if ($category['slug'] === self::NONE) {
                continue;
            }

            $label = "building '{$category['slug']}' ({$category['name']})";
            $matches = $this->match($category['slug'], $category['name']);

            if (\count($matches) !== 1) {
                $unreadable[] = $matches === []
                    ? "{$label} has no facilities entry"
                    : "{$label} matches more than one facilities entry by title";

                continue;
            }

            // The field holds one facility
            if (isset($data['facility'])) {
                $unreadable[] = "{$label}: left out, because facility holds one entry";

                continue;
            }

            $data['facility'] = $matches[0]['id'];

            // The index admits only the listed blueprints, all of them strings
            // @pest-mutate-ignore: TrueToFalse
            if (! \in_array($matches[0]['blueprint'], self::OFFERED, true)) {
                $notes[] = "{$label} is a {$matches[0]['blueprint']} entry, which the facility field's choices do not offer";
            }
        }

        return ['data' => $data, 'unreadable' => $unreadable, 'notes' => $notes];
    }

    /**
     * Find the entries a building term matches: by slug, then by title.
     *
     * @param  string  $slug  The term slug
     * @param  string  $name  The term name
     * @return list<array{id: string, blueprint: string}> The matches
     */
    private function match(
        string $slug,
        string $name
    ): array {
        $index = $this->index ??= $this->buildIndex();

        if (isset($index['slugs'][$slug])) {
            return [$index['slugs'][$slug]];
        }

        return $index['titles'][self::normalize($name)] ?? [];
    }

    /**
     * Index the entries by slug and by normalized title.
     *
     * @return array{slugs: array<string, array{id: string, blueprint: string}>, titles: array<string, list<array{id: string, blueprint: string}>>} The index
     */
    private function buildIndex(): array
    {
        $index = [];
        $index['slugs'] = [];
        $index['titles'] = [];
        $listed = ($this->entries)();

        foreach (\is_array($listed) ? $listed : [] as $entry) {
            if (! \is_array($entry) || ! \is_string($entry['id'] ?? null) || ! \is_string($entry['slug'] ?? null) || ! \in_array($entry['blueprint'] ?? null, self::BLUEPRINTS, true)) {
                continue;
            }

            $found = ['id' => $entry['id'], 'blueprint' => $entry['blueprint']];
            $index['slugs'][$entry['slug']] = $found;
            $title = $entry['title'] ?? null;

            if (\is_string($title) && trim($title) !== '') {
                $index['titles'][self::normalize($title)][] = $found;
            }
        }

        return $index;
    }

    /**
     * Normalize a title for comparison.
     *
     * @param  string  $title  The title
     * @return string The title in lower case, with curly quotes straightened and runs of space made one
     */
    private static function normalize(
        string $title
    ): string {
        $title = str_replace(["\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}"], ["'", "'", '"', '"'], html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        // `preg_replace()` returns null only for a malformed pattern, and this one is fixed
        // @pest-mutate-ignore: RemoveStringCast
        return mb_strtolower(trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $title)));
    }
}
