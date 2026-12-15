<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

/**
 * Maps a Find-a-Doc provider's trainee type onto `trainee_type` on the `person` blueprint
 * (wordpress-importer#846).
 *
 * `physician_resident` still records a resident, and WordPress shows the
 * `physician_trainee_type` select only while that switch is off, so:
 *
 * - `physician_resident` = `1` is `resident`, whatever the select holds or lacks. A resident
 *   not saved since the select was added has no row for it.
 * - Otherwise a stored `fellow`, `intern`, `student` or `none` is that key.
 * - Otherwise, with nothing stored, `none`.
 *
 * A stored value outside those keys is reported and not written. So is a stored `resident`
 * while the switch is off: the switch is what records a resident, and the two disagree.
 */
final class ProviderTraineeTypeMapper
{
    /**
     * The Statamic field.
     */
    public const string FIELD = 'trainee_type';

    /**
     * The WordPress select.
     */
    public const string META_KEY = 'physician_trainee_type';

    /**
     * The select's keys a provider who is not a resident may hold, each stored as itself.
     *
     * @var list<string>
     */
    public const array KEYS = ['none', 'fellow', 'intern', 'student'];

    /**
     * Map a provider's trainee type.
     *
     * @param  array<string, string>  $meta  The provider's postmeta, one value per key
     * @return array{data: array<string, string>, unreadable: list<string>} The field, and each value left out
     */
    public function map(array $meta): array
    {
        // The resident switch decides, as the select is hidden while it is on. A missing
        // flag reads as not a resident, as any value but "1" does
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        if (trim($meta['physician_resident'] ?? '') === '1') {
            return ['data' => [self::FIELD => 'resident'], 'unreadable' => []];
        }

        // With nothing stored, the provider is not a trainee
        $stored = trim($meta[self::META_KEY] ?? '');

        if ($stored === '') {
            return ['data' => [self::FIELD => 'none'], 'unreadable' => []];
        }

        // Every key is a non-numeric string, which PHP compares the same loosely as strictly
        // @pest-mutate-ignore: TrueToFalse
        if (\in_array($stored, self::KEYS, true)) {
            return ['data' => [self::FIELD => $stored], 'unreadable' => []];
        }

        $reason = $stored === 'resident'
            ? "'resident' while physician_resident is not 1"
            : "'{$stored}' is not none, resident, fellow, intern or student";

        return ['data' => [], 'unreadable' => [self::META_KEY.': '.$reason]];
    }
}
