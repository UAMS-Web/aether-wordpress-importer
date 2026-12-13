<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical;

/**
 * Reads a value WordPress stored serialized in postmeta (wordpress-importer#3,
 * wordpress-importer#4).
 */
final class StoredValue
{
    /**
     * Unserialize a stored value without rebuilding objects or raising a warning.
     *
     * A damaged value raises a warning that `@` hides from PHP but not from an error
     * handler, so a handler that drops it is set for the one call; the caller reports the
     * value through the `false` it returns.
     *
     * @param  string  $value  The stored value
     * @return mixed The value, or false when it cannot be read
     */
    public static function unserialize(
        string $value
    ): mixed {
        set_error_handler(static fn (): bool => true);

        try {
            return unserialize($value, ['allowed_classes' => false]);
        } finally {
            restore_error_handler();
        }
    }
}
