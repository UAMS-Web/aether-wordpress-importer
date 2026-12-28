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
    expect(expertiseMapper()->map([]))->toBe(['data' => [], 'images' => [], 'ctas' => [], 'unreadable' => [], 'notes' => []]);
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

it("returns the featured image and each section's feature-page image as attachment ids", function (): void {
    $meta = ['_thumbnail_id' => ' 50 '];

    foreach (array_keys(ExpertiseFieldMapper::SECTIONS) as $index => $from) {
        $meta["{$from}_fpage_featured_image"] = (string) (51 + $index);
    }

    $mapped = expertiseMapper()->map($meta);

    expect($mapped['images'])->toBe([
        'featured_image_16_9' => '50',
        'clinical_providers_fpage_featured_image' => '51',
        'clinical_locations_fpage_featured_image' => '52',
        'clinical_expertise_descendant_fpage_featured_image' => '53',
        'clinical_expertise_related_fpage_featured_image' => '54',
        'clinical_resources_fpage_featured_image' => '55',
    ])->and($mapped['unreadable'])->toBe([])->and($mapped['data'])->toBe([]);
});

it('returns no image for an empty or 0 attachment id', function (string $value): void {
    expect(expertiseMapper()->map(['_thumbnail_id' => $value, 'expertise_locations_fpage_featured_image' => $value])['images'])->toBe([]);
})->with(['empty' => [' '], 'zero' => ['0']]);

it('leaves out and reports an image whose attachment id is not digits', function (): void {
    $mapped = expertiseMapper()->map(['_thumbnail_id' => 'abc', 'expertise_locations_fpage_featured_image' => '-4']);

    expect($mapped['images'])->toBe([])
        ->and($mapped['unreadable'])->toBe([
            "_thumbnail_id: 'abc' is not an attachment id",
            "expertise_locations_fpage_featured_image: '-4' is not an attachment id",
        ]);
});

it('reports each value not written yet when present', function (string $key, string $holds): void {
    expect(expertiseMapper()->map([$key => 'a:1:{i:0;s:2:"12";}'])['unreadable'])
        ->toBe(["{$key}: no importer for {$holds} yet"]);
})->with(fn (): array => array_map(null, array_keys(ExpertiseFieldMapper::NOT_YET), array_values(ExpertiseFieldMapper::NOT_YET)));

it('does not report a value not written yet, or the medical codes, when it is empty or 0', function (string $value): void {
    expect(expertiseMapper()->map(['hide_from_sub_menu' => $value, 'schema_medicalcode' => $value, 'physician_expertise' => $value])['unreadable'])->toBe([]);
})->with(['empty' => [' '], 'zero' => ['0']]);

it('reports medical codes as not imported, writing no field for them', function (): void {
    $mapped = expertiseMapper()->map(['schema_medicalcode' => '1', 'schema_medicalcode_0_codevalue' => 'G40']);

    expect($mapped['unreadable'])->toBe(['schema_medicalcode: the medical codes are not imported, as no area of expertise is expected to carry one'])
        ->and($mapped['data'])->toBe([]);
});

it('writes each non-empty same-as URL as a same_as row, as written', function (): void {
    $mapped = expertiseMapper()->map([
        'schema_sameas' => '3',
        'schema_sameas_0_schema_sameas_url' => ' https://example.org/neurology ',
        'schema_sameas_1_schema_sameas_url' => ' ',
        'schema_sameas_2_schema_sameas_url' => 'https://www.wikidata.org/wiki/Q83042',
        'schema_sameas_3_schema_sameas_url' => 'https://example.org/past-the-count',
    ]);

    expect($mapped['data'])->toBe(['same_as' => [
        ['id' => 'row-1', 'type' => 'new_set', 'enabled' => true, 'url' => 'https://example.org/neurology'],
        ['id' => 'row-2', 'type' => 'new_set', 'enabled' => true, 'url' => 'https://www.wikidata.org/wiki/Q83042'],
    ]])->and($mapped['unreadable'])->toBe([]);
});

it('writes no same_as field when every row is blank', function (): void {
    expect(expertiseMapper()->map(['schema_sameas' => '1', 'schema_sameas_0_schema_sameas_url' => ''])['data'])->toBe([]);
});

