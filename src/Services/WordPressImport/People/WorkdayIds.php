<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People;

use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;

/**
 * Reads a person's four Workday ids and keeps each one held by a single entry of a
 * collection (#78).
 *
 * Both WordPress sources of a person carry the ids: a Find-a-Doc `provider` under
 * `physician_workday_{kind}_id` and a People Showcase `uamspeople` post under
 * `_psworkday{kind}id`, with the kind's underscores removed (`_psworkdaycontingentworkerid`).
 * Each id is a plain string, written verbatim: a Universal id is a
 * 32-character GUID, and an employee id may carry leading zeros. An empty value, and the
 * `0` WordPress stores for an unset field, read as absent, so a person without an id
 * writes none rather than an empty string every blank record would share.
 *
 * The importer never merges people from two WordPress posts: a provider and a `uamspeople`
 * post describing the same person become two `people` entries, and so does one person listed
 * on several sites. Only an entry made in the Control Panel is filled in (`ExistingPeople`). The host refuses a Workday id another entry of the collection already uses, so
 * an id already held by another entry is left out of the later one and reported, and the
 * first entry to write it keeps it. Values are compared as the host compares them,
 * ignoring capitalization and surrounding spaces. The holders are read from the
 * collection the first time it is asked about in a run, and each entry saved since is
 * recorded with `hold()`; `clear()` forgets them at the start of a run.
 *
 * The first writer is decided by import order, which leaves one accepted gap: within a
 * run, when an id moves from one record to another and the record that newly carries it
 * is imported first, it is left out there while the earlier holder still has it, and the
 * earlier holder's re-import then drops it, so the id ends the run on neither entry. The
 * warning names both, and the next run writes it.
 */
final class WorkdayIds
{
    /**
     * The four Workday id kinds, in the order the `uams_workday_id` group lists them.
     *
     * @var list<string>
     */
    public const array KINDS = ['universal', 'employee', 'contingent_worker', 'student'];

    /**
     * The group the ids are written to.
     */
    public const string GROUP = 'uams_workday_id';

    /**
     * Each collection's held ids: the compared value, mapped to the id of the entry that holds it.
     *
     * @var array<string, array<string, string>>
     */
    private static array $holders = [];

    /**
     * Read the four ids.
     *
     * @param  callable(string): string  $value  Reads the raw value for one kind, such as `universal`
     * @return array<string, string> Each id present, keyed by its field handle (`workday_universal_id`)
     */
    public static function read(callable $value): array
    {
        $ids = [];

        foreach (self::KINDS as $kind) {
            $id = trim($value($kind));

            // An empty value, or the `0` WordPress stores for an unset field, is no id
            if ($id === '' || $id === '0') {
                continue;
            }

            $ids["workday_{$kind}_id"] = $id;
        }

        return $ids;
    }

    /**
     * The fields the ids are written with: the worker switch that shows them, the group,
     * and the worker subtype an employee or contingent-worker id requires.
     *
     * @param  array<string, string>  $ids  The ids, keyed by field handle
     * @return array<string, mixed> The fields, or nothing when there are no ids
     */
    public static function fields(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $data = ['uams_worker_query' => true, self::GROUP => $ids];

        // The subtype the employee or contingent-worker id requires
        if (isset($ids['workday_employee_id'])) {
            $data['uams_worker_subtype'] = 'employee';
        } elseif (isset($ids['workday_contingent_worker_id'])) {
            $data['uams_worker_subtype'] = 'contingent_worker';
        }

        return $data;
    }

    /**
     * Check the ids for one entry, leaving out each id another entry already holds.
     *
     * Nothing is recorded: `hold()` records the ids once the entry is saved, so an entry
     * that is skipped, or whose save fails, holds nothing.
     *
     * @param  string  $collection  The collection the entry belongs to
     * @param  string  $entryId  The id the entry will be saved under; ids it already holds are its own
     * @param  array<string, string>  $ids  The ids, keyed by field handle
     * @return array{ids: array<string, string>, held: list<string>} The ids the entry keeps, and a description of each left out
     */
    public static function claim(string $collection, string $entryId, array $ids): array
    {
        $holders = self::holders($collection);

        $kept = [];
        $held = [];
        $claimedBy = [];

        foreach ($ids as $handle => $id) {
            $compared = self::compared($id);
            $holder = $holders[$compared] ?? $entryId;

            if ($holder !== $entryId) {
                $held[] = "{$handle}: '{$id}' is already the Workday id of entry {$holder}";

                continue;
            }

            if (isset($claimedBy[$compared])) {
                $held[] = "{$handle}: '{$id}' is already this person's {$claimedBy[$compared]}";

                continue;
            }

            $kept[$handle] = $id;
            $claimedBy[$compared] = $handle;
        }

        return ['ids' => $kept, 'held' => $held];
    }

