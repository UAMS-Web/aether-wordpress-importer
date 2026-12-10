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
        \assert(\is_string($slug));
        $previousPath = $entry->initialPath();
        if (! \is_string($previousPath)) {
            self::saveAndVerify($entry, $slug);

            return;
        }

        $basePath = $entry->buildPath();
        \assert(\is_string($basePath));
        // Statamic keeps the numbered suffix only when the entry stays at the same base path.
        $replacementPath = (new RemoveSuffixFromPath)($previousPath) === $basePath ? $previousPath : $basePath;
        if ($replacementPath !== $previousPath && LocalFile::exists($replacementPath)) {
            throw new RuntimeException("Could not move location '{$slug}'. '{$replacementPath}' already exists.");
        }

        $backup = \tempnam(\dirname($previousPath), '.location-import-');
        if ($backup === false) {
            throw new RuntimeException("Could not back up '{$previousPath}' before saving location '{$slug}'.");
        }

        $keepBackup = false;

        try {
            $permissions = \fileperms($previousPath);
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
                if (\is_string($writtenPath) && $writtenPath !== $previousPath) {
                    $replacementPath = $writtenPath;
                }

                self::restoreLocationFile($entry, $previousPath, $replacementPath, $backup, $failure);
                $keepBackup = false;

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

    private static function restoreLocationFile(
        Entry $entry,
        string $previousPath,
        string $replacementPath,
        string $backup,
        Throwable $failure
    ): void {
        if (! LocalFile::exists($previousPath) || LocalFile::get($previousPath) !== LocalFile::get($backup)) {
            if (! LocalFile::move($backup, $previousPath)) {
                throw new RuntimeException("Could not restore '{$previousPath}'. The original file is backed up at '{$backup}'.", previous: $failure);
            }
        }

        if ($replacementPath !== $previousPath && LocalFile::exists($replacementPath) && ! LocalFile::delete($replacementPath)) {
            throw new RuntimeException("Restored '{$previousPath}', but could not remove '{$replacementPath}'.", previous: $failure);
        }

        $entries = Stache::store('entries');
        \assert($entries instanceof EntriesStore);
        $store = $entries->store($entry->collectionHandle());
        \assert($store instanceof CollectionEntriesStore);
        $keys = $store->keys();
        \assert($keys instanceof Keys);
        $keys->forget($entry->id());
        $store->clear();
    }
}
