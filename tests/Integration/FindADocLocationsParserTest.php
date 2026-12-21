<?php

declare(strict_types=1);

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use Symfony\Component\Console\Output\NullOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\FindADocLocationsParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FindADocEntryResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FindADocTermResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

/**
 * Tests that `FindADocLocationsParser` maps an ACF Find-a-Doc Locations block
 * onto the `uamsweb_block_fad_locations` set: its required fields, the
 * location type and region term lookups, the expertise and location post
 * lookups against the entries already imported (#914), the terms it records, the optional more
 * link, and the warning each incomplete block (#919) and each miss gives.
 *
 * @command  php vendor/bin/pest tests/Integration/FindADocLocationsParserTest.php
 */
require_once __DIR__.'/../Support/incomplete-block-test-support.php';

uses(StatamicTestCase::class);

beforeEach(function (): void {
    ProcessingContext::clearWordPressPageLink();
    FindADocLocationsParser::resetTermsUsed();
    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    ProcessingContext::clearWordPressPageLink();
    FindADocLocationsParser::resetTermsUsed();
    ImportWarningManager::clearWarnings();
});

/**
 * An `AssetImporter` that imports nothing and knows no source blog.
 */
function fadlAssetImporter(): AssetImporter
{
    /** @var AssetImporter&MockInterface $assetImporter */
    $assetImporter = Mockery::mock(AssetImporter::class)->shouldIgnoreMissing();

    return $assetImporter;
}

/**
 * A resolver over entries that stand in for the imported ones.
 *
 * @param  array<int|string, mixed>  $entries  The entry ids, by `collection:post id`
 */
function fadlResolver(array $entries): FindADocEntryResolver
{
    return new FindADocEntryResolver(function (string $collection, string $site, string $postId) use ($entries): array {
        $found = $entries["{$collection}:{$postId}"] ?? [];

        return \is_array($found) ? array_values(array_filter($found, \is_string(...))) : [];
    });
}

/**
 * An export term with an id, a taxonomy and a slug.
 *
 * @param  string  $id  The term id
 * @param  string  $taxonomy  The term taxonomy
 * @param  ?string  $slug  The term slug, or null for none
 */
function fadlTerm(string $id, string $taxonomy, ?string $slug): SimpleXMLElement
{
    $slugElement = $slug === null ? '' : "<wp:term_slug>{$slug}</wp:term_slug>";

    return new SimpleXMLElement(
        '<wp:term xmlns:wp="http://wordpress.org/export/1.2/">'
        ."<wp:term_id>{$id}</wp:term_id><wp:term_taxonomy>{$taxonomy}</wp:term_taxonomy>{$slugElement}</wp:term>"
    );
}

/**
 * Block data with the required fields and one location filter.
 *
 * @param  array<int|string, mixed>  $fields  Fields to add or override
 * @return array<int|string, mixed> The block data
 */
function fadlData(array $fields = []): array
{
    return array_merge([
        'block_fad_locations_heading' => 'Heading',
        'block_fad_locations_description' => 'Description',
        'block_fad_locations_filter_ids' => ['7'],
    ], $fields);
}

/**
 * The entries the default data's location filter resolves against.
 *
 * @return array<string, list<string>> The entry ids, by `collection:post id`
 */
function fadlEntries(): array
{
    return ['clinical_locations:7' => ['main-clinic-7-aaaa']];
}

/**
 * Parse block data.
 *
 * @param  array<int|string, mixed>  $data  The block data
 * @param  array<int|string, mixed>  $terms  The export terms
 * @param  array<int|string, mixed>|null  $entries  The imported entries, or null for the default location
 * @param  ?string  $pageSlug  The page slug
 * @return array<int|string, mixed> The replicator set without its id, or the empty skip result
 */
function fadlParse(array $data, array $terms = [], ?array $entries = null, ?string $pageSlug = 'page'): array
{
    $set = (new FindADocLocationsParser(fadlResolver($entries ?? fadlEntries())))->parse(
        ['data' => $data],
        'default',
        fadlAssetImporter(),
        new NullOutput,
        $terms,
        [],
        $pageSlug
    );

    if ($set !== []) {
        expect($set['id'] ?? null)->toBeString()->toMatch('/^[A-Za-z0-9]{8}$/');
        unset($set['id']);
    }

    return $set;
}

