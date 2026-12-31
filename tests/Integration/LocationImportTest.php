<?php

declare(strict_types=1);

use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File as LocalFile;
use Statamic\Entries\Collection as EntryCollection;
use Statamic\Entries\Entry;
use Statamic\Events\EntryBlueprintFound;
use Statamic\Events\EntrySaved;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Blink;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\File;
use Statamic\Facades\Site;
use Statamic\Facades\Stache;
use Statamic\Facades\Taxonomy as TaxonomyFacade;
use Statamic\Facades\Term as TermFacade;
use Statamic\Facades\YAML;
use Statamic\Fields\Blueprint;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\CollectionTree;
use Statamic\Structures\Page;
use Statamic\Structures\Pages;
use Statamic\Taxonomies\Taxonomy;
use Statamic\Taxonomies\Term;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\DeferredClinicalResourceLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\UnresolvedFindADocLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\LocationEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Structures\TreeBuilder;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentRoot;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportFailures;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\SlugsByPostId;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\SourceIndexes;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\TemporaryFileRegistry;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Imports Find-a-Doc locations into `clinical_locations` through the production creator (wordpress-importer#7).
 *
 * The export is synthetic. Each location reproduces a shape read from uamshealth.com
 * on 2026-12-09: a published parent location with weekday hours, a split shift and
 * a monthly closure note on the same day; a child placed under it through
 * `location_parent_id`; and a draft carrying values the fields do not accept.
 *
 * Base class: `StatamicTestCase` (`tests/Integration`). A real collection and
 * blueprint are reachable under Testbench, so this runs in the standalone gate.
 *
 * @command  php vendor/bin/pest tests/Integration/LocationImportTest.php
 */
beforeEach(function (): void {
    UnresolvedFindADocLinks::clear();
    ImportFailures::clear();
    config(['statamic.search.indexes' => []]);

    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
    ]);

    $collection = CollectionFacade::make('clinical_locations');
    $collection->sites(['default']);
    $collection->save();

    // `another` sorts first, so an entry saved without naming `location` lands on it
    foreach (['another', 'location'] as $handle) {
        $blueprint = BlueprintFacade::make($handle);
        $blueprint->setNamespace('collections.clinical_locations');
        $blueprint->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]);
        $blueprint->save();
    }

    // The host's region terms, whose slugs differ from WordPress's while the titles agree
    foreach (['regions', 'google_business_profile_categories'] as $handle) {
        $taxonomy = TaxonomyFacade::make($handle);

        if (! $taxonomy instanceof Taxonomy) {
            throw new RuntimeException("Could not make the {$handle} taxonomy.");
        }

        $taxonomy->sites(['default']);
        $taxonomy->save();
    }

    $term = TermFacade::make();

    if (! $term instanceof Term) {
        throw new RuntimeException('Could not make a term.');
    }

    $term->taxonomy('regions');
    $term->slug('central-arkansas');
    $term->set('title', 'Central Arkansas');
    $term->save();

    // A building the facilities import wrote, under the term's slug
    $facilities = CollectionFacade::make('points_of_interest');
    $facilities->sites(['default']);
    $facilities->save();

    $building = BlueprintFacade::make('building');
    $building->setNamespace('collections.points_of_interest');
    $building->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]);
    $building->save();

    $facility = EntryFacade::make();

    if (! $facility instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $facility->collection('points_of_interest');
    $facility->blueprint('building');
    $facility->locale('default');
    $facility->id('facility-ed2');
    $facility->slug('education-building-ii');
    $facility->data(['title' => 'Education Building II']);
    $facility->save();

    // A service line the organizations consolidation wrote
    $organizations = CollectionFacade::make('organizations');
    $organizations->sites(['default']);
    $organizations->save();

    $organization = EntryFacade::make();

    if (! $organization instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $organization->collection('organizations');
    $organization->locale('default');
    $organization->id('org-msk');
    $organization->slug('musculoskeletal-service-line');
    $organization->data(['title' => 'Musculoskeletal Service Line', 'organization_role' => 'service_line']);
    $organization->save();

    // A third-party brand, under a slug that differs from the WordPress term's
    $brand = EntryFacade::make();

    if (! $brand instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $brand->collection('organizations');
    $brand->locale('default');
    $brand->id('org-cavhs');
    $brand->slug('va_cavhs');
    $brand->data(['title' => 'Central Arkansas Veterans Healthcare System', 'provenance' => 'third_party', 'organization_role' => 'brand']);
    $brand->save();

    // Image uploads are off, so an image resolves to its attachment URL without a download
    config(['wordpress-import.upload_images' => false, 'wordpress-import.upload_files' => false]);

    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    UnresolvedFindADocLinks::clear();
    DeferredClinicalResourceLinks::clear();
    LinkProcessor::clearDeferredData();
    BaseEntryCreator::clearTaxonomyCaches();
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearXmlPath();
    ProcessingContext::clearWordPressPageLink();

    foreach (['collections.clinical_locations.another', 'collections.clinical_locations.location'] as $handle) {
        $blueprint = BlueprintFacade::find($handle);

        if ($blueprint instanceof Blueprint) {
            $blueprint->delete();
        }
    }

    TemporaryFileRegistry::sweep();
    locationRemoveTree(ContentRoot::collections().'/clinical_locations');
    locationRemoveTree(ContentRoot::collections().'/clinical_locations.yaml');
});

it('imports every location on the location blueprint, publishing only the published one', function (): void {
    locationImportRun();

    $blueprint = locationEntry('main-clinic')->blueprint();

    expect($blueprint instanceof Blueprint ? $blueprint->handle() : null)->toBe('location')
        ->and(locationEntry('main-clinic')->published())->toBeTrue()
        ->and(locationEntry('pharmacy')->published())->toBeTrue()
        ->and(locationEntry('old-annex')->published())->toBeFalse()
        ->and(locationEntry('main-clinic')->id())->toBeString()->toContain('-201-')
        ->and(locationEntry('pharmacy')->get('wordpress_parent'))->toBe(201);
});

it('converts the rich text under the id the entry is saved with, on a first and a second import (#1275)', function (): void {
    foreach (['first', 'second'] as $import) {
        $run = locationImportRun();

        expect(array_values(array_unique($run['entryIds'])))->toBe([locationEntry('main-clinic')->id()], "The {$import} import");
    }
});

it('maps the plain values and converts the rich text', function (): void {
    $run = locationImportRun();
    $entry = locationEntry('main-clinic');

    expect($entry->get('title'))->toBe('Main Clinic')
        ->and($entry->get('phone'))->toBe('+15015550100')
        ->and($entry->get('hidden_query'))->toBeFalse()
        ->and($entry->get('closing_query'))->toBeTrue()
        ->and($entry->get('closing_permanent_query'))->toBeFalse()
        ->and($entry->get('closing_date'))->toBe('2026-01-23')
        ->and($entry->get('alert_color'))->toBe('alert-warning')
        ->and($entry->get('address'))->toBe([
            'street_address' => '4301 W. Markham St.',
            'city' => 'Little Rock',
            'state_province_region_american' => 'AR',
            'postal_code' => '72205',
            'preset' => 'american',
        ])
        ->and($entry->get('external_website_url'))->toBe('https://example.org/')
        ->and($entry->get('about'))->toBe(locationBody())
        ->and($entry->get('original_wordpress_url'))->toBe('https://example.test/location/main-clinic/')
        // No WordPress key leaks through under its source name
        ->and($entry->get('location_phone'))->toBeNull()
        // Each rich-text value was converted once, and an empty one not at all
        ->and($run['converted'])->toBe(['<p>Closed for renovation.</p>', '<p>About the clinic.</p>', '<p>Primary care.</p>', '<p>Affiliated.</p>', '<p>Renovation hours.</p>']);

});

it('writes the weekly hours as regular_hours rules, keeping open hours beside a closure note', function (): void {
    locationImportRun();

    $rules = locationEntry('main-clinic')->get('regular_hours');

    expect($rules)->toBeArray()->toHaveCount(2);

    $rules = is_array($rules) ? array_map(static function (mixed $rule): mixed {
        if (is_array($rule)) {
            unset($rule['id']);

            if (is_array($rule['time_span'] ?? null)) {
                $rule['time_span'] = array_map(static function (mixed $span): mixed {
                    if (is_array($span)) {
                        unset($span['id']);
                    }

                    return $span;
                }, $rule['time_span']);
            }
        }

        return $rule;
    }, $rules) : [];

    expect($rules)->toBe([
        [
            'type' => 'custom', 'enabled' => true, 'days' => ['monday', 'tuesday', 'wednesday', 'friday'],
            'service_mode' => 'in_person', 'status' => 'open',
            'time_span' => [['type' => 'new_set', 'enabled' => true, 'open' => '08:00', 'close' => '17:00']],
        ],
        [
            'type' => 'custom', 'enabled' => true, 'days' => ['thursday'],
            'service_mode' => 'in_person', 'status' => 'open',
            'time_span' => [
                ['type' => 'new_set', 'enabled' => true, 'open' => '08:00', 'close' => '12:00'],
                ['type' => 'new_set', 'enabled' => true, 'open' => '13:00', 'close' => '17:00'],
            ],
        ],
    ]);

    // A location with no hours carries no rules
    expect(locationEntry('pharmacy')->get('regular_hours'))->toBeNull();
});

it('writes a current modified-hours range as a temporary change, and leaves an expired one out', function (): void {
    locationImportRun();

    $sets = locationEntry('main-clinic')->get('special_hours');

    expect($sets)->toBeArray()->toHaveCount(1);

    $set = is_array($sets) && is_array($sets[0] ?? null) ? $sets[0] : [];

    expect($set['type'] ?? null)->toBe('temporary_change')
        ->and($set['title'] ?? null)->toBe('Renovation Hours')
        ->and($set['valid_from'] ?? null)->toBe(date('Y-m-d'))
        ->and($set['valid_through'] ?? null)->toBe(date('Y-m-d', strtotime('+1 year')))
        ->and($set['description'] ?? null)->toBe(locationBody())
        ->and(is_array($set['rules'] ?? null) && is_array($set['rules'][0] ?? null) ? [$set['rules'][0]['days'] ?? null, $set['rules'][0]['status'] ?? null] : null)->toBe([['monday'], 'closed'])
        ->and(locationEntry('pharmacy')->get('special_hours'))->toBeNull()
        ->and(ImportWarningManager::getWarnings('content', 'location_values_to_check'))->toBe([]);
});

it('saves a telemedicine notice only when its text converts', function (bool $converts): void {
    $prefix = 'location_hours_group_location_telemed_modified_hours';
    $note = '<p>Call ahead for a video visit.</p>';
    $run = locationImportRun(path: locationExport(extraMeta: [
        'location_hours_group_location_telemed_query' => '1',
        "{$prefix}_query" => '1',
        "{$prefix}_start_date" => date('Ymd', strtotime('+1 day')),
        "{$prefix}_end" => '1',
        "{$prefix}_end_date" => date('Ymd', strtotime('+20 years')),
        "{$prefix}_times" => '0',
        "{$prefix}_reason" => $note,
    ]), emptyFor: $converts ? null : $note);

    $sets = locationEntry('main-clinic')->get('special_hours');
    expect($run['converted'])->toContain($note);

    if (! $converts) {
        expect($sets)->toHaveCount(1)
            ->and($run['output'])->toContain('telemedicine modified hours: the notice could not be converted')
            ->not->toContain('imported as written');

        return;
    }

    $notice = is_array($sets) && is_array($sets[1] ?? null) ? $sets[1] : [];
    expect($sets)->toHaveCount(2)
        ->and($notice['telemedicine_note_only'] ?? null)->toBeTrue()
        ->and($notice['description'] ?? null)->toBe(locationBody())
        ->and($notice)->not->toHaveKey('rules')
        ->and($run['output'])->toContain('imported as written');
})->with(['converted text' => [true], 'empty conversion' => [false]]);

it('drops an imported telemedicine notice on an overwrite unless WordPress still holds it (#818)', function (?string $service, ?string $modified): void {
    $prefix = 'location_hours_group_location_telemed_modified_hours';
    $first = [
        'location_hours_group_location_modified_hours' => '0',
        'location_hours_group_location_telemed_query' => '1',
        "{$prefix}_query" => '1',
        "{$prefix}_start_date" => date('Ymd'),
        "{$prefix}_end" => '0',
        "{$prefix}_reason" => '<p>Call before a video visit.</p>',
    ];
    locationImportRun(path: locationExport(extraMeta: $first));

    $original = locationEntry('main-clinic');
    $before = locationFieldArray($original->get('special_hours'));
    expect($before)->toHaveCount(1);
    expect(locationFieldArray($before[0])['telemedicine_note_only'] ?? null)->toBeTrue();

    $second = locationExport(extraMeta: [
        ...$first,
        'location_hours_group_location_telemed_query' => $service,
        "{$prefix}_query" => $modified,
    ]);
    keepLocationExportPosts($second, [201]);
    locationImportRun(path: $second);

    $saved = locationEntry('main-clinic');
    expect($saved->id())->toBe($original->id())
        ->and($saved->get('special_hours'))->toBeNull();
})->with([
    'service turned off' => ['0', null],
    'notice turned off' => ['1', '0'],
    'notice turned off in a partial export' => [null, '0'],
    'no switches in the export' => [null, null],
    'blank switches' => ['', ''],
]);

it('keeps an imported telemedicine notice on an overwrite while WordPress still holds it', function (): void {
    $prefix = 'location_hours_group_location_telemed_modified_hours';
    $meta = [
        'location_hours_group_location_modified_hours' => '0',
        'location_hours_group_location_telemed_query' => '1',
        "{$prefix}_query" => '1',
        "{$prefix}_start_date" => date('Ymd'),
        "{$prefix}_end" => '0',
        "{$prefix}_reason" => '<p>Call before a video visit.</p>',
    ];
    locationImportRun(path: locationExport(extraMeta: $meta));
    $before = locationEntry('main-clinic')->get('special_hours');

    locationImportRun(path: locationExport(extraMeta: $meta));

    expect($before)->toHaveCount(1)
        ->and(locationEntry('main-clinic')->get('special_hours'))->toBe($before);
});

it('drops an older telemedicine notice on an overwrite, whatever its origin (#818)', function (bool $replaced): void {
    $prefix = 'location_hours_group_location_telemed_modified_hours';
    $first = [
        'location_hours_group_location_modified_hours' => '0',
        'location_hours_group_location_telemed_query' => '1',
        "{$prefix}_query" => '1',
        "{$prefix}_start_date" => date('Ymd'),
        "{$prefix}_reason" => '<p>Call before a video visit.</p>',
    ];
    locationImportRun(path: locationExport(extraMeta: $first));

    $original = locationEntry('main-clinic');
    $before = locationFieldArray($original->get('special_hours'));
    $legacy = [...locationFieldArray($before[0]), 'id' => 'earlier1'];
    $original->set('special_hours', [$legacy]);
    expect($original->save())->not->toBeFalse();

    $change = $replaced
        ? ["{$prefix}_title" => 'New hours for video visits', "{$prefix}_24_7" => '1']
        : ["{$prefix}_query" => '0'];
    $run = locationImportRun(path: locationExport(extraMeta: [...$first, ...$change]));

    $saved = locationEntry('main-clinic');
    expect($run['output'])->not->toContain('review the saved telemedicine notice');
    if ($replaced) {
        $sets = locationFieldArray($saved->get('special_hours'));
        expect($sets)->toHaveCount(1)
            ->and(locationFieldArray($sets[0])['title'])->toBe('New hours for video visits');
    } else {
        expect($saved->get('special_hours'))->toBeNull();
    }
})->with(['canceled' => [false], 'replaced' => [true]]);

it('writes the repeaters as replicator rows', function (): void {
    locationImportRun();

    $strip = static fn (mixed $rows): mixed => is_array($rows) ? array_map(static function (mixed $row): mixed {
        if (is_array($row)) {
            unset($row['id']);
        }

        return $row;
    }, $rows) : $rows;

    expect($strip(locationEntry('main-clinic')->get('phone_additional')))->toBe([
        ['type' => 'new_set', 'enabled' => true, 'text' => 'Billing', 'phone' => '+15015550102'],
    ])->and(locationEntry('main-clinic')->get('epic_dep_ids_query'))->toBeTrue()
        ->and($strip(locationEntry('main-clinic')->get('epic_dep_ids')))->toBe([
            ['type' => 'new_set', 'enabled' => true, 'dep' => '101000123'],
        ])->and(locationEntry('pharmacy')->get('phone_additional'))->toBeNull();
});

it('writes the Press Ganey ids in order as press_ganey_id, and nothing for a location without one', function (string $source): void {
    [$path, $with, $without] = locationPressGaneyExport($source, ['7730702', '1150044']);

    locationImportRun(path: $path);

    expect(locationPressGaneyItems(locationEntry($with)))->toBe(['7730702', '1150044'])
        ->and(locationEntry($without)->get('press_ganey_id'))->toBeNull()
        ->and(ImportWarningManager::getWarnings('content', 'location_values_to_check'))->toBe([]);
})->with(['file' => ['file'], 'migration API' => ['api']]);

it('replaces a different saved press_ganey_id on an overwrite without a report (#818)', function (string $source): void {
    [$path, $with] = locationPressGaneyExport($source, ['7730702', '1150044']);
    locationImportRun(path: $path);

    // Set in the Control Panel after the first import
    $entry = locationEntry($with);
    $saved = [['id' => 'cp-row', 'type' => 'new_set', 'enabled' => true, 'item' => '5550001']];
    $entry->set('press_ganey_id', $saved);
    $entry->save();
    ImportWarningManager::clearWarnings();

    locationImportRun(path: $path);

    expect(locationPressGaneyItems(locationEntry($with)))->toBe(['7730702', '1150044'])
        ->and(ImportWarningManager::getWarnings('content', 'location_values_to_check'))->toBe([]);
})->with(['file' => ['file'], 'migration API' => ['api']]);

it('writes the same press_ganey_id without a report when an overwrite holds the same ids', function (string $source): void {
    [$path, $with] = locationPressGaneyExport($source, ['7730702']);
    locationImportRun(path: $path);
    ImportWarningManager::clearWarnings();

    locationImportRun(path: $path);

    expect(locationPressGaneyItems(locationEntry($with)))->toBe(['7730702'])
        ->and(ImportWarningManager::getWarnings('content', 'location_values_to_check'))->toBe([]);
})->with(['file' => ['file'], 'migration API' => ['api']]);

it('writes press_ganey_id on a re-import of an entry that holds none', function (string $source): void {
    [$path, $with] = locationPressGaneyExport($source, ['7730702']);
    locationImportRun(path: $path);
    $entry = locationEntry($with);
    $entry->remove('press_ganey_id');
    $entry->save();

    locationImportRun(path: $path);

    expect(locationPressGaneyItems(locationEntry($with)))->toBe(['7730702']);
})->with(['file' => ['file'], 'migration API' => ['api']]);

it('writes press_ganey_id on a re-import of an entry whose saved rows hold no id', function (string $source): void {
    [$path, $with] = locationPressGaneyExport($source, ['7730702']);
    locationImportRun(path: $path);
    $entry = locationEntry($with);
    $entry->set('press_ganey_id', [['id' => 'cp-row', 'type' => 'new_set', 'enabled' => true, 'item' => ''], ['id' => 'cp-row-2', 'type' => 'new_set', 'enabled' => true]]);
    $entry->save();
    ImportWarningManager::clearWarnings();

    locationImportRun(path: $path);

    expect(locationPressGaneyItems(locationEntry($with)))->toBe(['7730702'])
        ->and(ImportWarningManager::getWarnings('content', 'location_values_to_check'))->toBe([]);
})->with(['file' => ['file'], 'migration API' => ['api']]);

it('clears a saved press_ganey_id on an overwrite of a location that holds none (#818)', function (string $source): void {
    [$path, $with] = locationPressGaneyExport($source, []);
    locationImportRun(path: $path);
    $saved = [['id' => 'cp-row', 'type' => 'new_set', 'enabled' => true, 'item' => '5550001']];
    $entry = locationEntry($with);
    $entry->set('press_ganey_id', $saved);
    $entry->save();

    locationImportRun(path: $path);

    expect(locationEntry($with)->get('press_ganey_id'))->toBeNull();
})->with(['file' => ['file'], 'migration API' => ['api']]);

it('writes how providers qualify at a location, and the same value on a repeat run (#867)', function (string $choice): void {
    $path = locationExport(extraMeta: ['provider_qualification' => $choice]);

    foreach (['first', 'repeat'] as $run) {
        locationImportRun(path: $path);

        expect(locationEntry('main-clinic')->get('provider_qualification'))->toBe($choice, "{$run} run");
    }
})->with(['usual_rules', 'every_provider', 'treatment_team']);

it('writes the usual rules for a location with no stored choice, and again on a repeat run (#867)', function (?string $stored): void {
    $path = locationExport(extraMeta: ['provider_qualification' => $stored]);

    foreach (['first', 'repeat'] as $run) {
        $output = locationImportRun(path: $path)['output'];

        expect(locationEntry('main-clinic')->get('provider_qualification'))->toBe('usual_rules', "{$run} run")
            ->and($output)->not->toContain('provider_qualification');
    }
})->with(['missing' => [null], 'empty' => [''], 'whitespace' => [' ']]);

it('writes the usual rules for a choice the field does not offer, and reports it (#867)', function (): void {
    $output = locationImportRun(path: locationExport(extraMeta: ['provider_qualification' => 'anyone']))['output'];

    expect(locationEntry('main-clinic')->get('provider_qualification'))->toBe('usual_rules')
        ->and($output)->toContain("provider_qualification: 'anyone' is not one of usual_rules, every_provider, treatment_team");
});

it('replaces how providers qualify with the WordPress choice on an overwrite (#867, #818)', function (?string $stored, string $expected): void {
    $path = locationExport(extraMeta: ['provider_qualification' => $stored]);
    locationImportRun(path: $path);

    // Set in the Control Panel after the first import
    $entry = locationEntry('main-clinic');
    $entry->set('provider_qualification', 'every_provider');
    expect($entry->save())->not->toBeFalse();

    locationImportRun(path: $path);

    expect(locationEntry('main-clinic')->get('provider_qualification'))->toBe($expected);
})->with(['a stored choice' => ['treatment_team', 'treatment_team'], 'no stored choice' => [null, 'usual_rules']]);

it('splits the description into the lead and its sections, with the affiliation last', function (): void {
    locationImportRun();

    $sections = locationEntry('main-clinic')->get('description_sections');

    expect($sections)->toBeArray()->toHaveCount(2);
    assert(is_array($sections));

    expect(array_map(static fn (mixed $set): mixed => is_array($set) ? array_diff_key($set, ['id' => true]) : $set, $sections))->toBe([
        ['type' => 'section', 'enabled' => true, 'heading' => 'Services', 'body' => locationBody()],
        ['type' => 'affiliation', 'enabled' => true, 'body' => locationBody()],
    ])
        ->and(locationEntry('pharmacy')->get('description_sections'))->toBeNull();
});

it('leaves an image out of each rich-text field and keeps a table as text, naming the field (#1342)', function (): void {
    $run = locationImportRun(path: locationExport(extraMeta: [
        'location_about' => '<img src="photo.jpg"><h3>Services</h3><p>Care.</p><img src="photo.jpg"><h3>Hours</h3><table><tr><td>Open</td></tr></table>',
        'location_affiliation' => '<img src="photo.jpg">',
        'location_parking' => '<p>Park.</p><img src="photo.jpg">',
    ]));

    $entry = locationEntry('main-clinic');
    $sections = locationFieldArray($entry->get('description_sections'));
    $details = static fn (string $type): array => array_column(ImportWarningManager::getWarnings('content', $type), 'detail');

    // A value that is only an image has nothing left, so neither the lead nor the affiliation is written
    expect($entry->get('about'))->toBeNull()
        ->and($entry->get('parking_instructions'))->toBe(locationBody())
        ->and(array_column($sections, 'heading'))->toBe(['Services', 'Hours'])
        ->and(array_column($sections, 'body'))->toBe([locationBody(), locationBody()])
        ->and($run['converted'])->toContain("\n\n<p>Open</p>\n\n")
        ->and($details('location_values_not_imported'))->toContain(
            "parking_instructions: the image 'photo.jpg', which the field cannot hold (page: https://example.test/location/main-clinic/)",
            "about: the image 'photo.jpg', which the field cannot hold (page: https://example.test/location/main-clinic/)",
            "description_sections.0.body: the image 'photo.jpg', which the field cannot hold (page: https://example.test/location/main-clinic/)",
            "description_sections.2.body: the image 'photo.jpg', which the field cannot hold (page: https://example.test/location/main-clinic/)"
        )
        ->and($details('location_values_to_check'))->toContain('description_sections.1.body: a table is kept as text, one paragraph per cell (page: https://example.test/location/main-clinic/)');
});

it('matches terms to existing Statamic terms by title, creating none', function (): void {
    locationImportRun();

    expect(locationEntry('main-clinic')->get('regions'))->toBe('central-arkansas')
        ->and(locationEntry('main-clinic')->get('google_business_profile_categories'))->toBeNull()
        ->and(TermFacade::whereTaxonomy('google_business_profile_categories')->count())->toBe(0)
        ->and(TermFacade::whereTaxonomy('regions')->count())->toBe(1);
});

it('links the location to the facilities entry of its building', function (): void {
    locationImportRun();

    expect(locationEntry('main-clinic')->get('facility'))->toBe('facility-ed2')
        ->and(locationEntry('pharmacy')->get('facility'))->toBeNull();
});

it('links the location to its service-line organizations', function (): void {
    locationImportRun();

    expect(locationEntry('main-clinic')->get('service_line'))->toBe(['org-msk'])
        ->and(locationEntry('main-clinic')->get('service_line_query'))->toBeTrue()
        ->and(locationEntry('pharmacy')->get('service_line_query'))->toBeNull();
});

it('maps the interpreter languages to BCP 47 codes, from terms and from term ids', function (): void {
    locationImportRun();

    expect(locationEntry('main-clinic')->get('interpreter_language'))->toBe(['es', 'ase'])
        ->and(locationEntry('main-clinic')->get('interpreter_query'))->toBeTrue()
        ->and(locationEntry('old-annex')->get('interpreter_query'))->toBeNull()
        ->and(locationEntry('pharmacy')->get('interpreter_language'))->toBeNull();
});

it('maps the schema fields from their schema group keys', function (): void {
    locationImportRun();
    $clinic = locationEntry('main-clinic');
    $sameAs = $clinic->get('same_as');

    expect($clinic->get('brand_organization_query'))->toBeFalse()
        ->and($clinic->get('schema_medicalorganization_subtype'))->toBe('MedicalClinic')
        ->and($clinic->get('schema_medicalspecialty'))->toBe(['Musculoskeletal'])
        ->and(is_array($sameAs) ? array_column($sameAs, 'url') : null)->toBe(['https://en.wikipedia.org/wiki/Main_Clinic'])
        ->and(locationEntry('pharmacy')->get('brand_organization_query'))->toBeTrue();
});

it('links a third-party brand to its organizations entry', function (): void {
    locationImportRun();

    expect(locationEntry('pharmacy')->get('brand_organization'))->toBe('org-cavhs')
        ->and(locationEntry('main-clinic')->get('brand_organization'))->toBeNull()
        ->and(locationEntry('old-annex')->get('brand_organization'))->toBeNull();
});

it('matches the migration API fixture terms and brands, and reports those the host lacks without creating them', function (): void {
    // The host holds the first term of each fixture taxonomy, and portals and location types exist
    foreach (['portals', 'location_types'] as $handle) {
        $taxonomy = TaxonomyFacade::make($handle);

        if (! $taxonomy instanceof Taxonomy) {
            throw new RuntimeException("Could not make the {$handle} taxonomy.");
        }

        $taxonomy->sites(['default']);
        $taxonomy->save();
    }

    $fixtures = ['portal' => 'portals', 'region' => 'regions', 'location_type' => 'location_types', 'gmb_cat_location' => 'google_business_profile_categories'];

    foreach ($fixtures as $wordpress => $handle) {
        $first = MigrationApiFixtures::record("terms/{$wordpress}");
        $term = TermFacade::make();

        if (! $term instanceof Term || ! is_string($first['slug']) || ! is_string($first['name'])) {
            throw new RuntimeException('Could not make a term.');
        }

        $term->taxonomy($handle);
        $term->slug($first['slug']);
        $term->set('title', $first['name']);
        $term->save();
    }

    // One location assigned both terms of each multi-valued taxonomy and the held portal and region,
    // and another assigned the portal and region the host lacks
    $assigned = static fn (string $taxonomy, int $index): array => array_intersect_key(
        MigrationApiFixtures::record("terms/{$taxonomy}", [], $index),
        array_flip(['name', 'slug', 'parent', 'description'])
    ) + ['term_id' => MigrationApiFixtures::record("terms/{$taxonomy}", [], $index)['id']];

    $first = MigrationApiFixtures::post('location', [
        'id' => 401,
        'slug' => 'fixture-clinic',
        'title' => 'Fixture Clinic',
        'meta' => ['schema_brandorg_query' => ['1'], 'schema_brandorg' => ['example-brand-organization-1']],
        'terms' => [
            'portal' => [$assigned('portal', 0)],
            'region' => [$assigned('region', 0)],
            'location_type' => [$assigned('location_type', 0), $assigned('location_type', 1)],
            'gmb_cat_location' => [$assigned('gmb_cat_location', 0), $assigned('gmb_cat_location', 1)],
            'patient_type' => [$assigned('patient_type', 0)],
        ],
    ]);
    $second = MigrationApiFixtures::post('location', [
        'id' => 402,
        'slug' => 'fixture-annex',
        'title' => 'Fixture Annex',
        'meta' => ['schema_brandorg_query' => ['1'], 'schema_brandorg' => ['example-brand-organization-2']],
        'terms' => ['portal' => [$assigned('portal', 1)], 'region' => [$assigned('region', 1)]],
    ]);

    // The host holds the first fixture brand as a third-party brand organization
    $brand = EntryFacade::make();

    if (! $brand instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $brand->collection('organizations');
    $brand->locale('default');
    $brand->id('org-fixture-brand');
    $brand->slug('example-brand-organization-1');
    $brand->data(['title' => 'Example Brand Organization 1', 'provenance' => 'third_party', 'organization_role' => 'brand']);
    $brand->save();

    $terms = ['brand_organization' => [MigrationApiFixtures::record('terms/brand_organization', [], 0), MigrationApiFixtures::record('terms/brand_organization', [], 1)]];

    foreach ([...array_keys($fixtures), 'patient_type'] as $wordpress) {
        $terms[$wordpress] = [MigrationApiFixtures::record("terms/{$wordpress}", [], 0), MigrationApiFixtures::record("terms/{$wordpress}", [], 1)];
    }

    // The missing portal's content is long markup, which the report strips and shortens
    $content = str_repeat('Sign in to   MyChart. ', 8);
    $terms['portal'][1] = MigrationApiFixtures::record('terms/portal', ['meta' => [
        'portal_url' => ['https://example.test/example-portal-2/'],
        'portal_content' => ["<p>{$content}</p>"],
    ]], 1);
    $shortened = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $content)), 0, 117).'...';

    // The location with the missing portal comes first, so its report reads the export's details fresh
    locationImportRun(path: MigrationApiFixtures::wxr(['location' => [$second, $first]], $terms));
    $clinic = locationEntry('fixture-clinic');
    $annex = locationEntry('fixture-annex');
    $details = array_column(ImportWarningManager::getWarnings('content', 'location_values_not_imported'), 'detail');

    expect($clinic->get('portals'))->toBe('example-portal-1')
        ->and($clinic->get('regions'))->toBe('example-region-1')
        ->and($clinic->get('location_types'))->toBe(['example-location-type-1'])
        ->and($clinic->get('google_business_profile_categories'))->toBe(['example-gmb-cat-location-1'])
        ->and($annex->get('portals'))->toBeNull()
        ->and($annex->get('regions'))->toBeNull()
        ->and($details)->toContain("location_type 'example-location-type-2' (Example Location Type 2) has no matching term in location_types")
        ->and($details)->toContain("gmb_cat_location 'example-gmb-cat-location-2' (Example Gmb Cat Location 2) has no matching term in google_business_profile_categories; seed it with clinical_locations in its collections")
        ->and($details)->toContain("portal 'example-portal-2' (Example Portal 2) has no matching term in portals; portal_url 'https://example.test/example-portal-2/', portal_content '{$shortened}'")
        ->and($details)->toContain("region 'example-region-2' (Example Region 2) has no matching term in regions")
        ->and($details)->toContain("patient_type 'example-patient-type-1' (Example Patient Type 1): no location field holds patient_type terms")
        ->and($clinic->has('patient_types'))->toBeFalse()
        ->and($clinic->get('brand_organization'))->toBe('org-fixture-brand')
        ->and($annex->get('brand_organization'))->toBeNull()
        ->and($details)->toContain("brand_organization 'example-brand-organization-2' (Example Brand Organization 2) has no third_party brand organization")
        ->and(EntryFacade::whereCollection('organizations')->count())->toBe(3);

    // Nothing was created: each taxonomy holds only the terms seeded for it, two in regions
    foreach ($fixtures as $handle) {
        $held = TermFacade::whereTaxonomy($handle)->count();

        expect($held)->toBe($handle === 'regions' ? 2 : 1);
    }
});

