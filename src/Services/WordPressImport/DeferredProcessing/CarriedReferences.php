<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\ClinicalResources\ClinicalResourceFieldMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\RevisionParents;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\DefaultSiteCollections;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FindADocEntryResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FindADocTermResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\NewsArticleResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\UnresolvedReferenceMarkers;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;

/**
 * Fills in the references entries still wait for, once the run's content types are all imported (#998).
 *
 * The references are read from the entries ({@see UnresolvedReferenceMarkers}), not from memory, so this covers
 * the ones this run left open and the ones any earlier run of the site did. What the entries and terms imported
 * since can answer is written into its field in WordPress order, and each one still open is reported, with its
 * page and id. A block an editor has deleted takes its references with it.
 *
 * @phpstan-import-type Source from WordPressSource
 * @phpstan-import-type Record from UnresolvedReferenceMarkers
 * @phpstan-import-type Slot from UnresolvedReferenceMarkers
 */
final class CarriedReferences
{
    /**
     * The terms found so far, by taxonomy and source, with null for a source nothing answers.
     *
     * @var array<string, ?string>
     */
    private array $terms = [];

    /**
     * The entries carrying each post looked up so far, by source site, collection, site and post id.
     *
     * @var array<string, list<string>>
     */
    private array $found = [];

    /**
     * The resolver of each source site's posts.
     *
     * @var array<string, FindADocEntryResolver>
     */
    private array $resolvers = [];

    /**
     * @param  string  $site  The Statamic site handle
     */
    private function __construct(
        private readonly string $site
    ) {}

    /**
     * Fill in what the site's entries still wait for, and report what stays open.
     *
     * @param  string  $site  The Statamic site handle
     * @param  OutputInterface  $output  Console output interface
     */
    public static function resolve(
        string $site,
        OutputInterface $output
    ): void {
        $pass = new self($site);
        $pageLink = ProcessingContext::getWordPressPageLink();

        $entries = UnresolvedReferenceMarkers::carriedBy($site);
        $pass->confirmPosts($pass->waitedForBy($entries));

        foreach ($entries as $entry) {
            // A report names the page it is about, not the last one the run imported
            $url = $entry->get('original_wordpress_url');
            ProcessingContext::setWordPressPageLink(\is_string($url) ? $url : null);

            $pass->finish($entry, $output);
        }

        ProcessingContext::setWordPressPageLink($pageLink);
    }

    /**
     * Keep the relationship links nothing answers on the entries that hold them, so a later run can fill them in
     * (#955).
     *
     * Each is tried once more before it is kept. A relationship mapper looks only for an entry that carries the id,
     * so an id that is a revision of an imported post is linked here, by the run that writes the entry (#1247).
     *
     * @param  list<array{source: string, site: string, post_id: string, collection: string, field?: string, slots?: list<array{entry: string}|array{post: string}>, ...}>  $links  The links left open, as {@see UnresolvedFindADocLinks} holds them
     * @param  string  $site  The Statamic site handle
     * @return list<array{source: string, post_id: string, field: string, posts: non-empty-list<string>}> The posts linked after all, by the item and field that name them
     */
    public static function keep(
        array $links,
        string $site
    ): array {
        $sourceSite = ProcessingContext::getSourceSite();
        $waiting = [];

        // Without a source site no later run can tell which post a reference names
        if ($sourceSite === null) {
            return [];
        }

        foreach ($links as $link) {
            // The collections are all distinct strings, so a loose search finds the same type
            // @pest-mutate-ignore: TrueToFalse
            $wordPressType = \array_search($link['collection'], FindADocEntryResolver::COLLECTIONS, true);

            if ($link['site'] !== $site || $wordPressType === false || ! isset($link['field'], $link['slots'])) {
                continue;
            }

            $order = self::slots($link['slots'], $sourceSite);

            if ($order === []) {
                continue;
            }

            $waiting["{$link['source']}::{$link['post_id']}"][$link['field']] = [
                'set' => null,
                'field' => $link['field'],
                'wordpress_type' => $wordPressType,
                'order' => $order,
            ];
        }

        $pass = new self($site);
        $pass->confirmPosts(\array_map(
            static fn (array $record): array => ['record' => $record, 'site' => $site],
            \array_merge(...\array_map(\array_values(...), \array_values($waiting)))
        ));
        $pageLink = ProcessingContext::getWordPressPageLink();
        $linked = [];

        foreach ($waiting as $item => $records) {
            // Neither a collection handle nor a post id holds `::`, so the limit changes nothing
            // @pest-mutate-ignore: IncrementInteger
            [$collection, $postId] = \explode('::', $item, 2);
            $home = DefaultSiteCollections::for($collection, $site);
            $found = ProviderRelationshipMapper::hostEntries($collection, $home, $postId);
            $entry = \count($found) === 1 ? EntryFacade::find($found[0]) : null;

            // An item that did not import, or imported twice, has no one entry to keep them on
            if (! $entry instanceof Entry) {
                continue;
            }

            // A report names the item it is about, not the last one the run imported
            $url = $entry->get('original_wordpress_url');
            ProcessingContext::setWordPressPageLink(\is_string($url) ? $url : null);

            foreach ($pass->mark($entry, $records, $home === $site ? null : $site) as $field => $posts) {
                $linked[] = ['source' => $collection, 'post_id' => $postId, 'field' => $field, 'posts' => $posts];
            }
        }

        ProcessingContext::setWordPressPageLink($pageLink);

        return $linked;
    }

