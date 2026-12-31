<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use Symfony\Component\Console\Output\NullOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\FindADocFacetsParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\FindADocRecognitionsParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\PageBuilder\AcfBlockParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRecognitionMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

/**
 * Tests that `FindADocRecognitionsParser` and `FindADocFacetsParser` map the two ACF
 * Find-a-Doc blocks no set was written for onto the providers and locations sets (#920),
 * and that each loss is reported.
 *
 * @command  php vendor/bin/pest tests/Integration/FindADocFadBlocksParserTest.php
 */
uses(StatamicTestCase::class);

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearWordPressPageLink();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
});

/**
 * The content warnings of one type, in the order recorded.
 *
 * @return list<array<string, mixed>>
 */
function fadbWarnings(string $type): array
{
    $warnings = ImportWarningManager::getWarningsByCategory('content')[$type] ?? [];

    $list = [];
    foreach (\is_array($warnings) ? $warnings : [] as $warning) {
        if (\is_array($warning)) {
            /** @var array<string, mixed> $warning */
            $list[] = $warning;
        }
    }

    return $list;
}

/**
 * A `recognition` term element.
 */
function fadbTerm(string $id, string $taxonomy, string $slug, string $name): SimpleXMLElement
{
    return new SimpleXMLElement(
        '<wp:term xmlns:wp="http://wordpress.org/export/1.2/">'
        ."<wp:term_id>{$id}</wp:term_id><wp:term_taxonomy>{$taxonomy}</wp:term_taxonomy>"
        ."<wp:term_slug>{$slug}</wp:term_slug><wp:term_name>{$name}</wp:term_name></wp:term>"
    );
}

/**
 * A recognitions parser over a host holding the given list entries.
 *
 * @param  array<string, string>  $ids  Entry ids by slug
 */
function fadbRecognitions(array $ids): FindADocRecognitionsParser
{
    return new FindADocRecognitionsParser(new ProviderRecognitionMapper(
        static fn (): array => ['titles' => \array_map(static fn (string $slug): string => $slug, \array_combine(\array_keys($ids), \array_keys($ids))), 'ids' => $ids]
    ));
}

/**
 * The block as the export holds it on make-an-appointment.
 *
 * @return array<string, mixed>
 */
function fadbFacetsBlock(): array
{
    return [
        'name' => 'acf/uamswp-fad-facetwp-blocks',
        'data' => [
            'facetwp_block_heading' => 'Location Phone Numbers',
            'facetwp_block_hide_heading' => '0',
            'facetwp_block_pre_template_facets_0_facet_name' => 'search',
            'facetwp_block_pre_template_facets' => 1,
            'facetwp_block_facet_template' => 'location_list',
            'facetwp_block_post_template_facets' => '',
            'facetwp_block_include_pager' => '1',
            'facetwp_block_background_color' => 'bg-gray',
        ],
        'align' => 'full',
    ];
}

it('maps a recognitions block onto the providers set filtered to the matching list', function (): void {
    $terms = [fadbTerm('7893', 'recognition', 'castle-connolly-top-doctors-2024', 'Castle Connolly Top Doctors 2024')];

    $set = fadbRecognitions(['castle-connolly-top-doctors-2024' => 'list-1'])
        ->parse(['name' => 'acf/fad-recognitions', 'data' => ['select_recognition_list' => '7893']], 'default', $terms, 'castle');

    expect($set)->toMatchArray([
        'type' => 'uamsweb_block_fad_providers',
        'enabled' => true,
        'block_heading' => 'Castle Connolly Top Doctors 2024',
        'hide_block_heading' => false,
        'block_description' => '',
        'background_color' => 'bg-white',
        'more_query' => false,
        'enable_filtering' => false,
        'layout' => 'table',
        'recognition_lists' => ['list-1'],
    ])
        ->and($set['id'])->toBeString()
        ->and(ImportWarningManager::getWarningsByCategory('content'))->toBe([]);
});