it('imports the featured image, the wayfinding photo and the gallery in stored order', function (): void {
    locationImportRun();
    $clinic = locationEntry('main-clinic');

    // Image uploads are disabled, so each image resolves to its attachment URL
    expect($clinic->get('featured_image'))->toBe('https://example.test/wp-content/uploads/location-7001.jpg')
        ->and($clinic->get('wayfinding_image'))->toBe('https://example.test/wp-content/uploads/location-7002.jpg')
        ->and($clinic->get('gallery_image'))->toBe([
            'https://example.test/wp-content/uploads/location-7003.jpg',
            'https://example.test/wp-content/uploads/location-7002.jpg',
        ])
        ->and(locationEntry('pharmacy')->get('featured_image'))->toBeNull();
});

it('reads the image ids padded, skips a blank featured image, and reads the gallery in order, reporting each id it cannot read', function (): void {
    $gallery = ' '.serialize([7003, ' 7002 ', ['x'], 'abc', '', '7003', '7001']).' ';
    $result = locationImages(['_thumbnail_id' => '', 'location_wayfinding_photo' => ' 7002 ', 'location_photo_gallery' => $gallery]);

    expect($result['data'])->toBe([
        'wayfinding_image' => 'https://example.test/wp-content/uploads/location-7002.jpg',
        'gallery_image' => [
            'https://example.test/wp-content/uploads/location-7003.jpg',
            'https://example.test/wp-content/uploads/location-7002.jpg',
            'https://example.test/wp-content/uploads/location-7001.jpg',
        ],
    ])->and($result['unreadable'])->toBe([
        "location_photo_gallery: '' is not an attachment id",
        "location_photo_gallery: 'abc' is not an attachment id",
        "location_photo_gallery: '' is not an attachment id",
    ]);
});