/**
 * The set the default data maps to, with the given fields changed.
 *
 * @param  array<string, mixed>  $fields  Fields to add or override
 * @return array<string, mixed> The replicator set without its id
 */
function fadlExpected(array $fields = []): array
{
    return array_merge([
        'type' => 'uamsweb_block_fad_locations',
        'enabled' => true,
        'block_heading' => 'Heading',
        'hide_block_heading' => false,
        'block_description' => 'Description',
        'background_color' => 'bg-white',
        'more_query' => false,
        'clinical_locations' => ['main-clinic-7-aaaa'],
    ], $fields);
}

/**
 * The warning messages logged while running a callback.
 *
 * @param  callable(): mixed  $callback  The code to run
 * @return list<string> The warning messages, in the order logged
 */
function fadlWarnings(callable $callback): array
{
    $warnings = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$warnings): void {
        if ($event->level === 'warning') {
            $warnings[] = $event->message;
        }
    });

    $callback();

    return $warnings;
}

/**
 * The data for a block with a complete more link, with the given fields changed.
 *
 * @param  array<int|string, mixed>  $fields  Fields to add or override
 * @return array<int|string, mixed> The block data
 */
function fadlMoreData(array $fields = []): array
{
    return fadlData(array_merge([
        'block_fad_locations_more' => '1',
        'block_fad_locations_more_text' => 'More',
        'block_fad_locations_more_button_text' => 'See all',
        'block_fad_locations_more_button_url' => ['url' => 'https://example.org/find/'],
        'block_fad_locations_more_button_description' => 'All locations',
    ], $fields));
}

it('maps every field of a full block', function (): void {
    expect(fadlParse([
        'field_block_fad_locations_heading' => 'Our <b>clinics</b>',
        'field_block_fad_locations_description' => 'Find <i>one</i>',
        'field_block_fad_locations_background_color' => 'bg-gray',
        'field_block_fad_locations_filter_type' => ['1'],
        'field_block_fad_locations_filter_aoe' => ['2'],
        'field_block_fad_locations_filter_region' => ['3'],
        'field_block_fad_locations_filter_ids' => ['7'],
        'field_block_fad_locations_more' => '1',
        'field_block_fad_locations_more_text' => 'More <b>clinics</b>',
        'field_block_fad_locations_more_button_text' => 'See <b>all</b>',
        'field_block_fad_locations_more_button_url' => ['url' => 'https://example.org/find/', 'target' => '_blank'],
        'field_block_fad_locations_more_button_description' => 'All <b>locations</b>',
    ], [fadlTerm('1', 'location_type', 'clinic'), fadlTerm('3', 'region', 'central')], [
        'clinical_expertise:2' => ['cardiology-2-bbbb'],
        'clinical_locations:7' => ['main-clinic-7-aaaa'],
    ]))->toBe([
        'type' => 'uamsweb_block_fad_locations',
        'enabled' => true,
        'block_heading' => 'Our clinics',
        'hide_block_heading' => false,
        'block_description' => 'Find one',
        'background_color' => 'bg-gray',
        'more_query' => true,
        'location_types' => ['clinic'],
        'expertise' => ['cardiology-2-bbbb'],
        'regions' => ['central'],
        'clinical_locations' => ['main-clinic-7-aaaa'],
        'more_heading' => 'More clinics',
        'more_button_text' => 'See all',
        'more_button_url' => 'https://example.org/find/',
        'more_button_target' => true,
        'more_button_link_description' => 'All locations',
    ]);
});

it('reads attributes that carry no data key', function (): void {
    $set = (new FindADocLocationsParser(fadlResolver(fadlEntries())))->parse(fadlData(), 'default', fadlAssetImporter(), new NullOutput, [], []);
    unset($set['id']);

    expect($set)->toBe(fadlExpected());
});

