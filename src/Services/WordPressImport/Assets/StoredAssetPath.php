<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets;

use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Assets\AssetUploader;
use Statamic\Facades\AssetContainer;

/**
 * Finds the path an earlier import stored an address under, when it is not the one a new
 * import would give it (#1306).
 *
 * Three kinds of address have such a path. An address with no year and month gets the month of
 * the import, so a later month gives another name. Statamic replaces some characters in a name
 * as it stores a file. And an image whose address has no image extension is given one (#1301).
 * A stored file counts only when it records the same address, so two
 * addresses that end in the same name do not take each other's.
 */
final class StoredAssetPath
{
    /**
     * The length of the `2026-12-` in front of every imported file's name.
     */
    private const int PREFIX_LENGTH = 8;

    /**
     * Find the path an address is stored under.
     *
     * @param  string  $url  The address
     * @param  string  $container  The asset container handle
     * @param  string  $path  The path a new import would give it
     * @param  ?string  $pageUrl  The page the file is for, for the log
     * @return string The stored path, or the given one when the address is stored under no other
     */
    public static function find(string $url, string $container, string $path, ?string $pageUrl): string
    {
        $name = \basename($path);
        $dated = AssetUtils::hasUploadMonth($url);

        // An ordinary upload is stored under the name it was given
        if ($dated && self::asStored($name) === $name && ! ImageFileName::needsExtension($container, $name)) {
            return $path;
        }

        $assetContainer = AssetContainer::find($container);

        if (! $assetContainer instanceof StatamicAssetContainer) {
            return $path;
        }

        // The names the address can be stored under, by name alone: reading every asset is slow
        $folder = \dirname($path);
        $pattern = self::pattern($container, $name, $dated);
        $candidates = [];

        foreach ($assetContainer->files($folder === '.' ? '/' : $folder) as $file) {
            if (\is_string($file) && \preg_match($pattern, \basename($file)) === 1) {
                $candidates[] = $file;
            }
        }

        // A numbered copy is longer than the first file, and the oldest month sorts first
        \usort($candidates, static fn (string $a, string $b): int => [\strlen($a), $a] <=> [\strlen($b), $b]);

        foreach ($candidates as $candidate) {
            $asset = AssetUtils::findAssetSafely("{$container}::{$candidate}", $container, $candidate, $pageUrl, 'StoredAssetPath::find');

            if ($asset instanceof Asset && $asset->get('original_wordpress_url') === $url) {
                return $candidate;
            }
        }

        return $path;
    }

    /**
     * The name Statamic stores a file under.
     *
     * @param  string  $name  The name the file is uploaded with
     */
    private static function asStored(string $name): string
    {
        // Statamic replaces characters in the part before the extension only
        return self::safe(\pathinfo($name, PATHINFO_FILENAME)).'.'.\pathinfo($name, PATHINFO_EXTENSION);
    }

    /**
     * The pattern of the names an address can be stored under.
     *
     * @param  string  $container  The asset container handle
     * @param  string  $name  The name a new import would give it
     * @param  bool  $dated  Whether the month in the name is the address's own
     */
    private static function pattern(string $container, string $name, bool $dated): string
    {
        $prefix = $dated ? \preg_quote(\substr($name, 0, self::PREFIX_LENGTH), '~') : '\d{4}-\d{2}-';
        $quote = static fn (string $safe): string => \preg_quote(\substr($safe, self::PREFIX_LENGTH), '~');

        // Statamic, or an import that keeps both files, puts a number behind a name that is taken.
        // A file with no extension does not match: Statamic cannot replace one
        $names = [$quote(self::safe(\pathinfo($name, PATHINFO_FILENAME))).'(?:-\d+)?\.'.\preg_quote(\pathinfo($name, PATHINFO_EXTENSION), '~')];

        // An image may have been given the extension its address lacks (#1301)
        if (ImageFileName::needsExtension($container, $name)) {
            $names[] = $quote(self::safe($name)).'(?:-\d+)?\.(?:'.\implode('|', \array_keys(ImageFileName::TYPES)).')';
        }

        return '~^'.$prefix.'(?:'.\implode('|', $names).')$~';
    }

    /**
     * Replace the characters Statamic replaces.
     *
     * @param  string  $name  A name, or a part of one
     */
    private static function safe(string $name): string
    {
        $safe = AssetUploader::getSafeFilename($name);

        return \is_string($safe) ? $safe : $name;
    }
}