    /**
     * A field's order as a marker stores it.
     *
     * @param  list<array{entry: string}|array{post: string}>  $slots  The order a relationship mapper gave
     * @param  string  $sourceSite  The source site the posts are on
     * @return list<Slot> The order, or nothing when no post in it can be waited for
     */
    private static function slots(
        array $slots,
        string $sourceSite
    ): array {
        $order = [];
        $waits = false;

        foreach ($slots as $slot) {
            if (isset($slot['entry'])) {
                $order[] = ['value' => $slot['entry']];
            } elseif (NewsArticleResolver::isWellFormedId($slot['post'])) {
                $order[] = ['source' => WordPressSource::make($sourceSite, (int) $slot['post'], WordPressSource::POST)];
                $waits = true;
            }
        }

        return $waits ? $order : [];
    }

    /**
     * Fill in what an entry's own fields wait for, and add what is still open to its marker, replacing any record it
     * had for those fields.
     *
     * @param  Entry  $entry  The entry
     * @param  array<string, Record>  $records  The records, by field
     * @param  ?string  $targetSite  The Statamic site the targets are on, when not the entry's own
     * @return array<string, non-empty-list<string>> The posts linked, by field
     */
    private function mark(
        Entry $entry,
        array $records,
        ?string $targetSite
    ): array {
        $marker = \array_values(\array_filter(
            UnresolvedReferenceMarkers::records($entry->get(UnresolvedReferenceMarkers::KEY)),
            static fn (array $record): bool => $record['set'] !== null || ! isset($records[$record['field']])
        ));

        if ($targetSite !== null) {
            $records = \array_map(static fn (array $record): array => [...$record, 'statamic_site' => $targetSite], $records);
        }

        [$data, $open] = $this->fillAll($entry, $records);

        if (! self::store($entry, $data, [...$marker, ...\array_values($open)])) {
            return [];
        }

        $linked = [];

        foreach ($records as $field => $record) {
            $posts = \array_values(\array_diff(self::postsIn($record), self::postsIn($open[$field] ?? null)));

            if ($posts !== []) {
                $linked[$field] = $posts;
            }
        }

        return $linked;
    }

    /**
     * The posts a record waits for.
     *
     * @param  ?Record  $record  The record, or null for one with nothing left open
     * @return list<string> The post ids, in WordPress order
     */
    private static function postsIn(
        ?array $record
    ): array {
        $posts = [];

        foreach ($record['order'] ?? [] as $slot) {
            if (isset($slot['source'])) {
                $posts[] = (string) $slot['source']['id'];
            }
        }

        return $posts;
    }

    /**
     * Save an entry's data with the records it still waits for, reporting a save the site refuses.
     *
     * @param  Entry  $entry  The entry
     * @param  array<int|string, mixed>  $data  Its data
     * @param  list<Record>  $open  The records still open
     * @return bool False when the site refused the save
     */
    private static function store(
        Entry $entry,
        array $data,
        array $open
    ): bool {
        unset($data[UnresolvedReferenceMarkers::KEY]);

        // Work on a copy, so a save a listener refuses leaves the entry in memory as its file is
        $copy = clone $entry;
        $copy->data($open === [] ? $data : [...$data, UnresolvedReferenceMarkers::KEY => $open]);

        if ($copy->save() === false) {
            self::reportRefused($entry);

            return false;
        }

        return true;
    }

