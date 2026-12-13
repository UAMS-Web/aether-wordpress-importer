<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Expertise\ExpertiseFieldMapper;

/**
 * Pins how an area of expertise's postmeta maps onto the `clinical_expertise` blueprint (wordpress-importer#6).
 *
 * Base class: bare `TestCase` (`tests/Unit`). The mapper is pure logic.
 *
 * @command  php vendor/bin/pest tests/Unit/Expertise/ExpertiseFieldMapperTest.php
 */

/**
 * A mapper whose row ids count up from `row-1`.
 *
 * @return ExpertiseFieldMapper The mapper
 */
function expertiseMapper(): ExpertiseFieldMapper
{
    $next = 0;

    return new ExpertiseFieldMapper(static function () use (&$next): string {
        $next++;

        return "row-{$next}";
    });
}

it('maps nothing, reports nothing and notes nothing for an area with no values', function (): void {
    expect(expertiseMapper()->map([]))->toBe(['data' => [], 'unreadable' => [], 'notes' => []]);
});

it('writes the post excerpt with its tags stripped', function (): void {
    expect(expertiseMapper()->map([], '  <p>About <b>it</b>.</p> ')['data'])->toBe(['excerpt' => 'About it.']);
});

it('falls back to the cached short description when the post excerpt is blank, and notes it', function (): void {
    $mapped = expertiseMapper()->map(['expertise_selected_post_excerpt' => ' <p>Cached.</p> '], '<p> </p>');

    expect($mapped['data'])->toBe(['excerpt' => 'Cached.'])
        ->and($mapped['notes'])->toBe(['excerpt: the post excerpt is blank, so expertise_selected_post_excerpt is used']);
});

it('prefers the post excerpt to the cached short description', function (): void {
    $mapped = expertiseMapper()->map(['expertise_selected_post_excerpt' => 'Cached.'], 'Written.');

    expect($mapped['data'])->toBe(['excerpt' => 'Written.'])->and($mapped['notes'])->toBe([]);
});

it('notes an excerpt longer than the field allows and imports it whole', function (): void {
    $mapped = expertiseMapper()->map([], str_repeat('a', 161));

    expect($mapped['data']['excerpt'])->toBe(str_repeat('a', 161))
        ->and($mapped['notes'])->toBe(['excerpt: longer than 160 characters (161)']);
});

it('does not note an excerpt exactly at the limit', function (): void {
    expect(expertiseMapper()->map([], str_repeat('a', 160))['notes'])->toBe([]);
});

it('writes one alternate name row per non-empty row text', function (): void {
    $mapped = expertiseMapper()->map([
        'expertise_alternate_names' => '3',
        'expertise_alternate_names_0_text' => ' Heart care ',
        'expertise_alternate_names_1_text' => ' ',
        'expertise_alternate_names_2_text' => 'Cardiology',
    ]);

    expect($mapped['data'])->toBe(['alternate_name' => [
        ['id' => 'row-1', 'type' => 'new_set', 'enabled' => true, 'text' => 'Heart care'],
        ['id' => 'row-2', 'type' => 'new_set', 'enabled' => true, 'text' => 'Cardiology'],
    ]]);
});

it('reads no alternate name rows from a count that is not a positive number', function (string $count): void {
    expect(expertiseMapper()->map([
        'expertise_alternate_names' => $count,
        'expertise_alternate_names_0_text' => 'Heart care',
    ])['data'])->toBe([]);
})->with(['not digits' => ['two'], 'zero' => ['0'], 'negative' => ['-1']]);

it('writes the video URL and the podcast topic as written', function (): void {
    expect(expertiseMapper()->map([
        'expertise_youtube_link' => ' https://youtu.be/abc ',
        'expertise_podcast_name' => 'Heart Health',
    ])['data'])->toBe([
        'video_url' => 'https://youtu.be/abc',
        'podcast_topic_name_uams_health_talk' => 'Heart Health',
    ]);
});

