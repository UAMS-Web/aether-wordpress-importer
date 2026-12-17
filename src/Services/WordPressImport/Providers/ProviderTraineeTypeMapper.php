<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

/**
 * Maps a Find-a-Doc provider's trainee type onto `trainee_type` on the `person` blueprint
 * (wordpress-importer#846, #873).
 *
 * The required `physician_trainee_type` radio alone records what kind of trainee a provider
 * is, and nothing writes the earlier `physician_resident` toggle any more, so:
 *
 * - A stored `none`, `resident`, `fellow`, `intern` or `student` is that key, whatever the
 *   toggle holds. Where the two disagree, the radio wins.
 * - With nothing stored, `physician_resident` = `1` is `resident`: a resident not saved since
 *   the radio was added has no row for it.
 * - Otherwise, with nothing stored, `none`.
 *
 * A stored value outside those keys is reported and not written.
 */
final class ProviderTraineeTypeMapper
{
    /**
     * The Statamic field.
     */
    public const string FIELD = 'trainee_type';

    /**
     * The WordPress radio.
     */
    public const string META_KEY = 'physician_trainee_type';

    /**
     * The radio's keys, each stored as itself.
     *
     * @var list<string>
     */
    public const array KEYS = ['none', 'resident', 'fellow', 'intern', 'student'];

    /**
     * Map a provider's trainee type.
     *
     * @param  array<string, string>  $meta  The provider's postmeta, one value per key
     * @return array{data: array<string, string>, unreadable: list<string>} The field, and each value left out
     */
    public function map(array $meta): array
    {
        $stored = trim($meta[self::META_KEY] ?? '');

        // With nothing stored, the earlier toggle still records a resident. A missing
        // flag reads as not a resident, as any value but "1" does
        if ($stored === '') {
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            $resident = trim($meta['physician_resident'] ?? '') === '1';

            return ['data' => [self::FIELD => $resident ? 'resident' : 'none'], 'unreadable' => []];
        }

        // Every key is a non-numeric string, which PHP compares the same loosely as strictly
        // @pest-mutate-ignore: TrueToFalse
        if (\in_array($stored, self::KEYS, true)) {
            return ['data' => [self::FIELD => $stored], 'unreadable' => []];
        }

        return ['data' => [], 'unreadable' => [self::META_KEY.": '{$stored}' is not none, resident, fellow, intern or student"]];
    }
}