it('skips a recognitions block whose list the host does not hold or the export does not name', function (string $listId, array $terms, string $list): void {
    ProcessingContext::setWordPressPageLink('https://old.test/castle/');

    $set = fadbRecognitions(['castle-connolly-top-doctors-2024' => 'list-1'])
        ->parse(['data' => ['select_recognition_list' => $listId]], 'health', $terms, 'castle');

    // The summary names the page and the list (#1292)
    expect($set)->toBe([])
        ->and(ImportWarningManager::getWarningsByCategory('content'))->toBe(['fad_recognition_list_not_found' => [[
            'site' => 'health',
            'page_slug' => 'castle',
            'page_url' => 'https://old.test/castle/',
            'term_id' => $listId,
            'list' => $list,
        ]]]);
})->with([
    'a list the host lacks' => ['7893', [fadbTerm('7893', 'recognition', 'other-list', '&lt;b&gt;Other&lt;/b&gt; List')], 'Other List'],
    'a term the export lacks' => ['9999', [fadbTerm('7893', 'recognition', 'castle-connolly-top-doctors-2024', 'Castle')], ''],
    'no list' => ['', [], ''],
    'a term of another taxonomy' => ['7893', [fadbTerm('7893', 'category', 'castle-connolly-top-doctors-2024', 'Castle')], ''],
]);

it('maps a locations facet template onto the locations table and does not report its search facet', function (): void {
    ProcessingContext::setWordPressPageLink('https://old.test/make-an-appointment/');

    $set = (new FindADocFacetsParser)->parse(fadbFacetsBlock(), 'default', 'make-an-appointment');

    expect($set)->toMatchArray([
        'type' => 'uamsweb_block_fad_locations',
        'enabled' => true,
        'block_heading' => 'Location Phone Numbers',
        'hide_block_heading' => false,
        'block_description' => '',
        'background_color' => 'bg-gray',
        'more_query' => false,
        'layout' => 'table',
        'table_paginate' => true,
        'table_columns' => ['general_phone', 'appointment_phone'],
    ])
        ->and(ImportWarningManager::getWarningsByCategory('content'))->toBe([]);
});

it('keeps a hidden heading and the default background, and reports no loss for a template with no facets', function (): void {
    $block = ['data' => [
        'facetwp_block_heading' => 'Locations',
        'facetwp_block_hide_heading' => '1',
        'facetwp_block_facet_template' => 'location_list',
        'facetwp_block_include_pager' => '0',
    ]];

    $set = (new FindADocFacetsParser)->parse($block, 'default', 'locations');

    expect($set)->toMatchArray(['hide_block_heading' => true, 'background_color' => 'bg-white', 'table_paginate' => false])->and($set)->not->toHaveKey('table_per_page')
        ->and(fadbWarnings('fad_facets_features_lost'))->toBe([]);
});

it('maps a providers facet template onto the providers table, without phone columns', function (): void {
    $block = fadbFacetsBlock();
    $block['data'] = ['facetwp_block_facet_template' => 'provider_list', 'facetwp_block_heading' => 'Location Phone Numbers'];

    $set = (new FindADocFacetsParser)->parse($block, 'default', 'doctors');

    expect($set)->toMatchArray(['type' => 'uamsweb_block_fad_providers', 'layout' => 'table', 'block_heading' => 'Location Phone Numbers'])
        ->and($set)->not->toHaveKey('table_columns');
});

it('does not map a facet template that lists neither locations nor providers', function (): void {
    $block = fadbFacetsBlock();
    $block['data'] = ['facetwp_block_facet_template' => 'news_list'];

    $set = (new FindADocFacetsParser)->parse($block, 'default', 'doctors');

    expect($set)->toBe([])
        ->and(fadbWarnings('fad_facets_template_unmapped')[0])->toMatchArray([
            'page_slug' => 'doctors',
            'template' => 'news_list',
        ])
        ->and(fadbWarnings('fad_facets_features_lost'))->toBe([]);
});

/**
 * Parse each node of the fragment in turn through an `AcfBlockParser` that matches one recognition list.
 *
 * @param  list<SimpleXMLElement>  $terms  The export's terms
 * @return list<?array<int|string, mixed>> The set each block gave, in order
 */