it('reports a gallery that is not a list, keeping the single images', function (): void {
    $result = locationImages(['_thumbnail_id' => '7001', 'location_photo_gallery' => 'none']);

    expect($result['data'])->toBe(['featured_image' => 'https://example.test/wp-content/uploads/location-7001.jpg'])
        ->and($result['unreadable'])->toBe(["location_photo_gallery: 'none' is not a list of attachment ids"]);
});

it('does not rebuild an object stored in the gallery', function (): void {
    LocationGalleryWakeup::$woke = false;

    $result = locationImages(['location_photo_gallery' => serialize([new LocationGalleryWakeup])]);

    expect(LocationGalleryWakeup::woke())->toBeFalse()
        ->and($result['unreadable'])->toBe(["location_photo_gallery: '' is not an attachment id"]);
});

it('reports an image whose attachment has no file', function (): void {
    $empty = '<item><title>image-7005</title><link></link><wp:post_id>7005</wp:post_id><wp:status>inherit</wp:status><wp:post_type>attachment</wp:post_type><wp:attachment_url></wp:attachment_url></item>';

    $result = locationImages(['_thumbnail_id' => '7005'], $empty);

    expect($result['data'])->toBe([])
        ->and($result['unreadable'])->toBe(['featured image: attachment 7005 was not imported']);
});

it('announces each location and maps its WordPress URL to its post, skipping saved ones under "Skip matching files"', function (): void {
    locationUrlMapReset();
    $run = locationImportRun();

    expect($run['output'])->toContain("Processing location 'main-clinic'...")
        ->and(locationUrlMap())->toMatchArray([
            'https://example.test/location/main-clinic/' => '201',
            'https://example.test/location/main-clinic/pharmacy/' => '202',
            'https://example.test/location/old-annex/' => '203',
        ])
        ->and(ProcessingContext::getWordPressPageLink())->toBe('https://example.test/location/old-annex/');

    locationUrlMapReset();
    $skip = locationImportRun('Skip matching files');

    expect($skip['output'])->toContain("Skipped entry 'main-clinic' as it already exists.")
        ->not->toContain("Processing location 'main-clinic'")
        ->and(locationUrlMap())->toMatchArray(['https://example.test/location/main-clinic/' => '201']);
});

it('imports every location under "Skip matching files" when none is saved', function (): void {
    $run = locationImportRun('Skip matching files');

    expect(locationEntry('main-clinic')->get('phone'))->toBe('+15015550100')
        ->and(locationEntry('old-annex')->get('title'))->toBe('Old Annex')
        ->and($run['output'])->not->toContain('Skipped entry');
});

it('records the WordPress blog a location came from, and when WordPress last modified it', function (): void {
    locationImportRun();

    expect(locationEntry('main-clinic')->get('wordpress_source_site'))->toBe('example.test')
        ->and(locationEntry('main-clinic')->get('updated_at'))->toBeInt();
});

it('stamps a created location with its site-qualified source, and no bare post id (#942, #990)', function (): void {
    locationImportRun();
    $entry = locationEntry('main-clinic');
    $source = $entry->get('wordpress_source');

    expect($source)->toBe(['site' => 'example.test', 'id' => 201, 'type' => 'post'])
        ->and($entry->get('wordpress_post_id'))->toBeNull()
        ->and($entry->get('wordpress_author_login'))->toBe('clinic-editor')
        // A reader keyed on either the stamp or the older site key finds the same entry
        ->and(\is_array($source) ? $source['site'] : null)->toBe($entry->get('wordpress_source_site'));
});

it('publishes a location by its WordPress status, keeping the saved state when the status is blank', function (): void {
    $run = static function (string $status): bool {
        $path = locationExport();
        $xml = str_replace('<wp:status>draft</wp:status>', "<wp:status>{$status}</wp:status>", LocalFile::get($path), $replacements);
        expect($replacements)->toBe(1);
        LocalFile::put($path, $xml);
        locationImportRun(path: $path);

        return locationEntry('old-annex')->published() === true;
    };

    expect($run(''))->toBeFalse()
        ->and($run('publish'))->toBeTrue()
        ->and($run(''))->toBeTrue()
        ->and($run('draft'))->toBeFalse()
        ->and($run(''))->toBeFalse();
});

it('places an untitled location in the tree under a placeholder title', function (): void {
    $path = locationExport();
    $xml = str_replace('<title>Old Annex</title>', '<title></title>', LocalFile::get($path), $replacements);
    expect($replacements)->toBe(1);
    LocalFile::put($path, $xml);

    $run = locationImportRun(path: $path);

    expect(locationPageRow($run['pageData'], 203)['title'] ?? null)->toBe('Untitled Location');
});

it('converts each scheduling option fallback onto its own option', function (bool $converts): void {
    $fallback = '<p>Call the clinic to schedule.</p>';
    $key = 'location_scheduling_options';
    $run = locationImportRun(path: locationExport(extraMeta: [
        $key => '2',
        "{$key}_0_location_scheduling_title" => 'In person',
        "{$key}_1_location_scheduling_title" => 'Video',
        "{$key}_1_location_scheduling_fallback" => $fallback,
    ]), emptyFor: $converts ? null : $fallback);

    $options = locationFieldArray(locationEntry('main-clinic')->get('mychart_scheduling_options'));

    expect($run['converted'])->toContain($fallback)
        ->and($options)->toHaveCount(2)
        ->and(locationFieldArray($options[0]))->not->toHaveKey('fallback');

    if ($converts) {
        expect(locationFieldArray($options[1])['fallback'] ?? null)->toBe(locationBody());
    } else {
        expect(locationFieldArray($options[1]))->not->toHaveKey('fallback');
    }
})->with(['converted text' => [true], 'empty conversion' => [false]]);

it('keeps a modified-hours set whose description does not convert, without the description', function (): void {
    locationImportRun(emptyFor: '<p>Renovation hours.</p>');

    $sets = locationFieldArray(locationEntry('main-clinic')->get('special_hours'));

    expect($sets)->toHaveCount(1)
        ->and(locationFieldArray($sets[0])['title'] ?? null)->toBe('Renovation Hours')
        ->and(locationFieldArray($sets[0]))->not->toHaveKey('description');
});

it('keeps a parking inheritance choice when the location has no parking body', function (string $override, bool $inherit): void {
    locationImportRun(path: locationExport(extraMeta: [
        'location_parking_override_parent_parking' => $override,
        'location_parking' => '',
    ]));

    expect(locationEntry('main-clinic')->get('parking_instructions_inherit_query'))->toBe($inherit);
})->with(['inherit' => ['0', true], 'override' => ['1', false]]);

it('gives a slug-less draft a slug a published location of the same title does not hold (#894)', function (): void {
    // The draft comes first, so only the slugs read from the export can move it
    $posts = [
        MigrationApiFixtures::post('location', ['id' => 9001, 'slug' => '', 'title' => 'Shoulder Arthritis', 'status' => 'draft', 'content' => '', 'excerpt' => '', 'meta' => [], 'terms' => []]),
        MigrationApiFixtures::post('location', ['id' => 9002, 'slug' => 'shoulder-arthritis', 'title' => 'Shoulder Arthritis', 'status' => 'publish', 'content' => '', 'excerpt' => '', 'meta' => [], 'terms' => []]),
    ];

    locationImportRun(path: MigrationApiFixtures::wxr(['location' => $posts]));

    expect(SlugsByPostId::in('clinical_locations'))->toBe([9001 => 'shoulder-arthritis-9001', 9002 => 'shoulder-arthritis']);
});

/**
 * The pharmacy's own address and parking values, as WordPress stores them under switches that may hide them.
 *
 * @param  array<string, string>  $switches  The pharmacy's override switches
 * @return string The export path
 */
function locationOverrideExport(array $switches): string
{
    return locationExport(
        pharmacyMeta: [
            'location_address_1' => '1 Stale Street',
            'location_city' => 'Stale City',
            'location_state' => 'AR',
            'location_zip' => '72000',
            'location_building_query' => '1',
            'location_building_floor' => '2',
            'location_suite' => 'Suite 210',
            'location_map' => serialize(['address' => '1 Stale Street', 'lat' => '34.7', 'lng' => -92.3, 'zoom' => 16]),
            'location_parking' => '<p>Park in deck 2.</p>',
            'location_direction' => '<p>Take elevator B.</p>',
            ...$switches,
        ],
        pharmacyCategories: '  <category domain="region" nicename="central"><![CDATA[Central Arkansas]]></category>'."\n",
    );
}

/**
 * The address and parking fields a saved location holds a value for, by handle.
 *
 * @param  Entry  $entry  The saved location
 * @return array<string, mixed> The fields with a value
 */
function locationOverrideFields(Entry $entry): array
{
    $fields = [];

    foreach (['parent_address_override_query', 'parent_address_override_street_query', 'parent_address_override_facility_query', 'parent_address_override_unit_query', 'parent_address_override_map_query', 'address', 'regions', 'facility_query', 'facility_level', 'suite', 'map', 'parent_parking_override_query', 'parking_facility_inherit_query', 'parking_instructions_inherit_query', 'parking_instructions', 'directions_from_parking_inherit_query', 'directions_from_parking'] as $handle) {
        // The import writes an owned field it has no value for as null (#1190), which is not a value
        if ($entry->get($handle) !== null) {
            $fields[$handle] = $entry->get($handle);
        }
    }

    return $fields;
}

it('imports a child with every override off with the overrides off and none of its stored address or parking', function (array $switches): void {
    /** @var array<string, string> $switches */
    locationImportRun(path: locationOverrideExport($switches));

    expect(locationOverrideFields(locationEntry('pharmacy')))->toBe([
        'parent_address_override_query' => false,
        'parent_parking_override_query' => false,
    ]);
})->with([
    'no switches stored' => [[]],
    'masters off, stale parts on' => [[
        'location_address_override_parent' => '0',
        'location_address_override_parent_street' => '1',
        'location_address_override_parent_unit' => '1',
        'location_parking_override_parent' => '0',
        'location_parking_override_parent_parking' => '1',
        'location_parking_override_parent_directions' => '1',
    ]],
]);

it('imports only the address parts a child overrides, with every part switch written', function (array $parts, array $kept): void {
    /** @var list<string> $parts */
    $switches = ['location_address_override_parent' => '1'];

    foreach ($parts as $part) {
        $switches["location_address_override_parent_{$part}"] = '1';
    }

    locationImportRun(path: locationOverrideExport($switches));
    $fields = locationOverrideFields(locationEntry('pharmacy'));

    expect(array_slice($fields, 0, 5))->toBe([
        'parent_address_override_query' => true,
        'parent_address_override_street_query' => in_array('street', $parts, true),
        'parent_address_override_facility_query' => in_array('facility', $parts, true),
        'parent_address_override_unit_query' => in_array('unit', $parts, true),
        'parent_address_override_map_query' => in_array('map', $parts, true),
    ])->and(array_keys(array_intersect_key($fields, array_flip(['address', 'regions', 'facility_query', 'facility_level', 'suite', 'map']))))->toBe($kept);
})->with([
    'unit only' => [['unit'], ['facility_level', 'suite']],
    'street only, with its region' => [['street'], ['address', 'regions']],
    'facility only' => [['facility'], ['facility_query']],
    'map only' => [['map'], ['map']],
]);

it('imports the street, region, floor, suite and map a child overrides as written', function (): void {
    locationImportRun(path: locationOverrideExport([
        'location_address_override_parent' => '1',
        'location_address_override_parent_street' => '1',
        'location_address_override_parent_unit' => '1',
        'location_address_override_parent_map' => '1',
    ]));
    $pharmacy = locationEntry('pharmacy');

    expect(locationFieldArray($pharmacy->get('address'))['street_address'] ?? null)->toBe('1 Stale Street')
        ->and($pharmacy->get('regions'))->toBe('central-arkansas')
        ->and($pharmacy->get('facility_level'))->toBe('2')
        ->and($pharmacy->get('suite'))->toBe('Suite 210')
        ->and($pharmacy->get('map'))->toBe(['lat' => 34.7, 'lng' => -92.3, 'zoom' => 16]);
});

it('stores a location map with no region as the GPS field coordinate array the region backfill reads', function (): void {
    // The map part on, the street part off: the pharmacy keeps its map and takes no region
    locationImportRun(path: locationOverrideExport([
        'location_address_override_parent' => '1',
        'location_address_override_parent_map' => '1',
    ]));
    $stored = YAML::parse(LocalFile::get(locationEntryPath(locationEntry('pharmacy'))));

    // The host's `LocationRegionBackfiller::coordinate()` needs an array with numeric `lat` and `lng`
    expect($stored)->not->toHaveKey('regions')
        ->and($stored['map'] ?? null)->toBe(['lat' => 34.7, 'lng' => -92.3, 'zoom' => 16]);
});

it('imports exactly the parking part a child overrides and inherits the rest', function (array $switches, array $inherit, array $bodies): void {
    /** @var array<string, string> $switches */
    locationImportRun(path: locationOverrideExport(['location_parking_override_parent' => '1', ...$switches]));
    $fields = locationOverrideFields(locationEntry('pharmacy'));

    expect($fields['parent_parking_override_query'] ?? null)->toBeTrue()
        ->and(array_intersect_key($fields, $inherit))->toBe($inherit)
        ->and(array_keys(array_intersect_key($fields, array_flip(['parking_instructions', 'directions_from_parking']))))->toBe($bodies);
})->with([
    'parking only' => [
        ['location_parking_override_parent_parking' => '1', 'location_parking_override_parent_directions' => '0'],
        ['parking_facility_inherit_query' => false, 'parking_instructions_inherit_query' => false, 'directions_from_parking_inherit_query' => true],
        ['parking_instructions'],
    ],
    'directions only' => [
        ['location_parking_override_parent_directions' => '1'],
        ['parking_facility_inherit_query' => true, 'parking_instructions_inherit_query' => true, 'directions_from_parking_inherit_query' => false],
        ['directions_from_parking'],
    ],
]);

it("imports a top-level location's address and parking as before and writes no override switch", function (): void {
    locationImportRun();
    $before = locationOverrideFields(locationEntry('main-clinic'));

    locationImportRun(path: locationExport(extraMeta: [
        'location_address_override_parent' => '1',
        'location_address_override_parent_street' => '0',
        'location_parking_override_parent' => '1',
    ]));
    $after = locationOverrideFields(locationEntry('main-clinic'));

    expect($after)->toBe($before)
        ->and($after)->toHaveKeys(['address', 'regions'])
        ->and($after)->not->toHaveKeys(['parent_address_override_query', 'parent_address_override_street_query', 'parent_parking_override_query']);
});

