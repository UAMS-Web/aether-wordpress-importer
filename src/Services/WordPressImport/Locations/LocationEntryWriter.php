<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations;

use Illuminate\Support\Facades\File as LocalFile;
use RuntimeException;
use Statamic\Entries\Entry;
use Statamic\Entries\RemoveSuffixFromPath;
use Statamic\Facades\YAML;
use Statamic\Yaml\ParseException;
use Throwable;
use TypeError;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\EntryOverwriter;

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
                    EntryOverwriter::forget($entry);
                }

                throw $failure;
            }
        } finally {
            if (! $keepBackup && LocalFile::exists($backup)) {
                LocalFile::delete($backup);
            }
        }
    }

    /**
     * Save the entry and check the file Statamic wrote, naming which check failed.
     *
     * @param  Entry  $entry  The entry to save
     * @param  string  $slug  Its slug, for the message
     *
     * @throws RuntimeException When the save is refused, leaves no file, or leaves a file that differs from the entry
     */
    private static function saveAndVerify(
        Entry $entry,
        string $slug
    ): void {
        $failure = "Could not save location '{$slug}' in Statamic.";

        // A listener that halts the save makes it return false
        if ($entry->save() === false) {
            throw new RuntimeException("{$failure} A listener refused the save.");
        }

        $path = $entry->path();
        if (! \is_string($path) || ! LocalFile::exists($path)) {
            // The path is exported as written, so an entry with no path reads NULL
            $shown = \var_export($path, true);

            throw new RuntimeException("{$failure} No file was found at {$shown} after the save.");
        }

        // The entry is read after the save, so a listener that changed it since the write shows here
        $onDisk = LocalFile::get($path);
        $expected = $entry->fileContents();
        // An entry's file contents are always text; the assertion is for the analyzer
        // @pest-mutate-ignore: RemoveFunctionCall
        \assert(\is_string($expected));
        // A host listener may rewrite the file or add to it, so the bytes decide only a match
        if ($onDisk !== $expected && ! self::holdsEntryData($onDisk, $expected)) {
            throw new RuntimeException("{$failure} The file at '{$path}' differs from the entry: ".self::describeDifference($onDisk, $expected).'.');
        }
    }

    /**
     * Whether a saved file holds every value the entry does, counting `\_` as a non-breaking space.
     *
     * Two host listeners change the file after Statamic writes it, without changing anything the
     * importer wrote (#908):
     *
     * - The Bard parser writes a non-breaking space as the two characters `\_`, and the host's
     *   `EntrySaved` sanitizer rewrites such a value double-quoted, where `\_` reads back as
     *   U+00A0, the allowance `FacilityEntryWriter` already makes (#698).
     * - The host's region step derives `regions` from the map and saves it, which adds a key
     *   the entry being written does not hold. With a `sync` queue that happens during the save.
     *
     * So the file may hold top-level keys the entry does not, but every key the entry holds, and
     * its body, must read back unchanged. Public so the comparison can be pinned directly; the
     * writer is its only caller.
     *
     * @param  string  $onDisk  The file as read
     * @param  string  $expected  The entry's file contents
     * @return bool Whether the file holds every value the entry does
     */
    public static function holdsEntryData(
        string $onDisk,
        string $expected
    ): bool {
        try {
            $file = self::asStored(YAML::parse($onDisk));
            $entry = self::asStored(YAML::parse($expected));
        } catch (ParseException|TypeError) {
            // Statamic's parser adds the body to the front matter, which fails as a type error
            // when the front matter is not a mapping; a file it cannot read holds nothing
            return false;
        }

        // Both parse to mappings, since a front matter that is not one fails above; the assertion
        // is for the analyzer, so neither removing it nor weakening it changes behavior
        // @pest-mutate-ignore: BooleanAndToBooleanOr, RemoveFunctionCall
        \assert(\is_array($file) && \is_array($entry));

        return array_all($entry, fn ($value, $key): bool => \array_key_exists($key, $file) && $file[$key] === $value);
    }

    /**
     * Read a parsed value with every `\_` in its text as the non-breaking space it stands for.
     *
     * @param  mixed  $value  A parsed value
     * @return mixed The value, with `\_` replaced in every string it holds
     */
    private static function asStored(mixed $value): mixed
    {
        if (\is_string($value)) {
            return \str_replace('\\_', "\u{00A0}", $value);
        }

        return \is_array($value) ? \array_map(self::asStored(...), $value) : $value;
    }

    /**
     * Say where two strings first differ, in bytes only so no field value reaches a log.
     *
     * Public so its offsets can be pinned directly; the writer is its only caller.
     *
     * @param  string  $onDisk  The file as read
     * @param  string  $expected  The entry's file contents
     * @return string The first differing byte, and both lengths
     */
    public static function describeDifference(
        string $onDisk,
        string $expected
    ): string {
        $shared = \min(\strlen($onDisk), \strlen($expected));
        $offset = 0;
        while ($offset < $shared && $onDisk[$offset] === $expected[$offset]) {
            $offset++;
        }

        $byteAt = static fn (string $text): string => $offset < \strlen($text) ? '0x'.\bin2hex($text[$offset]) : 'end of text';

        return "first difference at byte {$offset} (file {$byteAt($onDisk)}, entry {$byteAt($expected)}), file ".\strlen($onDisk).' bytes, entry '.\strlen($expected).' bytes';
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
}
