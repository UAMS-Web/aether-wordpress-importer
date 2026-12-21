<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Closure;
use Illuminate\Support\Collection;
use Statamic\Entries\Entry;

/**
 * Resolves a WordPress term id to the collection entry the term was imported as, by its stamp (#1080).
 *
 * A term that imports into a structured collection becomes an entry whose data carries
 * `wordpress_source` with the term's id and `type: term` ({@see WordPressSource}). A block
 * that names the term by id is parsed on a page run, whose export holds no such term and
 * whose in-process registry is empty, so the id is looked up on the entries already
 * imported, as #914 decided for the Find-a-Doc blocks.
 *
 * Only hits are remembered, because the term's own import can run later in the same process.
 */
final class StampedTermEntryResolver
{
    /**
     * Finds the ids of the entries carrying a term id, by collection, site and term id.
     *
     * @var Closure(string, string, int): list<string>
     */
    private readonly Closure $find;

    /**
     * The entries found, by collection, site and term id.
     *
     * @var array<string, string>
     */
    private array $hits = [];

    /**
     * Create the resolver.
     *
     * @param  (Closure(string, string, int): list<string>)|null  $find  Finds the ids of the entries carrying a term id, by collection, site and term id; reads Statamic when null
     */
    public function __construct(?Closure $find = null)
    {
        $this->find = $find ?? self::hostEntries(...);
    }

    /**
     * The entry a WordPress term was imported as.
     *
     * More than one entry can carry one term id (a duplicate made in the Control Panel). The
     * lowest entry id is used, which is stable though not necessarily the one intended, and
     * the tie is reported.
     *
     * @param  string  $collection  The collection the term imports into
     * @param  int|string  $termId  The raw term id from the block
     * @param  string  $site  The site the page is imported into
     * @return string|null The entry id, or null when the id is malformed or no entry carries it
     */
    public function entryIdFor(
        string $collection,
        int|string $termId,
        string $site
    ): ?string {
        $termId = (string) $termId;

        // A value that is not a term id names no entry
        if (! NewsArticleResolver::isWellFormedId($termId)) {
            return null;
        }

        $lookupSite = DefaultSiteCollections::for($collection, $site);
        $key = "{$collection}::{$lookupSite}::{$termId}";

        if (isset($this->hits[$key])) {
            return $this->hits[$key];
        }

        $found = ($this->find)($collection, $lookupSite, (int) $termId);

        if ($found === []) {
            return null;
        }

        \sort($found);

        if (\count($found) > 1) {
            ImportWarningManager::addWarning(
                'content',
                'ambiguous_wordpress_term_id',
                [
                    'collection' => $collection,
                    'site' => $lookupSite,
                    'wordpress_term_id' => $termId,
                    'entry_ids' => $found,
                    'page_url' => ProcessingContext::getWordPressPageLink(),
                    'reason' => "More than one `{$collection}` entry carries this WordPress term id, so a "
                        .'block that names it is ambiguous. The lowest entry id was used. Remove '
                        .'whichever entry is the stale one.',
                ]
            );
        }

        return $this->hits[$key] = $found[0];
    }

    /**
     * Find the host's entries carrying a WordPress term id.
     *
     * @param  string  $collection  The collection handle
     * @param  string  $site  The site handle
     * @param  int  $termId  The WordPress term id
     * @param  ?string  $sourceSite  The source site the term is on, or null for the site the run imports
     * @return list<string> The entry ids, sorted
     */
    public static function hostEntries(string $collection, string $site, int $termId, ?string $sourceSite = null): array
    {
        $query = EntryQueryHelper::query();
        $query->where('collection', $collection);
        $query->where('locale', $site);
        WordPressSource::constrain($query, $termId, WordPressSource::TERM, $sourceSite ?? ProcessingContext::getSourceSite());

        $found = $query->get();
        $ids = [];

        // An entry query answers with a collection of entries; the checks only narrow the types
        // @pest-mutate-ignore: InstanceOfToTrue
        $entries = $found instanceof Collection ? $found->all() : [];

        foreach ($entries as $entry) {
            // @pest-mutate-ignore: InstanceOfToTrue
            $id = $entry instanceof Entry ? $entry->id() : null;

            if (\is_string($id)) {
                $ids[] = $id;
            }
        }

        \sort($ids);

        return $ids;
    }
}
