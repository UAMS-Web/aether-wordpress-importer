<?php

declare(strict_types=1);

use Mockery\MockInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

/*
 * Logo list fixture helpers shared by LogoListBlockImportTest and
 * LogoListParserSetTest, so each file runs on its own as well as in the suite.
 */

/**
 * The page the logo list tests read: two `wp:acf/logo-list` blocks, the first
 * filtering on a top-level category and the second on a three-deep one.
 */
const LOGO_LIST_FIXTURE_CONTENT = <<<'HTML'
<!-- wp:acf/logo-list {"name":"acf/logo-list","data":{"block_logo_list_heading":"UAMS Orthopaedic Wins Gold in the 2024 Best of Northwest Arkansas","_block_logo_list_heading":"field_block_logo_list_heading","block_logo_list_hide_heading":"0","_block_logo_list_hide_heading":"field_block_logo_list_hide_heading","block_logo_list_description":"We are proud to be voted as providing the best orthopaedic care in Northwest Arkansas! ","_block_logo_list_description":"field_block_logo_list_description","block_logo_list_background_color":"bg-gray","_block_logo_list_background_color":"field_block_logo_list_background_color","block_logo_list_filter_ids":["7908"],"_block_logo_list_filter_ids":"field_block_logo_list_filter_ids","block_logo_list_filter_logic":"IN","_block_logo_list_filter_logic":"field_block_logo_list_filter_logic","block_logo_list_labels_ids":"","_block_logo_list_labels_ids":"field_block_logo_list_labels_ids","block_logo_list_featured":"0","_block_logo_list_featured":"field_block_logo_list_featured","block_logo_list_layout":"grid","_block_logo_list_layout":"field_block_logo_list_layout","block_logo_list_width":"alignfull","_block_logo_list_width":"field_block_logo_list_width","block_logo_list_titles":"0","_block_logo_list_titles":"field_block_logo_list_titles","block_logo_list_labels":"0","_block_logo_list_labels":"field_block_logo_list_labels","block_logo_list_shortdescr":"0","_block_logo_list_shortdescr":"field_block_logo_list_shortdescr","block_logo_list_links":"0","_block_logo_list_links":"field_block_logo_list_links","block_logo_list_order":["title|ASC"],"_block_logo_list_order":"field_block_logo_list_order","block_logo_list_max":"","_block_logo_list_max":"field_block_logo_list_max","block_logo_list_more":"0","_block_logo_list_more":"field_block_logo_list_more"},"align":"full","mode":"auto"} /-->

<!-- wp:acf/logo-list {"name":"acf/logo-list","data":{"block_logo_list_heading":"Official Orthopaedics \u0026 Sports Medicine Provider","_block_logo_list_heading":"field_block_logo_list_heading","block_logo_list_hide_heading":"0","_block_logo_list_hide_heading":"field_block_logo_list_hide_heading","block_logo_list_description":"UAMS Health provides orthopaedic care, sports medicine expertise and support to athletic programs, organizations and events across northwest Arkansas.","_block_logo_list_description":"field_block_logo_list_description","block_logo_list_background_color":"bg-white","_block_logo_list_background_color":"field_block_logo_list_background_color","block_logo_list_filter_ids":["7256"],"_block_logo_list_filter_ids":"field_block_logo_list_filter_ids","block_logo_list_filter_logic":"IN","_block_logo_list_filter_logic":"field_block_logo_list_filter_logic","block_logo_list_labels_ids":"","_block_logo_list_labels_ids":"field_block_logo_list_labels_ids","block_logo_list_featured":"0","_block_logo_list_featured":"field_block_logo_list_featured","block_logo_list_layout":"grid","_block_logo_list_layout":"field_block_logo_list_layout","block_logo_list_width":"alignfull","_block_logo_list_width":"field_block_logo_list_width","block_logo_list_titles":"1","_block_logo_list_titles":"field_block_logo_list_titles","block_logo_list_labels":"0","_block_logo_list_labels":"field_block_logo_list_labels","block_logo_list_shortdescr":"1","_block_logo_list_shortdescr":"field_block_logo_list_shortdescr","block_logo_list_links":"1","_block_logo_list_links":"field_block_logo_list_links","block_logo_list_links_target":"1","_block_logo_list_links_target":"field_block_logo_list_links_target","block_logo_list_order":["menu_order|DESC","rand|ASC","title|ASC"],"_block_logo_list_order":"field_block_logo_list_order","block_logo_list_max":"","_block_logo_list_max":"field_block_logo_list_max","block_logo_list_more":"0","_block_logo_list_more":"field_block_logo_list_more"},"align":"full","mode":"auto"} /-->
HTML;

