<?php

declare(strict_types=1);

use Statamic\Entries\Entry;
use Statamic\Facades\Antlers;
use Statamic\Facades\Entry as EntryFacade;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\ClinicalRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\DeferredClinicalResourceLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\LocationEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Structures\TreeBuilder;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Tests\Feature\WordPressImportTestCase;

/**
 * An imported child location's directory card reads "Part of {parent}" (wordpress-importer#60).
 *
 * The importer places a child under its parent in the `clinical_locations` tree, and the
 * host's card reads that tree through computeds that exist only in the host, so the
 * standalone suite cannot see the card.
 *
 * The export is a synthetic parent and child for the root `health` site.
 *
 * @command  php artisan test vendor/uams-web/aether-wordpress-importer/tests/Feature/LocationParentCardTest.php
 */
uses(WordPressImportTestCase::class);

/**
 * The WordPress post ids of the imported parent and child locations.
 */
const LOCATION_CARD_PARENT = '9060201';
const LOCATION_CARD_CHILD = '9060202';

beforeEach(function (): void {
    $this->captureSubmoduleStates();
    // The tree is built once per collection and site in a process
    TreeBuilder::resetProcessedCollections();
});

afterEach(function (): void {
    // Delete the child before its parent, so the tree is never left with an orphaned branch
    foreach ([LOCATION_CARD_CHILD, LOCATION_CARD_PARENT] as $postId) {
        foreach (ClinicalRelationshipMapper::hostEntries('clinical_locations', 'health', $postId) as $id) {
            $entry = EntryFacade::find($id);

            if ($entry instanceof Entry) {
                $entry->delete();
            }
        }
    }

    TreeBuilder::resetProcessedCollections();
    DeferredClinicalResourceLinks::clear();
    LinkProcessor::clearDeferredData();
    BaseEntryCreator::clearTaxonomyCaches();
    ImportWarningManager::clearWarnings();
    $this->assertSubmodulesUnchanged();
});

it('shows "Part of {parent}" on an imported child location\'s card and nothing on its parent\'s (#60)', function (): void {
    locationCardImport();

    $parent = locationCardRender(LOCATION_CARD_PARENT);
    $child = locationCardRender(LOCATION_CARD_CHILD);

    preg_match('#<p class="card-parent">.*?</p>#s', $child, $match);
    // The link names the card's own location in an attribute, so read the visible text
    $subtitle = strip_tags($match[0] ?? '');

    expect($parent)->toContain('Probe Parent Clinic 60')
        ->and($parent)->not->toContain('card-parent')
        ->and($child)->toContain('Probe Child Clinic 60')
        ->and($subtitle)->toContain('Part of')
        ->and($subtitle)->toContain('Probe Parent Clinic 60')
        ->and($subtitle)->not->toContain('Probe Child Clinic 60');
});

/**
 * Import a root-site parent location and a child that names it as its parent, then build the tree.
 */
function locationCardImport(): void
{
    $path = tempnam(sys_get_temp_dir(), 'loc60');

    if ($path === false) {
        throw new RuntimeException('Could not make the export file.');
    }

    $parent = locationCardItem(LOCATION_CARD_PARENT, 'Probe Parent Clinic 60', 'probe-parent-clinic-60', []);
    $child = locationCardItem(LOCATION_CARD_CHILD, 'Probe Child Clinic 60', 'probe-child-clinic-60', [
        'location_parent' => '1',
        'location_parent_id' => LOCATION_CARD_PARENT,
    ]);

    file_put_contents($path, <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wp="http://wordpress.org/export/1.2/">
<channel>
<title>UAMS Health</title>
<link>https://uamshealth.com</link>
<wp:base_blog_url>https://uamshealth.com</wp:base_blog_url>
{$parent}{$child}</channel>
</rss>
XML);

    try {
        $parser = new XmlParser;
        $parser->parse($path);
        $pageData = new LocationEntryCreator()->createEntries('health', 'clinical_locations', $parser, new AssetImporter, new BufferedOutput, new MetadataMapper, new ContentProcessor);

        // The command places the entries in the tree after creating them
        app(TreeBuilder::class)->buildAndSaveTree('health', 'location', 'clinical_locations', $pageData, new BufferedOutput, 'https://uamshealth.com');
    } finally {
        unlink($path);
    }
}

/**
 * One published `location` item of the export.
 *
 * @param  string  $postId  The WordPress post id
 * @param  string  $title  The title
 * @param  string  $slug  The slug
 * @param  array<string, string>  $meta  The postmeta
 * @return string The `item` element
 */
function locationCardItem(string $postId, string $title, string $slug, array $meta): string
{
    $rows = '';

    foreach ($meta as $key => $value) {
        $rows .= "  <wp:postmeta><wp:meta_key>{$key}</wp:meta_key><wp:meta_value><![CDATA[{$value}]]></wp:meta_value></wp:postmeta>\n";
    }

    return <<<XML
<item>
  <title>{$title}</title>
  <link>https://uamshealth.com/location/{$slug}/</link>
  <wp:post_id>{$postId}</wp:post_id>
  <wp:post_name>{$slug}</wp:post_name>
  <wp:post_date>2025-02-14 09:00:00</wp:post_date>
  <wp:status>publish</wp:status>
  <wp:menu_order>0</wp:menu_order>
  <wp:post_type>location</wp:post_type>
{$rows}</item>

XML;
}

/**
 * Render the host's directory card for one imported location, inside the collection loop the listings use.
 *
 * @param  string  $postId  The location's WordPress post id
 * @return string The card
 */
function locationCardRender(string $postId): string
{
    $found = ClinicalRelationshipMapper::hostEntries('clinical_locations', 'health', $postId);

    expect($found)->toHaveCount(1);

    return (string) Antlers::parse(
        '{{ collection:clinical_locations site="health" :id:is="location_id" }}{{ partial:clinical_locations/card }}{{ /collection:clinical_locations }}',
        ['location_id' => $found[0] ?? ''],
        true,
    );
}
