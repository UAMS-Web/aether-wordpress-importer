<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities;

/**
 * Spreads one Find-a-Doc place subtype across the chain of radio fields a facilities
 * blueprint asks it through (#55).
 *
 * WordPress stores a building's subtype as one flat Wikidata or schema.org key, such as
 * `Wikidata_AdministrativeBuilding_Q2519340`. The `aether-campus` blueprints ask for it
 * a level at a time: a top radio (`subtype_building`), then a radio for each narrower kind,
 * each shown by an `if` (or `if_any`) naming its parent radio's value. Each narrower radio
 * offers its parent's key first, as "None", so a key that is a radio's first option is a
 * pass-through there, and a key offered later is the choice made on that radio.
 *
 * The chain is read from the blueprint, so a subtype `aether-campus` adds needs no change
 * here. A key offered as a choice on more than one radio, or under a radio with more than
 * one parent, takes the first in blueprint order: `SchemaOrg_GovernmentBuilding` is both
 * an administrative building and a civic structure, and resolves as the former.
 */
final class PlaceSubtypeResolver
{
    /**
     * The radio fields, keyed by handle, each with its options and the parents it shows under.
     *
     * @var array<string, array{options: list<string>, parents: list<array{0: string, 1: string}>}>
     */
    private array $radios = [];

    /**
     * Read the radio fields from a blueprint's field configs.
     *
     * @param  array<string, array<array-key, mixed>>  $fields  Each field's config, keyed by handle, in blueprint order
     */
    public function __construct(array $fields)
    {
        foreach ($fields as $handle => $config) {
            if (($config['type'] ?? null) !== 'radio') {
                continue;
            }

            $this->radios[$handle] = [
                'options' => self::options($config['options'] ?? null),
                'parents' => [...self::parents($config['if'] ?? null), ...self::parents($config['if_any'] ?? null)],
            ];
        }
    }

    /**
     * The handles of the blueprint's subtype radios.
     *
     * @return list<string> The handles, in blueprint order
     */
    public function handles(): array
    {
        return \array_keys($this->radios);
    }

    /**
     * The value each radio in the key's chain takes.
     *
     * @param  string  $key  The WordPress subtype key
     * @return array<string, string> The values, keyed by field handle, or [] when no radio offers the key
     */
    public function resolve(string $key): array
    {
        $home = $this->home($key);

        if ($home === null) {
            return [];
        }

        $values = [$home => $key];

        // Up: each parent radio takes the value that shows the one below it
        $handle = $home;

        // Each step reaches a radio not yet given a value, so the walk takes at most one step
        // per radio, and the bound keeps it finite whatever the chain holds. The radios are
        // counted, never read, so the loop variable goes unused
        foreach ($this->radios as $ignored) { // @phpstan-ignore foreach.unusedValue
            $parent = $this->radios[$handle]['parents'][0] ?? null;

            if ($parent === null || isset($values[$parent[0]])) {
                // Continuing re-reads the same radio, which changes nothing, until the bound ends the walk
                // @pest-mutate-ignore: BreakToContinue
                break;
            }

            [$handle, $value] = $parent;
            $values[$handle] = $value;
        }

        // Down: a narrower radio the choice shows takes its first option, "None"
        $this->descend($home, $key, $values);

        return $values;
    }

    /**
     * Find the radio a key is chosen on.
     *
     * @param  string  $key  The subtype key
     * @return string|null The radio's handle, or null when none offers the key
     */
    private function home(string $key): ?string
    {
        foreach ($this->radios as $handle => $radio) {
            $position = \array_search($key, $radio['options'], true);

            // A key a narrower radio offers first is its parent's choice passed through
            if ($position !== false && ($position > 0 || $radio['parents'] === [])) {
                return $handle;
            }
        }

        return null;
    }

    /**
     * Set each radio shown by a radio's value to its first option, all the way down.
     *
     * @param  string  $handle  The radio that was set
     * @param  string  $value  The value it was set to
     * @param  array<string, string>  $values  The values so far
     */
    private function descend(string $handle, string $value, array &$values): void
    {
        foreach ($this->radios as $child => $radio) {
            if (isset($values[$child]) || ! \in_array([$handle, $value], $radio['parents'], true)) {
                continue;
            }

            $first = $radio['options'][0] ?? null;

            if ($first === null) {
                continue;
            }

            $values[$child] = $first;
            $this->descend($child, $first, $values);
        }
    }

    /**
     * Read a radio's option keys, from a list of key and value pairs or a map.
     *
     * @param  mixed  $options  The `options` config
     * @return list<string> The keys, in order
     */
    private static function options(mixed $options): array
    {
        $keys = [];

        foreach (\is_array($options) ? $options : [] as $index => $option) {
            $key = \is_array($option) ? ($option['key'] ?? null) : $index;

            if (\is_string($key) && $key !== '') {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Read the `equals` conditions a radio is shown by.
     *
     * @param  mixed  $conditions  The `if` or `if_any` config
     * @return list<array{0: string, 1: string}> Each parent handle with the value that shows the radio
     */
    private static function parents(mixed $conditions): array
    {
        $parents = [];

        foreach (\is_array($conditions) ? $conditions : [] as $handle => $condition) {
            if (! \is_string($handle) || ! \is_string($condition) || ! \str_starts_with($condition, 'equals ')) {
                continue;
            }

            // The seventh character is the space `equals ` ends with, which trim() removes anyway
            // @pest-mutate-ignore: DecrementInteger
            $value = \trim(\substr($condition, 7));

            // A condition on another kind of field (`schema_object: 'equals empty'`) is no parent
            if ($value !== '' && $value !== 'empty') {
                $parents[] = [$handle, $value];
            }
        }

        return $parents;
    }
}
