<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

use Illuminate\Support\Str;
use Statamic\Facades\GlobalSet;
use Statamic\Globals\Variables;

/**
 * Adds a podcast speaker mapping row for each guest name an imported provider carries (#1265).
 *
 * `uams-web/aether-media-embeds` credits a podcast episode's speakers from the rows of a
 * global set's `mappings` replicator. Its configuration names the set and the site whose
 * values hold the rows, and is read here by key, so this package does not require that one.
 *
 * Names are collected while providers are imported and written once, by `write()`, after the
 * last of them, so no provider's write can replace another's. A name is compared as that
 * add-on reads a row: trimmed, and otherwise exactly. Where two rows hold one name, the last
 * is the one it reads, so it is the one compared here.
 *
 * A row an editor mapped, or marked as expecting no entry, is never changed. A row still
 * unmapped is set to the imported person. Every other row, and the order of the rows, is kept.
 */
final class ProviderPodcastSpeakers
{
    /**
     * The configuration key naming the global set that holds the rows.
     */
    public const string GLOBAL_KEY = 'uams_health_talk.speaker_mappings.global';

    /**
     * The configuration key naming the site whose values hold the rows.
     */
    public const string SITE_KEY = 'uams_health_talk.speaker_mappings.site';

    /**
     * The replicator field holding the rows.
     */
    public const string FIELD = 'mappings';

    /**
     * The replicator set every row uses.
     */
    public const string SET = 'speaker_mapping';

    /**
     * The disposition of a row mapped to a `people` entry.
     */
    public const string PERSON = 'person';

    /**
     * The disposition of a row an editor marked as expecting no entry.
     */
    public const string NO_ENTRY = 'none';

    /**
     * What separates two guest names. Names contain commas, so only the semicolon does.
     */
    public const string SEPARATOR = ';';

    /**
     * Each guest name collected, in import order, with the entry and the provider it came from.
     *
     * @var list<array{speaker: string, entry: string, postId: string, title: string}>
     */
    private array $collected = [];

    /**
     * Collect a saved provider's guest names.
     *
     * @param  string  $guestNames  The guest name as entered in WordPress, or several separated by semicolons
     * @param  string  $entryId  The id of the provider's `people` entry
     * @param  string  $postId  The provider's WordPress post id
     * @param  string  $title  The provider's title
     */
    public function collect(
        string $guestNames,
        string $entryId,
        string $postId,
        string $title
    ): void {
        foreach (explode(self::SEPARATOR, $guestNames) as $speaker) {
            $speaker = trim($speaker);

            if ($speaker !== '') {
                $this->collected[] = ['speaker' => $speaker, 'entry' => $entryId, 'postId' => $postId, 'title' => $title];
            }
        }
    }

    /**
     * Write a row for each collected name that needs one, then forget the names.
     *
     * @return array{added: int, mapped: int, conflicts: list<array{postId: string, title: string, detail: string}>, problem: string|null} The rows added, the unmapped rows set to a person, each name another entry holds, and why nothing was written, if so
     */
    public function write(): array
    {
        $collected = $this->collected;
        $this->collected = [];
        $result = ['added' => 0, 'mapped' => 0, 'conflicts' => [], 'problem' => null];

        if ($collected === []) {
            return $result;
        }

        $names = \count($collected);
        $variables = $this->variables();

        // Without the add-on or its global set there is nowhere to write the rows
        if (\is_string($variables)) {
            return [...$result, 'problem' => "{$names} podcast guest name(s) not written as speaker mappings: {$variables}"];
        }

        $stored = $variables->get(self::FIELD);
        $rows = \is_array($stored) ? array_values($stored) : [];
        $positions = $this->positions($rows);

        foreach ($collected as ['speaker' => $speaker, 'entry' => $entry, 'postId' => $postId, 'title' => $title]) {
            $position = $positions[$speaker] ?? null;

            // A new name goes after the rows already there
            if ($position === null) {
                $positions[$speaker] = \count($rows);
                $rows[] = [
                    'id' => Str::random(8),
                    'type' => self::SET,
                    'enabled' => true,
                    'speaker' => $speaker,
                    'disposition' => self::PERSON,
                    'person' => $entry,
                ];
                $result['added']++;

                continue;
            }

            /** @var array<array-key, mixed> $row `positions()` names only rows that are arrays */
            $row = $rows[$position];
            $disposition = $row['disposition'] ?? null;

            // An editor's answer that no entry is expected stands
            if ($disposition === self::NO_ENTRY) {
                continue;
            }

            // The first person a name was mapped to keeps it
            if ($disposition === self::PERSON) {
                $person = \is_array($row['person'] ?? null) ? ($row['person'][0] ?? null) : ($row['person'] ?? null);

                if ($person !== $entry) {
                    $holder = \is_string($person) ? "people entry {$person}" : 'no people entry';
                    $result['conflicts'][] = [
                        'postId' => $postId,
                        'title' => $title,
                        'detail' => "physician_podcast_name: '{$speaker}' already has a podcast speaker mapping, to {$holder}, which was kept",
                    ];
                }

                continue;
            }

            // Any other disposition is a row nobody has mapped yet
            $rows[$position] = [...$row, 'disposition' => self::PERSON, 'person' => $entry];
            $result['mapped']++;
        }

        // A run that changes nothing saves nothing
        if ($result['added'] + $result['mapped'] === 0) {
            return $result;
        }

        $variables->set(self::FIELD, $rows);

        // A listener on the site can refuse the save
        if ($variables->save() === false) {
            return [...$result, 'added' => 0, 'mapped' => 0, 'problem' => "{$names} podcast guest name(s) not written as speaker mappings: the site refused to save the global set"];
        }

        return $result;
    }

    /**
     * The position of the row holding each name, the last one where two hold it.
     *
     * @param  list<mixed>  $rows  The stored rows
     * @return array<array-key, int> The positions, by trimmed name
     */
    private function positions(array $rows): array
    {
        $positions = [];

        foreach ($rows as $position => $row) {
            $speaker = \is_array($row) ? ($row['speaker'] ?? null) : null;

            if (\is_string($speaker)) {
                $positions[trim($speaker)] = $position;
            }
        }

        return $positions;
    }

    /**
     * The global set's values the rows are written to.
     *
     * @return Variables|string The values, or why there are none
     */
    private function variables(): Variables|string
    {
        $handle = config(self::GLOBAL_KEY);
        $site = config(self::SITE_KEY);

        if (! \is_string($handle) || $handle === '' || ! \is_string($site) || $site === '') {
            return 'uams-web/aether-media-embeds is not installed, or its speaker mapping settings are empty';
        }

        $global = GlobalSet::findByHandle($handle);

        if ($global === null) {
            return "the '{$handle}' global set does not exist";
        }

        $variables = $global->in($site);

        return $variables instanceof Variables ? $variables : "the '{$handle}' global set is not on the '{$site}' site";
    }
}