    /**
     * Record the ids a saved entry holds, releasing any it held before and no longer carries.
     *
     * @param  string  $collection  The collection the entry belongs to
     * @param  mixed  $entryId  The id the entry was saved under
     * @param  mixed  $group  The `uams_workday_id` group it was saved with
     */
    public static function hold(string $collection, mixed $entryId, mixed $group): void
    {
        // A saved entry always has a string id; this only narrows the type
        if (! \is_string($entryId)) {
            return;
        }

        $holders = array_filter(self::holders($collection), static fn (string $holder): bool => $holder !== $entryId);

        foreach (\is_array($group) ? $group : [] as $id) {
            if (\is_string($id)) {
                $holders[self::compared($id)] = $entryId;
            }
        }

        self::$holders[$collection] = $holders;
    }

    /**
     * Claim the ids in an entry's mapped fields, leaving out of its group each id another
     * entry already holds.
     *
     * The worker switch and subtype are left as mapped: they describe the person, whose
     * ids exist whichever entry holds them.
     *
     * @param  array<string, mixed>  $data  The entry's mapped fields
     * @param  string  $collection  The collection the entry belongs to
     * @param  ?string  $entryId  The id the entry will be saved under, or null when it will not be saved
     * @return array{data: array<string, mixed>, held: list<string>} The fields with the group the entry keeps, and a description of each id left out
     */
    public static function claimIn(array $data, string $collection, ?string $entryId): array
    {
        $group = $data[self::GROUP] ?? null;

        // An entry that will not be saved claims nothing
        if ($entryId === null || ! \is_array($group)) {
            return ['data' => $data, 'held' => []];
        }

        $ids = [];

        foreach ($group as $handle => $id) {
            // The mapped group is always string handles to string ids; this only narrows the type
            // @pest-mutate-ignore: BooleanAndToBooleanOr
            if (\is_string($handle) && \is_string($id)) {
                $ids[$handle] = $id;
            }
        }

        $claim = self::claim($collection, $entryId, $ids);

        unset($data[self::GROUP]);

        if ($claim['ids'] !== []) {
            $data[self::GROUP] = $claim['ids'];
        }

        return ['data' => $data, 'held' => $claim['held']];
    }

    /**
     * Forget every collection's holders, so the next run reads them again.
     */
    public static function clear(): void
    {
        self::$holders = [];
    }

    /**
     * A collection's holders, read from its entries the first time it is asked about.
     *
     * @param  string  $collection  The collection handle
     * @return array<string, string> The compared value, mapped to the id of the entry holding it
     */
    private static function holders(string $collection): array
    {
        if (isset(self::$holders[$collection])) {
            return self::$holders[$collection];
        }

        $holders = [];

        $query = EntryQueryHelper::query();
        $query->where('collection', $collection);

        $entries = $query->get();

        // A Stache query always answers a collection of concrete entries, so these
        // narrowings only type what follows
        // @pest-mutate-ignore: InstanceOfToTrue
        $entries = $entries instanceof Collection ? $entries->all() : [];

        foreach ($entries as $entry) {
            // @pest-mutate-ignore: InstanceOfToTrue, ContinueToBreak
            if (! $entry instanceof Entry) {
                continue;
            }

            // `get()` reads the entry's own data, so a localization, whose group is its
            // origin's because the group is not localizable, holds nothing of its own
            $group = $entry->get(self::GROUP);
            $entryId = $entry->id();

            if (! \is_array($group) || ! \is_string($entryId)) {
                continue;
            }

            foreach ($group as $id) {
                // The first entry read keeps an id two entries already share. A blank
                // id is recorded too, and is never asked about: `read()` drops blanks
                if (\is_string($id)) {
                    $holders[self::compared($id)] ??= $entryId;
                }
            }
        }

        self::$holders[$collection] = $holders;

        return $holders;
    }

    /**
     * The form two ids are compared in: trimmed, and ignoring capitalization.
     *
     * @param  string  $id  The id
     * @return string The compared form
     */
    private static function compared(string $id): string
    {
        return mb_strtolower(trim($id));
    }
}
