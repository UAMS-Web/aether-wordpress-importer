<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical;

/**
 * Reads the CTA bars a Find-a-Doc post stores in a repeater, for `CtaParser` to build.
 *
 * Areas of expertise, conditions and treatments clone the same field group, each under
 * its own key (`expertise_cta`, `condition_cta`, `treatment_procedure_cta`).
 */
final class CtaBarRows
{
    /**
     * The values each row stores, after its `{repeater}_{row}_` prefix.
     *
     * @var list<string>
     */
    public const array FIELDS = [
        'cta_bar_heading',
        'cta_bar_body',
        'cta_bar_action_type',
        'cta_bar_button_text',
        'cta_bar_button_url',
        'cta_bar_button_description',
        'cta_bar_phone_prepend',
        'cta_bar_phone',
    ];

    /**
     * Read the bars of a repeater.
     *
     * @param  array<string, string>  $meta  The post's postmeta, one value per key
     * @param  string  $repeater  The repeater's key
     * @return array{rows: list<array<string, string>>, unreadable: list<string>} Each bar's values, and a description of each value left out
     */
    public static function read(
        array $meta,
        string $repeater
    ): array {
        $rows = [];
        $unreadable = [];

        foreach (self::indexes($meta[$repeater] ?? null) as $row) {
            $values = [];

            foreach (self::FIELDS as $field) {
                $value = $meta["{$repeater}_{$row}_{$field}"] ?? '';

                if (trim($value) !== '') {
                    $values[$field] = $value;
                }
            }

            // A link the CTA builder cannot read is left out and reported
            if (isset($values['cta_bar_button_url']) && ! self::isReadableLink($values['cta_bar_button_url'])) {
                $unreadable[] = "{$repeater} row {$row}: cta_bar_button_url is not a readable link";
                unset($values['cta_bar_button_url']);
            }

            if ($values !== []) {
                $rows[] = $values;
            }
        }

        return ['rows' => $rows, 'unreadable' => $unreadable];
    }

    /**
     * The row indexes a repeater stores, from its row count.
     *
     * @param  ?string  $count  The stored count, or null without one
     * @return list<int> The indexes, from 0; none when the count is not digits
     */
    private static function indexes(
        ?string $count
    ): array {
        // A count that is not digits, a blank one included, reads no rows
        if ($count === null || ! ctype_digit($count)) {
            return [];
        }

        // A string of digits compares as the number it holds
        // owner: @joshdaugherty, review: 2027-06-30
        // @pest-mutate-ignore: RemoveIntegerCast
        $total = (int) $count;

        // A hand-written loop bound could only be mutated into an endless loop
        return $total > 0 ? range(0, $total - 1) : [];
    }

    /**
     * Whether a stored button link is an ACF link array with a URL.
     *
     * @param  string  $value  The stored value
     * @return bool True when it unserializes to an array with a non-empty `url`
     */
    private static function isReadableLink(
        string $value
    ): bool {
        // ACF stores a link as a serialized array, so anything else is not one
        if (! str_starts_with(trim($value), 'a:')) {
            // Only a string starting `a:` unserializes to an array, so without this return the
            // unserialize below still answers false; it only spares unserializing the value
            // owner: @joshdaugherty, review: 2027-06-30
            // @pest-mutate-ignore: RemoveEarlyReturn
            return false;
        }

        // Objects are never allowed; a malformed array reads as false and is reported
        $link = @unserialize(trim($value), ['allowed_classes' => false]);

        return \is_array($link) && \is_string($link['url'] ?? null) && trim($link['url']) !== '';
    }
}
