<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing;

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\TablePressShortcodeProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\WpBlockBlockProcessor;

/**
 * Keeps the updates an item's content waits for with the entry the item was saved as (#1275).
 *
 * Reading an item's content holds back its internal links and reusable blocks under the ID
 * generated for this run, and its tables under its WordPress post ID. An overwrite keeps the
 * ID the stored entry has, so the save carries them to it; a save that writes nothing drops them.
 */
final class HeldBackUpdates
{
    /**
     * Move the updates held under the generated ID to the ID the entry was saved with.
     *
     * @param  string  $generatedId  The ID generated for this run
     * @param  string  $savedId  The ID the entry was saved with
     */
    public static function carry(string $generatedId, string $savedId): void
    {
        LinkProcessor::setDeferredInternalLinks(
            self::moved(LinkProcessor::getDeferredInternalLinks(), $generatedId, $savedId)
        );
        WpBlockBlockProcessor::setDeferredWpBlockReferences(
            self::moved(WpBlockBlockProcessor::getDeferredWpBlockReferences(), $generatedId, $savedId)
        );
    }

    /**
     * Drop the updates of an item that was not saved, so the entry that stands is left alone.
     *
     * @param  string  $generatedId  The ID generated for this run
     * @param  string  $postId  The item's WordPress post ID
     */
    public static function drop(string $generatedId, string $postId): void
    {
        LinkProcessor::setDeferredInternalLinks(
            self::moved(LinkProcessor::getDeferredInternalLinks(), $generatedId, null)
        );
        WpBlockBlockProcessor::setDeferredWpBlockReferences(
            self::moved(WpBlockBlockProcessor::getDeferredWpBlockReferences(), $generatedId, null)
        );
        TablePressShortcodeProcessor::forgetTableIdsForPage($postId);
    }

    /**
     * The held updates with one ID's list added to another's, or left out.
     *
     * @template TUpdate
     *
     * @param  array<int|string, array<int, TUpdate>>  $held  The updates by entry ID
     * @param  string  $fromId  The ID to take the updates from
     * @param  ?string  $toId  The ID to add them to, or null to drop them
     * @return array<int|string, array<int, TUpdate>> The updates by entry ID
     */
    private static function moved(array $held, string $fromId, ?string $toId): array
    {
        $updates = $held[$fromId] ?? [];
        unset($held[$fromId]);

        if ($toId !== null && $updates !== []) {
            $held[$toId] = [...($held[$toId] ?? []), ...$updates];
        }

        return $held;
    }
}
