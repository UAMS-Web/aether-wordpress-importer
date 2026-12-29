<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Statamic\Entries\Entry;

/**
 * Carries the protections an editor set on an entry over an overwriting import (#1173, #1175).
 *
 * An overwrite keeps a stored field the import does not write, but the import can write these as off or
 * empty, which would make a hidden entry visible: `editors_only` takes the entry out
 * of listings and search, `password_protected` with `visibility_password` and
 * `is_password_hashed` puts the page behind a password, and `unpublish_at` takes the entry
 * down on a date. Each is kept from the stored entry unless the import itself hides the
 * entry the same way, so a rerun never makes an entry more public than it was.
 * `SavesEntries::saveEntry()` calls it on every overwrite, and so does `TablePressEntryCreator::saveEntry()`, which saves tables itself.
 *
 * `publish_at` is not kept: it makes an entry public rather than hiding it, and the import
 * writes it itself for a scheduled post, so keeping it would publish an entry WordPress has
 * since withdrawn. A stored date the import drops is reported instead, and so is a stored
 * `editors_only` or `password_protected` kept over the import's false, since the import may
 * have written that true itself for a post WordPress has since made public. An editor's own
 * unpublish is not covered here.
 */
final class EditorProtections
{
    /**
     * The switch that keeps an entry out of listings and search.
     */
    public const string EDITORS_ONLY = 'editors_only';

    /**
     * The password fields, kept together: the switch, the password, and whether it is hashed.
     *
     * @var list<string>
     */
    public const array PASSWORD_FIELDS = ['password_protected', 'visibility_password', 'is_password_hashed'];

    /**
     * The date that takes an entry down, kept like the switches above.
     */
    public const string UNPUBLISH_AT = 'unpublish_at';

    /**
     * The date that publishes an entry, reported when dropped but never kept.
     */
    public const string PUBLISH_AT = 'publish_at';

    /**
     * The warning type the run's summary lists these under.
     */
    public const string WARNING_TYPE = 'editor_protections_to_check';

    /**
     * Add the stored protections the import's data does not already carry.
     *
     * @template TKey of array-key
     *
     * @param  Entry|null  $existing  The entry an earlier run or an editor saved, if any
     * @param  array<TKey, mixed>  $data  The data the import is about to write
     * @return array<TKey|string, mixed> The data, with the stored protections added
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
                if ($existing->has($field) === true) {
                    $data[$field] = $existing->get($field);
                }
            }
        }

        // A stored date that takes the entry down stays where the import gives none
        $stored = $existing->get(self::UNPUBLISH_AT);

        if (self::isSet($stored) && ! self::isSet($data[self::UNPUBLISH_AT] ?? null)) {
            $data[self::UNPUBLISH_AT] = $stored;
        }

        return $data;
    }

    /**
     * The notes an editor should check, read before `keep()` changes the data.
     *
     * @param  Entry|null  $existing  The entry an earlier run or an editor saved, if any
     * @param  array<array-key, mixed>  $data  The data the import is about to write
     * @return list<string> One note per kept switch the import turned off, or dropped publish date
     */
    public static function notes(
        ?Entry $existing,
        array $data
    ): array {
        if (! $existing instanceof Entry) {
            return [];
        }

        $notes = [];

        // A switch the import turns off is kept on, which an earlier import may have set itself
        foreach ([self::EDITORS_ONLY, self::PASSWORD_FIELDS[0]] as $field) {
            if ($existing->get($field) === true && ($data[$field] ?? null) === false) {
                $notes[] = "{$field}: kept true although WordPress no longer sets it; an earlier import may have set it, so check whether the entry should stay hidden";
            }
        }

        // A publish date the import no longer writes is dropped, since keeping it could publish a withdrawn entry
        $storedPublishAt = $existing->get(self::PUBLISH_AT);

        if (self::isSet($storedPublishAt) && ! self::isSet($data[self::PUBLISH_AT] ?? null)) {
            // A scalar concatenates the same with or without the cast, which only satisfies the type check
            // owner: @joshdaugherty, review: 2027-03-27
            // @pest-mutate-ignore: RemoveStringCast
            $notes[] = self::PUBLISH_AT.': dropped the stored date '.(\is_scalar($storedPublishAt) ? (string) $storedPublishAt : '').", because WordPress no longer schedules it; set it again if it was an editor's";
        }

        return $notes;
    }

    /**
     * Read the WordPress post ID out of an import's entry ID, `slug-postId-random`.
     *
     * The report takes it from the entry being saved rather than from the processing
     * context, which only a body conversion sets and nothing clears between items.
     *
     * @param  string  $entryId  The entry ID the import built
     * @return string The post ID, or '' when the ID carries none
     */
    public static function postIdFromEntryId(string $entryId): string
    {
        $parts = \explode('-', $entryId);

        // An ID with no post ID and random part names no post
        if (\count($parts) < 3) {
            return '';
        }

        $postId = $parts[\count($parts) - 2];

        return \ctype_digit($postId) ? $postId : '';
    }

    /**
     * Record the notes in the run's summary, naming the entry so it can be found again.
     *
     * @param  list<string>  $notes  The notes from `notes()`
     * @param  string  $collectionHandle  The collection the entry is in
     * @param  string  $site  The site handle
     * @param  string  $entrySlug  The entry's slug
     * @param  string  $postId  The WordPress post ID
     */
    public static function report(
        array $notes,
        string $collectionHandle,
        string $site,
        string $entrySlug,
        string $postId
    ): void {
        if ($notes === []) {
            return;
        }

        ImportWarningManager::addWarning('content', self::WARNING_TYPE, [
            'collection' => $collectionHandle,
            'site' => $site,
            'slug' => $entrySlug,
            'post_id' => $postId,
            'notes' => $notes,
        ]);
    }

    /**
     * Whether a stored or imported value holds a date.
     *
     * @param  mixed  $value  The value
     */
    private static function isSet(mixed $value): bool
    {
        return $value !== null && $value !== '';
    }
}