it('reads none of the fields the recorded map drops', function (): void {
    expect(expertiseMapper()->map([
        'expertise_type' => '1',
        'expertise_brandorg' => 'a:1:{i:0;s:1:"3";}',
        'expertise_medical_terms' => 'a:1:{i:0;s:1:"9";}',
    ]))->toBe(['data' => [], 'images' => [], 'ctas' => [], 'unreadable' => [], 'notes' => []]);
});

it("returns each CTA bar row's non-empty values, and no row with none", function (): void {
    $link = serialize(['title' => 'Book', 'url' => 'https://uamshealth.com/book', 'target' => '']);

    $mapped = expertiseMapper()->map([
        'expertise_cta' => '3',
        'expertise_cta_0_cta_bar_heading' => 'Make an appointment',
        'expertise_cta_0_cta_bar_body' => '<p>Call us.</p>',
        'expertise_cta_0_cta_bar_action_type' => 'url',
        'expertise_cta_0_cta_bar_button_text' => 'Book',
        'expertise_cta_0_cta_bar_button_url' => $link,
        'expertise_cta_0_cta_bar_button_description' => 'Book online',
        'expertise_cta_1_cta_bar_heading' => ' ',
        'expertise_cta_2_cta_bar_action_type' => 'phone',
        'expertise_cta_2_cta_bar_phone_prepend' => 'Call',
        'expertise_cta_2_cta_bar_phone' => '501-686-8000',
    ]);

    expect($mapped['ctas'])->toBe([
        [
            'cta_bar_heading' => 'Make an appointment',
            'cta_bar_body' => '<p>Call us.</p>',
            'cta_bar_action_type' => 'url',
            'cta_bar_button_text' => 'Book',
            'cta_bar_button_url' => $link,
            'cta_bar_button_description' => 'Book online',
        ],
        [
            'cta_bar_action_type' => 'phone',
            'cta_bar_phone_prepend' => 'Call',
            'cta_bar_phone' => '501-686-8000',
        ],
    ])->and($mapped['unreadable'])->toBe([])->and($mapped['data'])->toBe([]);
});

it('leaves out and reports a CTA button link that is not a readable ACF link', function (string $value): void {
    $mapped = expertiseMapper()->map([
        'expertise_cta' => '1',
        'expertise_cta_0_cta_bar_heading' => 'Heading',
        'expertise_cta_0_cta_bar_button_url' => $value,
    ]);

    expect($mapped['ctas'])->toBe([['cta_bar_heading' => 'Heading']])
        ->and($mapped['unreadable'])->toBe(['expertise_cta row 0: cta_bar_button_url is not a readable link']);
})->with([
    'a bare URL' => ['https://uamshealth.com/book'],
    'a link with no URL' => [serialize(['title' => 'Book', 'url' => ' '])],
    'a link whose URL is not text' => [serialize(['url' => 5])],
    'a serialized object' => ['O:8:"stdClass":1:{s:3:"url";s:5:"https";}'],
]);

it("leaves the region postmeta to the post's region terms, reporting nothing for it", function (): void {
    expect(expertiseMapper()->map(['expertise_region' => 'a:1:{i:0;s:1:"7";}']))
        ->toBe(['data' => [], 'images' => [], 'ctas' => [], 'unreadable' => [], 'notes' => []]);
});

it('composes the medical specialties and medicine systems as member lists', function (): void {
    $mapped = expertiseMapper()->map([
        'schema_medicalspecialty_multiple' => serialize(['Cardiovascular', '0', 'Oncologic', 'Cardiovascular']),
        'schema_medicinesystem' => 'WesternConventional',
    ]);

    expect($mapped['data'])->toBe(['schema_medical_specialty' => ['Cardiovascular', 'Oncologic'], 'schema_medicine_system' => ['WesternConventional']])
        ->and($mapped['unreadable'])->toBe([]);
});

it('writes null for an explicit None, nothing for an empty list, and reports a name that is not a member', function (): void {
    $mapped = expertiseMapper()->map([
        'schema_medicalspecialty_multiple' => serialize(['0']),
        'schema_medicinesystem' => serialize(['western conventional']),
    ]);

    expect($mapped['data'])->toBe(['schema_medical_specialty' => null])
        ->and($mapped['unreadable'])->toBe(["schema_medicinesystem: 'western conventional' is not a schema.org member name"]);
});