    /**
     * Report an entry whose references the site refused to have saved on it.
     *
     * @param  Entry  $entry  The entry
     */
    private static function reportRefused(
        Entry $entry
    ): void {
        ImportWarningManager::addWarning('content', 'overwrite_refused', [
            'collection' => $entry->collectionHandle(),
            'slug' => $entry->slug(),
            'entry_id' => $entry->id(),
        ]);
    }

    /**
     * The records some entries wait on, each with the Statamic site its targets are on.
     *
     * @param  list<Entry>  $entries  The entries that wait for references
     * @return list<array{record: Record, site: string}> The records
     */
    private function waitedForBy(
        array $entries
    ): array {
        $waiting = [];

        foreach ($entries as $entry) {
            foreach (UnresolvedReferenceMarkers::records($entry->get(UnresolvedReferenceMarkers::KEY)) as $record) {
                $waiting[] = ['record' => $record, 'site' => $this->targetSite($entry, $record)];
            }
        }

        return $waiting;
    }

    /**
     * Settle which of the posts no entry carries are only not imported yet, before each is asked about (#1240).
     *
     * A run can leave thousands of them, and nearly all are posts a later run imports. Asked about one at a time,
     * they took most of a run.
     *
     * @param  list<array{record: Record, site: string}>  $records  The records waited on, each with the Statamic site its targets are on
     */
    private function confirmPosts(
        array $records
    ): void {
        // Only a run that reads the migration API can ask
        if (! RevisionParents::canConfirm()) {
            return;
        }

        $sourceSite = ProcessingContext::getSourceSite();
        $waiting = [];
        $seen = [];

        foreach ($records as ['record' => $record, 'site' => $site]) {
            $type = $record['wordpress_type'];
            $collection = FindADocEntryResolver::COLLECTIONS[$type] ?? null;

            if ($collection === null) {
                continue;
            }

            $home = DefaultSiteCollections::for($collection, $site);

            foreach ($record['order'] as $slot) {
                $source = $slot['source'] ?? null;

                // Only the site the run reads can say what an id is, and only a post has a revision
                if ($source === null || $source['type'] !== WordPressSource::POST || $source['site'] !== $sourceSite) {
                    continue;
                }

                $key = "{$type}::{$home}::{$source['id']}";

                // Many entries can wait for one post
                if (isset($seen[$key])) {
                    continue;
                }

                // `isset()` finds either boolean
                // owner: @joshdaugherty, review: 2027-03-27
                // @pest-mutate-ignore: TrueToFalse
                $seen[$key] = true;

                if ($this->entriesOf($source['site'], $collection, $home, (string) $source['id']) === []) {
                    $waiting[$type][] = $source['id'];
                }
            }
        }

        foreach ($waiting as $type => $ids) {
            RevisionParents::confirmPosts($type, $ids);
        }
    }

    /**
     * The Statamic site a record's targets are on: the entry's own, unless the record says otherwise (#955).
     *
     * @param  Entry  $entry  The entry
     * @param  Record  $record  One of its records
     * @return string The site handle
     */
    private function targetSite(
        Entry $entry,
        array $record
    ): string {
        $locale = $entry->locale();

        return $record['statamic_site'] ?? (\is_string($locale) ? $locale : $this->site);
    }

    /**
     * Fill in one entry's references, saving it when anything changed.
     *
     * @param  Entry  $entry  The entry
     * @param  OutputInterface  $output  Console output interface
     */
    private function finish(
        Entry $entry,
        OutputInterface $output
    ): void {
        $stored = $entry->get(UnresolvedReferenceMarkers::KEY);
        [$data, $open, $filled] = $this->fillAll($entry, UnresolvedReferenceMarkers::records($stored));
        $open = \array_values($open);

        $slug = $entry->slug();
        // An entry always has a slug; the check only narrows the type
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $slug = \is_string($slug) ? $slug : '';
        $this->report($open, $slug);

        // Nothing resolved and no block is gone, so the entry is as it was
        if ($open === $stored) {
            return;
        }

        if (! self::store($entry, $data, $open)) {
            $output->writeln("<comment>Left entry '{$slug}' as it was: the site refused the save that fills in its references.</comment>");

            return;
        }

        if ($filled > 0) {
            $output->writeln("Filled in {$filled} reference(s) of '{$slug}' to content imported after it.");
        }
    }

