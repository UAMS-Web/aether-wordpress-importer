<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks;

use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;

/**
 * Points the links of every imported entry at the entries imported from their addresses (#1282).
 *
 * It reads only saved entries. The end of an import runs it, so a link whose page a later command imports is
 * finished by that command, and `statamic:import:link-imported-entries` runs it alone. A link it has changed holds
 * no address any more, so a second pass changes nothing.
 *
 * The saves raise no events: only links change, and a site's check of another field would otherwise stop the pass at
 * the first entry an import saved without that field.
 *
 * A link typed from the root gets its place on the Statamic site the WordPress site was imported into (#1308).
 */
final class SavedLinkPass
{
    /**
     * Run the pass.
     *
     * @param  bool  $dryRun  Whether to count without saving
     * @param  array<string, true>  $typed  The links typed from the root that this run read from WordPress
     * @return array{links: int, entries: int, left: array<string, int>, rootPages: array<string, int>} The links changed, the entries they are in, and how often each address is left, and each link that opens a page of the root site
     */
    public static function run(
        bool $dryRun,
        array $typed = []
    ): array {
        $addresses = ImportedAddresses::read();
        $rewriter = new SavedLinkRewriter($addresses, $typed);
        $sites = self::sites();
        $links = [];
        $result = ['links' => 0, 'entries' => 0, 'left' => [], 'rootPages' => []];

        foreach (self::entries() as $id => $entry) {
            // A person or a location can be saved on another Statamic site than the pages of its WordPress site
            $source = $entry['source'];
            $site = $sites[$source] ?? $entry['site'];
            $links[$source][$site] ??= $source === '' ? null : new SiteLinks($addresses, 'https://'.$source, SiteLinks::sitePath($site));
            $rewritten = $rewriter->rewrite($entry['data'], $links[$source][$site]);

            foreach (['left', 'rootPages'] as $kind) {
                foreach ($rewritten[$kind] as $address) {
                    $result[$kind][$address] = ($result[$kind][$address] ?? 0) + 1;
                }
            }

            if ($rewritten['changed'] === 0) {
                continue;
            }

            $saved = $dryRun ? null : EntryFacade::find($id);

            if ($saved instanceof Entry) {
                $saved->data($rewritten['data']);
                $saved->saveQuietly();
            }

            $result['links'] += $rewritten['changed'];
            $result['entries']++;
        }

        \ksort($result['left']);
        \ksort($result['rootPages']);

        return $result;
    }

    /**
     * Find the Statamic site that the pages of each WordPress site were imported into.
     *
     * @return array<string, string> The handle of the site, by the key of the WordPress site; one whose pages are on more than one site is left out
     */
    private static function sites(): array
    {
        $query = EntryQueryHelper::query();
        $query->where('collection', 'pages');

        // A page with no source would only add an entry under an empty key, which run() never uses
        // owner: @joshdaugherty, review: 2027-06-30
        // @pest-mutate-ignore: RemoveMethodCall
        $query->whereNotNull('wordpress_source->site');

        /** @var Collection<int, string> $sources */
        $sources = $query->pluck('wordpress_source->site');
        /** @var Collection<int, string> $handles */
        $handles = $query->pluck('site');
        $found = [];

        // Both lists are of the same pages in the same order
        foreach ($sources->zip($handles) as $pair) {
            /** @var array{string, string} $page */
            $page = $pair->all();
            [$source, $handle] = $page;
            $found[$source] = ($found[$source] ?? $handle) === $handle ? $handle : '';
        }

        return \array_filter($found, static fn (string $handle): bool => $handle !== '');
    }

    /**
     * Read the data of the imported entries, one collection at a time.
     *
     * A site can make each lookup of one entry slow, so they are read by query: 3 seconds against 231 for 7,848
     * entries of a real import.
     *
     * @return iterable<string, array{data: array<int|string, mixed>, source: string, site: string}> The data of each, the key of the WordPress site it came from or an empty string, and its Statamic site, by its id
     */
    private static function entries(): iterable
    {
        foreach (CollectionFacade::handles() as $handle) {
            $query = EntryQueryHelper::query();
            $query->where('collection', $handle);
            $query->whereNotNull('original_wordpress_url');
            /** @var iterable<Entry> $entries */
            $entries = $query->get();

            foreach ($entries as $entry) {
                /** @var string $id */
                $id = $entry->id();
                /** @var Collection<int|string, mixed> $data */
                $data = $entry->data();

                /** @var string $site */
                $site = $entry->locale();
                $source = WordPressSource::read($entry->value(WordPressSource::KEY));

                yield $id => ['data' => $data->all(), 'source' => $source['site'] ?? '', 'site' => $site];
            }
        }
    }
}
