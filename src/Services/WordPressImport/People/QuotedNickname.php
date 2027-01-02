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
     * A nickname with periods that is the person's own initials, such as `J.D.`, is not stored: the
     * name is displayed by its initials instead. A nickname or a format the stored entry holds is
     * kept, since an editor may have set it.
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

        $name = $data['person_name'] ?? null;
        $initials = self::initials($name);

        if (\str_contains($nickname, '.') && \str_replace(['.', ' '], '', $nickname) === $initials) {
            $pattern = 'first_initial_middle_initial';
        } else {
            $held = $stored?->get(self::FIELD);
            $data[self::FIELD] = filled(data_get($held, 'text')) ? $held : ['text' => $nickname, 'phonetic_text' => ''];
            $pattern = data_get($data[self::FIELD], 'text') === $initials ? 'nickname_only' : self::pattern($name);
        }

        $format = $stored?->get(self::FORMAT);
        $data[self::FORMAT] = filled($format) ? $format : $pattern.'@'.(self::part($name, 'generational_suffix') === '' ? 'ns' : 'ws');

        return $data;
    }

    /**
     * The first and middle initials of a name, without periods, such as `JD`.
     *
     * @param  mixed  $name  The `person_name` value
     * @return ?string The initials, or null for a name without a middle name
     */
    private static function initials(mixed $name): ?string
    {
        $middle = self::part($name, 'middle_name.text');

        if ($middle === '') {
            return null;
        }

        \preg_match_all('/(?<![^\s\-])[^\s\-]/u', self::part($name, 'first_name.text').' '.$middle, $letters);

        return \implode('', $letters[0]);
    }

    /**
     * The display pattern that prints a name as WordPress does, its nickname before the last name.
     *
     * Of two patterns that print the same name the site offers only the one that shortens more, so a
     * part that is already an initial is named as one.
     *
     * @param  mixed  $name  The `person_name` value
     * @return string The pattern
     */
    private static function pattern(mixed $name): string
    {
        $middle = self::part($name, 'middle_name.text');

        if ($middle === '') {
            return 'full_first_only_nickname';
        }

        $first = PersonInitials::only(self::part($name, 'first_name.text')) ? 'first_initial' : 'full_first';

        return $first.(PersonInitials::only($middle) ? '_middle_initial' : '_full_middle').'_nickname';
    }

    /**
     * One part of a name as text.
     *
     * @param  mixed  $name  The `person_name` value
     * @param  string  $key  The part's key
     * @return string The text, empty when the name has none
     */
    private static function part(mixed $name, string $key): string
    {
        $text = data_get($name, $key);

        return \is_string($text) ? $text : '';
    }
}
