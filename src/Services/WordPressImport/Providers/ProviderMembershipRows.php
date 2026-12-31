<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

/**
 * Writes a provider's memberships as the rows of the `member_of` grid (#1331).
 *
 * Each row holds one `membership_organizations` term and the level of the membership. WordPress
 * records no level, so a new row gets the field's default. A row the entry already holds for the
 * same organization stays as it is, with the level an editor chose.
 */
final class ProviderMembershipRows
{
    /**
     * The grid's handle on the `person` blueprint.
     */
    public const string FIELD = 'member_of';

    /**
     * The level of a membership WordPress names, the field's default.
     */
    public const string LEVEL = 'member';

    /**
     * Make one row for each organization, keeping the rows an entry already holds for them.
     *
     * @param  list<string>  $organizations  The `membership_organizations` slugs, in order
     * @param  mixed  $stored  What the entry holds in the field, if anything
     * @return list<array<array-key, mixed>> The rows, one per organization
     */
    public static function make(array $organizations, mixed $stored): array
    {
        $held = [];

        // Find the entry's row for each organization; a second row for one adds nothing
        foreach (\is_array($stored) ? $stored : [] as $row) {
            $organization = \is_array($row) ? $row['organization'] ?? null : null;

            if (\is_array($row) && \is_string($organization)) {
                $held[$organization] ??= $row;
            }
        }

        return array_map(
            static fn (string $organization): array => $held[$organization] ?? self::row($organization),
            array_values(array_unique($organizations))
        );
    }

    /**
     * Turn each plain slug an earlier importer stored into a row, and leave the rows alone.
     *
     * @param  mixed  $stored  What the entry holds in the field
     * @return mixed The rows, or the value itself when it is not a list
     */
    public static function upgrade(mixed $stored): mixed
    {
        return \is_array($stored)
            ? array_map(static fn (mixed $row): mixed => \is_string($row) ? self::row($row) : $row, $stored)
            : $stored;
    }

    /**
     * Make a row at the default level. Its id follows from the organization, so it is the same in every run.
     *
     * @param  string  $organization  The `membership_organizations` slug
     * @return array{id: string, organization: string, membership_level: string} The row
     */
    private static function row(string $organization): array
    {
        return [
            'id' => substr(hash('sha256', self::FIELD.":{$organization}"), 0, 8),
            'organization' => $organization,
            'membership_level' => self::LEVEL,
        ];
    }
}
