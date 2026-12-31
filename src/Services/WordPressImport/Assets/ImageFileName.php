<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets;

use Statamic\Assets\Asset;
use Statamic\Assets\AssetUploader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;

/**
 * Names an image by its content when its address has no image extension (#1301).
 *
 * Statamic tells an image by its file extension alone, so an image stored as
 * `mri-scan.300x300` is not treated as one. Only the `images` container is covered: a file
 * in another container may be of any type.
 */
final class ImageFileName
{
    /**
     * The container whose files are all meant to be images.
     */
    private const string CONTAINER = 'images';

    /**
     * The type of image each extension stands for, of the types a site can show.
     *
     * @var array<string, string>
     */
    private const array TYPES = [
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'svg' => 'image/svg+xml',
    ];

    /**
     * Whether a path names an image Statamic would not treat as one.
     *
     * @param  string  $container  The asset container handle
     * @param  string  $path  The path in it
     */
    public static function needsExtension(string $container, string $path): bool
    {
        // Both sides are text that is no number, so a loose comparison gives the same answer
        // owner: @joshdaugherty, review: 2027-03-30
        // @pest-mutate-ignore: TrueToFalse
        return $container === self::CONTAINER
            && ! \in_array(\strtolower(\pathinfo($path, PATHINFO_EXTENSION)), [...Asset::IMAGE_EXTENSIONS, 'svg'], true);
    }

    /**
     * Find the path an earlier import stored an image under, when it added the extension.
     *
     * @param  string  $container  The asset container handle
     * @param  string  $path  The path the image's address gives
     * @param  ?string  $pageUrl  The page the image is for, for the log
     * @return string The stored path, or the given one when nothing is stored under another
     */
    public static function stored(string $container, string $path, ?string $pageUrl): string
    {
        // A file stored under the address's own name keeps it
        if (! self::needsExtension($container, $path) || self::exists($container, $path, $pageUrl)) {
            return $path;
        }

        foreach (\array_keys(self::TYPES) as $extension) {
            $candidate = self::withExtension($path, $extension);

            if (self::exists($container, $candidate, $pageUrl)) {
                return $candidate;
            }
        }

        return $path;
    }

    /**
     * Name a downloaded image by the type of its content.
     *
     * @param  string  $path  The path the image's address gives
     * @param  string  $file  The downloaded file
     * @return ?string The path with the extension added, or null when the content is not a known type of image
     */
    public static function fromContent(string $path, string $file): ?string
    {
        // A type is text that is no number, or false, which equals none of them, so a loose comparison finds the same
        // owner: @joshdaugherty, review: 2027-03-30
        // @pest-mutate-ignore: TrueToFalse
        $extension = \array_search(\mime_content_type($file), self::TYPES, true);

        return $extension === false ? null : self::withExtension($path, $extension);
    }

    /**
     * List a stored image that has no image extension in the run's summary.
     *
     * @param  string  $url  The address it came from
     * @param  string  $path  The path it is stored under
     * @param  ?string  $pageUrl  The page it is for
     */
    public static function report(string $url, string $path, ?string $pageUrl): void
    {
        ImportWarningManager::addWarning('assets', 'images_without_extension', [
            'url' => $url,
            'container' => self::CONTAINER,
            'path' => $path,
            'page_url' => $pageUrl,
        ]);
    }

    /**
     * Add an extension to a path, as Statamic stores the result.
     *
     * @param  string  $path  The path
     * @param  string  $extension  The extension
     */
    private static function withExtension(string $path, string $extension): string
    {
        $name = \basename($path);

        // Statamic replaces some characters as it stores a file, so a later run looks for the stored name
        $stored = AssetUploader::getSafeFilename($name);

        return \substr($path, 0, -\strlen($name)).(\is_string($stored) ? $stored : $name).'.'.$extension;
    }

    /**
     * Whether an asset is stored under a path.
     *
     * @param  string  $container  The asset container handle
     * @param  string  $path  The path
     * @param  ?string  $pageUrl  The page the image is for, for the log
     */
    private static function exists(string $container, string $path, ?string $pageUrl): bool
    {
        return AssetUtils::findAssetSafely("{$container}::{$path}", $container, $path, $pageUrl, 'ImageFileName::stored') instanceof Asset;
    }
}
