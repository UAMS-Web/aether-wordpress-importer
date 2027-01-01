<?php

declare(strict_types=1);

use Mockery\MockInterface;
use Symfony\Component\Console\Output\NullOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\FindADocProvidersParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FindADocEntryResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FindADocTermResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

/**
 * Tests that `FindADocProvidersParser` maps an ACF Find-a-Doc Providers block
 * onto the `uamsweb_block_fad_providers` set: its required fields, the
 * expertise, location and provider lookups against the entries already imported
 * (#914), the region term paths, the optional more link, and the warning each
 * incomplete block gives (#919).
 *
 * @command  php vendor/bin/pest tests/Integration/FindADocProvidersParserTest.php
 */
require_once __DIR__.'/../Support/incomplete-block-test-support.php';

uses(StatamicTestCase::class);

beforeEach(function (): void {
    ProcessingContext::clearWordPressPageLink();
    FindADocProvidersParser::resetTermsUsed();
    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    ProcessingContext::clearWordPressPageLink();
    FindADocProvidersParser::resetTermsUsed();
    ImportWarningManager::clearWarnings();
});

/**
 * An `AssetImporter` that imports nothing and knows no source blog.
 */
function fadAssetImporter(): AssetImporter
{
    /** @var AssetImporter&MockInterface $assetImporter */
    $assetImporter = Mockery::mock(AssetImporter::class)->shouldIgnoreMissing();

    return $assetImporter;
}

/**
 * A resolver over entries that stand in for the imported ones.
 *
 * @param  array<int|string, mixed>  $entries  The entry ids, by `collection:post id`
 * @param  list<array{string, string, string}>  $lookups  Each lookup the resolver makes, appended to
 */
function fadResolver(array $entries, array &$lookups = []): FindADocEntryResolver
{
    return new FindADocEntryResolver(function (string $collection, string $site, string $postId) use ($entries, &$lookups): array {
        $lookups[] = [$collection, $site, $postId];

        $found = $entries["{$collection}:{$postId}"] ?? [];

        return \is_array($found) ? array_values(array_filter($found, \is_string(...))) : [];
    });
}

/**
 * An export term with an id, a slug and a parent slug.
 *
 * @param  string  $id  The term id
 * @param  string  $slug  The term slug
 * @param  string  $parent  The parent term's slug, or empty for none
 */
function fadTerm(string $id, string $slug, string $parent = ''): SimpleXMLElement
{
    return new SimpleXMLElement(
        '<wp:term xmlns:wp="http://wordpress.org/export/1.2/">'
        ."<wp:term_id>{$id}</wp:term_id><wp:term_slug>{$slug}</wp:term_slug><wp:term_parent>{$parent}</wp:term_parent></wp:term>"
    );
}

/**
 * Block data with the required fields and one provider filter.
 *
 * @param  array<int|string, mixed>  $fields  Fields to add or override
 * @return array<int|string, mixed> The block data
 */
function fadData(array $fields = []): array
{
    return array_merge([
        'block_fad_providers_heading' => 'Heading',
        'block_fad_providers_description' => 'Description',
        'block_fad_providers_filter_ids' => ['7'],
    ], $fields);
}

/**
 * The entries the default data's provider filter resolves against.
 *
 * @return array<string, list<string>> The entry ids, by `collection:post id`
 */
function fadEntries(): array
{
    return ['people:7' => ['dr-smith-7-aaaa']];
}

/**
 * Parse block data.
 *
 * @param  array<int|string, mixed>  $data  The block data
 * @param  array<int|string, mixed>  $terms  The export terms
 * @param  array<int|string, mixed>|null  $entries  The imported entries, or null for the default provider
 * @param  ?string  $pageSlug  The page slug
 * @return array<int|string, mixed> The replicator set without its id, or the empty skip result
 */