    /**
     * Fill in an entry's references, in its data and not on the entry.
     *
     * @template TKey of array-key
     *
     * @param  Entry  $entry  The entry
     * @param  array<TKey, Record>  $records  The records to fill in
     * @return array{array<int|string, mixed>, array<TKey, Record>, int} The entry's data, the records still open, and the number of references filled in
     */
    private function fillAll(
        Entry $entry,
        array $records
    ): array {
        $fields = $entry->data();
        // An entry's data is a collection; the check only narrows the type
        // owner: @joshdaugherty, review: 2027-03-27
        // @pest-mutate-ignore: InstanceOfToTrue
        $data = $fields instanceof Collection ? $fields->all() : [];
        $open = [];
        $filled = 0;

        foreach ($records as $key => $record) {
            [$data, $left, $count] = $this->fill($data, $record, $this->targetSite($entry, $record));
            $filled += $count;

            // A Provider Spotlight's publish tether follows its featured provider (#65)
            if ($count > 0 && $record['set'] === null && $record['field'] === ClinicalResourceFieldMapper::FEATURED_PROVIDER) {
                $data[ClinicalResourceFieldMapper::PUBLISH_DEPENDENCY] = $data[ClinicalResourceFieldMapper::FEATURED_PROVIDER];
            }

            if ($left !== null) {
                $open[$key] = $left;
            }
        }

        return [$data, $open, $filled];
    }

    /**
     * Fill in the references of one field.
     *
     * @param  array<int|string, mixed>  $data  The entry's data
     * @param  Record  $record  The field's record
     * @param  string  $site  The Statamic site the targets are on
     * @return array{array<int|string, mixed>, ?Record, int} The data, the record when a reference is still open, and the number filled in
     */
    private function fill(
        array $data,
        array $record,
        string $site
    ): array {
        $order = $record['order'];
        $filled = [];

        // The references are resolved only where the field is, so a block that is gone reports none (#1243)
        $update = function (array $holder) use ($record, $site, &$filled): array {
            $order = $record['order'];

            foreach ($order as $position => $slot) {
                $value = isset($slot['source']) ? $this->answer($record['wordpress_type'], $slot['source'], $site) : null;

                if ($value !== null) {
                    $filled[$position] = $value;
                }
            }

            $values = \array_values(Arr::wrap($holder[$record['field']] ?? null));

            foreach ($filled as $position => $value) {
                $values = self::place($values, $order, $position, $value);
                $order[$position] = ['value' => $value];
            }

            if ($filled !== []) {
                $holder[$record['field']] = $values;
            }

            return $holder;
        };

        $updated = $record['set'] === null ? $update($data) : self::updateSet($data, $record['set'], $update);

        // The block is gone, and nothing is left to wait for
        if ($updated === null) {
            return [$data, null, 0];
        }

        foreach ($filled as $position => $value) {
            $order[$position] = ['value' => $value];
        }

        $isOpen = \array_filter($order, static fn (array $slot): bool => isset($slot['source'])) !== [];

        return [$updated, $isOpen ? [...$record, 'order' => $order] : null, \count($filled)];
    }

    /**
     * Put a resolved reference into a field, where WordPress had it.
     *
     * It takes its placeholder's place when the field still holds one. Otherwise it goes after the nearest
     * reference before it that the field still holds, so what an editor added or removed since stays that way.
     *
     * @param  list<mixed>  $values  The field's values
     * @param  non-empty-array<int, Slot>  $order  The field's references, in WordPress order
     * @param  int  $position  The place of the resolved reference in that order
     * @param  string  $value  What it resolved to
     * @return list<mixed> The field's values, with the reference once
     */
    private static function place(
        array $values,
        array $order,
        int $position,
        string $value
    ): array {
        $placeholder = $order[$position]['value'] ?? null;
        $at = $placeholder === null ? false : \array_search($placeholder, $values, true);

        if (\in_array($value, $values, true)) {
            // The field already holds it, so only the placeholder goes
            if ($at !== false) {
                \array_splice($values, $at, 1);
            }

            return $values;
        }

        if ($at !== false) {
            \array_splice($values, $at, 1, [$value]);

            return $values;
        }

        $index = 0;

        foreach (\array_slice($order, 0, $position) as $before) {
            $found = \array_search($before['value'] ?? null, $values, true);

            if ($found !== false) {
                $index = $found + 1;
            }
        }

        \array_splice($values, $index, 0, [$value]);

        return $values;
    }

