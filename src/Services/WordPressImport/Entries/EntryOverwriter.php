<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries;

use Illuminate\Support\Facades\File as LocalFile;
use RuntimeException;
use Statamic\Entries\Entry;
use Statamic\Facades\Stache;
use Statamic\Stache\Stores\CollectionEntriesStore;
use Statamic\Stache\Stores\EntriesStore;
use Statamic\Stache\Stores\Keys;
use Throwable;

/**
 * Updates an existing entry in place, and leaves it as it was when the save is refused or fails.
 */
final class EntryOverwriter
{
    /**
     * Make a working copy of an entry to write the import onto.
     *
     * The copy keeps the entry's ID and file, so saving it updates the entry. What
     * Statamic holds outside the entry's data is cleared, because replacing the data
     * would not replace it: a blueprint or origin read from the saved file would
     * otherwise outlive the import's own.
     *
     * @param  Entry  $existingEntry  The entry to update, which is not changed
     * @return Entry The working copy
     */
    public static function prepare(Entry $existingEntry): Entry
    {
        $entry = clone $existingEntry;
        $entry->origin(null);
        $entry->blueprint(null);
        $entry->template(null);
        $entry->layout(null);

        return $entry;
    }

    /**
     * Save a working copy over the entry it was made from.
     *
     * @param  Entry  $entry  The working copy
     * @return bool False when a listener refused the save, which writes nothing
     *
     * @throws Throwable What the save threw, once the entry's file is back as it was
     */
    public static function save(Entry $entry): bool
    {
        $previousPath = $entry->initialPath();

        // An entry with no file has nothing to put back
        if (! \is_string($previousPath) || ! LocalFile::exists($previousPath)) {
            return $entry->save() !== false;
        }

        // ---
        // Statamic deletes the old file before it writes the new one when a slug or
        // date moves the entry, so hold its contents until the save is done
        // ---
        $previousContents = LocalFile::get($previousPath);
        $newPath = $entry->buildPath();
        $newPathWasTaken = ! \is_string($newPath) || LocalFile::exists($newPath);

        try {
            $saved = $entry->save() !== false;
        } catch (Throwable $throwable) {
            self::restoreFile($previousPath, $previousContents, $throwable);

            // Statamic records the path once it is written. A write that failed part way
            // leaves a file at the path it was building, unless one was there already.
            $writtenPath = $entry->initialPath();
            $leftover = $writtenPath === $previousPath && ! $newPathWasTaken ? $newPath : $writtenPath;

            if (\is_string($leftover) && $leftover !== $previousPath) {
                LocalFile::delete($leftover);
            }

            self::forget($entry);

            throw $throwable;
        }

        // The working copy's blueprint is remembered under the ID it shares with the entry
        if (! $saved) {
            $entry->blueprint(null);
        }

        return $saved;
    }

    /**
     * Drop an entry from the Stache, so it is read again from its file.
     *
     * @param  Entry  $entry  The entry
     */
    public static function forget(Entry $entry): void
    {
        // Statamic registers these store classes; the checks are for the analyzer
        $entries = Stache::store('entries');
        // @pest-mutate-ignore: InstanceOfToTrue
        $store = $entries instanceof EntriesStore ? $entries->store($entry->collectionHandle()) : null;

        // @pest-mutate-ignore: InstanceOfToTrue
        if (! $store instanceof CollectionEntriesStore) {
            throw new RuntimeException('Could not find the entries in the Stache.');
        }

        $keys = $store->keys();

        // @pest-mutate-ignore: InstanceOfToTrue
        if (! $keys instanceof Keys) {
            throw new RuntimeException('Could not find the entry keys in the Stache.');
        }

        // The entry's key still names the file the failed save wrote, so it is forgotten first
        $keys->forget($entry->id());
        $store->clear();
    }

    /**
     * Put an entry's file back, unless the save left it alone.
     *
     * @param  string  $path  The file
     * @param  string  $contents  What it held before the save
     * @param  Throwable  $failure  Why the save failed
     *
     * @throws RuntimeException When the file cannot be written
     */
    private static function restoreFile(string $path, string $contents, Throwable $failure): void
    {
        if (LocalFile::exists($path) && LocalFile::get($path) === $contents) {
            return;
        }

        if (LocalFile::put($path, $contents) === false) {
            throw new RuntimeException("Could not restore '{$path}' after its save failed.", previous: $failure);
        }
    }
}
