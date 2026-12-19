<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FindADocEntryResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FindADocTermResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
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
     * The answers so far, by WordPress type and source, with null for a source nothing answers.
     *
     * @var array<string, ?string>
     */
    private array $answers = [];

    /**
     * The resolvers of each source site.
     *
     * @var array<string, array{FindADocEntryResolver, FindADocTermResolver}>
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

        foreach (UnresolvedReferenceMarkers::carriedBy($site) as $entry) {
            // A report names the page it is about, not the last one the run imported
            $url = $entry->get('original_wordpress_url');
            ProcessingContext::setWordPressPageLink(\is_string($url) ? $url : null);

            $pass->finish($entry, $output);
        }

        ProcessingContext::setWordPressPageLink($pageLink);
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
        // Work on a copy, so a save a listener refuses leaves the entry in memory as its file is
        $copy = clone $entry;
        $stored = $entry->get(UnresolvedReferenceMarkers::KEY);
        $fields = $entry->data();
        // An entry's data is a collection; the check only narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
        $data = $fields instanceof Collection ? $fields->all() : [];
        $open = [];
        $filled = 0;

        foreach (UnresolvedReferenceMarkers::records($stored) as $record) {
            [$data, $left, $count] = $this->fill($data, $record);
            $filled += $count;

            if ($left !== null) {
                $open[] = $left;
            }
        }

        $slug = $entry->slug();
        // An entry always has a slug; the check only narrows the type
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $slug = \is_string($slug) ? $slug : '';
        $this->report($open, $slug);

        // Nothing resolved and no block is gone, so the entry is as it was
        if ($open === $stored) {
            return;
        }

        unset($data[UnresolvedReferenceMarkers::KEY]);
        $copy->data($open === [] ? $data : [...$data, UnresolvedReferenceMarkers::KEY => $open]);

        if ($copy->save() === false) {
            ImportWarningManager::addWarning('content', 'overwrite_refused', [
                'collection' => $entry->collectionHandle(),
                'slug' => $slug,
                'entry_id' => $entry->id(),
            ]);
            $output->writeln("<comment>Left entry '{$slug}' as it was: the site refused the save that fills in its references.</comment>");

            return;
        }

        if ($filled > 0) {
            $output->writeln("Filled in {$filled} reference(s) of '{$slug}' to content imported after it.");
        }
    }

    /**
     * Fill in the references of one field.
     *
     * @param  array<int|string, mixed>  $data  The entry's data
     * @param  Record  $record  The field's record
     * @return array{array<int|string, mixed>, ?Record, int} The data, the record when a reference is still open, and the number filled in
     */
    private function fill(
        array $data,
        array $record
    ): array {
        $order = $record['order'];
        $filled = [];

        foreach ($order as $position => $slot) {
            $value = isset($slot['source']) ? $this->answer($record['wordpress_type'], $slot['source']) : null;

            if ($value !== null) {
                $filled[$position] = $value;
            }
        }

        $update = static function (array $holder) use ($record, $filled): array {
            $order = $record['order'];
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
     * @return ?string The entry id or term slug, or null when nothing imported carries it
     */
    private function answer(
        string $wordPressType,
        array $source
    ): ?string {
        $key = "{$source['type']}::{$wordPressType}::{$source['site']}::{$source['id']}";

        // Many pages can wait for one target, and nothing is imported during this pass, so a miss is kept as well
        if (! \array_key_exists($key, $this->answers)) {
            // The target is the one on the site the page came from, whatever site this run imports
            [$entries, $terms] = $this->resolvers[$source['site']] ??= [
                new FindADocEntryResolver(static fn (string $collection, string $site, string $postId): array => ProviderRelationshipMapper::hostEntries($collection, $site, $postId, $source['site'])),
                new FindADocTermResolver(static fn (string $taxonomy, int $termId): array => FindADocTermResolver::hostTerms($taxonomy, $termId, $source['site'])),
            ];

            $this->answers[$key] = $source['type'] === WordPressSource::TERM
                ? $terms->slugFor($wordPressType, (string) $source['id'])
                : $entries->entryIdFor($wordPressType, (string) $source['id'], $this->site);
        }

        return $this->answers[$key];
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
                } else {
                    FindADocEntryResolver::reportUnresolved($record['wordpress_type'], $id, $this->site, $slug);
                }
            }
        }
    }
}
