<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations;

/**
 * Maps a WordPress location's interpreter languages to BCP 47 codes (wordpress-importer#7).
 *
 * WordPress keeps them as `language` terms, through the ACF field `location_interpreter_languages`;
 * Statamic keeps `interpreter_language`, a select of BCP 47 codes, behind the `interpreter_query`
 * switch. The table covers every `language` term on uamshealth.com, read 2026-12-09, by slug; a
 * term it does not cover is reported, not guessed. Lulamogi has no BCP 47 subtag, so it is left out
 * of the table and reported. WordPress has no switch of its own, so `interpreter_query` is turned
 * on when at least one language maps, because `interpreter_language` is required once it is on.
 * No published location carried a language on 2026-12-09.
 */
final class LocationLanguageMapper
{
    /**
     * The BCP 47 code for each WordPress `language` term, by slug.
     *
     * @var array<string, string>
     */
    public const array CODES = [
        'afrikaans' => 'af',
        'american-sign-language' => 'ase',
        'arabic' => 'ar',
        'azerbaijani' => 'az',
        'bengali' => 'bn',
        'bulgarian' => 'bg',
        'cantonese' => 'yue',
        'chinese' => 'zh',
        'dutch' => 'nl',
        'english' => 'en',
        'filipino' => 'fil',
        'french' => 'fr',
        'german' => 'de',
        'greek' => 'el',
        'gujarati' => 'gu',
        'hebrew' => 'he',
        'hindi' => 'hi',
        'italian' => 'it',
        'japanese' => 'ja',
        'kannada' => 'kn',
        'kiswahili' => 'sw',
        'korean' => 'ko',
        'luganda' => 'lg',
        'lunyankole' => 'nyn',
        'lusoga' => 'xog',
        'maithili' => 'mai',
        'malay' => 'ms',
        'malayalam' => 'ml',
        'mandarin' => 'cmn',
        'marathi' => 'mr',
        'nepali' => 'ne',
        'persian' => 'fa',
        'polish' => 'pl',
        'portuguese' => 'pt',
        'punjabi' => 'pa',
        'pushto' => 'ps',
        'rajasthani' => 'raj',
        'russian' => 'ru',
        'serbian' => 'sr',
        'spanish' => 'es',
        'swedish' => 'sv',
        'tagalog' => 'tl',
        'tamil' => 'ta',
        'telugu' => 'te',
        'thai' => 'th',
        'turkish' => 'tr',
        'ukrainian' => 'uk',
        'urdu' => 'ur',
        'vietnamese' => 'vi',
        'yoruba' => 'yo',
    ];

    /**
     * Map a location's language terms.
     *
     * @param  list<array{slug: string, name: string}>  $terms  The location's `language` terms, in order
     * @return array{data: array<string, bool|list<string>>, unreadable: list<string>} The fields, and a description of each term left out
     */
    public function map(
        array $terms
    ): array {
        $codes = [];
        $unreadable = [];

        foreach ($terms as $term) {
            $code = self::CODES[$term['slug']] ?? null;

            if ($code === null) {
                $unreadable[] = "language '{$term['slug']}' ({$term['name']}) has no BCP 47 code";

                continue;
            }

            // The codes are letters only, so a loose comparison finds the same ones
            // @pest-mutate-ignore: TrueToFalse
            if (! \in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        $data = $codes === [] ? [] : ['interpreter_query' => true, 'interpreter_language' => $codes];

        return ['data' => $data, 'unreadable' => $unreadable];
    }
}