it('cancels a telemedicine notice on a rerun when none was saved', function (): void {
    locationImportRun(path: locationExport(extraMeta: ['location_hours_group_location_modified_hours' => '0']));
    expect(locationEntry('main-clinic')->get('special_hours'))->toBeNull();

    $run = locationImportRun(path: locationExport(extraMeta: [
        'location_hours_group_location_modified_hours' => '0',
        'location_hours_group_location_telemed_query' => '0',
    ]));

    expect($run['output'])->not->toContain('review the saved telemedicine notice');
});

it('places a child location under its parent, and a location whose parent switch is off at the root', function (): void {
    $pageData = locationImportRun()['pageData'];

    expect(locationPageRow($pageData, 202)['parent'] ?? null)->toBe('201')
        ->and(locationPageRow($pageData, 201)['parent'] ?? null)->toBe('0')
        // `old-annex` names a parent but its switch is off
        ->and(locationPageRow($pageData, 203)['parent'] ?? null)->toBe('0');
});

it('keeps the saved parent when the refreshed location has no parent choice', function (?string $switch, ?string $parentId, string $behavior): void {
    locationImportTree();
    $savedParent = locationEntry('main-clinic')->id();
    $before = locationEntry('pharmacy');
    expect(locationParentReference($before))->toBe($savedParent);

    $path = locationExport(pharmacyMeta: ['location_parent' => $switch, 'location_parent_id' => $parentId]);
    locationImportTree($path, $behavior);

    $after = locationEntry('pharmacy');
    expect($after->id())->toBe($before->id())
        ->and(locationParentReference($after))->toBe($savedParent);
})->with([
    'blank parent id' => ['1', '', 'Overwrite matching files'],
    'missing parent id' => ['1', null, 'Overwrite matching files'],
    'blank switch' => ['   ', '203', 'Overwrite matching files'],
    'missing switch and id' => [null, null, 'Overwrite matching files'],
    'skipped location' => ['1', null, 'Skip matching files'],
]);

it('applies a new parent and an explicit move to the root on later runs', function (): void {
    locationImportTree();
    $original = locationEntry('pharmacy');
    expect(locationParentReference($original))->toBe(locationEntry('main-clinic')->id());

    locationImportTree(locationExport(pharmacyMeta: ['location_parent_id' => '203']));

    $moved = locationEntry('pharmacy');
    expect($moved->id())->toBe($original->id())
        ->and(locationParentReference($moved))->toBe(locationEntry('old-annex')->id());

    // The stale ID can remain in WordPress when the editor answers No.
    locationImportTree(locationExport(pharmacyMeta: ['location_parent' => '0', 'location_parent_id' => '203']));

    expect(locationParentReference(locationEntry('pharmacy')))->toBeNull();
});

it('keeps a saved parent chain outside a partial export', function (): void {
    locationImportTree(locationExport(extraMeta: ['location_parent' => '1', 'location_parent_id' => '203']));
    $parent = locationEntry('main-clinic');
    $grandparent = locationEntry('old-annex')->id();
    expect(locationParentReference(locationEntry('pharmacy')))->toBe($parent->id())
        ->and(locationParentReference($parent))->toBe($grandparent);

    $parent->remove('wordpress_source');
    expect($parent->save())->not->toBeFalse();

    $path = locationExport(pharmacyMeta: ['location_parent_id' => '']);
    keepLocationExportPosts($path, [202]);

    locationImportTree($path);

    expect(locationParentReference(locationEntry('pharmacy')))->toBe($parent->id())
        ->and(locationParentReference(locationEntry('main-clinic')))->toBe($grandparent);
});

it('keeps the saved tree when an explicit move would form a cycle with a saved parent', function (): void {
    locationImportTree();
    $parent = locationEntry('main-clinic')->id();
    expect(locationParentReference(locationEntry('pharmacy')))->toBe($parent);

    $path = locationExport(
        extraMeta: ['location_parent' => '1', 'location_parent_id' => '202'],
        pharmacyMeta: ['location_parent_id' => null],
    );

    expect(fn () => locationImportTree($path))->toThrow(RuntimeException::class, 'parent cycle')
        ->and(locationParentReference(locationEntry('pharmacy')))->toBe($parent)
        ->and(locationParentReference(locationEntry('main-clinic')))->toBeNull();
});

it('keeps locations omitted from a partial export under their saved parent', function (): void {
    $initial = locationExport(annexMeta: ['location_parent' => '1']);
    locationImportTree($initial);
    $parent = locationEntry('main-clinic')->id();
    $omitted = locationEntry('old-annex');
    $omitted->remove('wordpress_source');

    expect($omitted->save())->not->toBeFalse();

    $omittedPath = locationEntryPath($omitted);
    $contents = LocalFile::get($omittedPath);
    expect(locationParentReference(locationEntry('pharmacy')))->toBe($parent)
        ->and(locationParentReference($omitted))->toBe($parent);

    $path = locationExport(pharmacyMeta: ['location_parent_id' => '']);
    keepLocationExportPosts($path, [202]);
    locationImportTree($path);

    expect(locationParentReference(locationEntry('pharmacy')))->toBe($parent)
        ->and(locationParentReference(locationEntry('old-annex')))->toBe($parent)
        ->and(LocalFile::get($omittedPath))->toBe($contents);
});

it('keeps a location moved in Statamic in place, and moves one that moved in WordPress (#1023)', function (string $behavior, bool $partial): void {
    locationImportTree();
    moveLocationPharmacyBelowAnnex();
    $annex = locationEntry('old-annex')->id();

    $same = locationExport();
    $moved = locationExport(pharmacyMeta: ['location_parent' => '0']);
    if ($partial) {
        keepLocationExportPosts($same, [202]);
        keepLocationExportPosts($moved, [202]);
    }

    locationImportTree($same, $behavior);
    expect(locationParentReference(locationEntry('pharmacy')))->toBe($annex)
        ->and(locationEntry('pharmacy')->get('wordpress_parent'))->toBe(201);

    locationImportTree($moved, $behavior);
    expect(locationParentReference(locationEntry('pharmacy')))->toBeNull()
        ->and(locationEntry('pharmacy')->get('wordpress_parent'))->toBe(0);
})->with([
    'skipping, every location' => ['Skip matching files', false],
    'skipping, that location alone' => ['Skip matching files', true],
    'overwriting, that location alone' => ['Overwrite matching files', true],
]);

it('keeps a location with no recorded WordPress parent in place, and reports it (#1023)', function (): void {
    locationImportTree();
    moveLocationPharmacyBelowAnnex();
    $pharmacy = locationEntry('pharmacy');
    $pharmacy->remove('wordpress_parent');
    expect($pharmacy->save())->not->toBeFalse();
    ImportWarningManager::clearWarnings();

    locationImportTree(behavior: 'Skip matching files');

    $warnings = ImportWarningManager::getWarnings('content', 'saved_parent_kept');
    expect(locationParentReference(locationEntry('pharmacy')))->toBe(locationEntry('old-annex')->id())
        ->and(locationEntry('pharmacy')->get('wordpress_parent'))->toBe(201)
        ->and(array_column($warnings, 'post_id'))->toBe(['202'])
        ->and(array_column($warnings, 'collection'))->toBe(['clinical_locations']);
});

it('keeps saved sibling order until a rerun covers the entire saved tree', function (): void {
    $nested = ['location_parent' => '1'];
    locationImportTree(locationExport(annexMeta: $nested, menuOrders: [203 => 10]));
    $parent = locationEntry('main-clinic');
    $pharmacy = locationEntry('pharmacy')->id();
    $annex = locationEntry('old-annex')->id();
    expect(locationChildReferences($parent))->toBe([$pharmacy, $annex]);

    $pharmacyOnly = locationExport(pharmacyMeta: ['location_parent_id' => '']);
    keepLocationExportPosts($pharmacyOnly, [202]);
    locationImportTree($pharmacyOnly);
    expect(locationChildReferences(locationEntry('main-clinic')))->toBe([$pharmacy, $annex]);

    $annexOnly = locationExport(annexMeta: $nested, menuOrders: [203 => -10]);
    keepLocationExportPosts($annexOnly, [203]);
    locationImportTree($annexOnly);
    expect(locationChildReferences(locationEntry('main-clinic')))->toBe([$pharmacy, $annex]);

    locationImportTree(locationExport(annexMeta: $nested, menuOrders: [203 => -10]));
    expect(locationChildReferences(locationEntry('main-clinic')))->toBe([$annex, $pharmacy]);
});

it('joins new and moved locations after saved siblings on a partial rerun', function (bool $alreadySaved): void {
    $initial = locationExport();
    if (! $alreadySaved) {
        keepLocationExportPosts($initial, [201, 202]);
    }

    locationImportTree($initial);
    $parent = locationEntry('main-clinic');
    $pharmacy = locationEntry('pharmacy')->id();
    expect(locationChildReferences($parent))->toBe([$pharmacy]);

    $path = locationExport(annexMeta: ['location_parent' => '1'], menuOrders: [203 => -10]);
    keepLocationExportPosts($path, [203]);
    locationImportTree($path);

    $annex = locationEntry('old-annex')->id();
    expect(locationChildReferences(locationEntry('main-clinic')))->toBe([$pharmacy, $annex]);

    locationImportTree($path);
    expect(locationChildReferences(locationEntry('main-clinic')))->toBe([$pharmacy, $annex]);
})->with(['new location' => false, 'moved location' => true]);

it('moves a location to a saved parent outside a partial export while its omitted child follows', function (): void {
    locationImportTree();
    $moving = locationEntry('main-clinic')->id();
    $legacyParent = locationEntry('old-annex');
    $legacyParent->remove('wordpress_source_site');
    $legacyParent->remove('wordpress_source');
    $legacyParent->set('wordpress_post_id', 203);

    expect($legacyParent->save())->not->toBeFalse();
    $parent = $legacyParent->id();

    expect(locationParentReference(locationEntry('main-clinic')))->toBeNull()
        ->and(locationParentReference(locationEntry('pharmacy')))->toBe($moving);

    $path = locationExport(extraMeta: ['location_parent' => '1', 'location_parent_id' => '203']);
    keepLocationExportPosts($path, [201]);
    locationImportTree($path);
    locationImportTree($path);

    expect(locationEntry('main-clinic')->id())->toBe($moving)
        ->and(locationParentReference(locationEntry('main-clinic')))->toBe($parent)
        ->and(locationParentReference(locationEntry('pharmacy')))->toBe($moving);

    $path = locationExport(extraMeta: ['location_parent' => '0', 'location_parent_id' => '203']);
    keepLocationExportPosts($path, [201]);
    locationImportTree($path);

    expect(locationParentReference(locationEntry('main-clinic')))->toBeNull()
        ->and(locationParentReference(locationEntry('pharmacy')))->toBe($moving);
});

it('refuses a parent cycle in a partial export before replacing the saved tree', function (bool $includeChild): void {
    locationImportTree();
    $parent = locationEntry('main-clinic')->id();
    expect(locationParentReference(locationEntry('pharmacy')))->toBe($parent);

    $path = locationExport(extraMeta: ['location_parent' => '1', 'location_parent_id' => '202']);
    keepLocationExportPosts($path, $includeChild ? [201, 202] : [201]);

    expect(fn () => locationImportTree($path))->toThrow(RuntimeException::class, 'parent cycle')
        ->and(locationParentReference(locationEntry('pharmacy')))->toBe($parent)
        ->and(locationParentReference(locationEntry('main-clinic')))->toBeNull();
})->with(['omitted child' => false, 'two explicit moves' => true]);

it('keeps a saved parent when the requested parent is unavailable from the same WordPress site', function (string $requested): void {
    locationImportTree();
    $otherSite = locationEntry('old-annex');
    $otherSite->set('wordpress_source_site', 'other.example.test');
    $otherSite->set('wordpress_source', ['site' => 'other.example.test', 'id' => 203, 'type' => 'post']);

    expect($otherSite->save())->not->toBeFalse();
    $original = locationEntry('main-clinic')->id();

    $path = locationExport(pharmacyMeta: ['location_parent_id' => $requested]);
    keepLocationExportPosts($path, [202]);
    ImportWarningManager::clearWarnings();
    locationImportTree($path);

    expect(locationParentReference(locationEntry('pharmacy')))->toBe($original)
        ->and(ImportWarningManager::getWarnings('content', 'location_values_not_imported'))->toContain([
            'site' => 'default',
            'post_id' => '202',
            'title' => 'Pharmacy',
            'detail' => "location parent {$requested}: no matching location from this WordPress site",
        ]);
})->with(['different WordPress site' => '203', 'missing parent' => '999']);

it('reports a schema repeater count that is not digits, naming the location, the key and the count', function (): void {
    $path = locationExport(pharmacyMeta: ['schema_sameas' => 'two', 'schema_sameas_0_schema_sameas_url' => 'https://unread.test/']);
    keepLocationExportPosts($path, [202]);
    ImportWarningManager::clearWarnings();
    locationImportTree($path);

    expect(ImportWarningManager::getWarnings('content', 'location_values_not_imported'))->toContain([
        'site' => 'default',
        'post_id' => '202',
        'title' => 'Pharmacy',
        'detail' => "schema_sameas: row count 'two' is not digits",
    ])
        ->and(locationEntry('pharmacy')->get('same_as'))->toBeNull();
});

it('reports each value it left out, naming the location', function (): void {
    $output = locationImportRun()['output'];

    $warnings = ImportWarningManager::getWarnings('content', 'location_values_not_imported');

    expect($warnings)->toBe([
        ['site' => 'default', 'post_id' => '201', 'title' => 'Main Clinic', 'detail' => "in-person Thursday has open hours and a closed row; kept the open hours, not the closed row's note 'Closed the third Thursday of each month'"],
        ['site' => 'default', 'post_id' => '201', 'title' => 'Main Clinic', 'detail' => "location_epic_dep_ids row 1: DEP id 'n/a' is not digits"],
        ['site' => 'default', 'post_id' => '201', 'title' => 'Main Clinic', 'detail' => "gmb_cat_location 'physical-therapy-clinic' (Physical Therapy Clinic) has no matching term in google_business_profile_categories; seed it with clinical_locations in its collections"],
        ['site' => 'default', 'post_id' => '201', 'title' => 'Main Clinic', 'detail' => 'gallery image: attachment 7999 was not imported'],
        ['site' => 'default', 'post_id' => '202', 'title' => 'Pharmacy', 'detail' => 'modified hours: the range 2020-07-03 to 2020-07-04 ended before the import'],
        ['site' => 'default', 'post_id' => '203', 'title' => 'Old Annex', 'detail' => "location_hidden: 'maybe' is not 0 or 1"],
        ['site' => 'default', 'post_id' => '203', 'title' => 'Old Annex', 'detail' => "in-person row 0: day 'Funday' is not a weekday"],
        ['site' => 'default', 'post_id' => '203', 'title' => 'Old Annex', 'detail' => "language 'lulamogi' (Lulamogi) has no BCP 47 code"],
        ['site' => 'default', 'post_id' => '203', 'title' => 'Old Annex', 'detail' => "brand_organization 'baptist-health' (Baptist Health) has no third_party brand organization"],
    ])->and($output)->toContain("Location 203 'Old Annex': location_hidden: 'maybe' is not 0 or 1; not imported.")
        ->and(locationEntry('old-annex')->get('hidden_query'))->toBeNull();
});

it('reports the description, service line, language and schema values it left out, and links a building complex without a note', function (): void {
    // A building complex, which is linked with no note
    $complex = BlueprintFacade::make('building_complex');
    $complex->setNamespace('collections.points_of_interest');
    $complex->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]);
    $complex->save();

    // The collection's blueprints were read when the first building was saved
    Blink::flush();

    $campus = EntryFacade::make();

    if (! $campus instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $campus->collection('points_of_interest');
    $campus->blueprint('building_complex');
    $campus->locale('default');
    $campus->id('facility-campus');
    $campus->slug('campus');
    $campus->data(['title' => 'Campus']);
    $campus->save();

    // The pharmacy is a child, so it holds a facility only where it overrides its parent's
    $path = locationExport(pharmacyMeta: [
        'location_address_override_parent' => '1',
        'location_address_override_parent_facility' => '1',
        'location_about' => '<p>About.</p><h3>Empty</h3>',
        'location_service_line' => '99999',
        'location_interpreter_languages' => '99998',
        'schema_google_cid' => 'abc',
    ]);
    $xml = str_replace('<wp:post_name>pharmacy</wp:post_name>', '<wp:post_name>pharmacy</wp:post_name><category domain="building" nicename="campus"><![CDATA[Campus]]></category>', LocalFile::get($path), $replacements);
    expect($replacements)->toBe(1);
    LocalFile::put($path, $xml);

    $output = locationImportRun(path: $path)['output'];

    $details = static fn (string $type): array => array_column(array_filter(
        ImportWarningManager::getWarnings('content', $type),
        static fn (mixed $warning): bool => \is_array($warning) && ($warning['post_id'] ?? null) === '202'
    ), 'detail');

    expect($details('location_values_not_imported'))->toContain(
        "location_about: the heading 'Empty' has no text under it",
        'location_service_line: term 99999 is not in the export',
        "location_interpreter_languages: term '99998' is not in the export",
        "schema_google_cid: 'abc' is not digits",
    )->and($details('location_values_to_check'))->toBe([])
        ->and($output)->not->toContain("building 'campus'")
        ->and(locationEntry('pharmacy')->get('facility'))->toBe('facility-campus');
});