it('reads a data key that is not an array as empty data, and keeps the block empty', function (): void {
    $set = (new FindADocLocationsParser(fadlResolver(fadlEntries())))->parse(
        array_merge(fadlData(), ['data' => 'x']),
        'default',
        fadlAssetImporter(),
        new NullOutput,
        [],
        []
    );
    unset($set['id']);

    $expected = fadlExpected(['block_heading' => '', 'block_description' => '']);
    unset($expected['clinical_locations']);

    expect($set)->toBe($expected)
        ->and(ImportWarningManager::getWarnings('content', 'block_kept_incomplete'))
        ->toBe([incompleteBlockWarning('acf/fad-locations', 'block_heading, filters', '', null)]);
});

it('reads integer and float text values as strings', function (mixed $value, string $text): void {
    expect(fadlParse(fadlData([
        'block_fad_locations_heading' => $value,
        'block_fad_locations_description' => $value,
        'block_fad_locations_background_color' => $value,
    ])))->toBe(fadlExpected([
        'block_heading' => $text,
        'block_description' => $text,
        'background_color' => $text,
    ]));
})->with([
    'an integer' => [5, '5'],
    'a float' => [1.5, '1.5'],
]);

it('defaults a background color that is missing, null or not a string or number', function (mixed $value): void {
    expect(fadlParse(fadlData(['block_fad_locations_background_color' => $value]))['background_color'] ?? null)
        ->toBe('bg-white');
})->with([
    'null' => [null],
    'an array' => [['bg-gray']],
    'true' => [true],
]);

it('truncates the description to 290 characters', function (int $length, int $kept): void {
    expect(fadlParse(fadlData(['block_fad_locations_description' => str_repeat('a', $length)]))['block_description'] ?? null)
        ->toBe(str_repeat('a', $kept));
})->with([
    'one over' => [291, 290],
    'exactly' => [290, 290],
]);

it('keeps a block missing a required field, and reports it once with the page and the field', function (array $fields, array $changed, string $empty): void {
    /** @var array<string, mixed> $changed */
    ProcessingContext::setWordPressPageLink('https://example.org/clinics/');

    $expected = array_filter(fadlExpected($changed), static fn (mixed $value): bool => $value !== null);
    $set = fadlParse(fadlData($fields));

    /** @var string $heading */
    $heading = $set['block_heading'] ?? null;

    expect($set)->toBe($expected)
        ->and(ImportWarningManager::getAllWarnings())->toBe(['content' => ['block_kept_incomplete' => [
            incompleteBlockWarning('acf/fad-locations', $empty, $heading, pageUrl: 'https://example.org/clinics/'),
        ]]]);
})->with([
    'no heading' => [['block_fad_locations_heading' => null], ['block_heading' => ''], 'block_heading'],
    'a heading of tags only' => [['block_fad_locations_heading' => '<b></b>'], ['block_heading' => ''], 'block_heading'],
    'a heading of true' => [['block_fad_locations_heading' => true], ['block_heading' => ''], 'block_heading'],
    'no filter' => [['block_fad_locations_filter_ids' => []], ['clinical_locations' => null], 'filters'],
    'a filter that is not an array' => [['block_fad_locations_filter_ids' => '7'], ['clinical_locations' => null], 'filters'],
    'an empty background color' => [['block_fad_locations_background_color' => ''], ['background_color' => ''], 'background_color'],
    'several fields' => [
        ['block_fad_locations_heading' => '', 'block_fad_locations_description' => '', 'block_fad_locations_background_color' => ''],
        ['block_heading' => '', 'block_description' => '', 'background_color' => ''],
        'block_heading, background_color',
    ],
]);

/**
 * The set a block with only one filter maps to.
 *
 * @param  string  $setKey  The set key the filter maps to
 * @param  list<string>  $values  The mapped values
 * @return array<string, mixed> The replicator set without its id
 */
function fadlOneFilter(string $setKey, array $values): array
{
    $set = fadlExpected();
    unset($set['clinical_locations']);
    $set[$setKey] = $values;

    return $set;
}

