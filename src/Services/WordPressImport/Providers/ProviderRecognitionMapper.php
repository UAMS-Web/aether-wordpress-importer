<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

use Closure;
use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationTermMatcher;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;

/**
 * Maps a Find-a-Doc provider's recognitions onto the `person` blueprint
 * (wordpress-importer#8).
 *
 * `physician_recognitions` is a list of `recognition` term ids. Each term is matched to
 * an existing `recognition_lists` entry by slug or title, and none is created, so a list
 * the host does not have is reported. `recognition_lists` holds the matched entries' ids,
 * in stored order; the host keeps each list's members in step with it.
 */
final class ProviderRecognitionMapper
{
    /**
     * The collection the recognitions are matched to.
     */
    public const string COLLECTION = 'recognition_lists';

    /**
     * Lists the `recognition_lists` entries as slug to title and as slug to id.
     *
     * @var Closure(): array{titles: array<string, string>, ids: array<string, string>}
     */
    private readonly Closure $lists;

    /**
     * The `recognition_lists` entries, read once.
     *
     * @var array{titles: array<string, string>, ids: array<string, string>}|null
     */
    private ?array $entries = null;

    /**
     * Matches recognitions to `recognition_lists` entries.
     */
    private readonly LocationTermMatcher $matcher;

    /**
     * Create the mapper.
     *
     * @param  (Closure(): array{titles: array<string, string>, ids: array<string, string>})|null  $lists  Lists the `recognition_lists` entries; reads Statamic when null
     */
    public function __construct(?Closure $lists = null)
    {
        $this->lists = $lists ?? self::hostLists(...);
        $this->matcher = new LocationTermMatcher(
            fn (string $collection): ?array => $collection === self::COLLECTION ? $this->entries()['titles'] : null,
            ['recognition' => ['field' => 'recognition_lists', 'taxonomy' => self::COLLECTION, 'single' => false]]
        );
    }

    /**
     * Map a provider's recognitions.
     *
     * @param  array<string, string>  $meta  The provider's postmeta, one value per key
     * @param  Closure(string): array<array-key, array{slug: string, name: string}>  $terms  Lists the export's terms in a WordPress taxonomy, by term id
     * @return array{data: array<string, mixed>, unreadable: list<string>} The fields, and each value left out
     */
    public function map(array $meta, Closure $terms): array
    {
        $unreadable = [];

        // Match each recognition to an existing list, in stored order
        $matched = $this->matcher->map(array_map(
            static fn (array $term): array => ['taxonomy' => 'recognition', 'slug' => $term['slug'], 'name' => $term['name']],
            ProviderTermMapper::resolve($meta, 'physician_recognitions', $terms('recognition'), $unreadable)
        ));
        $unreadable = [...$unreadable, ...$matched['unreadable']];
        $slugs = $matched['data']['recognition_lists'] ?? [];
        $ids = [];

        foreach (\is_array($slugs) ? $slugs : [] as $slug) {
            $id = $this->entries()['ids'][$slug] ?? null;

            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return ['data' => $ids === [] ? [] : ['recognition_lists' => $ids], 'unreadable' => $unreadable];
    }

    /**
     * The `recognition_lists` entries, read on first use.
     *
     * @return array{titles: array<string, string>, ids: array<string, string>} The titles and ids, by slug
     */
    private function entries(): array
    {
        return $this->entries ??= ($this->lists)();
    }

    /**
     * List the host's `recognition_lists` entries.
     *
     * @return array{titles: array<string, string>, ids: array<string, string>} The titles and ids, by slug
     */
    public static function hostLists(): array
    {
        $query = EntryQueryHelper::query();
        $query->where('collection', self::COLLECTION);

        $found = $query->get();
        $lists = ['titles' => [], 'ids' => []];

        // An entry query answers with a collection of entries; the checks only narrow the types
        // @pest-mutate-ignore: InstanceOfToTrue
        $entries = $found instanceof Collection ? $found->all() : [];

        // A localized copy shares its origin's slug, so only origins are read
        foreach ($entries as $entry) {
            // @pest-mutate-ignore: InstanceOfToTrue
            if (! $entry instanceof Entry || $entry->hasOrigin() === true) {
                continue;
            }

            $id = $entry->id();
            $slug = $entry->slug();
            $title = $entry->get('title');

            if (\is_string($id) && \is_string($slug)) {
                $lists['ids'][$slug] = $id;
                $lists['titles'][$slug] = \is_string($title) ? $title : '';
            }
        }

        return $lists;
    }
}
