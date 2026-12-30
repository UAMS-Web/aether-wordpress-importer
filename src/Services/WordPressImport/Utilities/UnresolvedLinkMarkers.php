<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Illuminate\Support\Collection;
use Statamic\Entries\Entry;

/**
 * Keeps the internal links an invocation could not resolve on the entry that holds them (#893).
 *
 * A run imports one content type per invocation, and the deferred links live in memory, so a link to a type
 * imported by a later invocation was reported and then forgotten. The marker is the same record the run keeps
 * in memory, stored on the entry under {@see self::KEY}: the final pass of a later invocation reads it back,
 * resolves what the entries imported since can answer, and writes back only what is still open. The link
 * itself stays in the entry's content as the WordPress URL until it resolves.
 *
 * @phpstan-import-type DeferredLinkData from LinkProcessor
 */
final class UnresolvedLinkMarkers
{
    /**
     * The entry key holding the links that are still unresolved.
     */
    public const string KEY = 'wordpress_unresolved_links';

    /**
     * The links earlier invocations left unresolved, by the id of the entry that holds them.
     *
     * An entry of a collection such as `people` is on the default site, whatever site the run was for, so its links
     * say which site they belong to (#1289).
     *
     * @param  string  $site  The Statamic site handle
     * @return array<string, list<DeferredLinkData>> The links, for each entry carrying a marker
     */
    public static function carried(
        string $site
    ): array {
        $query = EntryQueryHelper::query();
        // Only narrows what is loaded: an entry without the marker yields no links below
        // @pest-mutate-ignore: RemoveMethodCall
        $query->whereNotNull(self::KEY);

        $found = $query->get();
        $carried = [];

        // An entry query answers with a collection; the check only narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
        $entries = $found instanceof Collection ? $found->all() : [];

        foreach ($entries as $entry) {
            // Every item of an entry query is an entry; the check only narrows the type
            // @pest-mutate-ignore: InstanceOfToTrue
            $id = $entry instanceof Entry ? $entry->id() : null;

            if (\is_string($id)) {
                $links = self::links($entry->get(self::KEY));
                $collection = $entry->collectionHandle();
                $isOfSite = \is_string($collection) && DefaultSiteCollections::contains($collection)
                    ? isset(\array_column($links, null, 'site')[$site])
                    : $entry->locale() === $site;

                if ($isOfSite && $links !== []) {
                    $carried[$id] = $links;
                }
            }
        }

        return $carried;
    }

    /**
     * Put the links still unresolved on an entry, or drop the marker when none are, without saving it.
     *
     * @param  Entry  $entry  The entry that holds the links
     * @param  list<DeferredLinkData>  $links  The links still unresolved
     * @return bool Whether the marker changed, so the entry needs saving
     */
    public static function apply(
        Entry $entry,
        array $links
    ): bool {
        if (self::links($entry->get(self::KEY)) === $links) {
            return false;
        }

        if ($links === []) {
            $entry->remove(self::KEY);
        } else {
            $entry->set(self::KEY, $links);
        }

        return true;
    }

    /**
     * Read the links a stored marker holds, leaving out anything that is not a link record.
     *
     * @param  mixed  $value  The stored value
     * @return list<DeferredLinkData> The well-formed links
     */
    public static function links(
        mixed $value
    ): array {
        $links = [];

        foreach (\is_array($value) ? $value : [] as $record) {
            if (! \is_array($record)) {
                continue;
            }

            $link = self::link($record);

            if ($link !== null) {
                $links[] = $link;
            }
        }

        return $links;
    }

    /**
     * Read one stored link record.
     *
     * @param  array<mixed>  $record  The stored record
     * @return ?DeferredLinkData The link, or null when a required value is missing or not a string
     */
    private static function link(
        array $record
    ): ?array {
        $url = $record['url'] ?? null;
        $postName = $record['post_name'] ?? null;
        $postId = $record['post_id'] ?? null;
        $postType = $record['post_type'] ?? null;
        $sourceCollection = $record['source_collection_handle'] ?? null;
        $site = $record['site'] ?? null;

        if (! \is_string($url) || ! \is_string($postName) || ! \is_string($postId) || ! \is_string($postType)
            || ! \is_string($sourceCollection) || ! \is_string($site)) {
            return null;
        }

        $collection = $record['collection_handle'] ?? null;
        $fragment = $record['fragment'] ?? null;
        $query = $record['query'] ?? null;

        return [
            'url' => $url,
            'post_name' => $postName,
            'post_id' => $postId,
            'post_type' => $postType,
            'collection_handle' => \is_string($collection) ? $collection : null,
            'source_collection_handle' => $sourceCollection,
            'site' => $site,
            'fragment' => \is_string($fragment) ? $fragment : null,
            'query' => \is_string($query) ? $query : null,
        ];
    }
}