function fadbParseBlocks(string $html, array $terms): array
{
    $parser = new AcfBlockParser(findADocRecognitionsParser: fadbRecognitions(['castle-connolly-top-doctors-2024' => 'list-1']));
    $document = new DOMDocument;
    $document->loadHTML('<html><body>'.$html.'</body></html>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    $nodes = $document->getElementsByTagName('body')->item(0)?->childNodes;
    /** @var AssetImporter&MockInterface $assets */
    $assets = Mockery::mock(AssetImporter::class)->shouldIgnoreMissing();
    $sets = [];

    for ($index = 0; $nodes instanceof DOMNodeList && $index < $nodes->length; $index++) {
        $node = $nodes->item($index);
        $result = $node instanceof DOMNode ? $parser->parseNode($node, $index, $nodes, 'default', $assets, new NullOutput, [], $terms, [], 'castle') : null;

        if ($result !== null && $result['processed'] === true) {
            $sets[] = $result['set'];
            $index += max(0, $result['skipCount'] - 1);
        }
    }

    return $sets;
}

it('names a recognitions block with the heading of the empty section just before it, and reports the pairing', function (): void {
    $terms = [fadbTerm('7893', 'recognition', 'castle-connolly-top-doctors-2024', 'Castle Connolly Top Doctors 2024')];
    $html = '<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"Castle Connolly Top Doctors at UAMS Health"}} --><!-- /wp:acf/uams-section -->'
        .'<!-- wp:acf/fad-recognitions {"name":"acf/fad-recognitions","data":{"select_recognition_list":"7893"}} /-->';

    $sets = fadbParseBlocks($html, $terms);

    expect($sets)->toHaveCount(2)
        ->and($sets[0])->toBeNull()
        ->and($sets[1])->toMatchArray(['block_heading' => 'Castle Connolly Top Doctors at UAMS Health', 'recognition_lists' => ['list-1']])
        ->and(fadbWarnings('fad_heading_from_section'))->toBe([[
            'page_slug' => 'castle',
            'block' => 'acf/fad-recognitions',
            'page_url' => null,
            'heading' => 'Castle Connolly Top Doctors at UAMS Health',
        ]]);
});

it('keeps the list name when no empty section comes just before the recognitions block', function (): void {
    $terms = [fadbTerm('7893', 'recognition', 'castle-connolly-top-doctors-2024', 'Castle Connolly Top Doctors 2024')];
    $block = '<!-- wp:acf/fad-recognitions {"name":"acf/fad-recognitions","data":{"select_recognition_list":"7893"}} /-->';

    $afterOther = fadbParseBlocks('<!-- wp:acf/fad-recognitions {"data":{"select_recognition_list":"1"}} /-->'.$block, $terms);
    $alone = fadbParseBlocks($block, $terms);

    expect($alone[0])->toMatchArray(['block_heading' => 'Castle Connolly Top Doctors 2024'])
        ->and($afterOther[1])->toMatchArray(['block_heading' => 'Castle Connolly Top Doctors 2024'])
        ->and(fadbWarnings('fad_heading_from_section'))->toBe([]);
});

it('leaves no empty item where a block was skipped, and keeps the block after it (#1292)', function (string $skipped): void {
    $html = $skipped.'<!-- wp:acf/uamswp-fad-facetwp-blocks {"name":"acf/uamswp-fad-facetwp-blocks","data":{"facetwp_block_heading":"Phones","facetwp_block_facet_template":"location_list"}} /-->';
    /** @var AssetImporter&MockInterface $assets */
    $assets = Mockery::mock(AssetImporter::class)->shouldIgnoreMissing();

    // Both callers of the block parser keep any set that is not null
    $fromNodes = fadbParseBlocks($html, []);
    $fromHtml = (new AcfBlockParser(findADocRecognitionsParser: fadbRecognitions(['castle-connolly-top-doctors-2024' => 'list-1'])))
        ->parseAcfBlocksFromHtml($html, 'default', $assets, new NullOutput, [], [], [], 'castle')['acfSets'];

    expect($fromNodes)->toHaveCount(2)
        ->and($fromNodes[0])->toBeNull()
        ->and($fromNodes[1])->toMatchArray(['block_heading' => 'Phones'])
        ->and($fromHtml)->toHaveCount(1)
        ->and(data_get($fromHtml, '0'))->toMatchArray(['block_heading' => 'Phones']);
})->with([
    'a recognitions block' => ['<!-- wp:acf/fad-recognitions {"name":"acf/fad-recognitions","data":{"select_recognition_list":"1"}} /-->'],
    'a facets block' => ['<!-- wp:acf/uamswp-fad-facetwp-blocks {"name":"acf/uamswp-fad-facetwp-blocks","data":{"facetwp_block_facet_template":"news_list"}} /-->'],
]);

it('leaves no empty item where an image-side block has no picture (#1292)', function (): void {
    /** @var AssetImporter&MockInterface $assets */
    $assets = Mockery::mock(AssetImporter::class)->shouldIgnoreMissing();
    $assets->shouldReceive('getUploadImages')->andReturn(true);

    $html = '<!-- wp:acf/image-side {"name":"acf/image-side","data":{"side_image_heading":"About us"}} /-->';

    expect((new AcfBlockParser)->parseAcfBlocksFromHtml($html, 'default', $assets, new NullOutput, [], [], [], 'castle'))
        ->toBe(['acfSets' => [], 'remainingHtml' => '']);
});

it('gives a skipped block no item and reports no pairing when an empty section comes before it (#1292)', function (): void {
    $html = '<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"Awards"}} --><!-- /wp:acf/uams-section -->'
        .'<!-- wp:acf/fad-recognitions {"name":"acf/fad-recognitions","data":{"select_recognition_list":"1"}} /-->';

    expect(fadbParseBlocks($html, []))->toBe([null, null])
        ->and(fadbWarnings('fad_heading_from_section'))->toBe([]);
});

it('names a FacetWP block with the heading of the empty section just before it', function (): void {
    $html = '<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"Phone Numbers"}} --><!-- /wp:acf/uams-section -->'
        .'<!-- wp:acf/uamswp-fad-facetwp-blocks {"name":"acf/uamswp-fad-facetwp-blocks","data":{"facetwp_block_heading":"Own heading","facetwp_block_facet_template":"location_list"}} /-->';

    $sets = fadbParseBlocks($html, []);

    expect($sets[1])->toMatchArray(['type' => 'uamsweb_block_fad_locations', 'block_heading' => 'Phone Numbers'])
        ->and(fadbWarnings('fad_heading_from_section')[0]['block'])->toBe('acf/uamswp-fad-facetwp-blocks');
});

it('routes a facet template by its name whatever the case', function (string $template, string $type): void {
    expect((new FindADocFacetsParser)->parse(['data' => ['facetwp_block_facet_template' => $template]], 'default', 'doctors'))
        ->toMatchArray(['type' => $type]);
})->with([
    'locations in capitals' => ['LOCATION_List', 'uamsweb_block_fad_locations'],
    'providers in capitals' => ['Provider_LIST', 'uamsweb_block_fad_providers'],
]);

it('gives a facets set a row id and an empty description, and reports nothing for the description (#1082)', function (string $template): void {
    ProcessingContext::setWordPressPageLink('https://old.test/make-an-appointment/');

    $set = (new FindADocFacetsParser)->parse(['data' => ['facetwp_block_facet_template' => $template]], 'health', 'make-an-appointment');

    expect($set['id'] ?? null)->toBeString()->not->toBe('')
        ->and($set['block_description'] ?? null)->toBe('')
        ->and(ImportWarningManager::getWarningsByCategory('content'))->toBe([]);
})->with([
    'a locations template' => ['location_list'],
    'a providers template' => ['provider_list'],
]);

it('reports an unmapped facet template with the site, page and address', function (): void {
    ProcessingContext::setWordPressPageLink('https://old.test/doctors/');

    expect((new FindADocFacetsParser)->parse(['data' => ['facetwp_block_facet_template' => 'news_list']], 'health', 'doctors'))->toBe([])
        ->and(fadbWarnings('fad_facets_template_unmapped'))->toBe([[
            'site' => 'health',
            'page_slug' => 'doctors',
            'page_url' => 'https://old.test/doctors/',
            'template' => 'news_list',
        ]]);
});

it('reads a facet field that is a number or carries spaces', function (mixed $hide, mixed $pager, string $template): void {
    $set = (new FindADocFacetsParser)->parse(['data' => [
        'facetwp_block_hide_heading' => $hide,
        'facetwp_block_include_pager' => $pager,
        'facetwp_block_facet_template' => $template,
    ]], 'default', 'locations');

    expect($set)->toMatchArray(['type' => 'uamsweb_block_fad_locations', 'hide_block_heading' => true, 'table_paginate' => true]);
})->with([
    'numbers' => [1, 1, 'location_list'],
    'spaces' => [' 1 ', ' 1 ', ' location_list '],
]);

it('maps a recognitions list id that is a number or carries spaces', function (mixed $listId): void {
    $terms = [fadbTerm('7893', 'recognition', 'castle-connolly-top-doctors-2024', 'Castle Connolly Top Doctors 2024')];

    expect(fadbRecognitions(['castle-connolly-top-doctors-2024' => 'list-1'])
        ->parse(['data' => ['select_recognition_list' => $listId]], 'default', $terms, 'castle'))
        ->toMatchArray(['recognition_lists' => ['list-1']]);
})->with([
    'a number' => [7893],
    'spaces' => [' 7893 '],
]);

it('logs a skipped recognitions block with the site, page and what the mapper could not read', function (mixed $listId, string $shown, array $unreadable): void {
    $log = Log::spy();

    $set = fadbRecognitions(['castle-connolly-top-doctors-2024' => 'list-1'])
        ->parse(['data' => ['select_recognition_list' => $listId]], 'health', [fadbTerm('7893', 'recognition', 'other-list', 'Other List')], 'castle');

    expect($set)->toBe([]);

    $log->shouldHaveReceived('warning')->once()->with(
        "FindADocRecognitionsParser::parse: Skipping wp:acf/fad-recognitions block, recognition list '{$shown}' is not a list the host holds",
        ['site' => 'health', 'page_slug' => 'castle', 'unreadable' => $unreadable]
    );
})->with([
    'a list the host lacks' => ['7893', '7893', ["recognition 'other-list' (Other List) has no matching term in recognition_lists"]],
    'no id' => ['', '', []],
    'an id of spaces' => ['   ', '', []],
    'an id that is a list' => [['7893'], '', []],
]);

it('imports a recognitions block with an empty description and reports nothing for it (#1082)', function (): void {
    ProcessingContext::setWordPressPageLink('https://old.test/castle/');

    $set = fadbRecognitions(['castle-connolly-top-doctors-2024' => 'list-1'])
        ->parse(['data' => ['select_recognition_list' => '7893']], 'health', [fadbTerm('7893', 'recognition', 'castle-connolly-top-doctors-2024', 'Castle')], 'castle');

    expect($set['block_description'] ?? null)->toBe('')
        ->and(ImportWarningManager::getWarningsByCategory('content'))->toBe([]);
});

it('finds the recognition term past entries that are not recognition terms', function (): void {
    $terms = [
        'not a term',
        fadbTerm('1', 'category', 'cardiology', 'Cardiology'),
        fadbTerm('7893', 'recognition', 'castle-connolly-top-doctors-2024', 'Castle Connolly'),
    ];

    expect(fadbRecognitions(['castle-connolly-top-doctors-2024' => 'list-1'])
        ->parse(['data' => ['select_recognition_list' => '7893']], 'default', $terms, 'castle'))
        ->toMatchArray(['block_heading' => 'Castle Connolly', 'recognition_lists' => ['list-1']]);
});

it('keeps the list name when the section before a recognitions block had no heading', function (): void {
    $terms = [fadbTerm('7893', 'recognition', 'castle-connolly-top-doctors-2024', 'Castle Connolly Top Doctors 2024')];
    $html = '<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{}} --><!-- /wp:acf/uams-section -->'
        .'<!-- wp:acf/fad-recognitions {"name":"acf/fad-recognitions","data":{"select_recognition_list":"7893"}} /-->';

    $sets = fadbParseBlocks($html, $terms);

    expect($sets[1])->toMatchArray(['block_heading' => 'Castle Connolly Top Doctors 2024'])
        ->and(fadbWarnings('fad_heading_from_section'))->toBe([]);
});

it('keeps the list name when the section before a recognitions block was kept', function (): void {
    $terms = [fadbTerm('7893', 'recognition', 'castle-connolly-top-doctors-2024', 'Castle Connolly Top Doctors 2024')];
    $html = '<!-- wp:acf/uams-section {"name":"acf/uams-section","data":{"section_heading":"A kept section"}} --><p>Body</p><!-- /wp:acf/uams-section -->'
        .'<!-- wp:acf/fad-recognitions {"name":"acf/fad-recognitions","data":{"select_recognition_list":"7893"}} /-->';

    $sets = fadbParseBlocks($html, $terms);

    expect($sets)->toHaveCount(2)
        ->and($sets[0])->not->toBeNull()
        ->and($sets[1])->toMatchArray(['block_heading' => 'Castle Connolly Top Doctors 2024'])
        ->and(fadbWarnings('fad_heading_from_section'))->toBe([]);
});
