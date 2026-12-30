<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks;

use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;

/**
 * Points the links of every imported entry at the entries imported from their addresses (#1282).
 *
 * It reads only saved entries. The end of an import runs it, so a link whose page a later command imports is
 * finished by that command, and `statamic:import:link-imported-entries` runs it alone. A link it has changed holds
 * no address any more, so a second pass changes nothing.
 *
 * The saves raise no events: only links change, and a site's check of another field would otherwise stop the pass at
 * the first entry an import saved without that field.
 */
final class SavedLinkPass
{
    /**
     * Run the pass.
     *
     * @param  bool  $dryRun  Whether to count without saving
     * @return array{links: int, entries: int, left: array<string, int>} The links changed, the entries they are in, and how often each address is left
     */
    public static function run(
        bool $dryRun
    ): array {
        $addresses = ImportedAddresses::read();
        $rewriter = new SavedLinkRewriter($addresses);
        $result = ['links' => 0, 'entries' => 0, 'left' => []];

        foreach (self::entries() as $id => $data) {
            $rewritten = $rewriter->rewrite($data);

            foreach ($rewritten['left'] as $address) {
                $result['left'][$address] = ($result['left'][$address] ?? 0) + 1;
            }

            if ($rewritten['changed'] === 0) {
                continue;
            }

            $entry = $dryRun ? null : EntryFacade::find($id);

            if ($entry instanceof Entry) {
                $entry->data($rewritten['data']);
                $entry->saveQuietly();
            }

            $result['links'] += $rewritten['changed'];
            $result['entries']++;
        }

        \ksort($result['left']);

        return $result;
    }

    /**
     * Read the data of the imported entries, one collection at a time.
     *
     * A site can make each lookup of one entry slow, so they are read by query: 3 seconds against 231 for 7,848
     * entries of a real import.
     *
     * @return iterable<string, array<int|string, mixed>> The data of each, by its id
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

                yield $id => $data->all();
            }
        }
    }
}
