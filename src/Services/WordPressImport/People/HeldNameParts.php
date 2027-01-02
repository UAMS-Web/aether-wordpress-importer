<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People;

use Statamic\Entries\Entry;

/**
 * Keeps what an entry holds about a person's name that WordPress has no field for (#1424).
 *
 * The nickname, the pronunciation of each part and the display format are stored inside `person_name`,
 * which an import writes whole, so each is carried into the name the import writes. An entry from before
 * UAMS-Web/aether-people#601 holds them in three fields of their own; those are read first, as the site
 * reads them, and emptied once the name holds them.
 */
final class HeldNameParts
{
    /**
     * The field that held the nickname.
     */
    private const string NICKNAME = 'nickname';

    /**
     * The field that held the pronunciation of each part.
     */
    private const string PRONUNCIATION = 'name_pronunciation';

    /**
     * The field that held the display format.
     */
    private const string FORMAT = 'name_display_format';

    /**
     * Carry the parts an entry holds into the name the import writes over it.
     *
     * @param  array<int|string, mixed>  $data  The data the import writes, its name included
     * @param  ?Entry  $stored  The entry the import writes over, or null for a new one
     * @return array<int|string, mixed> The data
     */
    public static function keep(array $data, ?Entry $stored): array
    {
        $name = $data['person_name'] ?? null;

        // Without a name there is nothing to hold them
        if (! $stored instanceof Entry || ! \is_array($name)) {
            return $data;
        }

        $held = $stored->get('person_name');

        // Give each part its pronunciation, unless the part is gone
        foreach (['first_name', 'middle_name', 'last_name'] as $part) {
            $phonetic = data_get($stored->get(self::PRONUNCIATION), $part) ?? data_get($held, $part.'.phonetic_text');

            $text = data_get($name, $part.'.text');

            if (filled($phonetic) && filled($text)) {
                $name[$part] = ['text' => $text, 'phonetic_text' => $phonetic];
            }
        }

        // Take the nickname with its pronunciation
        $nickname = $stored->get(self::NICKNAME) ?? data_get($held, 'nickname');

        if (filled(data_get($nickname, 'text'))) {
            $name = [...$name, 'no_nickname' => false, 'nickname' => $nickname];
        }

        $format = $stored->get(self::FORMAT) ?? data_get($held, 'display_format');

        if (filled($format)) {
            $name['display_format'] = $format;
        }

        $data['person_name'] = $name;

        // Empty the fields of their own, which the site would read before the name
        foreach ([self::NICKNAME, self::PRONUNCIATION, self::FORMAT] as $field) {
            if ($stored->get($field) !== null) {
                $data[$field] = null;
            }
        }

        return $data;
    }
}
