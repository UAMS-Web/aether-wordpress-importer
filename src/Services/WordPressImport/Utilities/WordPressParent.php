<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;

/**
 * Keeps, on an entry, the WordPress parent the import last placed it by (#1023).
 *
 * The tree holds only where an entry is now, so without this value an entry moved in Statamic and one moved in
 * WordPress look the same. The value is a WordPress post ID, with 0 for the top level. It changes only when the
 * tree was saved with the entry placed by it, so a move that could not be applied is tried again by a later run.
 */
final class WordPressParent
{
    /**
     * The entry key holding the parent's post ID.
     */
    public const string KEY = 'wordpress_parent';

    /**
     * Build the data that stores a parent.
     *
     * @param  string  $postId  The parent's post ID, '0' for none
     * @return array{wordpress_parent?: int} The data, empty when the export names no parent
     */
    public static function stamp(
        string $postId
    ): array {
        return \ctype_digit($postId) ? [self::KEY => (int) $postId] : [];
    }

    /**
     * Read the parent an entry stores.
     *
     * @param  Entry  $entry  The entry
     * @return ?string The parent's post ID, or null when the entry stores none
     */
    public static function stored(
        Entry $entry
    ): ?string {
        $value = $entry->get(self::KEY);

        return \is_scalar($value) && \ctype_digit((string) $value) ? (string) $value : null;
    }

    /**
     * Give the data of an overwrite the parent the entry already stores, in place of the export's.
     *
     * The tree is built after the entry is saved, and reads the stored value to tell whether the entry moved.
     *
     * @param  array<int|string, mixed>  $data  The data the import writes
     * @param  Entry  $overwritten  The entry as it was
     * @return array<int|string, mixed> The data
     */
    public static function carry(
        array $data,
        Entry $overwritten
    ): array {
        $stored = self::stored($overwritten);

        if ($stored === null) {
            unset($data[self::KEY]);
        } else {
            $data[self::KEY] = (int) $stored;
        }

        return $data;
    }

    /**
     * Store a parent on a saved entry, unless it already stores that one.
     *
     * The entry is read again first, because the run can have saved it since through another object. The save is
     * quiet: nothing an editor sees changes, so no listener is asked about it.
     *
     * @param  Entry  $entry  The entry, as the run holds it
     * @param  string  $postId  The parent's post ID, '0' for none
     */
    public static function record(
        Entry $entry,
        string $postId
    ): void {
        if (self::stored($entry) === $postId) {
            return;
        }

        $saved = EntryFacade::find($entry->id());

        if ($saved instanceof Entry) {
            $saved->merge(self::stamp($postId));
            $saved->saveQuietly();
        }
    }
}