it('keeps a block with any one filter', function (string $key, array $entries, array $terms, array $expected): void {
    expect(fadlParse([
        'block_fad_locations_heading' => 'Heading',
        'block_fad_locations_description' => 'Description',
        $key => ['5'],
    ], $terms, $entries))->toBe($expected)
        ->and(ImportWarningManager::getWarnings('content', 'block_kept_incomplete'))->toBe([]);
})->with([
    'a location type' => ['block_fad_locations_filter_type', [], [fadlTerm('5', 'location_type', 'clinic')], fadlOneFilter('location_types', ['clinic'])],
    'expertise' => ['block_fad_locations_filter_aoe', ['clinical_expertise:5' => ['aoe-5-x']], [], fadlOneFilter('expertise', ['aoe-5-x'])],
    'a region' => ['block_fad_locations_filter_region', [], [fadlTerm('5', 'region', 'north')], fadlOneFilter('regions', ['north'])],
    'a location' => ['block_fad_locations_filter_ids', ['clinical_locations:5' => ['loc-5-x']], [], fadlOneFilter('clinical_locations', ['loc-5-x'])],
]);

it('keeps a block whose filters resolve to nothing', function (): void {
    $expected = fadlExpected();
    unset($expected['clinical_locations']);

    expect(fadlParse(fadlData(['block_fad_locations_filter_ids' => [null]])))->toBe($expected);
});

it('reads string and integer filter ids and skips the rest', function (): void {
    expect(fadlParse(fadlData(['block_fad_locations_filter_ids' => [null, '7', 9.0, 8, ['7'], true]]), [], [
        'clinical_locations:7' => ['a-7-x'],
        'clinical_locations:8' => ['b-8-x'],
        'clinical_locations:9' => ['c-9-x'],
        'clinical_locations:1' => ['d-1-x'],
    ])['clinical_locations'] ?? null)->toBe(['a-7-x', 'b-8-x']);
});

it('reads string and integer term ids and skips the rest', function (string $key, string $taxonomy, string $setKey): void {
    expect(fadlParse(fadlData([$key => [null, '3', 5.0, 4, true]]), [
        fadlTerm('3', $taxonomy, 'a'),
        fadlTerm('4', $taxonomy, 'b'),
        fadlTerm('5', $taxonomy, 'c'),
        fadlTerm('1', $taxonomy, 'd'),
    ])[$setKey] ?? null)->toBe(['a', 'b']);
})->with([
    'location types' => ['block_fad_locations_filter_type', 'location_type', 'location_types'],
    'regions' => ['block_fad_locations_filter_region', 'region', 'regions'],
]);

it('looks a post up by both its collection and its id', function (string $key, string $collection, string $setKey): void {
    expect(fadlParse(fadlData([$key => ['5']]), [], [
        'people:5' => ['wrong-collection-5-x'],
        "{$collection}:50" => ['wrong-id-50-x'],
        "{$collection}:5" => ['right-5-x'],
        'clinical_locations:7' => ['main-clinic-7-x'],
    ])[$setKey] ?? null)->toBe(['right-5-x']);
})->with([
    'expertise' => ['block_fad_locations_filter_aoe', 'clinical_expertise', 'expertise'],
    'a location' => ['block_fad_locations_filter_ids', 'clinical_locations', 'clinical_locations'],
]);

it('names an entry once however many times a block names its post', function (): void {
    expect(fadlParse(fadlData(['block_fad_locations_filter_ids' => ['7', 7]]))['clinical_locations'] ?? null)
        ->toBe(['main-clinic-7-aaaa']);
});

it('looks a term up by both its id and its taxonomy, skipping what is not a term', function (string $key, string $taxonomy, string $setKey): void {
    expect(fadlParse(fadlData([$key => ['5']]), [
        'not a term',
        fadlTerm('5', 'category', 'wrong-taxonomy'),
        fadlTerm('50', $taxonomy, 'wrong-id'),
        fadlTerm('5', $taxonomy, 'right'),
        fadlTerm('5', $taxonomy, 'later'),
    ])[$setKey] ?? null)->toBe(['right']);
})->with([
    'a location type' => ['block_fad_locations_filter_type', 'location_type', 'location_types'],
    'a region' => ['block_fad_locations_filter_region', 'region', 'regions'],
]);

