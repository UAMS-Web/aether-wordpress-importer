<?php

declare(strict_types=1);

/**
 * Tests that the video, podcast, clinical trials, MedlinePlus and CTA bar values of a
 * Find-a-Doc condition or treatment import into the entry fields of the same things
 * (#1427), where the site's blueprint has them.
 *
 * @command  php vendor/bin/pest tests/Integration/PageSectionImporterTest.php
 */

use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\NullOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\CtaBarRows;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\PageSectionImporter;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\FakeAssetImporter;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

covers(CtaBarRows::class, PageSectionImporter::class);

afterEach(function (): void {
    BlueprintFacade::find('collections.clinical_conditions.clinical_condition')?->delete();
});

/**
 * Give the site a condition blueprint with some fields.
 *
 * @param  list<string>  $fields  The fields' handles
 */
function pageSectionSite(array $fields): void
{
    $collection = CollectionFacade::make('clinical_conditions');
    $collection->save();

    $blueprint = BlueprintFacade::make('clinical_condition');
    $blueprint->setNamespace('collections.clinical_conditions');
    $blueprint->setContents(['fields' => array_map(
        static fn (string $handle): array => ['handle' => $handle, 'field' => ['type' => 'text']],
        ['title', ...$fields]
    )]);
    $blueprint->save();
}

/**
 * Import the values of one condition.
 *
 * @param  array<array-key, mixed>  $meta  Its postmeta, each value a string
 * @param  string  $prefix  The prefix of its keys
 * @return array{data: array<string, mixed>, unreadable: list<string>, notes: list<string>} What the importer returns
 */
function pageSectionImport(array $meta, string $prefix = 'condition'): array
{
    $strings = [];

    foreach ($meta as $key => $value) {
        expect($value)->toBeString();
        $strings[(string) $key] = \is_string($value) ? $value : '';
    }

    return new PageSectionImporter()->import($strings, $prefix, 'clinical_conditions', 'clinical_condition', 'default', new FakeAssetImporter(imported: 'health/pic.png', baseBlogUrl: 'https://example.test'), new NullOutput);
}

it('imports each value into its field', function (string $prefix): void {
    pageSectionSite(PageSectionImporter::FIELDS);

    $imported = pageSectionImport([
        "{$prefix}_youtube_link" => ' https://www.youtube.com/watch?v=abcdefghijk ',
        "{$prefix}_podcast_name" => ' Example topic ',
        "{$prefix}_clinical_trials" => ' 1 ',
        'medline_code_type' => ' icd ',
        'medline_code_id' => ' A00.0 ',
        "{$prefix}_cta" => '2',
        "{$prefix}_cta_0_cta_bar_heading" => 'Make an appointment',
        "{$prefix}_cta_0_cta_bar_action_type" => 'phone',
        "{$prefix}_cta_0_cta_bar_phone" => '501-555-0100',
        "{$prefix}_cta_1_cta_bar_heading" => 'Refer a patient',
        "{$prefix}_cta_1_cta_bar_action_type" => 'none',
    ], $prefix);

    expect($imported['unreadable'])->toBe([])
        ->and($imported['notes'])->toBe([])
        ->and(array_keys($imported['data']))->toBe(PageSectionImporter::FIELDS)
        ->and($imported['data'])->toMatchArray([
            'video_url' => 'https://www.youtube.com/watch?v=abcdefghijk',
            'podcast_topic_name_uams_health_talk' => 'Example topic',
            'clinical_trials' => true,
            'medline_code_type' => 'icd',
            'medline_code_id' => 'A00.0',
        ])
        ->and($imported['data']['cta'])->toHaveCount(2)
        ->and(data_get($imported['data'], 'cta.*.type'))->toBe(['new_set', 'new_set'])
        ->and(json_encode($imported['data']['cta']))->toContain('Make an appointment')->toContain('0100')->toContain('Refer a patient');
})->with(['condition', 'treatment_procedure']);

it('writes each field empty without a value', function (array $meta): void {
    pageSectionSite(PageSectionImporter::FIELDS);

    expect(pageSectionImport($meta))->toBe([
        'data' => array_fill_keys(PageSectionImporter::FIELDS, null),
        'unreadable' => [],
        'notes' => [],
    ]);
})->with([
    'nothing stored' => [[]],
    'blank values' => [['condition_youtube_link' => ' ', 'condition_podcast_name' => ' ', 'condition_clinical_trials' => '', 'medline_code_type' => '', 'medline_code_id' => '', 'condition_cta' => '']],
    'switched off' => [['condition_clinical_trials' => '0', 'medline_code_type' => 'none', 'medline_code_id' => 'A00.0', 'condition_cta' => '0']],
    'a code type without a code' => [['medline_code_type' => 'icd', 'medline_code_id' => ' ']],
    'a code without a type' => [['medline_code_id' => 'A00.0']],
    'bars without values' => [['condition_cta' => '1', 'condition_cta_0_cta_bar_heading' => ' ']],
    'a bar past the count' => [['condition_cta' => '0', 'condition_cta_0_cta_bar_heading' => 'Left over']],
    'a count that is not digits' => [['condition_cta' => 'x', 'condition_cta_0_cta_bar_heading' => 'Left over']],
]);

it('reports a value it cannot read', function (array $meta, string $report): void {
    pageSectionSite(PageSectionImporter::FIELDS);

    $imported = pageSectionImport($meta);

    expect($imported['unreadable'])->toBe([$report])
        ->and(array_filter($imported['data'], static fn (mixed $value): bool => $value !== null))->toBe([]);
})->with([
    'a video that is no address' => [['condition_youtube_link' => 'abcdefghijk'], "condition_youtube_link: 'abcdefghijk' is not a URL"],
    'another switch value' => [['condition_clinical_trials' => 'yes'], "condition_clinical_trials: 'yes' is not 0 or 1"],
    'another code type' => [['medline_code_type' => 'other', 'medline_code_id' => 'A00.0'], "medline_code_type: 'other' is not one of icd, ndc, lonic"],
    'a bar with only an unreadable link' => [['condition_cta' => '1', 'condition_cta_0_cta_bar_button_url' => '12'], 'condition_cta row 0: cta_bar_button_url is not a readable link'],
]);

it('notes more bars than the field holds, and imports them', function (): void {
    pageSectionSite(PageSectionImporter::FIELDS);

    $meta = ['condition_cta' => '3'];

    foreach ([0, 1, 2] as $row) {
        $meta["condition_cta_{$row}_cta_bar_heading"] = "Bar {$row}";
    }

    $imported = pageSectionImport($meta);

    expect($imported['data']['cta'])->toHaveCount(3)
        ->and($imported['notes'])->toBe(['cta: 3 CTA bars, more than the field allows (2)']);
});

it('writes only the fields the blueprint has, and reports a value without one', function (): void {
    pageSectionSite(['video_url', 'clinical_trials']);

    expect(pageSectionImport(['condition_youtube_link' => 'https://youtu.be/abcdefghijk', 'condition_podcast_name' => 'Example topic']))->toBe([
        'data' => ['video_url' => 'https://youtu.be/abcdefghijk', 'clinical_trials' => null],
        'unreadable' => ['podcast_topic_name_uams_health_talk: the clinical_condition blueprint has no such field'],
        'notes' => [],
    ]);
});

it('writes nothing where the site has no such collection', function (): void {
    expect(pageSectionImport(['condition_podcast_name' => 'Example topic']))->toBe([
        'data' => [],
        'unreadable' => ['podcast_topic_name_uams_health_talk: the clinical_condition blueprint has no such field'],
        'notes' => [],
    ]);
});