it('reads each section, intro and value not written yet from the keys the field map names', function (): void {
    expect(ExpertiseFieldMapper::SECTIONS)->toBe([
        'expertise_providers' => 'clinical_providers',
        'expertise_locations' => 'clinical_locations',
        'expertise_descendant' => 'clinical_expertise_descendant',
        'expertise_associated' => 'clinical_expertise_related',
        'expertise_clinical_resources' => 'clinical_resources',
    ])->and(ExpertiseFieldMapper::INTROS)->toBe([
        'expertise_condition_treatment_fpage_intro' => 'clinical_conditions_services_fpage_intro',
        'expertise_conditions_fpage_intro' => 'clinical_conditions_fpage_intro',
        'expertise_treatments_fpage_intro' => 'clinical_services_fpage_intro',
    ])->and(ExpertiseFieldMapper::NOT_YET)->toBe([
        'hide_sub_areas_of_expertise' => 'the hide sub-areas option, which the field map does not place',
        'hide_from_sub_menu' => 'the hide from sub-menu option, which the field map does not place',
    ]);
});

it('gives each alternate name row a random 8-character id by default', function (): void {
    $rows = new ExpertiseFieldMapper()->map([
        'expertise_alternate_names' => '2',
        'expertise_alternate_names_0_text' => 'Heart care',
        'expertise_alternate_names_1_text' => 'Cardiology',
    ])['data']['alternate_name'] ?? [];

    $ids = array_map(static fn (mixed $id): string => is_string($id) ? $id : '', is_array($rows) ? array_column($rows, 'id') : []);

    expect(array_map(strlen(...), $ids))->toBe([8, 8])
        ->and(array_unique($ids))->toHaveCount(2);
});

it('writes no alternate name row for a row the count names but the export does not carry', function (): void {
    expect(expertiseMapper()->map([
        'expertise_alternate_names' => '2',
        'expertise_alternate_names_0_text' => 'Heart care',
    ])['data'])->toBe(['alternate_name' => [
        ['id' => 'row-1', 'type' => 'new_set', 'enabled' => true, 'text' => 'Heart care'],
    ]]);
});

it('reads exactly the rows the count names, from row 0', function (string $count): void {
    expect(expertiseMapper()->map([
        'expertise_alternate_names' => $count,
        'expertise_alternate_names_-1_text' => 'Before',
        'expertise_alternate_names_0_text' => 'First',
        'expertise_alternate_names_1_text' => 'Past the count',
    ])['data'])->toBe(['alternate_name' => [
        ['id' => 'row-1', 'type' => 'new_set', 'enabled' => true, 'text' => 'First'],
    ]]);
})->with(['one' => ['1']]);

it('reads no rows from a count that is a number but not digits', function (string $count): void {
    expect(expertiseMapper()->map([
        'expertise_alternate_names' => $count,
        'expertise_alternate_names_0_text' => 'Heart care',
    ])['data'])->toBe([]);
})->with(['a decimal' => ['1.5'], 'a padded number' => [' 1']]);

it('trims each text value before writing it', function (): void {
    expect(expertiseMapper()->map([
        'expertise_podcast_name' => ' Heart Health ',
        'expertise_providers_fpage_intro' => ' Intro. ',
        'expertise_providers_fpage_short_desc' => ' Short. ',
        'expertise_providers_fpage_short_desc_query' => ' 1 ',
        'expertise_conditions_fpage_intro' => ' Conditions. ',
    ])['data'])->toBe([
        'podcast_topic_name_uams_health_talk' => 'Heart Health',
        'clinical_providers_fpage_intro' => 'Intro.',
        'clinical_providers_fpage_excerpt' => 'Short.',
        'clinical_providers_fpage_excerpt_query' => true,
        'clinical_conditions_fpage_intro' => 'Conditions.',
    ]);
});

it('reads a CTA button link with whitespace around it', function (): void {
    $link = ' '.serialize(['title' => 'Book', 'url' => 'https://uamshealth.com/book']).' ';

    $mapped = expertiseMapper()->map([
        'expertise_cta' => '1',
        'expertise_cta_0_cta_bar_button_url' => $link,
    ]);

    expect($mapped['ctas'])->toBe([['cta_bar_button_url' => $link]])
        ->and($mapped['unreadable'])->toBe([]);
});

it('never makes an object while reading a CTA button link', function (): void {
    ExpertiseLinkProbe::$woken = false;
    $link = serialize(['url' => 'https://uamshealth.com/book', 'probe' => new ExpertiseLinkProbe]);

    $mapped = expertiseMapper()->map([
        'expertise_cta' => '1',
        'expertise_cta_0_cta_bar_button_url' => $link,
    ]);

    expect(ExpertiseLinkProbe::woken())->toBeFalse()
        ->and($mapped['ctas'])->toBe([['cta_bar_button_url' => $link]]);
});

