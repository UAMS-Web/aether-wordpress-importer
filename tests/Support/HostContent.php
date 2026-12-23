<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Tests\Support;

use RuntimeException;

/**
 * Where a checkout of the host app's `content/` is, for the tests that check this
 * package's data against the host's taxonomies (#1111).
 *
 * The content lives in the host app's content repository, not here, so a test that reads
 * it takes the location of a local checkout from the `UAMS_STATAMIC_CONTENT` environment
 * variable, and skips when the variable is unset, which is its normal state in a slot and
 * in the gate. It follows `ExportsCorpus`: a variable that is set but names no directory
 * throws rather than skipping.
 */
final class HostContent
{
    /** The environment variable naming a local checkout of the host's content. */
    public const ENV = 'UAMS_STATAMIC_CONTENT';

    /** The skip message for a test that needs the content while the variable is unset. */
    public const SKIP_MESSAGE = "Set UAMS_STATAMIC_CONTENT to a checkout of the host app's content to run this test.";

    /**
     * The content root, or a path under it, or null when the variable is unset.
     *
     * @param  string  $relative  A path under the content root, such as `taxonomies/fields_of_study`
     * @return string|null The path, or null when `UAMS_STATAMIC_CONTENT` is unset or empty
     *
     * @throws RuntimeException When the variable is set but names no directory
     */
    public static function path(string $relative = ''): ?string
    {
        // Unset or empty means the content is not available here
        $root = \getenv(self::ENV);

        if (! \is_string($root) || \trim($root) === '') {
            return null;
        }

        // Set, so it has to be a real directory
        $root = \rtrim($root, '/\\');

        if (! \is_dir($root)) {
            throw new RuntimeException(\sprintf(
                "%s is set to %s, which is not a directory. Point it at a checkout of the host app's content, or unset it to skip the content tests.",
                self::ENV,
                $root
            ));
        }

        return $relative === '' ? $root : $root.'/'.\ltrim($relative, '/\\');
    }
}