/**
 * One `logo-list-category` term, from the API fixture's record.
 *
 * @param  int  $id  The term id the block filters name
 * @param  string  $slug  The term slug
 * @param  string  $name  The term name
 * @param  string  $parentSlug  The parent's slug, or '' for a top-level term
 * @return array<string, mixed> The term record
 */
function logoListFixtureTerm(int $id, string $slug, string $name, string $parentSlug = ''): array
{
    return MigrationApiFixtures::record('terms/logo-list-category', [
        'id' => $id,
        'term_taxonomy_id' => $id,
        'slug' => $slug,
        'name' => $name,
        'parent' => 0,
        'parent_slug' => $parentSlug,
    ]);
}

/**
 * The WXR the logo list tests read, materialized once per process from the API
 * fixtures: the page record carrying the two blocks, and four categories, three
 * of them a chain (7254, 7255, 7256).
 *
 * Built through `WxrMaterializer`, so the production parser reads the WXR the
 * `--source=api` path writes, and no WXR fixture file is involved (#70). It needs
 * the booted container that `Http::fake()` does.
 */
function logoListFixturePath(): string
{
    static $path = null;

    return $path ??= MigrationApiFixtures::wxr(
        ['page' => [MigrationApiFixtures::record('posts/page', [
            'id' => 1,
            'slug' => 'logo-list-test',
            'title' => 'Logo List Test',
            'content' => LOGO_LIST_FIXTURE_CONTENT,
            'terms' => [],
        ])]],
        ['logo-list-category' => [
            logoListFixtureTerm(7254, 'uams-health-stuff', 'UAMS Health Stuff'),
            logoListFixtureTerm(7255, 'official-orthopaedics-sports-medicine-provider', 'Official Orthopaedics & Sports Medicine Provider', 'uams-health-stuff'),
            logoListFixtureTerm(7256, 'northwest-arkansas', 'Northwest Arkansas', 'official-orthopaedics-sports-medicine-provider'),
            logoListFixtureTerm(7908, '2024-best-of-northwest-arkansas', '2024 Best of Northwest Arkansas'),
        ]],
        'https://uamshealth.com/'
    );
}

/**
 * Read the fixture's four `logo-list-category` terms with the production parser.
 *
 * `TermMapBuilder::buildTermMap()` reads `wp:term_id` by XPath, so the elements
 * must carry the `wp` namespace. A hand-built `SimpleXMLElement` silently yields
 * an empty term map, the category filter collapses to `[]`, and a test that only
 * checked the heading would stay green with the whole term path dead.
 *
 * @return array<int|string, mixed> SimpleXMLElement term nodes
 */
function logoListFixtureTerms(): array
{
    $xmlParser = new XmlParser;
    $xmlParser->parse(logoListFixturePath());

    return $xmlParser->getTerms();
}

/**
 * A mocked `AssetImporter`, the only collaborator `parse()` requires.
 *
 * `LinkProcessor` participates solely through `more_button_url`; with an empty URL
 * it early-returns, so no network, filesystem, or asset container is touched.
 */
function logoListAssetImporter(): AssetImporter
{
    /** @var AssetImporter&MockInterface $assetImporter */
    $assetImporter = Mockery::mock(
        AssetImporter::class,
        ['getBaseBlogUrl' => 'https://uamshealth.com/']
    )->shouldIgnoreMissing();

    return $assetImporter;
}

/**
 * Minimal valid block attributes, shaped like the fixture's first block.
 *
 * The negative cases each vary exactly one field away from this known-good block,
 * so a skip test cannot pass because of the wrong guard.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function logoListAttributes(array $overrides = []): array
{
    return [
        'name' => 'acf/logo-list',
        'data' => array_merge([
            'block_logo_list_heading' => 'Valid Heading',
            'block_logo_list_hide_heading' => '0',
            'block_logo_list_background_color' => 'bg-gray',
            'block_logo_list_filter_ids' => ['7908'],
            'block_logo_list_filter_logic' => 'IN',
            'block_logo_list_labels_ids' => '',
            'block_logo_list_featured' => '0',
            'block_logo_list_layout' => 'grid',
            'block_logo_list_width' => 'alignfull',
            'block_logo_list_titles' => '0',
            'block_logo_list_labels' => '0',
            'block_logo_list_shortdescr' => '0',
            'block_logo_list_links' => '0',
            'block_logo_list_order' => ['title|ASC'],
            'block_logo_list_max' => '',
            'block_logo_list_more' => '0',
        ], $overrides),
        'align' => 'full',
        'mode' => 'auto',
    ];
}