/**
 * Records whether unserializing made one of it, which a stored link must never do.
 */
final class ExpertiseLinkProbe
{
    /**
     * Whether an instance has been unserialized.
     */
    public static bool $woken = false;

    /**
     * Record the unserializing.
     */
    public function __wakeup(): void
    {
        self::$woken = true;
    }

    /**
     * Whether an instance has been unserialized.
     *
     * @return bool True once one has
     */
    public static function woken(): bool
    {
        return self::$woken;
    }
}

it('writes no same_as row for a row whose URL key is missing', function (): void {
    expect(expertiseMapper()->map([
        'schema_sameas' => '2',
        'schema_sameas_0_schema_sameas_url' => 'https://example.org/neurology',
    ])['data'])->toBe(['same_as' => [
        ['id' => 'row-1', 'type' => 'new_set', 'enabled' => true, 'url' => 'https://example.org/neurology'],
    ]]);
});

it('lists every field it writes for an area that fills them all, so the creator can write the empty ones (#1187)', function (): void {
    $meta = [
        '_thumbnail_id' => '9001',
        'expertise_selected_post_excerpt' => 'A description.',
        'expertise_alternate_names' => '1',
        'expertise_alternate_names_0_text' => 'Another name',
        'schema_sameas' => '1',
        'schema_sameas_0_schema_sameas_url' => 'https://example.test/same',
        'expertise_youtube_link' => 'https://www.youtube.com/watch?v=abcdefghijk',
        'expertise_podcast_name' => 'A topic',
        'schema_medicalspecialty_multiple' => serialize(['Cardiovascular']),
        'schema_medicinesystem' => 'WesternConventional',
    ];

    foreach (ExpertiseFieldMapper::SECTIONS as $from => $to) {
        $meta["{$from}_fpage_intro"] = 'Intro';
        $meta["{$from}_fpage_short_desc"] = 'Short';
        $meta["{$from}_fpage_short_desc_query"] = '1';
        $meta["{$from}_fpage_featured_image"] = '9002';
    }

    foreach (\array_keys(ExpertiseFieldMapper::INTROS) as $key) {
        $meta[$key] = 'Intro';
    }

    $mapped = (new ExpertiseFieldMapper)->map($meta);

    // Every data key and image field, and nothing else, is in the list
    $written = [...\array_keys($mapped['data']), ...\array_keys($mapped['images'])];
    $fields = ExpertiseFieldMapper::fields();

    \sort($written);
    \sort($fields);

    expect($written)->toBe($fields)
        ->and($mapped['unreadable'])->toBe([]);
});

it('names every field it can write as a list, so the creator writes each one empty when the area has none (#1187)', function (): void {
    // toBe compares keys too, so a string key spread from a constant fails it
    expect(ExpertiseFieldMapper::fields())->toBe([
        'featured_image_16_9', 'excerpt', 'alternate_name', 'same_as', 'video_url', 'podcast_topic_name_uams_health_talk',
        'clinical_providers_fpage_intro', 'clinical_providers_fpage_excerpt', 'clinical_providers_fpage_excerpt_query', 'clinical_providers_fpage_featured_image',
        'clinical_locations_fpage_intro', 'clinical_locations_fpage_excerpt', 'clinical_locations_fpage_excerpt_query', 'clinical_locations_fpage_featured_image',
        'clinical_expertise_descendant_fpage_intro', 'clinical_expertise_descendant_fpage_excerpt', 'clinical_expertise_descendant_fpage_excerpt_query', 'clinical_expertise_descendant_fpage_featured_image',
        'clinical_expertise_related_fpage_intro', 'clinical_expertise_related_fpage_excerpt', 'clinical_expertise_related_fpage_excerpt_query', 'clinical_expertise_related_fpage_featured_image',
        'clinical_resources_fpage_intro', 'clinical_resources_fpage_excerpt', 'clinical_resources_fpage_excerpt_query', 'clinical_resources_fpage_featured_image',
        'clinical_conditions_services_fpage_intro', 'clinical_conditions_fpage_intro', 'clinical_services_fpage_intro',
        'schema_medical_specialty', 'schema_medicine_system',
    ]);
});