it('reports a modified-hours range that runs more than ten years as a value to check', function (): void {
    $modified = 'location_hours_group_location_modified_hours';
    $path = locationExport(pharmacyMeta: [
        "{$modified}_start_date" => '20300703',
        "{$modified}_end_date" => '21300703',
    ]);

    $output = locationImportRun(path: $path)['output'];

    $details = array_column(array_filter(
        ImportWarningManager::getWarnings('content', 'location_values_to_check'),
        static fn (mixed $warning): bool => \is_array($warning) && ($warning['post_id'] ?? null) === '202'
    ), 'detail');

    expect($details)->toHaveCount(1)
        ->and($details[0])->toContain('the range 2030-07-03 to 2130-07-03 ends more than ten years after it starts')
        ->and($output)->toContain("Location 202 'Pharmacy': modified hours: the range 2030-07-03 to 2130-07-03 ends more than ten years after it starts; imported as written, and the end year may be mistyped.".PHP_EOL);
});

it('leaves an existing location alone under "Skip matching files", keeping it in the tree', function (): void {
    locationImportRun();
    $before = locationEntry('main-clinic')->get('phone');

    $second = locationImportRun(entryBehavior: 'Skip matching files');

    expect(locationEntry('main-clinic')->get('phone'))->toBe($before)
        ->and($second['output'])->toContain('already exists')
        ->and(locationPageRow($second['pageData'], 202)['parent'] ?? null)->toBe('201');
});

it('replaces the location fields it writes on an overwrite, blank values included, and keeps one it does not (#818, #1199)', function (?string $blank): void {
    locationImportRun(path: locationExport(extraMeta: [
        'location_hidden' => '1',
        'location_appointment' => '<p>Call before arriving.</p>',
        'location_building_floor' => '3',
    ]));

    $original = locationEntry('main-clinic');
    $original->set('system_closures', 'suppress');
    $original->set('address', [...locationFieldArray($original->get('address')), 'street_address_2' => 'Suite 300']);

    expect($original->save())->not->toBeFalse();

    $path = locationEntryPath($original);
    $read = static fn (): array => YAML::parse(LocalFile::get($path));
    $before = $read();
    $beforeAddress = locationFieldArray($before['address']);

    $blankFields = [
        'location_phone' => 'phone',
        'location_url' => 'external_website_url',
        'location_appointment' => 'setting_up_appointment_info',
        'location_about' => 'about',
        'location_phone_numbers' => 'phone_additional',
        'location_hours_group_location_hours' => 'regular_hours',
        'location_hours_group_location_modified_hours' => 'special_hours',
    ];

    foreach ($blankFields as $handle) {
        expect($before[$handle] ?? null)->not->toBeEmpty();
    }
    expect($before['hidden_query'])->toBeTrue()
        ->and($before['facility_level'])->toBe('3')
        ->and($beforeAddress['postal_code'])->toBe('72205');

    locationImportRun(path: locationExport(extraMeta: [
        ...array_fill_keys(array_keys($blankFields), $blank),
        'location_zip' => $blank,
        'location_city' => 'North Little Rock',
        'location_hidden' => '0',
        'location_building_floor' => '0',
    ]));

    $after = $read();
    $afterAddress = locationFieldArray($after['address']);
    expect(locationEntry('main-clinic')->id())->toBe($original->id())
        ->and($afterAddress['city'])->toBe('North Little Rock')
        ->and($afterAddress)->not->toHaveKey('street_address_2')
        ->and($afterAddress['postal_code'] ?? '')->toBe('')
        ->and($after['hidden_query'])->toBeFalse()
        ->and($after['facility_level'])->toBe('false')
        ->and($after['system_closures'] ?? null)->toBe('suppress');

    foreach ($blankFields as $handle) {
        expect($after[$handle] ?? null)->toBeEmpty();
    }
})->with(['empty' => [''], 'missing' => [null], 'whitespace' => [" \t "], 'nonbreaking spaces' => ["\u{00A0}"]]);

it('replaces saved hours and locally authored notices with the hours WordPress holds on an overwrite (#818)', function (): void {
    locationImportRun();
    $original = locationEntry('main-clinic');
    $holiday = [
        'id' => 'audithol',
        'type' => 'holiday',
        'enabled' => true,
        'title' => 'New Year',
        'rules' => [['type' => 'single', 'date' => '2027-01-01', 'status' => 'closed']],
    ];
    $original->set('special_hours', [...locationFieldArray($original->get('special_hours')), $holiday]);
    expect($original->get('regular_hours'))->not->toBeEmpty()
        ->and($original->save())->not->toBeFalse();

    $telemedicine = 'location_hours_group_location_telemed_modified_hours';
    locationImportRun(path: locationExport(extraMeta: [
        'location_hours_group_location_hours' => '',
        'location_hours_group_location_modified_hours' => '',
        'location_hours_group_location_telemed_query' => '1',
        'location_hours_group_location_telemed_24_7' => '1',
        "{$telemedicine}_query" => '1',
        "{$telemedicine}_start_date" => date('Ymd', strtotime('+1 day')),
        "{$telemedicine}_reason" => '<p>Call before a video visit.</p>',
    ]));

    $saved = locationEntry('main-clinic');
    $weekly = locationFieldArray($saved->get('regular_hours'));
    $special = locationFieldArray($saved->get('special_hours'));
    expect($weekly)->toHaveCount(1)
        ->and(locationFieldArray($weekly[0])['service_mode'])->toBe('telemedicine')
        ->and($special)->toHaveCount(1)
        ->and(locationFieldArray($special[0])['telemedicine_note_only'])->toBeTrue();

    locationImportRun(path: locationExport(extraMeta: [
        'location_hours_group_location_hours' => '',
        'location_hours_group_location_modified_hours' => '0',
        'location_hours_group_location_telemed_query' => '0',
    ]));

    $disabled = locationEntry('main-clinic');
    expect($disabled->get('telemed_query'))->toBeFalse()
        ->and($disabled->get('regular_hours'))->toBeNull()
        ->and($disabled->get('special_hours'))->toBeNull();
});

it('writes no field for a deselected value on a first import', function (): void {
    $path = locationExport();
    $xml = str_replace(
        '<category domain="building" nicename="education-building-ii"><![CDATA[Education Building II]]></category>',
        '<category domain="building" nicename="_none"><![CDATA[None]]></category>',
        LocalFile::get($path),
        $replacements
    );
    expect($replacements)->toBe(1);
    LocalFile::put($path, $xml);

    locationImportRun(path: $path);

    $stored = YAML::parse(LocalFile::get(locationEntryPath(locationEntry('main-clinic'))));
    expect($stored)->not->toHaveKey('facility')
        ->and($stored)->toHaveKey('phone');
});

it('clears an explicitly deselected specialty on a rerun', function (): void {
    locationImportRun();
    $original = locationEntry('main-clinic');
    expect($original->get('schema_medicalspecialty'))->toBe(['Musculoskeletal']);

    locationImportRun(path: locationExport(extraMeta: ['schema_medicalspecialty_multiple' => serialize(['0'])]));

    $saved = locationEntry('main-clinic');
    expect($saved->id())->toBe($original->id())
        ->and(YAML::parse(LocalFile::get(locationEntryPath($saved))))->not->toHaveKey('schema_medicalspecialty');
});

it('keeps a facility added by hand, its answer and its floor, through two imports when WordPress names no building (#1347)', function (string $category, ?string $query, ?string $floor): void {
    $path = locationBuildingExport($category, ['location_building_query' => $query, 'location_building_floor' => $floor]);
    locationImportRun(path: $path);
    $entry = locationEntry('main-clinic');
    $kept = ['facility' => 'facility-by-hand', 'facility_query' => true, 'facility_level' => '3'];

    foreach ($kept as $handle => $value) {
        $entry->set($handle, $value);
    }

    expect($entry->save())->not->toBeFalse();

    for ($run = 1; $run <= 2; $run++) {
        locationImportRun(path: $path);

        expect(locationFacilityFields('main-clinic'))->toBe($kept);
    }
})->with([
    'no term' => ['', null, null],
    'the no-building term' => ['<category domain="building" nicename="_none"><![CDATA[None]]></category>', '0', '0'],
    'the no-building term with the switch on' => ['<category domain="building" nicename="_none"><![CDATA[None]]></category>', '1', '2'],
]);

it('gives a new location with no building the values WordPress has (#1347)', function (): void {
    locationImportRun(path: locationBuildingExport('<category domain="building" nicename="_none"><![CDATA[None]]></category>', ['location_building_query' => '0', 'location_building_floor' => '0']));

    expect(locationFacilityFields('main-clinic'))->toBe(['facility' => null, 'facility_query' => false, 'facility_level' => 'false']);
});

it('replaces a facility added by hand with the building WordPress names (#1347)', function (): void {
    $path = locationExport(extraMeta: ['location_building_query' => '1', 'location_building_floor' => '2']);
    locationImportRun(path: $path);
    $entry = locationEntry('main-clinic');
    $entry->set('facility', 'facility-by-hand');
    $entry->set('facility_query', false);
    $entry->set('facility_level', '3');
    expect($entry->save())->not->toBeFalse();

    locationImportRun(path: $path);

    expect(locationFacilityFields('main-clinic'))->toBe(['facility' => 'facility-ed2', 'facility_query' => true, 'facility_level' => '2']);
});

it('keeps the facility when the building WordPress names has no entry, and still reports it (#1347)', function (): void {
    $path = locationBuildingExport('<category domain="building" nicename="lost-tower"><![CDATA[Lost Tower]]></category>', ['location_building_query' => '1', 'location_building_floor' => '2']);
    locationImportRun(path: $path);
    $entry = locationEntry('main-clinic');
    $entry->set('facility', 'facility-by-hand');
    $entry->set('facility_level', '3');
    expect($entry->save())->not->toBeFalse();
    ImportWarningManager::clearWarnings();

    $run = locationImportRun(path: $path);

    // The floor is the one WordPress gives for the building it names
    expect(locationFacilityFields('main-clinic'))->toBe(['facility' => 'facility-by-hand', 'facility_query' => true, 'facility_level' => '2'])
        ->and($run['output'])->toContain("building 'lost-tower' (Lost Tower) has no facilities entry");
});

it('keeps a child\'s own facility only when WordPress names no building for it (#1347)', function (string $category, array $switches, ?string $expected): void {
    /** @var array<string, string> $switches */
    $path = locationExport(pharmacyMeta: $switches, pharmacyCategories: "  {$category}\n");
    locationImportRun(path: $path);
    $entry = locationEntry('pharmacy');
    $entry->set('facility', 'facility-by-hand');
    expect($entry->save())->not->toBeFalse();

    locationImportRun(path: $path);

    expect(locationEntry('pharmacy')->get('facility'))->toBe($expected);
})->with([
    'no building named' => ['', [], 'facility-by-hand'],
    'a building named, taken from the parent' => ['<category domain="building" nicename="lost-tower"><![CDATA[Lost Tower]]></category>', [], null],
    'an unmatched building of its own' => ['<category domain="building" nicename="lost-tower"><![CDATA[Lost Tower]]></category>', ['location_address_override_parent' => '1', 'location_address_override_parent_facility' => '1'], 'facility-by-hand'],
    'a matched building of its own' => ['<category domain="building" nicename="education-building-ii"><![CDATA[Education Building II]]></category>', ['location_address_override_parent' => '1', 'location_address_override_parent_facility' => '1'], 'facility-ed2'],
]);

it('drops a parking inheritance set by hand when an overwrite finds a body of formatting only (#818)', function (string $blank): void {
    locationImportRun();
    $original = locationEntry('main-clinic');
    $original->set('parking_instructions_inherit_query', true);

    expect($original->save())->not->toBeFalse();

    $run = locationImportRun(path: locationExport(extraMeta: ['location_parking' => $blank]));

    expect($run['converted'])->not->toContain($blank)
        ->and(locationEntry('main-clinic')->get('parking_instructions_inherit_query'))->toBeNull();
})->with(['<p>&nbsp;<br></p>', '<p><span>&nbsp;</span></p>', '<p>&#160; &#x200B;</p>']);

it('replaces a populated list on a rerun without carrying over old rows', function (): void {
    locationImportRun(path: locationExport(extraMeta: [
        'location_phone_numbers' => '2',
        'location_phone_numbers_1_location_appointments_text' => 'Old line',
        'location_phone_numbers_1_location_appointments_phone' => '501-555-0103',
    ]));
    $original = locationEntry('main-clinic');
    expect($original->get('phone_additional'))->toHaveCount(2);

    locationImportRun(path: locationExport(extraMeta: [
        'location_phone_numbers_0_location_appointments_text' => 'New line',
        'location_phone_numbers_0_location_appointments_phone' => '501-555-0104',
    ]));

    $saved = locationEntry('main-clinic');
    $list = locationFieldArray($saved->get('phone_additional'));
    $row = locationFieldArray($list[0]);
    expect($saved->id())->toBe($original->id())
        ->and($list)->toHaveCount(1)
        ->and($row['text'])->toBe('New line')
        ->and($row['phone'])->toBe('+15015550104');
});

it('keeps the title, URL, slug and published state when the rerun has no values for them', function (): void {
    locationImportRun();
    $original = locationEntry('main-clinic');
    $path = locationExport(phone: '501-555-0109');
    $xml = LocalFile::get($path);
    $metadata = "  <title>Main Clinic</title>\n  <link>https://example.test/location/main-clinic/</link>\n  <wp:post_id>201</wp:post_id>\n  <wp:post_name>main-clinic</wp:post_name>\n  <wp:post_date>2025-02-14 09:00:00</wp:post_date>\n  <wp:post_modified>2025-02-20 10:30:00</wp:post_modified>\n  <wp:status>publish</wp:status>";
    $xml = str_replace($metadata, "  <title>   </title>\n  <wp:post_id>201</wp:post_id>\n  <wp:status>   </wp:status>", $xml, $replacements);
    expect($replacements)->toBe(1);
    LocalFile::put($path, $xml);

    locationUrlMapReset();
    $run = locationImportRun(path: $path);

    $saved = locationEntry('main-clinic');
    expect(locationPageRow($run['pageData'], 201)['link'] ?? null)->toBe('https://example.test/location/main-clinic/')
        ->and(locationUrlMap())->toMatchArray(['https://example.test/location/main-clinic/' => '201'])
        ->and($saved->id())->toBe($original->id())
        ->and($saved->get('title'))->toBe('Main Clinic')
        ->and($saved->get('original_wordpress_url'))->toBe('https://example.test/location/main-clinic/')
        ->and($saved->published())->toBeTrue()
        ->and($saved->get('phone'))->toBe('+15015550109');
});

it('does not report a location it overwrote as refused (#817)', function (): void {
    locationImportRun();

    $output = locationImportRun()['output'];

    expect($output)->toContain("Created entry '")
        ->and(ImportWarningManager::getWarnings('content', 'overwrite_refused'))->toBe([]);
});

it('keeps the saved location when a reimport save is refused', function (): void {
    locationImportRun();
    $original = locationEntry('main-clinic');
    $path = locationEntryPath($original);
    $contents = LocalFile::get($path);
    expect($contents)->toContain('+15015550100');

    Event::listen(EntrySaving::class, static fn (EntrySaving $event): ?bool => $event->entry instanceof Entry && $event->entry->get('phone') === '+15015550109'
        ? false
        : null);

    $output = new BufferedOutput;
    $run = locationImportRun(
        path: locationExport(phone: '501-555-0109'),
        output: $output
    );

    expect(locationEntry('main-clinic')->id())->toBe($original->id())
        ->and(locationEntry('main-clinic')->get('phone'))->toBe('+15015550100')
        ->and(LocalFile::get($path))->toBe($contents)
        ->and($run['output'])->not->toContain("Created entry 'main-clinic'")
        ->and(ImportFailures::failures('location'))->toHaveCount(1)
        ->and(ImportFailures::failures('location')[0]['slug'] ?? null)->toBe('main-clinic');
});