function fadParse(array $data, array $terms = [], ?array $entries = null, ?string $pageSlug = 'page'): array
{
    $set = (new FindADocProvidersParser(fadResolver($entries ?? fadEntries())))->parse(
        ['data' => $data],
        'default',
        fadAssetImporter(),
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
function fadExpected(array $fields = []): array
{
    return array_merge([
        'type' => 'uamsweb_block_fad_providers',
        'block_heading' => 'Heading',
        'hide_block_heading' => false,
        'block_description' => 'Description',
        'background_color' => 'bg-white',
        'more_query' => false,
        'enable_filtering' => false,
        'enabled' => true,
        'providers' => ['dr-smith-7-aaaa'],
    ], $fields);
}

it('maps every field of a full block', function (): void {
    expect(fadParse([
        'field_block_fad_providers_heading' => 'Our <b>doctors</b>',
        'field_block_fad_providers_description' => 'Find <i>one</i>',
        'field_block_fad_providers_background_color' => 'bg-gray',
        'field_block_fad_providers_filter_aoe' => ['1'],
        'field_block_fad_providers_filter_location' => ['2'],
        'field_block_fad_providers_filter_region' => ['3'],
        'field_block_fad_providers_filter_ids' => ['7'],
        'field_block_fad_providers_more' => '1',
        'field_block_fad_providers_more_text' => 'More <b>doctors</b>',
        'field_block_fad_providers_more_button_text' => 'See <b>all</b>',
        'field_block_fad_providers_more_button_url' => ['url' => 'https://example.org/find/', 'target' => '_blank'],
        'field_block_fad_providers_more_button_description' => 'All <b>providers</b>',
    ], [fadTerm('3', 'central')], [
        'clinical_expertise:1' => ['cardiology-1-bbbb'],
        'clinical_locations:2' => ['main-clinic-2-cccc'],
        'people:7' => ['dr-smith-7-aaaa'],
    ]))->toBe([
        'type' => 'uamsweb_block_fad_providers',
        'block_heading' => 'Our doctors',
        'hide_block_heading' => false,
        'block_description' => 'Find one',
        'background_color' => 'bg-gray',
        'more_query' => true,
        'enable_filtering' => false,
        'enabled' => true,
        'expertise' => ['cardiology-1-bbbb'],
        'clinical_locations' => ['main-clinic-2-cccc'],
        'regions' => ['central'],
        'providers' => ['dr-smith-7-aaaa'],
        'more_heading' => 'More doctors',
        'more_button_text' => 'See all',
        'more_button_url' => 'https://example.org/find/',
        'more_button_target' => true,
        'more_button_link_description' => 'All providers',
    ]);
});

it('reads attributes that carry no data key, or a data key that is not an array', function (array $attributes): void {
    $set = (new FindADocProvidersParser(fadResolver(fadEntries())))->parse($attributes, 'default', fadAssetImporter(), new NullOutput, [], []);
    unset($set['id']);

    expect($set)->toBe(fadExpected());
})->with([
    'no data key' => [fadData()],
    'a data key that is not an array' => [array_merge(fadData(), ['data' => 'x'])],
]);

it('reads scalar text values as strings and defaults the rest', function (mixed $value, string $text, string $background): void {
    expect(fadParse(fadData([
        'block_fad_providers_heading' => $value,
        'block_fad_providers_description' => $value,
        'block_fad_providers_background_color' => $value,
    ])))->toBe(fadExpected([
        'block_heading' => $text,
        'block_description' => $text,
        'background_color' => $background,
    ]));
})->with([
    'an integer' => [5, '5', '5'],
    'true' => [true, '1', '1'],
]);

it('defaults a background color that is missing, null or not scalar', function (mixed $value): void {
    expect(fadParse(fadData(['block_fad_providers_background_color' => $value]))['background_color'] ?? null)
        ->toBe('bg-white');
})->with([
    'null' => [null],
    'an array' => [['bg-gray']],
]);

it('truncates the description to 290 characters', function (int $length, int $kept): void {
    expect(fadParse(fadData(['block_fad_providers_description' => str_repeat('a', $length)]))['block_description'] ?? null)
        ->toBe(str_repeat('a', $kept));
})->with([
    'one over' => [291, 290],
    'exactly' => [290, 290],
]);

it('keeps a block missing a required field, and reports it once with the page and the field', function (array $fields, array $changed, string $empty): void {
    /** @var array<string, mixed> $changed */
    ProcessingContext::setWordPressPageLink('https://example.org/doctors/');

    $expected = array_filter(fadExpected($changed), static fn (mixed $value): bool => $value !== null);
    $set = fadParse(fadData($fields));

    /** @var string $heading */
    $heading = $set['block_heading'] ?? null;

    expect($set)->toBe($expected)
        ->and(ImportWarningManager::getAllWarnings())->toBe(['content' => ['block_kept_incomplete' => [
            incompleteBlockWarning('acf/fad-providers', $empty, $heading, pageUrl: 'https://example.org/doctors/'),
        ]]]);
})->with([
    'no heading' => [['block_fad_providers_heading' => null], ['block_heading' => ''], 'block_heading'],
    'a heading of tags only' => [['block_fad_providers_heading' => '<b></b>'], ['block_heading' => ''], 'block_heading'],
    'a heading that is an array' => [['block_fad_providers_heading' => ['x']], ['block_heading' => ''], 'block_heading'],
    'no filter' => [['block_fad_providers_filter_ids' => []], ['providers' => null], 'filters'],
    'filters that are all empty' => [['block_fad_providers_filter_ids' => ['', null, ['7']]], ['providers' => null], 'filters'],
    'an empty background color' => [['block_fad_providers_background_color' => ''], ['background_color' => ''], 'background_color'],
    'several fields' => [
        ['block_fad_providers_heading' => '', 'block_fad_providers_background_color' => ''],
        ['block_heading' => '', 'background_color' => ''],
        'block_heading, background_color',
    ],
]);

it('keeps a block that carries no data at all', function (): void {
    $set = (new FindADocProvidersParser(fadResolver([])))->parse(
        ['name' => 'acf/fad-providers', 'align' => 'full', 'mode' => 'auto'],
        'default',
        fadAssetImporter(),
        new NullOutput
    );
    unset($set['id']);

    $expected = fadExpected(['block_heading' => '', 'block_description' => '']);
    unset($expected['providers']);

    expect($set)->toBe($expected)
        ->and(ImportWarningManager::getWarnings('content', 'block_kept_incomplete'))
        ->toBe([incompleteBlockWarning('acf/fad-providers', 'block_heading, filters', '', null)]);
});

/**
 * The set a block with only one filter maps to.
 *
 * @param  string  $setKey  The set key the filter maps to
 * @param  list<string>  $values  The mapped values
 * @return array<string, mixed> The replicator set without its id
 */
function fadOneFilter(string $setKey, array $values): array
{
    $set = fadExpected();
    unset($set['providers']);
    $set[$setKey] = $values;

    return $set;
}

it('keeps a block with any one filter', function (string $key, array $entries, array $terms, array $expected): void {
    expect(fadParse([
        'block_fad_providers_heading' => 'Heading',
        'block_fad_providers_description' => 'Description',
        $key => ['5'],
    ], $terms, $entries))->toBe($expected)
        ->and(ImportWarningManager::getWarnings('content', 'block_kept_incomplete'))->toBe([]);
})->with([
    'expertise' => ['block_fad_providers_filter_aoe', ['clinical_expertise:5' => ['aoe-5-x']], [], fadOneFilter('expertise', ['aoe-5-x'])],
    'a location' => ['block_fad_providers_filter_location', ['clinical_locations:5' => ['loc-5-x']], [], fadOneFilter('clinical_locations', ['loc-5-x'])],
    'a region' => ['block_fad_providers_filter_region', [], [fadTerm('5', 'north')], fadOneFilter('regions', ['north'])],
    'a provider' => ['block_fad_providers_filter_ids', ['people:5' => ['doc-5-x']], [], fadOneFilter('providers', ['doc-5-x'])],
]);

it('normalizes a filter into a list of non-empty string ids', function (mixed $filter, array $providers): void {
    expect(fadParse(fadData(['block_fad_providers_filter_ids' => $filter]), [], [
        'people:7' => ['a-7-x'],
        'people:8' => ['b-8-x'],
    ])['providers'] ?? null)->toBe($providers);
})->with([
    'a single string' => ['7', ['a-7-x']],
    'a single integer' => [8, ['b-8-x']],
    'a list with empty and non-scalar entries' => [['', 8, null, ['7'], '7'], ['b-8-x', 'a-7-x']],
]);

it('looks a post up by both its collection and its id', function (): void {
    expect(fadParse(fadData(), [], [
        'clinical_expertise:7' => ['wrong-collection-7-x'],
        'people:70' => ['wrong-id-70-x'],
        'people:7' => ['right-7-x'],
    ])['providers'] ?? null)->toBe(['right-7-x']);
});

it('names an entry once however many times a block names its post', function (): void {
    expect(fadParse(fadData(['block_fad_providers_filter_ids' => ['7', '7']]))['providers'] ?? null)
        ->toBe(['dr-smith-7-aaaa']);
});

it('reports each filtered post no entry carries, once per page, and keeps the rest', function (string $key, string $postType, string $collection, string $field): void {
    ProcessingContext::setWordPressPageLink('https://example.org/doctors/');

    $set = fadParse(fadData([$key => ['9', '7', '9']]), [], ['people:7' => ['dr-smith-7-aaaa'], "{$collection}:7" => ['kept-7-x']]);

    expect($set[$field] ?? null)->toBe(['kept-7-x'])
        ->and(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_post'))->toBe([
            [
                'site' => 'default',
                'page_slug' => 'page',
                'page_url' => 'https://example.org/doctors/',
                'post_type' => $postType,
                'post_id' => '9',
                'reason' => "No `{$collection}` entry carries WordPress post id 9. The post is not imported yet, or it no longer exists. What did resolve is kept.",
            ],
        ]);
})->with([
    'expertise' => ['block_fad_providers_filter_aoe', 'expertise', 'clinical_expertise', 'expertise'],
    'a location' => ['block_fad_providers_filter_location', 'location', 'clinical_locations', 'clinical_locations'],
]);

it('reports a provider no entry carries, and keeps the ones it can', function (): void {
    expect(fadParse(fadData(['block_fad_providers_filter_ids' => ['9', '7', '8']]))['providers'] ?? null)
        ->toBe(['dr-smith-7-aaaa'])
        ->and(array_column(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_post'), 'post_id'))
        ->toBe(['9', '8']);
});

it('reports the same missing post again on another page', function (): void {
    ProcessingContext::setWordPressPageLink('https://example.org/one/');
    fadParse(fadData(['block_fad_providers_filter_ids' => ['9']]));
    ProcessingContext::setWordPressPageLink('https://example.org/two/');
    fadParse(fadData(['block_fad_providers_filter_ids' => ['9']]));

    expect(array_column(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_post'), 'page_url'))
        ->toBe(['https://example.org/one/', 'https://example.org/two/']);
});

it('leaves a block with no resolvable post a block with no posts', function (): void {
    expect(fadParse(fadData(['block_fad_providers_filter_ids' => ['9']]))['providers'] ?? null)->toBeNull();
});

it('looks providers up on the default site and clinical posts on the page site', function (): void {
    $lookups = [];
    $parser = new FindADocProvidersParser(fadResolver([], $lookups));

    $parser->parse(['data' => fadData([
        'block_fad_providers_filter_aoe' => ['1'],
        'block_fad_providers_filter_location' => ['2'],
    ])], 'student_information_system', fadAssetImporter(), new NullOutput);

    expect($lookups)->toBe([
        ['clinical_expertise', 'student_information_system', '1'],
        ['clinical_locations', 'student_information_system', '2'],
        ['people', 'default', '7'],
    ]);
});

it('builds each region slug from its ancestors', function (array $terms, array $regions): void {
    expect(fadParse(fadData(['block_fad_providers_filter_region' => ['3', '9']]), $terms)['regions'] ?? null)
        ->toBe($regions);
})->with([
    'a grandparent and a parent' => [
        [fadTerm('1', 'state'), fadTerm('2', 'central', 'state'), fadTerm('3', 'city', 'central')],
        ['state_central_city', 'term-9'],
    ],
    'a parent slug no term carries' => [[fadTerm('3', 'city', 'gone')], ['city', 'term-9']],
    'the first term carrying the parent slug' => [
        [fadTerm('3', 'city', 'p'), 'not a term', fadTerm('5', 'p'), fadTerm('6', 'p', 'top'), fadTerm('7', 'top')],
        ['p_city', 'term-9'],
    ],
    'a parent term with no id' => [[fadTerm('', 'p'), fadTerm('3', 'city', 'p')], ['city', 'term-9']],
    'a term with no slug' => [[fadTerm('3', ''), fadTerm('9', 'nine')], ['term-3', 'nine']],
    'a term with no id' => [[fadTerm('', 'x', ''), fadTerm('3', 'city')], ['city', 'term-9']],
    'a circular parent' => [[fadTerm('3', 'a', 'b'), fadTerm('9', 'b', 'a')], ['a_b_a', 'b_a_b']],
    'a term that is its own parent' => [[fadTerm('3', 'a', 'a')], ['a_a', 'term-9']],
]);

it('records the pages each region term is used on, once each', function (): void {
    fadParse(fadData(['block_fad_providers_filter_region' => ['3', '4']]), [], null, 'one');
    fadParse(fadData(['block_fad_providers_filter_region' => ['3']]), [], null, 'one');
    fadParse(fadData(['block_fad_providers_filter_region' => ['3']]), [], null, 'two');

    expect(FindADocProvidersParser::getTermsUsed())->toBe(['3' => ['one', 'two'], '4' => ['one']]);
});

it('records no region use without a page slug', function (?string $pageSlug): void {
    expect(fadParse(fadData(['block_fad_providers_filter_region' => ['3']]), [], null, $pageSlug)['regions'] ?? null)
        ->toBe(['term-3'])
        ->and(FindADocProvidersParser::getTermsUsed())->toBe([]);
})->with([
    'null' => [null],
    'empty' => [''],
]);

it('forgets the recorded region uses on reset', function (): void {
    fadParse(fadData(['block_fad_providers_filter_region' => ['3']]));
    FindADocProvidersParser::resetTermsUsed();

    expect(FindADocProvidersParser::getTermsUsed())->toBe([]);
});

it('adds the more link only when it is switched on exactly', function (mixed $more): void {
    expect(fadParse(fadData([
        'block_fad_providers_more' => $more,
        'block_fad_providers_more_text' => 'More',
        'block_fad_providers_more_button_text' => 'See all',
        'block_fad_providers_more_button_url' => ['url' => 'https://example.org/find/'],
    ])))->toBe(fadExpected());
})->with([
    'zero' => ['0'],
    'an integer one' => [1],
    'true' => [true],
    'missing' => [null],
]);

it('opens the more link in a new tab only for a _blank target', function (mixed $urlData, bool $target, ?string $description): void {
    $set = fadParse(fadData([
        'block_fad_providers_more' => '1',
        'block_fad_providers_more_text' => 'More',
        'block_fad_providers_more_button_text' => 'See all',
        'block_fad_providers_more_button_url' => $urlData,
        'block_fad_providers_more_button_description' => $description,
    ]));

    expect($set['more_button_target'] ?? null)->toBe($target)
        ->and($set)->not->toHaveKey('more_button_link_description');
})->with([
    'no target' => [['url' => 'https://example.org/find/'], false, null],
    'another target' => [['url' => 'https://example.org/find/', 'target' => '_self'], false, ''],
]);

it('keeps a block whose more link is missing a field, and reports it', function (array $fields, string $empty): void {
    $more = fadData([
        'block_fad_providers_more' => '1',
        'block_fad_providers_more_text' => 'More',
        'block_fad_providers_more_button_text' => 'See all',
        'block_fad_providers_more_button_url' => ['url' => 'https://example.org/find/'],
    ]);
    $complete = fadParse($more);

    expect(ImportWarningManager::getAllWarnings())->toBe([])
        ->and(fadParse(array_merge($more, $fields)))->toBe(array_merge($complete, [$empty => '']))
        ->and(ImportWarningManager::getWarnings('content', 'block_kept_incomplete'))
        ->toBe([incompleteBlockWarning('acf/fad-providers', $empty)]);
})->with([
    'no heading' => [['block_fad_providers_more_text' => '<b></b>'], 'more_heading'],
    'no button text' => [['block_fad_providers_more_button_text' => null], 'more_button_text'],
    'no button URL' => [['block_fad_providers_more_button_url' => ['target' => '']], 'more_button_url'],
    'a button URL that is not an array' => [['block_fad_providers_more_button_url' => 'https://example.org/find/'], 'more_button_url'],
]);

it('tells numeric term ids apart while walking the ancestors', function (): void {
    expect(fadParse(fadData(['block_fad_providers_filter_region' => ['01']]), [
        fadTerm('01', 'a', 'b'),
        fadTerm('1', 'b', 'c'),
        fadTerm('2', 'c'),
    ])['regions'] ?? null)->toBe(['c_b_a']);
});

it('gives no parent to a term without a parent slug, even when a term has no slug', function (): void {
    expect(fadParse(fadData(['block_fad_providers_filter_region' => ['5']]), [
        fadTerm('5', ''),
        fadTerm('5', 'b'),
    ])['regions'] ?? null)->toBe(['b']);
});

it('tells numeric page slugs apart when recording region use', function (): void {
    fadParse(fadData(['block_fad_providers_filter_region' => ['3']]), [], null, '1');
    fadParse(fadData(['block_fad_providers_filter_region' => ['3']]), [], null, '01');

    expect(FindADocProvidersParser::getTermsUsed())->toBe(['3' => ['1', '01']]);
});

it('keeps two entries whose ids only compare equal loosely', function (): void {
    expect(fadParse(fadData(['block_fad_providers_filter_ids' => ['5', '6']]), [], [
        'people:5' => ['10'],
        'people:6' => ['1e1'],
    ])['providers'] ?? null)->toBe(['10', '1e1']);
});

/**
 * Parse block data with a term resolver over the given imported terms.
 *
 * @param  array<int|string, mixed>  $data  The block data
 * @param  array<string, list<string>>  $imported  The term slugs, by `taxonomy:term id`
 * @param  array<int|string, mixed>  $terms  The export terms
 * @return array<int|string, mixed> The replicator set without its id, or the empty skip result
 */
function fadParseWithTerms(array $data, array $imported, array $terms = []): array
{
    $termResolver = new FindADocTermResolver(fn (string $taxonomy, int $id): array => $imported["{$taxonomy}:{$id}"] ?? []);
    $set = (new FindADocProvidersParser(fadResolver(fadEntries()), $termResolver))->parse(
        ['data' => $data],
        'default',
        fadAssetImporter(),
        new NullOutput,
        $terms,
        [],
        'northwest'
    );
    unset($set['id']);

    return $set;
}

it('resolves a region the export does not carry to the term imported for it', function (): void {
    $set = fadParseWithTerms(fadData(['block_fad_providers_filter_region' => ['5629']]), ['regions:5629' => ['northwest']]);

    expect($set['regions'] ?? null)->toBe(['northwest'])
        ->and(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_term'))->toBe([]);
});

it('takes the stamped region over the export one, whose slug can differ', function (): void {
    $set = fadParseWithTerms(
        fadData(['block_fad_providers_filter_region' => ['5629']]),
        ['regions:5629' => ['northwest-arkansas']],
        [fadTerm('5629', 'northwest')]
    );

    expect($set['regions'] ?? null)->toBe(['northwest-arkansas']);
});

it('takes the export region when nothing is stamped with its id, and keeps the ancestors in its path', function (): void {
    $set = fadParseWithTerms(
        fadData(['block_fad_providers_filter_region' => ['3']]),
        [],
        [fadTerm('9', 'state'), fadTerm('3', 'city', 'state')]
    );

    expect($set['regions'] ?? null)->toBe(['state_city'])
        ->and(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_term'))->toBe([]);
});

it('reports a region neither the export nor an imported term carries, and keeps the placeholder and the block', function (): void {
    $set = fadParseWithTerms(fadData(['block_fad_providers_filter_region' => ['5629', '5700']]), ['regions:5629' => ['northwest']]);
    $warnings = ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_term');

    expect($set['regions'] ?? null)->toBe(['northwest', 'term-5700'])
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0])->toMatchArray(['term_id' => '5700', 'page_slug' => 'northwest']);
});

it('imports an empty or missing description empty, and reports nothing for it (#1066)', function (array $fields): void {
    expect(fadParse(fadData($fields)))->toBe(fadExpected(['block_description' => '']))
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
})->with([
    'an empty description' => [['block_fad_providers_description' => '']],
    'no description' => [['block_fad_providers_description' => null]],
]);

it('still reports a required field left empty beside an empty description (#1066)', function (): void {
    expect(fadParse(fadData(['block_fad_providers_description' => '', 'block_fad_providers_background_color' => ''])))
        ->toBe(fadExpected(['block_description' => '', 'background_color' => '']))
        ->and(ImportWarningManager::getWarnings('content', 'block_kept_incomplete'))
        ->toBe([incompleteBlockWarning('acf/fad-providers', 'background_color')]);
});