    /**
     * Update the block with the given id, wherever the data holds it.
     *
     * @param  array<int|string, mixed>  $node  The data
     * @param  string  $set  The block's id
     * @param  callable(array<int|string, mixed>): array<int|string, mixed>  $update  Gives the updated block
     * @return ?array<int|string, mixed> The data with the block updated, or null when it holds no such block
     */
    private static function updateSet(
        array $node,
        string $set,
        callable $update
    ): ?array {
        if (($node['id'] ?? null) === $set) {
            return $update($node);
        }

        foreach ($node as $key => $child) {
            $updated = \is_array($child) ? self::updateSet($child, $set, $update) : null;

            if ($updated !== null) {
                $node[$key] = $updated;

                return $node;
            }
        }

        return null;
    }

    /**
     * What a reference resolves to now.
     *
     * @param  string  $wordPressType  The WordPress post type or taxonomy
     * @param  Source  $source  The WordPress object it names
     * @param  string  $site  The Statamic site the target is on
     * @return ?string The entry id or term slug, or null when nothing imported carries it
     */
    private function answer(
        string $wordPressType,
        array $source,
        string $site
    ): ?string {
        // The target is the one on the site the page came from, whatever site this run imports. Many pages can wait
        // for one target, and nothing is imported during this pass, so what is found is kept, a miss included
        $from = $source['site'];

        // Asked for every page, so each page linked through a revision is reported (#1243). Only the entries are kept
        if ($source['type'] !== WordPressSource::TERM) {
            $resolver = $this->resolvers[$from] ??= new FindADocEntryResolver(
                fn (string $collection, string $site, string $postId): array => $this->entriesOf($from, $collection, $site, $postId),
                $from
            );

            return $resolver->entryIdFor($wordPressType, (string) $source['id'], $site);
        }

        $key = "{$wordPressType}::{$from}::{$source['id']}";

        if (! \array_key_exists($key, $this->terms)) {
            $this->terms[$key] = new FindADocTermResolver(static fn (string $taxonomy, int $termId): array => FindADocTermResolver::hostTerms($taxonomy, $termId, $from))
                ->slugFor($wordPressType, (string) $source['id']);
        }

        return $this->terms[$key];
    }

    /**
     * The entries carrying a post, looked up once.
     *
     * @param  string  $from  The source site the post is on
     * @param  string  $collection  The collection the post is imported into
     * @param  string  $site  The Statamic site its entry is on
     * @param  string  $postId  The WordPress post id
     * @return list<string> The entry ids
     */
    private function entriesOf(
        string $from,
        string $collection,
        string $site,
        string $postId
    ): array {
        return $this->found["{$from}::{$collection}::{$site}::{$postId}"] ??= ProviderRelationshipMapper::hostEntries($collection, $site, $postId, $from);
    }

    /**
     * Report each reference still open.
     *
     * @param  list<Record>  $records  The records still open
     * @param  string  $slug  The entry's slug
     */
    private function report(
        array $records,
        string $slug
    ): void {
        foreach ($records as $record) {
            foreach ($record['order'] as $slot) {
                if (! isset($slot['source'])) {
                    continue;
                }

                $id = (string) $slot['source']['id'];

                if ($slot['source']['type'] === WordPressSource::TERM) {
                    FindADocTermResolver::reportUnresolved($record['wordpress_type'], $id, $this->site, $slug);
                } elseif (FindADocEntryResolver::noPostOn($id, $slot['source']['site'])) {
                    // A post deleted from the source site is counted, not reported (#1091)
                    FindADocEntryResolver::skipDeleted($record['wordpress_type'], $id, $this->site, $slug);
                } else {
                    FindADocEntryResolver::reportUnresolved($record['wordpress_type'], $id, $this->site, $slug);
                }
            }
        }
    }
}