it('reports a location that fails to save and imports the others (#909)', function (): void {
    Event::listen(EntrySaving::class, static fn (EntrySaving $event): ?bool => $event->entry instanceof Entry && $event->entry->slug() === 'pharmacy'
        ? false
        : null);

    $run = locationImportRun();

    expect(ImportFailures::failures('location'))->toBe([[
        'slug' => 'pharmacy',
        'post_id' => '202',
        'message' => "Could not save location 'pharmacy' in Statamic. A listener refused the save.",
    ]])
        ->and(ImportFailures::hasFailures())->toBeTrue()
        ->and($run['output'])->toContain("Location 'pharmacy' (post 202) was not imported: Could not save location 'pharmacy' in Statamic. A listener refused the save.")
        ->and(locationEntry('main-clinic')->get('phone'))->toBe('+15015550100')
        ->and(locationEntry('old-annex')->slug())->toBe('old-annex')
        ->and(locationPageRow($run['pageData'], 201)['entry'] ?? null)->toBeString()
        ->and($run['pageData'])->not->toHaveKey('202');

    $output = new BufferedOutput;
    ImportFailures::display($output);

    expect($output->fetch())->toContain('1 of 3 location items attempted could not be written:')
        ->toContain("  - pharmacy (post 202): Could not save location 'pharmacy' in Statamic. A listener refused the save.");
});

it('updates the existing location when its WordPress URL changes', function (array $stored): void {
    locationImportRun();
    $original = locationEntry('main-clinic');

    // Leave only the source keys the case names, as an earlier import or the backfill would
    foreach (['wordpress_source', 'wordpress_source_site', 'wordpress_post_id'] as $key) {
        $original->remove($key);
    }

    foreach ($stored as $key => $value) {
        $original->set((string) $key, $value);
    }

    $original->save();

    $path = locationEntryPath($original);
    expect(LocalFile::exists($path))->toBeTrue();

    $run = locationImportRun(path: locationExport(slug: 'renamed-clinic', phone: '501-555-0109'));

    $updated = locationEntry('renamed-clinic');
    expect($updated->id())->toBe($original->id())
        ->and($updated->get('phone'))->toBe('+15015550109')
        ->and($updated->get('original_wordpress_url'))->toBe('https://example.test/location/renamed-clinic/')
        ->and(LocalFile::exists($path))->toBeFalse()
        ->and(LocalFile::exists(locationEntryPath($updated)))->toBeTrue()
        ->and(locationPageRow($run['pageData'], 201)['entry'])->toBe($original->id())
        ->and(locationPageRow($run['pageData'], 202)['parent'])->toBe('201')
        // An updated entry carries the stamp too, including one saved before it had a site key (#942)
        ->and($updated->get('wordpress_source'))->toBe(['site' => 'example.test', 'id' => 201, 'type' => 'post'])
        ->and($updated->get('wordpress_source_site'))->toBe('example.test');
})->with([
    'holding only wordpress_source (#990)' => [['wordpress_source' => ['site' => 'example.test', 'id' => 201, 'type' => 'post']]],
    'holding only wordpress_post_id (#990)' => [['wordpress_post_id' => 201]],
    'holding the bare id and the older site key' => [['wordpress_post_id' => 201, 'wordpress_source_site' => 'example.test']],
    'holding every key' => [['wordpress_post_id' => 201, 'wordpress_source_site' => 'example.test', 'wordpress_source' => ['site' => 'example.test', 'id' => 201, 'type' => 'post']]],
]);

it('restores the original location if writing the replacement only saves part of the file', function (string $slug): void {
    locationImportRun();
    $original = locationEntry('main-clinic');
    $path = locationEntryPath($original);
    $replacementPath = \dirname($path)."/{$slug}.md";
    $contents = LocalFile::get($path);
    $permissions = LocalFile::chmod($path);

    File::partialMock()->shouldReceive('put')
        ->with($replacementPath, Mockery::type('string'))
        ->once()
        ->andReturnUsing(static function (string $path, string $contents): bool {
            LocalFile::put($path, \substr($contents, 0, 30));

            return false;
        });

    locationImportRun(path: locationExport(slug: $slug, phone: '501-555-0109'));

    expect(ImportFailures::failures('location')[0]['message'] ?? null)->toContain("Could not save location '{$slug}'")
        ->and(LocalFile::get($path))->toBe($contents)
        ->and(LocalFile::chmod($path))->toBe($permissions)
        ->and(LocalFile::exists($replacementPath))->toBe($slug === 'main-clinic')
        ->and(locationEntry('main-clinic')->get('phone'))->toBe('+15015550100');
})->with(['same path' => 'main-clinic', 'new path' => 'renamed-clinic']);

it('does not reuse an entry for the same post ID from a different WordPress blog', function (): void {
    locationImportRun();
    $original = locationEntry('main-clinic');

    $second = locationImportRun(path: locationExport(phone: '501-555-0109', blogUrl: 'https://example.test/branch'));
    $entryId = locationPageRow($second['pageData'], 201)['entry'];
    $other = EntryFacade::find($entryId);
    $preserved = EntryFacade::find($original->id());
    \assert($other instanceof Entry);
    \assert($preserved instanceof Entry);

    expect($other->id())->not->toBe($original->id())
        ->and($other->get('phone'))->toBe('+15015550109')
        ->and($other->get('original_wordpress_url'))->toBe('https://example.test/branch/location/main-clinic/')
        ->and($preserved->get('phone'))->toBe('+15015550100');
});

it('keeps explicit copies separate when the original is replaced', function (): void {
    locationImportRun();
    $original = locationEntry('main-clinic');
    $original->set('system_closures', 'suppress');

    expect($original->save())->not->toBeFalse();
    $originalId = $original->id();
    $copyRun = locationImportRun(entryBehavior: 'Create an additional file');
    $copyId = locationPageRow($copyRun['pageData'], 201)['entry'];
    expect($copyId)->not->toBe($originalId);

    locationImportRun(path: locationExport(slug: 'renamed-clinic', phone: '501-555-0109'));

    $copy = EntryFacade::find($copyId);
    \assert($copy instanceof Entry);
    expect(locationEntry('renamed-clinic')->id())->toBe($originalId)
        ->and(locationEntry('renamed-clinic')->get('phone'))->toBe('+15015550109')
        ->and(locationEntry('renamed-clinic')->get('system_closures'))->toBe('suppress')
        ->and($copy->get('phone'))->toBe('+15015550100')
        ->and($copy->get('system_closures'))->toBeNull();
});

it('restores the old path if a listener fails after the renamed location was written', function (): void {
    locationImportRun();
    $original = locationEntry('main-clinic');
    $path = locationEntryPath($original);
    $newPath = \dirname($path).'/renamed-clinic.md';
    $contents = LocalFile::get($path);

    Event::listen(EntrySaved::class, static function (EntrySaved $event) use ($newPath): void {
        if ($event->entry instanceof Entry && $event->entry->slug() === 'renamed-clinic') {
            expect(LocalFile::exists($newPath))->toBeTrue();

            throw new RuntimeException('Location save listener failed.');
        }
    });

    locationImportRun(path: locationExport(slug: 'renamed-clinic'));

    expect(ImportFailures::failures('location')[0]['message'] ?? null)->toBe('Location save listener failed.')
        ->and(LocalFile::get($path))->toBe($contents)
        ->and(LocalFile::exists($newPath))->toBeFalse()
        ->and(locationEntry('main-clinic')->id())->toBe($original->id());
});

it('restores a nested location file if Statamic moved it before the save failed', function (): void {
    $original = EntryFacade::make();
    \assert($original instanceof Entry);
    $original->id('nested-location');
    $original->collection('clinical_locations');
    $original->locale('default');
    $original->slug('main-clinic');
    $original->data([
        'blueprint' => 'location',
        'title' => 'Main Clinic',
        'wordpress_post_id' => 201,
        'original_wordpress_url' => 'https://example.test/location/main-clinic/',
    ]);
    $canonicalPath = locationEntryPath($original);
    $nestedPath = \dirname($canonicalPath).'/nested/main-clinic.md';
    LocalFile::ensureDirectoryExists(\dirname($nestedPath));
    $contents = $original->fileContents();
    \assert(\is_string($contents));
    LocalFile::put($nestedPath, $contents);
    Stache::clear();
    expect(locationEntryPath(locationEntry('main-clinic')))->toBe($nestedPath);

    Event::listen(EntrySaved::class, static function (EntrySaved $event) use ($canonicalPath): void {
        if ($event->entry instanceof Entry && $event->entry->id() === 'nested-location') {
            expect(LocalFile::exists($canonicalPath))->toBeTrue();

            throw new RuntimeException('Location save listener failed.');
        }
    });

    locationImportRun();

    expect(ImportFailures::failures('location')[0]['message'] ?? null)->toBe('Location save listener failed.')
        ->and(LocalFile::get($nestedPath))->toBe($contents)
        ->and(LocalFile::exists($canonicalPath))->toBeFalse()
        ->and(locationEntryPath(locationEntry('main-clinic')))->toBe($nestedPath);
});

it('does not move a renamed location over an occupied path', function (): void {
    locationImportRun();
    $original = locationEntry('main-clinic');
    $pharmacy = locationEntry('pharmacy');

    locationImportRun(path: locationExport(slug: 'pharmacy'));

    expect(ImportFailures::failures('location')[0]['message'] ?? null)->toContain("Could not move location 'pharmacy'")
        ->and(locationEntry('main-clinic')->id())->toBe($original->id())
        ->and(locationEntry('pharmacy')->id())->toBe($pharmacy->id());
});

it('imports the migration API fixture locations as captured, reporting each value a field refuses', function (): void {
    $run = locationImportRun(path: MigrationApiFixtures::wxr(['location' => [MigrationApiFixtures::record('posts/location', [], 0), MigrationApiFixtures::record('posts/location', [], 1)]]));

    $reported = static fn (string $postId): array => array_column(array_filter(
        ImportWarningManager::getWarnings('content', 'location_values_not_imported'),
        static fn (mixed $warning): bool => is_array($warning) && ($warning['post_id'] ?? null) === $postId
    ), 'detail');

    // Both records import, keeping only the values their fields accept
    expect(array_keys($run['pageData']))->toBe([1001, 1002])
        ->and(locationEntry('example-location-1')->get('title'))->toBe('Example Location 1')
        ->and(locationEntry('example-location-1')->get('wordpress_source'))->toMatchArray(['id' => 1001, 'type' => 'post'])
        ->and(array_filter(
            ['fax', 'closing_query', 'location_types', 'portals', 'regions', 'facility'],
            static fn (string $handle): bool => locationEntry('example-location-1')->get($handle) !== null
        ))->toBe([])
        // A choice field holds one of its declared choices, so it imports (#776)
        ->and(locationEntry('example-location-1')->get('hidden_query'))->not->toBeNull()
        ->and(locationEntry('example-location-1')->get('alert_modification'))->not->toBeNull()
        ->and(locationEntry('example-location-2')->get('wordpress_source'))->toMatchArray(['id' => 1002, 'type' => 'post'])
        // The Press Ganey id is plain text, so the placeholder imports as written (#863)
        ->and(locationPressGaneyItems(locationEntry('example-location-1')))->toBe(['example location_press_ganey_ids_0_location_press_ganey_id_item 1'])
        ->and(ImportWarningManager::getWarnings('content', 'location_values_to_check'))->toBe([])
        // Every placeholder value a field refuses is reported, naming its key
        // Each repeater row the importer reads is reached, and its placeholder values reported (#776)
        ->and($reported('1001'))->toBe([
            "location_scheduling_query: 'example location_scheduling_query 1' is not 0 or 1",
            "location_closing: 'example location_closing 1' is not 0 or 1",
            "location_phone: 'example location_phone 1' is not a U.S. phone number",
            "location_ac_appointments_primary: 'example location_ac_appointments_primary 1' is not a U.S. phone number",
            "location_ac_appointments_specialty: 'example location_ac_appointments_specialty 1' is not a U.S. phone number",
            "location_new_appointments_phone: 'example location_new_appointments_phone 1' is not a U.S. phone number",
            "location_return_appointments_phone: 'example location_return_appointments_phone 1' is not a U.S. phone number",
            "location_fax: 'example location_fax 1' is not a U.S. phone number",
            "location_building_floor: 'a:1:{i:0;s:1:\"0\";}' is not a floor the facility level offers",
            'location_map: the map holds no latitude and longitude',
            "location_closing_date: 'example location_closing_date 1' is not a date",
            "location_reopen_date: 'example location_reopen_date 1' is not a date",
            'in-person row 0: Sunday is open without an opening and closing time',
            'telemedicine row 0: Sunday is open without an opening and closing time',
            'modified hours group 0 row 0: Sunday is open without an opening and closing time',
            'telemedicine modified hours row 0: Sunday is open without an opening and closing time',
            "location_phone_numbers row 0: 'example location_phone_numbers_0_location_appointments_phone 1' is not a U.S. phone number",
            "location_npi row 0: 'example location_npi_0_location_npi_item 1' is not a ten-digit NPI",
            "location_epic_dep_ids row 0: DEP id 'example location_epic_dep_ids_0_location_epic_dep_id_item 1' is not digits",
            "location_scheduling_options row 0: DEP id 'example location_scheduling_options_0_location_scheduling_dep 1' is not digits",
            "gmb_cat_location 'example-location-1' (Example Location 1) has no matching term in google_business_profile_categories; seed it with clinical_locations in its collections",
            "location_type 'example-location-1' (Example Location 1): the location_types taxonomy does not exist",
            "portal 'example-location-1' (Example Location 1): the portals taxonomy does not exist",
            "region 'example-location-1' (Example Location 1) has no matching term in regions",
            "building 'example-location-1' (Example Location 1) has no facilities entry",
            "location_service_line: 'example location_service_line 1' is not a list of term ids",
            "schema_google_cid: 'example schema_google_cid 1' is not digits",
            "schema_brandorg 'example schema_brandorg 1' is set while schema_brandorg_query is off, so it is not linked",
            'wayfinding photo: attachment example location_wayfinding_photo 1 was not imported',
            "location_photo_gallery: 'example location_photo_gallery 1' is not a list of attachment ids",
            // The fixture's links are placeholders, not post ids (#700)
            "physician_locations: 'example physician_locations 1' is not a list of post ids",
            "location_expertise: 'example location_expertise 1' is not a list of post ids",
            "location_conditions_cpt: 'example location_conditions_cpt 1' is not a list of post ids",
            "location_treatments_cpt: 'example location_treatments_cpt 1' is not a list of post ids",
            "location_clinical_resources: 'example location_clinical_resources 1' is not a list of post ids",
        ])
        ->and($reported('1002'))->toHaveCount(35);
});

/**
 * A class whose wakeup is recorded, to show an unserialized gallery builds no object.
 */
final class LocationGalleryWakeup
{
    /**
     * Whether an instance woke.
     */
    public static bool $woke = false;

    /**
     * Whether an instance woke since the flag was cleared.
     */
    public static function woke(): bool
    {
        return self::$woke;
    }

    /**
     * Record the wakeup.
     */
    public function __wakeup(): void
    {
        self::$woke = true;
    }
}

it('links a location to the entries its WordPress post links to, in WordPress order, reporting a post that never imports (#700)', function (): void {
    locationLinkTarget('people', 902, 'person-902');
    locationLinkTarget('people', 901, 'person-901');
    locationLinkTarget('clinical_expertise', 911, 'expertise-911');
    locationLinkTarget('clinical_conditions', 921, 'condition-921');
    locationLinkTarget('clinical_services', 931, 'treatment-931');
    locationLinkTarget('clinical_resources', 941, 'resource-941');

    locationImportRun(path: locationExport(extraMeta: locationLinkMeta()));

    // The post with no entry waits for the final pass, so nothing is reported yet
    $before = locationLinkWarnings();
    $output = new BufferedOutput;

    // The run read clinical resource 949, and it did not import (#816)
    UnresolvedFindADocLinks::recordPost('clinical_resources', 'default', '949');
    DeferredClinicalResourceLinks::resolve('default', $output);
    UnresolvedFindADocLinks::resolve('default', $output);
    $entry = locationEntry('main-clinic');

    expect($entry->get('physician_locations'))->toBe(['person-902', 'person-901'])
        ->and($entry->get('expertise'))->toBe(['expertise-911'])
        ->and($entry->get('conditions'))->toBe(['condition-921'])
        ->and($entry->get('treatments'))->toBe(['treatment-931'])
        ->and($entry->get('clinical_resources'))->toBe(['resource-941'])
        ->and($before)->toBe([])
        ->and(locationLinkWarnings())->toBe([['site' => 'default', 'post_id' => '201', 'title' => 'Main Clinic', 'detail' => 'location_clinical_resources: post 949 has no clinical_resources entry']])
        ->and($output->fetch())->toContain("Location 201 'Main Clinic': location_clinical_resources: post 949 has no clinical_resources entry; not imported.");
});

