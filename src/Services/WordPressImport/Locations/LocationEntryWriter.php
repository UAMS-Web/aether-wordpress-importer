<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations;

use Illuminate\Support\Facades\File as LocalFile;
use RuntimeException;
use Statamic\Entries\Entry;
use Statamic\Entries\RemoveSuffixFromPath;
use Statamic\Facades\Stache;
use Statamic\Stache\Stores\CollectionEntriesStore;
use Statamic\Stache\Stores\EntriesStore;
use Statamic\Stache\Stores\Keys;
use Throwable;

/**
 * Writes locations without losing the old file if Statamic rejects or fails the update.
 */
final class LocationEntryWriter
{
    /**
     * Keep the old file until a renamed entry is on disk. Stop on failure before the tree is rebuilt.
     */
    public static function save(Entry $entry): void
    {
        $slug = $entry->slug();
        // An entry being saved always has a slug; the assertion is for the analyzer
        // @pest-mutate-ignore: RemoveFunctionCall
        \assert(\is_string($slug));
        $previousPath = $entry->initialPath();
        if (! \is_string($previousPath)) {
            self::saveAndVerify($entry, $slug);

            return;
        }

        $basePath = $entry->buildPath();
        // An entry with a slug always builds a path; the assertion is for the analyzer
        // @pest-mutate-ignore: RemoveFunctionCall
        \assert(\is_string($basePath));
        // Statamic keeps the numbered suffix only when the entry stays at the same base path.
        $replacementPath = (new RemoveSuffixFromPath)($previousPath) === $basePath ? $previousPath : $basePath;
        if ($replacementPath !== $previousPath && LocalFile::exists($replacementPath)) {
            throw new RuntimeException("Could not move location '{$slug}'. '{$replacementPath}' already exists.");
        }

        $backup = \tempnam(\dirname($previousPath), '.location-import-');
        // `tempnam()` falls back to the system temporary directory before it returns false,
        // and the previous file's directory exists
        // @pest-mutate-ignore: FalseToTrue
        if ($backup === false) {
            throw new RuntimeException("Could not back up '{$previousPath}' before saving location '{$slug}'.");
        }

        $keepBackup = false;

        try {
            $permissions = \fileperms($previousPath);
            // `fileperms()` returns false only for a file that does not exist, and this one does
            // @pest-mutate-ignore: FalseToTrue
            if ($permissions === false || ! LocalFile::copy($previousPath, $backup) || ! \chmod($backup, $permissions & 0777)) {
                throw new RuntimeException("Could not copy '{$previousPath}' before saving location '{$slug}'.");
            }

            try {
                if ($replacementPath !== $previousPath) {
                    // Statamic normally deletes the old file before writing the new one.
                    $entry->initialPath(null);
                }

                self::saveAndVerify($entry, $slug);

                if ($entry->path() !== $previousPath && LocalFile::exists($previousPath) && ! LocalFile::delete($previousPath)) {
                    throw new RuntimeException("Could not remove the previous file for location '{$slug}'.");
                }
            } catch (Throwable $failure) {
                $keepBackup = true;
                $writtenPath = $entry->initialPath();
                // Statamic writes the path computed above, since a move onto an existing file is
                // refused, so the written path differs from the previous one exactly when it does
                // @pest-mutate-ignore: NotIdenticalToIdentical
                if (\is_string($writtenPath) && $writtenPath !== $previousPath) {
                    $replacementPath = $writtenPath;
                }

                self::restorePreviousFile($previousPath, $backup, $failure);

                // The previous file is back, so the backup is no longer needed
                $keepBackup = false;

                try {
                    self::removeReplacementFile($previousPath, $replacementPath, $failure);
                } finally {
                    self::forgetEntry($entry);
                }

                throw $failure;
            }
        } finally {
            if (! $keepBackup && LocalFile::exists($backup)) {
                LocalFile::delete($backup);
            }
        }
    }

    private static function saveAndVerify(
        Entry $entry,
        string $slug
    ): void {
        if ($entry->save() !== false) {
            $path = $entry->path();
            if (\is_string($path) && LocalFile::exists($path) && LocalFile::get($path) === $entry->fileContents()) {
                return;
            }
        }

        throw new RuntimeException("Could not save location '{$slug}' in Statamic.");
    }

    /**
     * Put the previous file back from its backup, unless it is still whole.
     *
     * @param  string  $previousPath  The previous file
     * @param  string  $backup  Its backup
     * @param  Throwable  $failure  Why the save failed
     *
     * @throws RuntimeException When the backup cannot be moved back
     */
    private static function restorePreviousFile(
        string $previousPath,
        string $backup,
        Throwable $failure
    ): void {
        if (! LocalFile::exists($previousPath) || LocalFile::get($previousPath) !== LocalFile::get($backup)) {
            if (! LocalFile::move($backup, $previousPath)) {
                throw new RuntimeException("Could not restore '{$previousPath}'. The original file is backed up at '{$backup}'.", previous: $failure);
            }
        }
    }

    /**
     * Remove the file a failed move wrote.
     *
     * @param  string  $previousPath  The previous file, now restored
     * @param  string  $replacementPath  The file the move wrote
     * @param  Throwable  $failure  Why the save failed
     *
     * @throws RuntimeException When the file cannot be removed
     */
    private static function removeReplacementFile(
        string $previousPath,
        string $replacementPath,
        Throwable $failure
    ): void {
        if ($replacementPath !== $previousPath && LocalFile::exists($replacementPath) && ! LocalFile::delete($replacementPath)) {
            throw new RuntimeException("Restored '{$previousPath}', but could not remove '{$replacementPath}'.", previous: $failure);
        }
    }

    /**
     * Drop the entry from the Stache, so it is read again from its restored file.
     *
     * @param  Entry  $entry  The entry
     */
    private static function forgetEntry(Entry $entry): void
    {
        // Statamic registers these store classes; the checks are for the analyzer
        $entries = Stache::store('entries');
        // @pest-mutate-ignore: InstanceOfToTrue
        $store = $entries instanceof EntriesStore ? $entries->store($entry->collectionHandle()) : null;

        // @pest-mutate-ignore: InstanceOfToTrue
        if (! $store instanceof CollectionEntriesStore) {
            throw new RuntimeException('Could not find the location entries in the Stache.');
        }

        $keys = $store->keys();

        // @pest-mutate-ignore: InstanceOfToTrue
        if (! $keys instanceof Keys) {
            throw new RuntimeException('Could not find the location entry keys in the Stache.');
        }

        // The entry's key still names the file the failed save wrote, so it is forgotten first
        $keys->forget($entry->id());
        $store->clear();
    }
}
