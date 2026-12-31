<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People;

use Statamic\Entries\Entry;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\SharedRelationships;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderMembershipRows;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;

/**
 * Puts a provider's imported values into the entry a person made by hand for the same provider (#1303).
 *
 * A value the entry holds stays, a switch set to no included, and the import fills what is empty. That holds
 * at every import, so a value an earlier import filled in stays too. Memberships an earlier import stored as
 * plain slugs become rows (#1331). Three kinds of field take more:
 *
 * - `job_title` gets each imported title it does not hold, after its own.
 * - `person_name` gets the middle name when it has none.
 * - The links to other Find-a-Doc entries get each imported link they do not hold, since an earlier import
 *   could not make a link to an entry that did not exist yet.
 */
final class HandMadePerson
{
    /**
     * The keys that say which WordPress post the entry is, and what that post names, so the import always writes them.
     *
     * @var list<string>
     */
    private const array IMPORTED = [WordPressSource::KEY, SharedRelationships::KEY];

    /**
     * Whether an entry holds a value in a field.
     *
     * @param  Entry  $person  The entry
     * @param  string  $field  The field handle
     */
    public static function holds(Entry $person, string $field): bool
    {
        return ! \in_array($person->get($field), [null, '', []], true);
    }

    /**
     * Combine the imported values with those the entry holds.
     *
     * @param  Entry  $person  The entry
     * @param  array<int|string, mixed>  $data  The values the import has
     * @return array<int|string, mixed> The values to write
     */
    public static function merge(Entry $person, array $data): array
    {
        $links = \array_flip(\array_column(ProviderRelationshipMapper::RELATIONSHIPS, 'field'));

        foreach (\array_diff_key($data, \array_flip(self::IMPORTED)) as $field => $imported) {
            if (! \is_string($field) || ! self::holds($person, $field)) {
                continue;
            }

            $held = $person->get($field);

            $data[$field] = match (true) {
                $field === ProviderMembershipRows::FIELD => ProviderMembershipRows::upgrade($held),
                ! \is_array($held) || ! \is_array($imported) => $held,
                $field === 'job_title' => self::withTitles($held, $imported),
                $field === 'person_name' => self::withMiddleName($held, $imported),
                isset($links[$field]) => [...$held, ...\array_filter($imported, static fn (mixed $id): bool => ! \in_array($id, $held, true))],
                default => $held,
            };
        }

        return $data;
    }

    /**
     * Add the imported job titles the entry does not hold.
     *
     * @param  array<array-key, mixed>  $held  The entry's rows
     * @param  array<array-key, mixed>  $imported  The imported rows
     * @return list<mixed> The rows
     */
    private static function withTitles(array $held, array $imported): array
    {
        $rows = \array_values($held);

        foreach ($imported as $row) {
            if (! \array_any($rows, static fn (mixed $other): bool => self::isSameTitle($other, $row))) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Whether two rows give the same title. A row with no department says less, not something else.
     *
     * @param  mixed  $one  A row
     * @param  mixed  $other  A row
     */
    private static function isSameTitle(mixed $one, mixed $other): bool
    {
        $one = self::given($one);
        $other = self::given($other);

        return ($one['type'] ?? null) === ($other['type'] ?? null)
            && ($one['title'] ?? null) === ($other['title'] ?? null)
            && (! isset($one['department'], $other['department']) || $one['department'] === $other['department']);
    }

    /**
     * Give a name the imported middle name when it has none.
     *
     * @param  array<array-key, mixed>  $held  The entry's name
     * @param  array<array-key, mixed>  $imported  The imported name
     * @return array<array-key, mixed> The name
     */
    private static function withMiddleName(array $held, array $imported): array
    {
        if (isset(self::given($held)['middle_name']) || ! isset(self::given($imported)['middle_name'])) {
            return $held;
        }

        return [...$held, 'no_middle_name' => false, 'middle_name' => $imported['middle_name']];
    }

    /**
     * Leave out every part of a value that is empty or switched off, at any depth.
     *
     * The Control Panel saves each part of a title and of a name, and the import only those it has.
     *
     * @param  mixed  $value  The value
     * @return array<array-key, mixed> The parts given
     */
    private static function given(mixed $value): array
    {
        $given = [];

        foreach (\is_array($value) ? $value : [] as $key => $part) {
            $part = \is_array($part) ? self::given($part) : $part;

            if (! \in_array($part, [null, '', false, []], true)) {
                $given[$key] = $part;
            }
        }

        // A form and an import can write the same parts in another order
        \ksort($given);

        return $given;
    }
}