it('links a large location without asking any person for a blueprint, and times its stages (#907)', function (): void {
    // The shape of the location that held a pilot import for 28 minutes: hundreds of postmeta rows, and
    // links into a collection whose lookup has not been built in this process
    foreach (range(1001, 1060) as $postId) {
        locationLinkTarget('people', $postId, "person-{$postId}");
    }

    SourceIndexes::forget('people');
    $asked = [];
    Event::listen(EntryBlueprintFound::class, static function (EntryBlueprintFound $event) use (&$asked): void {
        $asked[] = $event->entry instanceof Entry ? $event->entry->collectionHandle() : null;
    });

    $links = array_map(strval(...), range(1060, 1031));
    $rows = array_fill_keys(array_map(static fn (int $row): string => "unused_location_row_{$row}", range(1, 450)), 'value');
    $run = locationImportRun(path: locationExport(extraMeta: [...$rows, 'physician_locations' => serialize($links)]), output: new BufferedOutput(OutputInterface::VERBOSITY_VERBOSE));

    expect(locationEntry('main-clinic')->get('physician_locations'))->toBe(array_map(static fn (string $postId): string => "person-{$postId}", $links))
        // The saves ask the locations, so the listener hears an entry that is asked
        ->and($asked)->toContain('clinical_locations')->not->toContain('people')
        ->and($run['output'])->toMatch("/Location 'main-clinic' took [0-9.]+ s: finding the saved entry [0-9.]+ s, fields and terms [0-9.]+ s, images [0-9.]+ s, links [0-9.]+ s, rich text [0-9.]+ s, save [0-9.]+ s, the rest [0-9.]+ s/");
});

it('finishes a link to a post imported after the location, keeping a link the host added from the other side (#700)', function (): void {
    locationImportRun(path: locationExport(extraMeta: ['physician_locations' => serialize(['903', '904'])]));

    // The providers import after the location, and one provider's own import links it from its side
    locationLinkTarget('people', 904, 'person-904');
    locationLinkTarget('people', 903, 'person-903');
    $saved = locationEntry('main-clinic');
    $saved->set('physician_locations', ['person-other', 'person-904']);

    expect($saved->save())->not->toBeFalse();

    DeferredClinicalResourceLinks::resolve('default', new BufferedOutput);

    expect(locationEntry('main-clinic')->get('physician_locations'))->toBe(['person-903', 'person-904', 'person-other'])
        ->and(locationLinkWarnings())->toBe([])
        ->and(DeferredClinicalResourceLinks::all())->toBe([]);
});

it('replaces its links on an overwrite, dropping one WordPress removed and one added from the other side (#818)', function (): void {
    locationLinkTarget('people', 901, 'person-901');
    locationLinkTarget('people', 902, 'person-902');
    locationImportRun(path: locationExport(extraMeta: ['physician_locations' => serialize(['902', '901'])]));

    $saved = locationEntry('main-clinic');
    expect($saved->get('physician_locations'))->toBe(['person-902', 'person-901']);
    $saved->set('physician_locations', ['person-902', 'person-901', 'person-other']);

    expect($saved->save())->not->toBeFalse();

    locationImportRun(path: locationExport(extraMeta: ['physician_locations' => serialize(['901'])]));

    expect(locationEntry('main-clinic')->get('physician_locations'))->toBe(['person-901'])
        ->and(DeferredClinicalResourceLinks::all())->toBe([]);
});

it('clears its links on an overwrite when WordPress holds none (#818)', function (): void {
    locationLinkTarget('people', 901, 'person-901');
    locationImportRun(path: locationExport(extraMeta: ['physician_locations' => serialize(['901'])]));

    locationImportRun(path: locationExport(extraMeta: ['physician_locations' => '']));

    expect(locationEntry('main-clinic')->get('physician_locations'))->toBeNull();
});

it('finishes a link to a post imported later in an overwrite run, after dropping the one WordPress removed (#818)', function (): void {
    locationLinkTarget('people', 901, 'person-901');
    locationImportRun(path: locationExport(extraMeta: ['physician_locations' => serialize(['901'])]));

    // The rerun drops 901 and links 905, whose provider imports after the location
    locationImportRun(path: locationExport(extraMeta: ['physician_locations' => serialize(['905'])]));
    $beforePass = locationEntry('main-clinic')->get('physician_locations');

    locationLinkTarget('people', 905, 'person-905');
    DeferredClinicalResourceLinks::resolve('default', new BufferedOutput);

    expect($beforePass)->toBeNull()
        ->and(locationEntry('main-clinic')->get('physician_locations'))->toBe(['person-905'])
        ->and(DeferredClinicalResourceLinks::all())->toBe([]);
});

/**
 * The location's links: two providers, out of id order; an area of expertise; a condition
 * stored as one bare id; a treatment; and two clinical resources, one of which never imports.
 *
 * @return array<string, string> The postmeta, by key
 */
function locationLinkMeta(): array
{
    return [
        'physician_locations' => serialize(['902', '901']),
        'location_expertise' => serialize(['911']),
        'location_conditions_cpt' => '921',
        'location_treatments_cpt' => serialize(['931']),
        'location_clinical_resources' => serialize(['941', '949']),
    ];
}

/**
 * The link reports the run recorded, without the location values the shared export leaves out.
 *
 * @return list<mixed> The warnings naming a link
 */
function locationLinkWarnings(): array
{
    $links = array_keys(LocationEntryCreator::RELATIONSHIPS);

    return array_values(array_filter(
        ImportWarningManager::getWarnings('content', 'location_values_not_imported'),
        static fn (mixed $warning): bool => \is_array($warning) && \is_string($warning['detail'] ?? null) && \in_array(strstr($warning['detail'], ':', true), $links, true)
    ));
}

/**
 * Save an entry carrying a WordPress post id, as another post type's import would.
 *
 * @param  string  $collection  The collection, made when it does not exist
 * @param  int  $postId  The WordPress post id
 * @param  string  $id  The entry id
 */
function locationLinkTarget(string $collection, int $postId, string $id): void
{
    if (CollectionFacade::find($collection) === null) {
        $made = CollectionFacade::make($collection);
        $made->sites(['default']);
        $made->save();
    }

    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $entry->id($id);
    $entry->collection($collection);
    $entry->locale('default');
    $entry->slug($id);
    $entry->data(['title' => $id, 'wordpress_source' => ['site' => 'uamshealth.com', 'id' => $postId, 'type' => 'post']]);
    $entry->save();
}

/**
 * Read a location's images from the fixture export.
 *
 * @param  array<string, string>  $meta  The location's postmeta
 * @param  string  $items  Items to add to the export
 * @return array{data: array<string, mixed>, unreadable: list<string>} The image fields, and each image left out
 */
function locationImages(array $meta, string $items = ''): array
{
    $path = locationExport();

    if ($items !== '') {
        file_put_contents($path, str_replace('</channel>', $items.'</channel>', (string) file_get_contents($path)));
    }

    $parser = new XmlParser;
    $parser->parse($path);

    /** @var array{data: array<string, mixed>, unreadable: list<string>} $result */
    $result = new ReflectionMethod(LocationEntryCreator::class, 'images')
        ->invoke(new LocationEntryCreator, $meta, 'default', $parser, new AssetImporter, new BufferedOutput, 'https://example.test/location/main-clinic/');

    return $result;
}

/**
 * The WordPress URLs mapped to post ids for link resolution.
 *
 * @return array<string, string> The post id by URL
 */
function locationUrlMap(): array
{
    /** @var array<string, string> $map */
    $map = new ReflectionProperty(LinkProcessor::class, 'urlToPostIdMap')->getValue();

    return $map;
}

/**
 * Forget every mapped WordPress URL.
 */
function locationUrlMapReset(): void
{
    new ReflectionProperty(LinkProcessor::class, 'urlToPostIdMap')->setValue(null, []);
}

/**
 * An export with one location holding the given Press Ganey ids and one holding none.
 *
 * @param  string  $source  `file` for a WXR export, `api` for migration API records
 * @param  list<string>  $ids  The first location's Press Ganey ids, in order
 * @return array{0: string, 1: string, 2: string} The export path, the slug of the location with the ids, and the slug of the one without
 */
function locationPressGaneyExport(string $source, array $ids): array
{
    $meta = $ids === [] ? [] : ['location_press_ganey_ids' => (string) count($ids)];

    foreach ($ids as $row => $id) {
        $meta["location_press_ganey_ids_{$row}_location_press_ganey_id_item"] = $id;
    }

    if ($source === 'file') {
        return [locationExport(extraMeta: $meta), 'main-clinic', 'pharmacy'];
    }

    $with = MigrationApiFixtures::post('location', [
        'id' => 401,
        'slug' => 'fixture-clinic',
        'title' => 'Fixture Clinic',
        'meta' => array_map(static fn (string $value): array => [$value], $meta),
    ]);
    $without = MigrationApiFixtures::post('location', [
        'id' => 402,
        'slug' => 'fixture-annex',
        'title' => 'Fixture Annex',
        'meta' => [],
    ]);

    return [MigrationApiFixtures::wxr(['location' => [$with, $without]]), 'fixture-clinic', 'fixture-annex'];
}

/**
 * The Press Ganey ids an entry holds, in order.
 *
 * @return list<mixed> Each row's item
 */
function locationPressGaneyItems(Entry $entry): array
{
    return array_values(array_map(
        static fn (mixed $row): mixed => is_array($row) ? ($row['item'] ?? null) : null,
        locationFieldArray($entry->get('press_ganey_id'))
    ));
}

/**
 * Run the creator over the fixture export.
 *
 * @param  string  $entryBehavior  The entry overwrite behavior
 * @param  ?string  $path  Optional fixture export path
 * @param  ?BufferedOutput  $output  Optional console output to inspect on failure
 * @param  ?string  $emptyFor  HTML for which the converter returns no content
 * @return array{output: string, pageData: array<int|string, mixed>, converted: list<string>, entryIds: list<?string>} What the run printed, returned and converted
 */
function locationImportRun(
    string $entryBehavior = 'Overwrite matching files',
    ?string $path = null,
    ?BufferedOutput $output = null,
    ?string $emptyFor = null
): array {
    $parser = new XmlParser;
    $parser->parse($path ?? locationExport());

    $converter = LocationBodyConverter::make();
    $converter->emptyFor = $emptyFor;
    $output ??= new BufferedOutput;

    $creator = new LocationEntryCreator;
    $creator->setEntryOverwriteBehavior($entryBehavior);

    $pageData = $creator->createEntries('default', 'clinical_locations', $parser, new AssetImporter, $output, new MetadataMapper, $converter);

    return ['output' => $output->fetch(), 'pageData' => $pageData, 'converted' => $converter->converted, 'entryIds' => $converter->entryIds];
}

/**
 * Remove location posts that were not selected for a partial WordPress export.
 *
 * @param  list<int>  $ids  WordPress post IDs to include
 */
function keepLocationExportPosts(string $path, array $ids): void
{
    $found = [];
    $xml = preg_replace_callback('~<item>.*?</item>~s', static function (array $matches) use ($ids, &$found): string {
        $item = $matches[0];
        if (! str_contains($item, '<wp:post_type>location</wp:post_type>')) {
            return $item;
        }

        if (preg_match('~<wp:post_id>([0-9]+)</wp:post_id>~', $item, $post) !== 1) {
            throw new RuntimeException('The fixture location has no post ID.');
        }

        $id = (int) $post[1];
        if (! \in_array($id, $ids, true)) {
            return '';
        }

        $found[] = $id;

        return $item;
    }, LocalFile::get($path));

    if (! \is_string($xml)) {
        throw new RuntimeException('Could not build a partial location export.');
    }

    expect($found)->toEqualCanonicalizing($ids);
    LocalFile::put($path, $xml);
}

/**
 * Run the normal tree builder after a location import, with a fresh run's guard.
 */
function locationImportTree(?string $path = null, string $behavior = 'Overwrite matching files'): void
{
    $collection = CollectionFacade::findByHandle('clinical_locations');
    if (! $collection instanceof EntryCollection) {
        throw new RuntimeException('The test location collection was not created.');
    }

    if ($collection->hasStructure() !== true) {
        $collection->structureContents(['root' => false]);
        $collection->save();
    }

    $run = locationImportRun(entryBehavior: $behavior, path: $path);
    TreeBuilder::resetProcessedCollections();
    app(TreeBuilder::class)->buildAndSaveTree('default', 'location', 'clinical_locations', $run['pageData'], new BufferedOutput);
}

/**
 * Save the tree an editor leaves after moving the pharmacy below the annex.
 */
function moveLocationPharmacyBelowAnnex(): void
{
    $collection = CollectionFacade::findByHandle('clinical_locations');
    $structure = $collection instanceof EntryCollection ? $collection->structure() : null;
    $tree = $structure instanceof CollectionStructure ? $structure->in('default') : null;

    if (! $tree instanceof CollectionTree) {
        throw new RuntimeException('The test location collection has no tree.');
    }

    $tree->tree([
        ['entry' => locationEntry('main-clinic')->id()],
        ['entry' => locationEntry('old-annex')->id(), 'children' => [['entry' => locationEntry('pharmacy')->id()]]],
    ]);
    $tree->save();
}

function locationParentReference(Entry $entry): ?string
{
    $parent = $entry->parent();
    $reference = $parent instanceof Page ? $parent->reference() : null;

    return \is_string($reference) ? $reference : null;
}

/**
 * Read the child references in saved sibling order.
 *
 * @return list<string> Statamic entry IDs
 */
function locationChildReferences(Entry $entry): array
{
    $page = $entry->page();
    $pages = $page instanceof Page ? $page->pages() : null;
    $children = $pages instanceof Pages ? $pages->all() : null;
    if (! \is_iterable($children)) {
        throw new RuntimeException('Could not read the location children from the tree.');
    }

    $references = [];
    foreach ($children as $child) {
        $reference = $child instanceof Page ? $child->reference() : null;
        if (! \is_string($reference)) {
            throw new RuntimeException('Could not read a child location ID.');
        }

        $references[] = $reference;
    }

    return $references;
}

/**
 * The Bard body the converter returns.
 *
 * @return list<array<string, mixed>> A one-paragraph Bard document
 */