it("keeps each section's feature-page overrides apart, renaming short_desc to excerpt", function (string $from, string $to): void {
    expect(expertiseMapper()->map([
        "{$from}_fpage_intro" => 'Intro.',
        "{$from}_fpage_short_desc" => 'Short.',
        "{$from}_fpage_short_desc_query" => '1',
    ])['data'])->toBe([
        "{$to}_fpage_intro" => 'Intro.',
        "{$to}_fpage_excerpt" => 'Short.',
        "{$to}_fpage_excerpt_query" => true,
    ]);
})->with(fn (): array => array_map(null, array_keys(ExpertiseFieldMapper::SECTIONS), array_values(ExpertiseFieldMapper::SECTIONS)));

it('writes a switch of 0 as false', function (): void {
    expect(expertiseMapper()->map(['expertise_locations_fpage_short_desc_query' => '0'])['data'])
        ->toBe(['clinical_locations_fpage_excerpt_query' => false]);
});

it('leaves out and reports a switch that is not 0 or 1', function (): void {
    $mapped = expertiseMapper()->map(['expertise_locations_fpage_short_desc_query' => 'yes']);

    expect($mapped['data'])->toBe([])
        ->and($mapped['unreadable'])->toBe(["expertise_locations_fpage_short_desc_query: 'yes' is not 0 or 1"]);
});

it('writes each intro outside the sections', function (string $from, string $to): void {
    expect(expertiseMapper()->map([$from => 'Intro.'])['data'])->toBe([$to => 'Intro.']);
})->with(fn (): array => array_map(null, array_keys(ExpertiseFieldMapper::INTROS), array_values(ExpertiseFieldMapper::INTROS)));

it('notes an intro longer than the field allows, and not one at the limit', function (): void {
    expect(expertiseMapper()->map(['expertise_conditions_fpage_intro' => str_repeat('a', 118)])['notes'])
        ->toBe(['clinical_conditions_fpage_intro: longer than 117 characters (118)'])
        ->and(expertiseMapper()->map(['expertise_conditions_fpage_intro' => str_repeat('a', 117)])['notes'])->toBe([]);
});

it('notes a feature-page short description longer than the field allows', function (): void {
    expect(expertiseMapper()->map(['expertise_providers_fpage_short_desc' => str_repeat('a', 161)])['notes'])
        ->toBe(['clinical_providers_fpage_excerpt: longer than 160 characters (161)']);
});

it("reports a section's feature-page image, and not an empty one", function (): void {
    expect(expertiseMapper()->map(['expertise_providers_fpage_featured_image' => '55'])['unreadable'])
        ->toBe(["expertise_providers_fpage_featured_image: no importer for the section's feature-page image yet"])
        ->and(expertiseMapper()->map(['expertise_providers_fpage_featured_image' => '0'])['unreadable'])->toBe([]);
});

it('reports each value not written yet when present', function (string $key, string $holds): void {
    expect(expertiseMapper()->map([$key => 'a:1:{i:0;s:2:"12";}'])['unreadable'])
        ->toBe(["{$key}: no importer for {$holds} yet"]);
})->with(fn (): array => array_map(null, array_keys(ExpertiseFieldMapper::NOT_YET), array_values(ExpertiseFieldMapper::NOT_YET)));

it('does not report a value not written yet when it is empty or 0', function (string $value): void {
    expect(expertiseMapper()->map(['expertise_cta' => $value, '_thumbnail_id' => $value])['unreadable'])->toBe([]);
})->with(['empty' => [' '], 'zero' => ['0']]);

it('reads none of the fields the recorded map drops', function (): void {
    expect(expertiseMapper()->map([
        'expertise_type' => '1',
        'expertise_brandorg' => 'a:1:{i:0;s:1:"3";}',
        'expertise_medical_terms' => 'a:1:{i:0;s:1:"9";}',
    ]))->toBe(['data' => [], 'unreadable' => [], 'notes' => []]);
});
