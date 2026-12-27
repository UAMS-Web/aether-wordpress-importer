<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Statamic\Contracts\Entries\Entry;

/**
 * Carries the protections an editor set on an entry over an overwriting import (#1173, #1175).
 *
 * An overwrite replaces the entry's data, so a field the import does not write is dropped.
 * For these fields that makes a hidden entry visible: `editors_only` takes it out of
 * listings and search, `password_protected` with `visibility_password` and
 * `is_password_hashed` puts the page behind a password, and `publish_at` and `unpublish_at`
 * schedule publishing. Each is kept from the stored entry unless the import itself hides
 * the entry the same way, so a rerun never makes an entry more public than it was.
 * `SavesEntries::saveEntry()` calls it on every overwrite. An editor's own unpublish is not
 * covered here.
 */
final class EditorProtections
{
    /**
     * The switch that keeps a person out of listings and search.
     */
    public const string EDITORS_ONLY = 'editors_only';

    /**
     * The password fields, kept together: the switch, the password, and whether it is hashed.
     *
     * @var list<string>
     */
    public const array PASSWORD_FIELDS = ['password_protected', 'visibility_password', 'is_password_hashed'];

    /**
     * The scheduled publishing dates.
     *
     * @var list<string>
     */
    public const array DATE_FIELDS = ['publish_at', 'unpublish_at'];

    /**
     * Add the stored protections the import's data does not already carry.
     *
     * @param  Entry|null  $existing  The entry an earlier run or an editor saved, if any
     * @param  array<string, mixed>  $data  The data the import is about to write
     * @return array<string, mixed> The data, with the stored protections added
     */
    public static function keep(
        ?Entry $existing,
        array $data
    ): array {
        if (! $existing instanceof Entry) {
            return $data;
        }

        // An entry an editor took out of listings stays out, whatever WordPress says
        if ($existing->get(self::EDITORS_ONLY) === true) {
            $data[self::EDITORS_ONLY] = true;
        }

        // A stored password stays, as a set, unless the import writes one of its own
        if ($existing->get(self::PASSWORD_FIELDS[0]) === true && ($data[self::PASSWORD_FIELDS[0]] ?? null) !== true) {
            foreach (self::PASSWORD_FIELDS as $field) {
                if ($existing->has($field)) {
                    $data[$field] = $existing->get($field);
                }
            }
        }

        // A stored schedule stays where the import gives none
        foreach (self::DATE_FIELDS as $field) {
            $stored = $existing->get($field);

            if ($stored !== null && $stored !== '' && \in_array($data[$field] ?? null, [null, ''], true)) {
                $data[$field] = $stored;
            }
        }

        return $data;
    }
}