function locationBody(): array
{
    return [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Converted.']]]];
}

/**
 * The one `clinical_locations` entry whose slug starts with the given slug.
 *
 * @param  string  $slug  The WordPress post name
 * @return Entry The entry
 */
function locationEntry(string $slug): Entry
{
    $matches = [];

    foreach (EntryFacade::all() as $entry) {
        if ($entry instanceof Entry && $entry->collectionHandle() === 'clinical_locations' && is_string($entry->slug()) && str_starts_with($entry->slug(), $slug)) {
            $matches[] = $entry;
        }
    }

    expect($matches)->toHaveCount(1);

    $entry = $matches[0] ?? null;

    if (! $entry instanceof Entry) {
        throw new RuntimeException("No clinical_locations entry for '{$slug}'.");
    }

    return $entry;
}

/**
 * Read a saved structured field in a rerun assertion.
 *
 * @return array<mixed> The saved field value
 */
function locationFieldArray(mixed $value): array
{
    if (! \is_array($value)) {
        throw new RuntimeException('Expected a saved location field to contain an array.');
    }

    return $value;
}

function locationEntryPath(Entry $entry): string
{
    $path = $entry->path();
    \assert(\is_string($path));

    return $path;
}

/**
 * One row of the page data a run returned.
 *
 * @param  array<int|string, mixed>  $pageData  The page data
 * @param  int  $postId  The WordPress post id
 * @return array<int|string, mixed> The row
 */
function locationPageRow(array $pageData, int $postId): array
{
    $row = $pageData[$postId] ?? ($pageData[(string) $postId] ?? null);

    expect($row)->toBeArray();

    return is_array($row) ? $row : [];
}

/**
 * Remove a file or a directory tree.
 *
 * @param  string  $path  The path
 */
function locationRemoveTree(string $path): void
{
    if (is_file($path) || is_link($path)) {
        unlink($path);

        return;
    }

    if (! is_dir($path)) {
        return;
    }

    $children = scandir($path);

    foreach (is_array($children) ? $children : [] as $child) {
        if ($child !== '.' && $child !== '..') {
            locationRemoveTree($path.'/'.$child);
        }
    }

    rmdir($path);
}

/**
 * The fixture export with the main clinic's building term replaced.
 *
 * @param  string  $category  The category element to write in its place, or an empty string for none
 * @param  array<string, ?string>  $meta  Overrides for the main clinic; null leaves a field out
 * @return string The export path
 */
function locationBuildingExport(string $category, array $meta): string
{
    $path = locationExport(extraMeta: $meta);
    $xml = str_replace(
        '<category domain="building" nicename="education-building-ii"><![CDATA[Education Building II]]></category>',
        $category,
        LocalFile::get($path),
        $replacements
    );
    expect($replacements)->toBe(1);
    LocalFile::put($path, $xml);

    return $path;
}

/**
 * A saved location's facility, its answer and its floor.
 *
 * @param  string  $slug  The location's slug
 * @return array<string, mixed> The stored values
 */
function locationFacilityFields(string $slug): array
{
    $entry = locationEntry($slug);

    return ['facility' => $entry->get('facility'), 'facility_query' => $entry->get('facility_query'), 'facility_level' => $entry->get('facility_level')];
}

/**
 * Write the fixture export.
 *
 * @param  array<string, ?string>  $extraMeta  Overrides for the main clinic; null leaves a field out
 * @param  array<string, ?string>  $pharmacyMeta  Overrides for the pharmacy; null leaves a field out
 * @param  array<string, ?string>  $annexMeta  Overrides for the annex; null leaves a field out
 * @param  array<int, int>  $menuOrders  WordPress menu order overrides by post ID
 * @param  string  $pharmacyCategories  Category elements for the pharmacy, a child of the main clinic
 * @return string The export path
 */
function locationExport(
    string $slug = 'main-clinic',
    string $phone = '501-555-0100',
    string $blogUrl = 'https://example.test',
    array $extraMeta = [],
    array $pharmacyMeta = [],
    array $annexMeta = [],
    array $menuOrders = [],
    string $pharmacyCategories = ''
): string {
    $clinicOrder = $menuOrders[201] ?? 0;
    $pharmacyOrder = $menuOrders[202] ?? 1;
    $annexOrder = $menuOrders[203] ?? 0;

    $meta = static function (array $values): string {
        $xml = '';

        foreach ($values as $key => $value) {
            if ($value === null) {
                continue;
            }

            $xml .= "  <wp:postmeta><wp:meta_key>{$key}</wp:meta_key><wp:meta_value><![CDATA[{$value}]]></wp:meta_value></wp:postmeta>\n";
        }

        return $xml;
    };

    // Weekday hours with a split Thursday and a monthly closure note on Thursday
    $hours = [];
    $row = 0;

    foreach ([['Monday', '08:00', '17:00'], ['Tuesday', '08:00', '17:00'], ['Wednesday', '08:00', '17:00'], ['Thursday', '08:00', '12:00'], ['Thursday', '13:00', '17:00'], ['Friday', '08:00', '17:00']] as [$day, $open, $close]) {
        $hours["location_hours_group_location_hours_{$row}_day"] = $day;
        $hours["location_hours_group_location_hours_{$row}_closed"] = '0';
        $hours["location_hours_group_location_hours_{$row}_open"] = "{$open}:00";
        $hours["location_hours_group_location_hours_{$row}_close"] = "{$close}:00";
        $row++;
    }

    $hours["location_hours_group_location_hours_{$row}_day"] = 'Thursday';
    $hours["location_hours_group_location_hours_{$row}_closed"] = '1';
    $hours["location_hours_group_location_hours_{$row}_comment"] = 'Closed the third Thursday of each month';
    $hours['location_hours_group_location_hours'] = (string) ($row + 1);

    $link = serialize(['title' => '', 'url' => 'https://example.org/', 'target' => '_blank']);

    // A modified-hours range from today to a year out, closed on Mondays
    $modified = 'location_hours_group_location_modified_hours';
    $current = [
        $modified => '1',
        "{$modified}_start_date" => date('Ymd'),
        "{$modified}_end" => '1',
        "{$modified}_end_date" => date('Ymd', strtotime('+1 year')),
        "{$modified}_reason" => '<p>Renovation hours.</p>',
        "{$modified}_group" => '1',
        "{$modified}_group_0_location_modified_hours_title" => 'Renovation Hours',
        "{$modified}_group_0_location_modified_hours_24_7" => '0',
        "{$modified}_group_0_location_modified_hours_times" => '1',
        "{$modified}_group_0_location_modified_hours_times_0_location_modified_hours_day" => 'Monday',
        "{$modified}_group_0_location_modified_hours_times_0_location_modified_hours_closed" => '1',
    ];

    $main = $meta([
        'location_phone' => $phone,
        'location_hidden' => '0',
        'location_closing' => '1',
        'location_closing_length' => 'temporary',
        'location_closing_date' => '20260123',
        'location_alert_color' => 'alert-warning',
        'location_address_1' => '4301 W. Markham St.',
        'location_city' => 'Little Rock',
        'location_state' => 'AR',
        'location_zip' => '72205',
        'location_url' => $link,
        'location_about' => '<p>About the clinic.</p><h3>Services</h3><p>Primary care.</p>',
        'location_affiliation' => '<p>Affiliated.</p>',
        'location_closing_info' => '<p>Closed for renovation.</p>',
        'location_appointment' => '   ',
        ...$hours,
        ...$current,
        'location_phone_numbers' => '1',
        'location_phone_numbers_0_location_appointments_text' => 'Billing',
        'location_phone_numbers_0_location_appointments_phone' => '(501) 555-0102',
        'location_epic_dep_ids' => '2',
        'location_epic_dep_ids_0_location_epic_dep_id_item' => '101000123',
        'location_epic_dep_ids_1_location_epic_dep_id_item' => 'n/a',
        'location_service_line' => serialize(['5286']),
        'location_interpreter_languages' => serialize(['491', '24']),
        'schema_brandorg_query' => '0',
        '_thumbnail_id' => '7001',
        'location_wayfinding_photo' => '7002',
        'location_photo_gallery' => serialize(['7003', '7002', '7999']),
        'schema_localbusiness_single' => 'MedicalClinic',
        'schema_medicalspecialty_multiple' => serialize(['Musculoskeletal']),
        'schema_sameas' => '1',
        'schema_sameas_0_schema_sameas_url' => 'https://en.wikipedia.org/wiki/Main_Clinic',
        ...$extraMeta,
    ]);
    $pharmacy = $meta([
        'location_parent' => '1',
        'location_parent_id' => '201',
        'location_phone' => '501-555-0101',
        'schema_brandorg_query' => '1',
        'schema_brandorg' => '_va_cavhs',
        // The shape of the 2020 Independence Day closure, long expired
        ...[...$current, "{$modified}_start_date" => '20200703', "{$modified}_end_date" => '20200704'],
        ...$pharmacyMeta,
    ]);
    $annex = $meta([
        'location_parent' => '0',
        'location_parent_id' => '201',
        'location_hidden' => 'maybe',
        'schema_brandorg_query' => '1',
        'schema_brandorg' => 'baptist-health',
        'location_hours_group_location_hours' => '1',
        'location_hours_group_location_hours_0_day' => 'Funday',
        'location_hours_group_location_hours_0_closed' => '0',
        'location_hours_group_location_hours_0_open' => '08:00:00',
        'location_hours_group_location_hours_0_close' => '17:00:00',
        ...$annexMeta,
    ]);

    $path = TemporaryFileRegistry::create('location-import');

    file_put_contents($path, <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:wp="http://wordpress.org/export/1.2/">
<channel>
<title>UAMS Health</title>
<link>{$blogUrl}</link>
<wp:base_blog_url>{$blogUrl}</wp:base_blog_url>
<wp:term><wp:term_id>5286</wp:term_id><wp:term_taxonomy>service_line</wp:term_taxonomy><wp:term_slug>musculoskeletal</wp:term_slug><wp:term_name><![CDATA[Musculoskeletal]]></wp:term_name></wp:term>
<wp:term><wp:term_id>3001</wp:term_id><wp:term_taxonomy>brand_organization</wp:term_taxonomy><wp:term_slug>_va_cavhs</wp:term_slug><wp:term_name><![CDATA[Central Arkansas Veterans Healthcare System]]></wp:term_name></wp:term>
<wp:term><wp:term_id>3002</wp:term_id><wp:term_taxonomy>brand_organization</wp:term_taxonomy><wp:term_slug>baptist-health</wp:term_slug><wp:term_name><![CDATA[Baptist Health]]></wp:term_name></wp:term>
<wp:term><wp:term_id>24</wp:term_id><wp:term_taxonomy>language</wp:term_taxonomy><wp:term_slug>american-sign-language</wp:term_slug><wp:term_name><![CDATA[American Sign Language]]></wp:term_name></wp:term>
<wp:term><wp:term_id>491</wp:term_id><wp:term_taxonomy>language</wp:term_taxonomy><wp:term_slug>spanish</wp:term_slug><wp:term_name><![CDATA[Spanish]]></wp:term_name></wp:term>
<item>
  <title>image-7001</title>
  <link>https://example.test/image-7001/</link>
  <wp:post_id>7001</wp:post_id>
  <wp:status>inherit</wp:status>
  <wp:post_type>attachment</wp:post_type>
  <wp:attachment_url>https://example.test/wp-content/uploads/location-7001.jpg</wp:attachment_url>
</item>
<item>
  <title>image-7002</title>
  <link>https://example.test/image-7002/</link>
  <wp:post_id>7002</wp:post_id>
  <wp:status>inherit</wp:status>
  <wp:post_type>attachment</wp:post_type>
  <wp:attachment_url>https://example.test/wp-content/uploads/location-7002.jpg</wp:attachment_url>
</item>
<item>
  <title>image-7003</title>
  <link>https://example.test/image-7003/</link>
  <wp:post_id>7003</wp:post_id>
  <wp:status>inherit</wp:status>
  <wp:post_type>attachment</wp:post_type>
  <wp:attachment_url>https://example.test/wp-content/uploads/location-7003.jpg</wp:attachment_url>
</item>
<item>
  <title>Main Clinic</title>
  <link>{$blogUrl}/location/{$slug}/</link>
  <wp:post_id>201</wp:post_id>
  <wp:post_name>{$slug}</wp:post_name>
  <wp:post_date>2025-02-14 09:00:00</wp:post_date>
  <wp:post_modified>2025-02-20 10:30:00</wp:post_modified>
  <wp:status>publish</wp:status>
  <wp:menu_order>{$clinicOrder}</wp:menu_order>
  <wp:post_type>location</wp:post_type>
  <category domain="region" nicename="central"><![CDATA[Central Arkansas]]></category>
  <category domain="building" nicename="education-building-ii"><![CDATA[Education Building II]]></category>
  <category domain="gmb_cat_location" nicename="physical-therapy-clinic"><![CDATA[Physical Therapy Clinic]]></category>
  <category domain="language" nicename="spanish"><![CDATA[Spanish]]></category>
  <dc:creator><![CDATA[clinic-editor]]></dc:creator>
{$main}</item>
<item>
  <title>Pharmacy</title>
  <link>{$blogUrl}/location/{$slug}/pharmacy/</link>
  <wp:post_id>202</wp:post_id>
  <wp:post_name>pharmacy</wp:post_name>
  <wp:post_date>2025-02-14 09:00:00</wp:post_date>
  <wp:status>publish</wp:status>
  <wp:menu_order>{$pharmacyOrder}</wp:menu_order>
  <wp:post_type>location</wp:post_type>
{$pharmacyCategories}{$pharmacy}</item>
<item>
  <title>Old Annex</title>
  <link>{$blogUrl}/location/old-annex/</link>
  <wp:post_id>203</wp:post_id>
  <wp:post_name>old-annex</wp:post_name>
  <wp:post_date>2025-02-14 09:00:00</wp:post_date>
  <wp:status>draft</wp:status>
  <wp:menu_order>{$annexOrder}</wp:menu_order>
  <wp:post_type>location</wp:post_type>
  <category domain="language" nicename="lulamogi"><![CDATA[Lulamogi]]></category>
{$annex}</item>
</channel>
</rss>
XML);

    return $path;
}

/**
 * A converter that records each HTML value it is given and returns a fixed Bard body.
 */
final class LocationBodyConverter extends ContentProcessor
{
    /**
     * The HTML each call was made with, in order.
     *
     * @var list<string>
     */
    public array $converted = [];

    /**
     * The entry id each call was made with, in order.
     *
     * @var list<?string>
     */
    public array $entryIds = [];

    public ?string $emptyFor = null;

    /**
     * Build the converter without `ContentProcessor`'s constructor, which needs the host app.
     *
     * @return self The converter
     */
    public static function make(): self
    {
        return new ReflectionClass(self::class)->newInstanceWithoutConstructor();
    }

    /**
     * Record the HTML and return the fixed body.
     *
     * @param  string  $content  The HTML
     * @param  string  $site  The site handle
     * @param  AssetImporter  $assetImporter  The asset importer
     * @param  OutputInterface  $output  Console output
     * @param  XmlParser  $xmlParser  The parser
     * @param  string  $pageTitle  The location title
     * @param  string  $pageId  The WordPress post id
     * @param  string  $pageLink  The location URL
     * @param  array<int|string, mixed>  $attachments  Attachment elements
     * @param  array<int|string, mixed>  $terms  Term elements
     * @param  array<int|string, mixed>  $items  Items
     * @param  array<int|string, mixed>  $data  The entry data so far
     * @param  string  $collectionHandle  The collection handle
     * @param  ?string  $pageSlug  The entry slug
     * @param  ?string  $statamicEntryId  The entry id
     * @return array{content: mixed, page_builder: array<int|string, mixed>} The fixed body
     */
    public function process(
        string $content,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output,
        XmlParser $xmlParser,
        string $pageTitle = '',
        string $pageId = '',
        string $pageLink = '',
        array $attachments = [],
        array $terms = [],
        array $items = [],
        array $data = [],
        string $collectionHandle = '',
        ?string $pageSlug = null,
        ?string $statamicEntryId = null
    ): array {
        $this->converted[] = $content;
        $this->entryIds[] = $statamicEntryId;

        // An image becomes a set, as the real converter makes it
        $image = str_contains($content, '<img') ? [['type' => 'set', 'attrs' => ['id' => 'x', 'values' => ['type' => 'image', 'image' => 'photo.jpg', 'align' => 'aligncenter']]]] : [];

        // An image alone leaves no text
        $body = $content === $this->emptyFor || $content === '<img src="photo.jpg">' ? [] : locationBody();

        return ['content' => [...$image, ...$body], 'page_builder' => []];
    }
}

it('notes each location it reads, so a link to one is reported against the item that holds it (#816)', function (): void {
    locationImportRun();
    UnresolvedFindADocLinks::add('treatment_values_not_imported', 'clinical_services', 'Treatment', 'default', '9', 'Treatment 9', [
        ['key' => 'treatment_link', 'collection' => 'clinical_locations', 'posts' => ['201']],
    ]);

    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);

    expect(array_column(ImportWarningManager::getWarnings('content', 'treatment_values_not_imported'), 'detail'))
        ->toBe(['treatment_link: post 201 has no clinical_locations entry']);
});

it('hands the save every field it owns for each location, the empty ones as null (#1190)', function (): void {
    /** @var array<string, array<array-key, mixed>> $saved */
    $saved = [];

    // The data as it reaches the save, before Statamic leaves null values out of the file
    Event::listen(EntrySaving::class, static function (EntrySaving $event) use (&$saved): void {
        $entry = $event->entry;

        if ($entry instanceof Entry && $entry->collectionHandle() === 'clinical_locations' && \is_string($entry->slug())) {
            $data = $entry->data();
            \assert($data instanceof SupportCollection);
            $saved[$entry->slug()] = $data->all();
        }
    });

    locationImportRun();

    expect($saved)->toHaveKey('pharmacy');

    // An overwrite keeps a field the import leaves out, so every owned field is handed over
    foreach ($saved as $data) {
        expect(array_values(array_diff(LocationEntryCreator::ownedFields(), array_keys($data))))->toBe([]);
    }

    expect($saved['pharmacy'])->toHaveKey('regular_hours')
        ->and($saved['pharmacy']['regular_hours'])->toBeNull();
});
