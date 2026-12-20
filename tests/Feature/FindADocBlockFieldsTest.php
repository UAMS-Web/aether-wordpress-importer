<?php

declare(strict_types=1);

use Mockery\MockInterface;
use Statamic\Facades\Fieldset;
use Symfony\Component\Console\Output\NullOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\FindADocFacetsParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\FindADocLocationsParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\FindADocProvidersParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\FindADocRecognitionsParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRecognitionMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FindADocEntryResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Tests\Feature\HostTestCase;

/**
 * Every key the Find-a-Doc block parsers write is a field the host's block fieldset
 * declares (#1001).
 *
 * The Control Panel shows only declared fields, so a renamed one hides what an import
 * wrote, with no error. The fieldsets come from `aether-clinical`, which only the host
 * installs, so the standalone suite cannot see a rename. Nothing is saved here.
 *
 * @command  php artisan test vendor/uams-web/aether-wordpress-importer/tests/Feature/FindADocBlockFieldsTest.php
 */
uses(HostTestCase::class);

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
    FindADocLocationsParser::resetTermsUsed();
    FindADocProvidersParser::resetTermsUsed();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    FindADocLocationsParser::resetTermsUsed();
    FindADocProvidersParser::resetTermsUsed();
});

/**
 * An export term.
 *
 * @param  string  $id  The term id
 * @param  string  $taxonomy  The term taxonomy
 * @param  string  $slug  The term slug
 */
function fadFieldsTerm(string $id, string $taxonomy, string $slug): SimpleXMLElement
{
    return new SimpleXMLElement(
        '<wp:term xmlns:wp="http://wordpress.org/export/1.2/">'
        ."<wp:term_id>{$id}</wp:term_id><wp:term_taxonomy>{$taxonomy}</wp:term_taxonomy>"
        ."<wp:term_slug>{$slug}</wp:term_slug><wp:term_name>{$slug}</wp:term_name></wp:term>"
    );
}

/**
 * Parse a locations or providers block that fills every field the parser can write.
 *
 * @param  string  $block  `locations` or `providers`
 * @return array<int|string, mixed> The replicator set
 */
function fadFieldsFilterSet(string $block): array
{
    $data = [];
    $values = [
        'heading' => 'Heading',
        'description' => 'Description',
        'filter_type' => ['990001'],
        'filter_aoe' => ['990002'],
        'filter_location' => ['990003'],
        'filter_region' => ['990004'],
        'filter_ids' => ['990005'],
        'more' => '1',
        'more_text' => 'More',
        'more_button_text' => 'See all',
        'more_button_url' => ['url' => 'https://example.org/find/', 'target' => '_blank'],
        'more_button_description' => 'All of them',
    ];
    foreach ($values as $field => $value) {
        $data["block_fad_{$block}_{$field}"] = $value;
    }

    /** @var AssetImporter&MockInterface $assetImporter */
    $assetImporter = Mockery::mock(AssetImporter::class)->shouldIgnoreMissing();

    // Any post id resolves to a made-up entry, so nothing is read from the host's content
    $resolver = new FindADocEntryResolver(static fn (string $collection, string $site, string $postId): array => ["{$collection}-{$postId}"]);
    $parser = $block === 'locations' ? new FindADocLocationsParser($resolver) : new FindADocProvidersParser($resolver);

    return $parser->parse(['data' => $data], 'default', $assetImporter, new NullOutput, [
        fadFieldsTerm('990001', 'location_type', 'probe-type'),
        fadFieldsTerm('990004', 'region', 'probe-region'),
    ], [], 'page');
}

/**
 * Parse a facets block.
 *
 * @param  string  $template  The facet template the block names
 * @return array<int|string, mixed> The replicator set
 */
function fadFieldsFacetsSet(string $template): array
{
    return (new FindADocFacetsParser)->parse(['data' => [
        'facetwp_block_heading' => 'Heading',
        'facetwp_block_facet_template' => $template,
        'facetwp_block_include_pager' => '1',
    ]], 'default', 'page');
}

it('writes only keys the block fieldset declares', function (Closure $parse, string $type, array $mustHold): void {
    /** @var list<string> $mustHold */
    $set = $parse();
    assert(is_array($set));

    expect($set['type'] ?? null)->toBe($type)
        // The fields the block is for are written, so the comparison below covers them
        ->and($set)->toHaveKeys($mustHold);

    $declared = Fieldset::find("aether-clinical::{$type}")?->fields()->all()->keys()->all() ?? [];

    expect($declared)->toContain('block_heading')
        // `id`, `type` and `enabled` are the replicator's own keys
        ->and(array_values(array_diff(array_keys($set), $declared, ['id', 'type', 'enabled'])))->toBe([]);
})->with([
    'locations' => [
        static fn (): array => fadFieldsFilterSet('locations'),
        'uamsweb_block_fad_locations',
        ['location_types', 'expertise', 'regions', 'clinical_locations', 'more_button_link_description'],
    ],
    'providers' => [
        static fn (): array => fadFieldsFilterSet('providers'),
        'uamsweb_block_fad_providers',
        ['expertise', 'clinical_locations', 'regions', 'providers', 'more_button_link_description'],
    ],
    'a facets block of locations' => [
        static fn (): array => fadFieldsFacetsSet('location_list'),
        'uamsweb_block_fad_locations',
        ['table_columns', 'table_paginate'],
    ],
    'a facets block of providers' => [
        static fn (): array => fadFieldsFacetsSet('provider_list'),
        'uamsweb_block_fad_providers',
        ['layout', 'table_paginate'],
    ],
    'a recognitions block' => [
        static fn (): array => (new FindADocRecognitionsParser(new ProviderRecognitionMapper(
            static fn (): array => ['titles' => ['probe-list' => 'probe-list'], 'ids' => ['probe-list' => 'list-1']]
        )))->parse(['data' => ['select_recognition_list' => '990006']], 'default', [fadFieldsTerm('990006', 'recognition', 'probe-list')], 'page'),
        'uamsweb_block_fad_providers',
        ['recognition_lists'],
    ],
]);
