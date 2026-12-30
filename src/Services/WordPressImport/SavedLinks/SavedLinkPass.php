<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks;

use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;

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

        foreach ($addresses->ids() as $id) {
            $entry = EntryFacade::find($id);

            // The index can name an entry whose file is gone
            if (! $entry instanceof Entry) {
                continue;
            }

            $rewritten = $rewriter->rewrite($entry->data()->all());

            foreach ($rewritten['left'] as $address) {
                $result['left'][$address] = ($result['left'][$address] ?? 0) + 1;
            }

            if ($rewritten['changed'] === 0) {
                continue;
            }

            if (! $dryRun) {
                $entry->data($rewritten['data'])->saveQuietly();
            }

            $result['links'] += $rewritten['changed'];
            $result['entries']++;
        }

        \ksort($result['left']);

        return $result;
    }
}