it('reports each filtered post no entry carries, once per page, and keeps the ones it can', function (string $key, string $type, string $collection, string $setKey): void {
    ProcessingContext::setWordPressPageLink('https://example.org/clinics/');

    expect(fadlParse(fadlData([$key => ['9', '5', '8', '9']]), [], [
        "{$collection}:5" => ['found-5-x'],
        'clinical_locations:7' => ['main-clinic-7-x'],
    ])[$setKey] ?? null)->toBe(['found-5-x']);

    expect(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_post'))->toBe(array_map(
        static fn (string $id): array => [
            'site' => 'default',
            'page_slug' => 'page',
            'page_url' => 'https://example.org/clinics/',
            'post_type' => $type,
            'post_id' => $id,
            'reason' => "No `{$collection}` entry carries WordPress post id {$id}. The post is not imported yet, or it no longer exists. What did resolve is kept.",
        ],
        ['9', '8']
    ));
})->with([
    'expertise' => ['block_fad_locations_filter_aoe', 'expertise', 'clinical_expertise', 'expertise'],
    'a location' => ['block_fad_locations_filter_ids', 'location', 'clinical_locations', 'clinical_locations'],
]);

it('reports each filtered term it cannot find, once per page, and keeps the ones it can', function (string $key, string $taxonomy, string $setKey): void {
    /** @var MockInterface $logSpy */
    $logSpy = Log::spy();
    $terms = [fadlTerm('9', $taxonomy, ''), fadlTerm('5', $taxonomy, 'found')];

    // Two blocks of one page name the same terms
    expect(fadlParse(fadlData([$key => ['9', '5', '8']]), $terms)[$setKey] ?? null)->toBe(['found'])
        ->and(fadlParse(fadlData([$key => ['9', '5', '8']]), $terms)[$setKey] ?? null)->toBe(['found'])
        ->and(array_column(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_term'), 'term_id'))->toBe(['9', '8'])
        ->and(array_column(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_term'), 'taxonomy'))->toBe([$taxonomy, $taxonomy]);

    $logSpy->shouldNotHaveReceived('warning');
})->with([
    'a location type' => ['block_fad_locations_filter_type', 'location_type', 'location_types'],
    'a region' => ['block_fad_locations_filter_region', 'region', 'regions'],
]);

it('omits a filter whose ids all miss', function (): void {
    expect(fadlParse(fadlData(['block_fad_locations_filter_aoe' => ['9'], 'block_fad_locations_filter_type' => ['9']])))
        ->toBe(fadlExpected());
});

it('records each term it finds, with the page and the block link', function (): void {
    $terms = [fadlTerm('1', 'location_type', 'clinic'), fadlTerm('3', 'region', 'central')];

    fadlParse(fadlData([
        'block_fad_locations_filter_type' => ['1', '9'],
        'block_fad_locations_filter_region' => [3],
        'link' => 'https://example.org/a/',
    ]), $terms, null, 'one');

    expect(FindADocLocationsParser::getTermsUsed())->toBe([
        'location_type' => ['1' => ['slug' => 'one', 'link' => 'https://example.org/a/']],
        'region' => ['3' => ['slug' => 'one', 'link' => 'https://example.org/a/']],
    ]);

    // A later use of the same term replaces the record, and a page with no slug reads as unknown
    fadlParse(fadlData([
        'block_fad_locations_filter_type' => ['1'],
        'block_fad_locations_filter_region' => ['3'],
        'link' => ['x'],
    ]), $terms, null, null);

    expect(FindADocLocationsParser::getTermsUsed())->toBe([
        'location_type' => ['1' => ['slug' => 'unknown', 'link' => '']],
        'region' => ['3' => ['slug' => 'unknown', 'link' => '']],
    ]);
});

it('records the term link from the block data, not the normalized data', function (): void {
    fadlParse(fadlData([
        'block_fad_locations_filter_type' => ['1'],
        'link' => 5,
    ]), [fadlTerm('1', 'location_type', 'clinic')]);

    expect(FindADocLocationsParser::getTermsUsed())->toBe([
        'location_type' => ['1' => ['slug' => 'page', 'link' => '5']],
    ]);
});

it('forgets the recorded terms on reset', function (): void {
    fadlParse(fadlData(['block_fad_locations_filter_region' => ['3']]), [fadlTerm('3', 'region', 'central')]);
    FindADocLocationsParser::resetTermsUsed();

    expect(FindADocLocationsParser::getTermsUsed())->toBe([]);
});

it('adds the more link only when it reads as one', function (mixed $more, bool $query): void {
    $set = fadlParse(fadlMoreData(['block_fad_locations_more' => $more]));

    expect($set['more_query'] ?? null)->toBe($query)
        ->and(array_key_exists('more_heading', $set))->toBe($query);
})->with([
    'a string one' => ['1', true],
    'an integer one' => [1, true],
    'zero' => ['0', false],
    'true' => [true, false],
    'missing' => [null, false],
    'yes' => ['yes', false],
]);

it('maps the more link fields, stripping their tags', function (mixed $urlData, bool $target): void {
    expect(fadlParse(fadlMoreData([
        'block_fad_locations_more_text' => 'More <b>clinics</b>',
        'block_fad_locations_more_button_text' => 'See <i>all</i>',
        'block_fad_locations_more_button_url' => $urlData,
        'block_fad_locations_more_button_description' => '<b>All</b> locations',
    ])))->toBe(fadlExpected([
        'more_query' => true,
        'more_heading' => 'More clinics',
        'more_button_text' => 'See all',
        'more_button_url' => 'https://example.org/find/',
        'more_button_target' => $target,
        'more_button_link_description' => 'All locations',
    ]));
})->with([
    'no target' => [['url' => 'https://example.org/find/'], false],
    'a _blank target' => [['url' => 'https://example.org/find/', 'target' => '_blank'], true],
    'another target' => [['url' => 'https://example.org/find/', 'target' => '_self'], false],
    'a target that is not a string' => [['url' => 'https://example.org/find/', 'target' => ['_blank']], false],
]);

it('keeps a block whose more link is missing a field, and reports it', function (array $fields, array $empty): void {
    /** @var list<string> $empty */
    $complete = fadlParse(fadlMoreData());

    expect(fadlParse(fadlMoreData($fields)))->toBe(array_merge($complete, array_fill_keys($empty, '')))
        ->and(ImportWarningManager::getWarnings('content', 'block_kept_incomplete'))
        ->toBe([incompleteBlockWarning('acf/fad-locations', implode(', ', $empty))]);
})->with([
    'no heading' => [['block_fad_locations_more_text' => '<b></b>'], ['more_heading']],
    'no button text' => [['block_fad_locations_more_button_text' => null], ['more_button_text']],
    'no button URL' => [['block_fad_locations_more_button_url' => ['target' => '']], ['more_button_url']],
    'a button URL that is not an array' => [['block_fad_locations_more_button_url' => 'https://example.org/find/'], ['more_button_url']],
    'no button description' => [['block_fad_locations_more_button_description' => ''], ['more_button_link_description']],
    'every more field missing' => [[
        'block_fad_locations_more_text' => '',
        'block_fad_locations_more_button_text' => '',
        'block_fad_locations_more_button_url' => [],
        'block_fad_locations_more_button_description' => '',
    ], ['more_heading', 'more_button_text', 'more_button_url', 'more_button_link_description']],
]);

it('reports two incomplete blocks on one page separately', function (): void {
    $fields = fadlData(['block_fad_locations_background_color' => '']);
    fadlParse($fields);
    fadlParse($fields);

    expect(ImportWarningManager::getWarnings('content', 'block_kept_incomplete'))->toBe([
        incompleteBlockWarning('acf/fad-locations', 'background_color'),
        incompleteBlockWarning('acf/fad-locations', 'background_color'),
    ]);
});

it('imports an empty or missing description empty, and reports nothing for it (#1066)', function (array $fields): void {
    expect(fadlParse(fadlData($fields)))->toBe(fadlExpected(['block_description' => '']))
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
})->with([
    'an empty description' => [['block_fad_locations_description' => '']],
    'no description' => [['block_fad_locations_description' => null]],
]);

it('still reports a required field left empty beside an empty description (#1066)', function (): void {
    expect(fadlParse(fadlData(['block_fad_locations_description' => '', 'block_fad_locations_background_color' => ''])))
        ->toBe(fadlExpected(['block_description' => '', 'background_color' => '']))
        ->and(ImportWarningManager::getWarnings('content', 'block_kept_incomplete'))
        ->toBe([incompleteBlockWarning('acf/fad-locations', 'background_color')]);
});

it('reports nothing for a complete block', function (): void {
    expect(fadlParse(fadlMoreData()))->not->toBe([])
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
});

it('keeps two entries whose ids only compare equal loosely', function (): void {
    expect(fadlParse(fadlData(['block_fad_locations_filter_ids' => ['5', '6']]), [], [
        'clinical_locations:5' => ['10'],
        'clinical_locations:6' => ['1e1'],
    ])['clinical_locations'] ?? null)->toBe(['10', '1e1']);
});

/**
 * Parse block data with a term resolver over the given imported terms.
 *
 * @param  array<int|string, mixed>  $data  The block data
 * @param  array<string, list<string>>  $imported  The term slugs, by `taxonomy:term id`
 * @param  array<int|string, mixed>  $terms  The export terms
 * @return array<int|string, mixed> The replicator set without its id, or the empty skip result
 */
function fadlParseWithTerms(array $data, array $imported, array $terms = []): array
{
    $termResolver = new FindADocTermResolver(fn (string $taxonomy, int $id): array => $imported["{$taxonomy}:{$id}"] ?? []);
    $set = (new FindADocLocationsParser(fadlResolver(fadlEntries()), $termResolver))->parse(
        ['data' => $data],
        'default',
        fadlAssetImporter(),
        new NullOutput,
        $terms,
        [],
        'northwest'
    );
    unset($set['id']);

    return $set;
}

it('resolves a region and a location type the export does not carry to the terms imported for them', function (): void {
    $set = fadlParseWithTerms(
        fadlData(['block_fad_locations_filter_region' => ['5629'], 'block_fad_locations_filter_type' => ['5630']]),
        ['regions:5629' => ['northwest'], 'location_types:5630' => ['clinic']]
    );

    expect($set['regions'] ?? null)->toBe(['northwest'])
        ->and($set['location_types'] ?? null)->toBe(['clinic'])
        ->and(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_term'))->toBe([]);
});

it('takes the stamped term over the export one, whose slug can differ', function (): void {
    $set = fadlParseWithTerms(
        fadlData(['block_fad_locations_filter_region' => ['5629'], 'block_fad_locations_filter_type' => ['5630']]),
        ['regions:5629' => ['northwest-arkansas'], 'location_types:5630' => ['outpatient-clinic']],
        [fadlTerm('5629', 'region', 'northwest'), fadlTerm('5630', 'location_type', 'clinic')]
    );

    expect($set['regions'] ?? null)->toBe(['northwest-arkansas'])
        ->and($set['location_types'] ?? null)->toBe(['outpatient-clinic']);
});

it('takes the export term when nothing is stamped with its id', function (): void {
    $set = fadlParseWithTerms(
        fadlData(['block_fad_locations_filter_region' => ['5629']]),
        [],
        [fadlTerm('5629', 'region', 'northwest')]
    );

    expect($set['regions'] ?? null)->toBe(['northwest'])
        ->and(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_term'))->toBe([]);
});

it('reports a term neither the export nor an imported term carries, and keeps the block and the others', function (): void {
    $set = fadlParseWithTerms(
        fadlData(['block_fad_locations_filter_region' => ['5629', '5700']]),
        ['regions:5629' => ['northwest']]
    );
    $warnings = ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_term');

    expect($set['regions'] ?? null)->toBe(['northwest'])
        ->and($set['clinical_locations'] ?? null)->toBe(['main-clinic-7-aaaa'])
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0])->toMatchArray(['term_id' => '5700', 'page_slug' => 'northwest']);
});
