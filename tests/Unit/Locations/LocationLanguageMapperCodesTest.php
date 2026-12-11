<?php

declare(strict_types=1);

/**
 * Tests that the location language mapper maps every language term the
 * corpus carries to its BCP 47 code, and reports in order (#710).
 *
 * @command  php vendor/bin/pest tests/Unit/Locations/LocationLanguageMapperCodesTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationLanguageMapper;

it('maps each language term to its own code', function (): void {
    expect(new LocationLanguageMapper()->map([
        ['slug' => 'afrikaans', 'name' => 'afrikaans'],
        ['slug' => 'american-sign-language', 'name' => 'american-sign-language'],
        ['slug' => 'arabic', 'name' => 'arabic'],
        ['slug' => 'azerbaijani', 'name' => 'azerbaijani'],
        ['slug' => 'bengali', 'name' => 'bengali'],
        ['slug' => 'bulgarian', 'name' => 'bulgarian'],
        ['slug' => 'cantonese', 'name' => 'cantonese'],
        ['slug' => 'chinese', 'name' => 'chinese'],
        ['slug' => 'dutch', 'name' => 'dutch'],
        ['slug' => 'english', 'name' => 'english'],
        ['slug' => 'filipino', 'name' => 'filipino'],
        ['slug' => 'french', 'name' => 'french'],
        ['slug' => 'german', 'name' => 'german'],
        ['slug' => 'greek', 'name' => 'greek'],
        ['slug' => 'gujarati', 'name' => 'gujarati'],
        ['slug' => 'hebrew', 'name' => 'hebrew'],
        ['slug' => 'hindi', 'name' => 'hindi'],
        ['slug' => 'italian', 'name' => 'italian'],
        ['slug' => 'japanese', 'name' => 'japanese'],
        ['slug' => 'kannada', 'name' => 'kannada'],
        ['slug' => 'kiswahili', 'name' => 'kiswahili'],
        ['slug' => 'korean', 'name' => 'korean'],
        ['slug' => 'luganda', 'name' => 'luganda'],
        ['slug' => 'lunyankole', 'name' => 'lunyankole'],
        ['slug' => 'lusoga', 'name' => 'lusoga'],
        ['slug' => 'maithili', 'name' => 'maithili'],
        ['slug' => 'malay', 'name' => 'malay'],
        ['slug' => 'malayalam', 'name' => 'malayalam'],
        ['slug' => 'mandarin', 'name' => 'mandarin'],
        ['slug' => 'marathi', 'name' => 'marathi'],
        ['slug' => 'nepali', 'name' => 'nepali'],
        ['slug' => 'persian', 'name' => 'persian'],
        ['slug' => 'polish', 'name' => 'polish'],
        ['slug' => 'portuguese', 'name' => 'portuguese'],
        ['slug' => 'punjabi', 'name' => 'punjabi'],
        ['slug' => 'pushto', 'name' => 'pushto'],
        ['slug' => 'rajasthani', 'name' => 'rajasthani'],
        ['slug' => 'russian', 'name' => 'russian'],
        ['slug' => 'serbian', 'name' => 'serbian'],
        ['slug' => 'spanish', 'name' => 'spanish'],
        ['slug' => 'swedish', 'name' => 'swedish'],
        ['slug' => 'tagalog', 'name' => 'tagalog'],
        ['slug' => 'tamil', 'name' => 'tamil'],
        ['slug' => 'telugu', 'name' => 'telugu'],
        ['slug' => 'thai', 'name' => 'thai'],
        ['slug' => 'turkish', 'name' => 'turkish'],
        ['slug' => 'ukrainian', 'name' => 'ukrainian'],
        ['slug' => 'urdu', 'name' => 'urdu'],
        ['slug' => 'vietnamese', 'name' => 'vietnamese'],
        ['slug' => 'yoruba', 'name' => 'yoruba'],
    ]))->toBe([
        'data' => ['interpreter_query' => true, 'interpreter_language' => ['af', 'ase', 'ar', 'az', 'bn', 'bg', 'yue', 'zh', 'nl', 'en', 'fil', 'fr', 'de', 'el', 'gu', 'he', 'hi', 'it', 'ja', 'kn', 'sw', 'ko', 'lg', 'nyn', 'xog', 'mai', 'ms', 'ml', 'cmn', 'mr', 'ne', 'fa', 'pl', 'pt', 'pa', 'ps', 'raj', 'ru', 'sr', 'es', 'sv', 'tl', 'ta', 'te', 'th', 'tr', 'uk', 'ur', 'vi', 'yo']],
        'unreadable' => [],
    ]);
});

it('carries on past a term with no code', function (): void {
    expect(new LocationLanguageMapper()->map([['slug' => 'klingon', 'name' => 'Klingon'], ['slug' => 'spanish', 'name' => 'Spanish']]))->toBe([
        'data' => ['interpreter_query' => true, 'interpreter_language' => ['es']],
        'unreadable' => ["language 'klingon' (Klingon) has no BCP 47 code"],
    ]);
});
