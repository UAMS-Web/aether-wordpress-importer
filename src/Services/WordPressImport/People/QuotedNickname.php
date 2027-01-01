<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People;

use Statamic\Entries\Entry;

/**
 * Moves a nickname out of a middle name that holds it in quotation marks (#1390).
 *
 * WordPress has no nickname field for a provider, so some middle names hold one, such as
 * `B. "Sam"`. The `people` collection keeps it in a field of its own, and prints it only when
 * the entry names a display format that has it.
 */
final class QuotedNickname
{
    /**
     * The field holding the nickname.
     */
    public const string FIELD = 'nickname';

    /**
     * The field holding the key of the format the name is displayed in.
     */
    public const string FORMAT = 'name_display_format';

    /**
     * A middle name that ends with a nickname in straight or curly quotation marks.
     *
     * The nickname is a name of the form the host's `name` rule accepts, or two initials with their
     * periods, `X.X.` or `X. X.`, which the host accepts in a nickname alone (UAMS-Web/uams-statamic#2915).
     */
    private const string PATTERN = '/^(?<middle>[^"“”]*)["“”]\s*(?<nickname>[a-zA-Z\x{00C0}-\x{017F}]\.\s?[a-zA-Z\x{00C0}-\x{017F}]\.|[a-zA-Z\x{00C0}-\x{017F}]+(?:[\s\-\'][a-zA-Z\x{00C0}-\x{017F}]+)*)\s*["“”]$/uD';

    /**
     * Split a middle name into the name and the nickname after it.
     *
     * @param  string  $middle  The middle name, as WordPress holds it
     * @return array{middle: string, nickname: ?string} The two parts; the middle name as given when it holds no nickname that can be read
     */
    public static function split(string $middle): array
    {
        if (\preg_match(self::PATTERN, $middle, $match) !== 1) {
            return ['middle' => $middle, 'nickname' => null];
        }

        return ['middle' => \trim($match['middle']), 'nickname' => $match['nickname']];
    }

    /**
     * Whether a middle name holds a quotation mark.
     *
     * @param  string  $middle  The middle name
     */
    public static function isQuoted(string $middle): bool
    {
        return \preg_match('/["“”]/u', $middle) === 1;
    }

    /**
     * Add a nickname to an entry's data, with the display format that prints it.
     *
     * A nickname or a format the stored entry holds is kept, since an editor may have set it.
     *
     * @param  array<int|string, mixed>  $data  The entry's data, its name included
     * @param  ?string  $nickname  The nickname, or null when WordPress has none
     * @param  ?Entry  $stored  The entry the import writes over, or null for a new one
     * @return array<int|string, mixed> The data
     */
    public static function add(array $data, ?string $nickname, ?Entry $stored): array
    {
        if ($nickname === null) {
            return $data;
        }

        $held = $stored?->get(self::FIELD);
        $format = $stored?->get(self::FORMAT);

        $data[self::FIELD] = filled(data_get($held, 'text')) ? $held : ['text' => $nickname, 'phonetic_text' => ''];
        $data[self::FORMAT] = filled($format) ? $format : self::format($data['person_name'] ?? null);

        return $data;
    }

    /**
     * The key of the display format that prints a name as WordPress does, its nickname before the last name.
     *
     * Of two formats that print the same name the site offers only the one that shortens more, so a
     * part that is already an initial is named as one.
     *
     * @param  mixed  $name  The `person_name` value
     * @return string The key
     */
    private static function format(mixed $name): string
    {
        $part = static function (string $key) use ($name): string {
            $text = data_get($name, $key);

            return \is_string($text) ? $text : '';
        };

        $first = PersonInitials::only($part('first_name.text')) ? 'first_initial' : 'full_first';
        $middle = PersonInitials::only($part('middle_name.text')) ? 'middle_initial' : 'full_middle';
        $parts = $part('middle_name.text') === '' ? 'full_first_only' : "{$first}_{$middle}";

        return "{$parts}_nickname@".($part('generational_suffix') === '' ? 'ns' : 'ws');
    }
}
