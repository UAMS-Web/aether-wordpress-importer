<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities;

/**
 * What an import changed in a form's fields, from its blueprint before and after.
 *
 * The order of a field's settings is not a change, because the Control Panel writes them in
 * an order of its own. The order of anything inside a setting is, a field's options included.
 */
final readonly class FormFieldChanges
{
    /**
     * Hold the changes between two blueprints.
     *
     * @param  list<string>  $added  The fields only the new blueprint has
     * @param  list<string>  $removed  The fields only the old blueprint has
     * @param  list<string>  $changed  The fields both have with different settings, each
     *                                 followed by the settings that differ
     * @param  bool  $rearranged  Whether the fields both have are in another order or section,
     *                            or a section differs in its own settings, such as its instructions
     */
    private function __construct(
        public array $added,
        public array $removed,
        public array $changed,
        public bool $rearranged
    ) {}

    /**
     * Compare a form's blueprint before and after an import.
     *
     * @param  array<array-key, mixed>  $before  The contents before the import
     * @param  array<array-key, mixed>  $after  The contents after it
     * @return ?self The changes, or null when there are none
     */
    public static function between(
        array $before,
        array $after
    ): ?self {
        [$old, $oldLayout] = self::read($before);
        [$new, $newLayout] = self::read($after);

        // Name the fields only one of the two has
        $added = self::names(\array_diff_key($new, $old));
        $removed = self::names(\array_diff_key($old, $new));

        // Name the settings that differ of each field both have
        $changed = [];

        foreach (\array_intersect_key($old, $new) as $name => $settings) {
            $differing = self::differingSettings($settings, $new[$name]);

            if ($differing !== []) {
                $changed[] = \sprintf('%s (%s)', $name, \implode(', ', $differing));
            }
        }

        // A field that came or went moves the rest without rearranging them, so leave it out
        $rearranged = self::without($oldLayout, $removed) !== self::without($newLayout, $added);

        if ($added === [] && $removed === [] && $changed === [] && ! $rearranged) {
            return null;
        }

        return new self($added, $removed, $changed, $rearranged);
    }

    /**
     * Separate a blueprint's fields from how it arranges them.
     *
     * @param  array<array-key, mixed>  $contents  The blueprint's contents
     * @return array{array<array-key, array<array-key, mixed>>, list<array{array<array-key, mixed>, list<string>}>}
     *                                                                                                              The settings of each field by its name, and
     *                                                                                                              each section's own settings with the names
     *                                                                                                              of its fields
     */
    private static function read(
        array $contents
    ): array {
        $fields = [];
        $layout = [];

        foreach (self::arrays($contents['tabs'] ?? null) as $tab) {
            foreach (self::arrays($tab['sections'] ?? null) as $section) {
                $names = [];

                foreach (self::arrays($section['fields'] ?? null) as $field) {
                    // A whole fieldset has no handle, only the name it is imported by
                    $name = $field['handle'] ?? $field['import'] ?? null;
                    $name = \is_scalar($name) ? (string) $name : '';

                    // A field taken from a fieldset names it in place of its settings
                    $settings = $field['field'] ?? [];
                    unset($field['handle'], $field['field']);

                    $fields[$name] = (\is_array($settings) ? $settings : ['field' => $settings]) + $field;
                    $names[] = $name;
                }

                unset($section['fields']);
                \ksort($section);
                $layout[] = [$section, $names];
            }
        }

        return [$fields, $layout];
    }

    /**
     * The names of the settings that differ between two versions of a field.
     *
     * @param  array<array-key, mixed>  $old  The field's settings before the import
     * @param  array<array-key, mixed>  $new  Its settings after it
     * @return list<string> The names
     */
    private static function differingSettings(
        array $old,
        array $new
    ): array {
        $differing = [];

        foreach (\array_keys($old + $new) as $setting) {
            if (($old[$setting] ?? null) !== ($new[$setting] ?? null)) {
                $differing[] = (string) $setting;
            }
        }

        return $differing;
    }

    /**
     * Leave fields out of an arrangement.
     *
     * @param  list<array{array<array-key, mixed>, list<string>}>  $layout  Each section's settings and field names
     * @param  list<string>  $names  The fields to leave out
     * @return list<array{array<array-key, mixed>, list<string>}> The arrangement of the others
     */
    private static function without(
        array $layout,
        array $names
    ): array {
        return \array_map(
            static fn (array $section): array => [$section[0], \array_values(\array_diff($section[1], $names))],
            $layout
        );
    }

    /**
     * The names of a set of fields, as text.
     *
     * @param  array<array-key, mixed>  $fields  The fields by name
     * @return list<string> The names
     */
    private static function names(
        array $fields
    ): array {
        return \array_map(strval(...), \array_keys($fields));
    }

    /**
     * The arrays in a value, which is none when it is not an array itself.
     *
     * @param  mixed  $value  The value
     * @return list<array<array-key, mixed>> The arrays
     */
    private static function arrays(
        mixed $value
    ): array {
        return \is_array($value) ? \array_values(\array_filter($value, \is_array(...))) : [];
    }
}
