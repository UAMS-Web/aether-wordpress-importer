<?php

declare(strict_types=1);

use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\ClinicalRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\DeferredClinicalResourceLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ConditionEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\LocationEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;
use UAMSWeb\Aether\WordPressImporter\Tests\Feature\WordPressImportTestCase;

/**
 * A location's links reach both sides in the host (#700, #814), and an overwrite removes
 * one WordPress removed from both (#818) but keeps one the other post still names (#1283).
 *
 * The importer writes a location's links on the location only. The host's
 * `stillat/relationships` pairs `clinical_locations.physician_locations` with
 * `people.clinical_locations`, and `clinical_locations.expertise` with
 * `clinical_expertise.clinical_locations`, and writes the other side on save. That
 * pairing exists only in the host, so the standalone suite cannot see it.
 *
 * The export is a synthetic WXR for the root `health` site, not a real
 * uamshealth.com export: the exports corpus carries none.
 *
 * @command  php artisan test vendor/uams-web/aether-wordpress-importer/tests/Feature/LocationRelationshipSyncTest.php
 */
uses(WordPressImportTestCase::class);

beforeEach(function (): void {
    $this->captureSubmoduleStates();
});

afterEach(function (): void {
    // Delete what the test saved, the location first so the host unlinks it from the others
    foreach (array_reverse(locationSyncSaved(clear: true)) as $id) {
        $entry = EntryFacade::find($id);

        if ($entry instanceof Entry) {
            $entry->delete();
        }
    }

    DeferredClinicalResourceLinks::clear();
    LinkProcessor::clearDeferredData();
    BaseEntryCreator::clearTaxonomyCaches();
    ImportWarningManager::clearWarnings();
    $this->assertSubmodulesUnchanged();
});

it('shows a root-site location on its provider and its area of expertise when both import first', function (): void {
    $person = locationSyncTarget('people', 9_814_001, 'Probe Provider 814');
    // A draft, since the host refuses to publish an area of expertise with no controlled term
    $expertise = locationSyncTarget('clinical_expertise', 9_814_011, 'Probe Expertise 814', published: false);

    $location = locationSyncImport(['9814001'], ['9814011']);

    expect($location->get('physician_locations'))->toBe([$person])
        ->and($location->get('expertise'))->toBe([$expertise])
        ->and(locationSyncLinks($person, 'clinical_locations'))->toContain($location->id())
        ->and(locationSyncLinks($expertise, 'clinical_locations'))->toContain($location->id());
});

it('shows a root-site location on a provider that imports after it, once the final pass runs', function (): void {
    $location = locationSyncImport(['9814002'], []);

    // The provider imports after the location, so the link waits for the final pass
    expect($location->get('physician_locations'))->toBeNull();

    $person = locationSyncTarget('people', 9_814_002, 'Probe Late Provider 814');
    DeferredClinicalResourceLinks::resolve('health', new BufferedOutput);

    $location = locationSyncEntry($location->id());

    expect($location->get('physician_locations'))->toBe([$person])
        ->and(locationSyncLinks($person, 'clinical_locations'))->toContain($location->id());
});

it('unlinks a provider from a location when WordPress removed the link and the import runs again (#818)', function (string $run): void {
    $person = locationSyncTarget('people', 9_818_001, 'Probe Provider 818');
    $location = locationSyncImport(['9818001'], []);

    expect(locationSyncLinks($person, 'clinical_locations'))->toContain($location->id());

    // The provider overwrite writes the provider's own links as the whole field, which
    // without the location is this save
    if ($run !== 'locations') {
        $provider = locationSyncEntry($person);
        $provider->set('clinical_locations', []);
        $provider->save();
    }

    if ($run !== 'providers') {
        $location = locationSyncImport([], []);
    }

    $locationId = \is_string($location->id()) ? $location->id() : '';

    expect($locationId)->not->toBe('')
        ->and(locationSyncLinks($person, 'clinical_locations'))->not->toContain($locationId)
        ->and(locationSyncLinks($locationId, 'physician_locations'))->not->toContain($person);
})->with(['providers only' => ['providers'], 'locations only' => ['locations'], 'both' => ['both']]);

it('keeps a location on a condition imported again, until the location\'s post drops it (#1283)', function (): void {
    // A draft, since the host refuses to publish a condition with no controlled term
    $import = static fn (): Entry => locationSyncPost(new ConditionEntryCreator, 'condition', 'clinical_conditions', 9_128_301, [], 'draft');
    $condition = $import()->id();
    $location = locationSyncImport([], [], ['9128301'])->id();

    if (! \is_string($condition) || ! \is_string($location)) {
        throw new RuntimeException('An entry was saved with no id.');
    }

    // Only the location's post names the pair, and the host writes the condition's side
    expect([locationSyncLinks($condition, 'clinical_locations'), locationSyncLinks($location, 'conditions')])->toBe([[$location], [$condition]]);

    $import();

    expect([locationSyncLinks($condition, 'clinical_locations'), locationSyncLinks($location, 'conditions')])->toBe([[$location], [$condition]]);

    locationSyncImport([], []);

    expect([locationSyncLinks($condition, 'clinical_locations'), locationSyncLinks($location, 'conditions')])->toBe([[], []]);
});

/**
 * Save an entry carrying a WordPress post id as another post type's import would: a person on the default
 * site, where the importer keeps people, and every other collection on the `health` site.
 *
 * @param  string  $collection  The host collection
 * @param  int  $postId  The WordPress post id
 * @param  string  $title  The title
 * @param  bool  $published  Whether the entry is published
 * @return string The entry id
 */
function locationSyncTarget(string $collection, int $postId, string $title, bool $published = true): string
{
    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $entry->collection($collection);
    $entry->locale($collection === 'people' ? 'default' : 'health');
    $entry->slug('probe-814-'.$postId);
    // Stamped with the export's site, as an import of that post would leave it (#929)
    $entry->data(['title' => $title, 'wordpress_post_id' => $postId] + WordPressSource::stamp('https://uamshealth.com', $postId, WordPressSource::POST));
    $entry->published($published);
    $entry->save();

    $id = $entry->id();

    if (! \is_string($id)) {
        throw new RuntimeException("The {$collection} entry has no id.");
    }

    locationSyncSaved($id);

    return $id;
}

/**
 * Import one root-site location linking to the given providers, areas of expertise and conditions.
 *
 * @param  list<string>  $providers  The provider post ids
 * @param  list<string>  $expertise  The area of expertise post ids
 * @param  list<string>  $conditions  The condition post ids
 * @return Entry The saved location
 */
function locationSyncImport(array $providers, array $expertise, array $conditions = []): Entry
{
    return locationSyncPost(new LocationEntryCreator, 'location', 'clinical_locations', 9_814_201, [
        'physician_locations' => $providers,
        'location_expertise' => $expertise,
        'location_conditions_cpt' => $conditions,
    ]);
}

/**
 * Import one root-site post.
 *
 * @param  BaseEntryCreator  $creator  The creator of its type
 * @param  string  $type  The post type
 * @param  string  $collection  The host collection
 * @param  int  $postId  The WordPress post id
 * @param  array<string, list<string>>  $links  The post ids it names, by meta key
 * @param  string  $status  The post status
 * @return Entry The saved entry
 */
function locationSyncPost(BaseEntryCreator $creator, string $type, string $collection, int $postId, array $links, string $status = 'publish'): Entry
{
    $meta = '';
    foreach ($links as $key => $ids) {
        if ($ids !== []) {
            $value = serialize($ids);
            $meta .= "  <wp:postmeta><wp:meta_key>{$key}</wp:meta_key><wp:meta_value><![CDATA[{$value}]]></wp:meta_value></wp:postmeta>\n";
        }
    }

    $path = tempnam(sys_get_temp_dir(), 'loc814');

    if ($path === false) {
        throw new RuntimeException('Could not make the export file.');
    }

    file_put_contents($path, <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wp="http://wordpress.org/export/1.2/">
<channel>
<title>UAMS Health</title>
<link>https://uamshealth.com</link>
<wp:base_blog_url>https://uamshealth.com</wp:base_blog_url>
<item>
  <title>Probe {$type} {$postId}</title>
  <link>https://uamshealth.com/{$type}/probe-{$postId}/</link>
  <wp:post_id>{$postId}</wp:post_id>
  <wp:post_name>probe-{$postId}</wp:post_name>
  <wp:post_date>2025-02-14 09:00:00</wp:post_date>
  <wp:status>{$status}</wp:status>
  <wp:menu_order>0</wp:menu_order>
  <wp:post_type>{$type}</wp:post_type>
{$meta}</item>
</channel>
</rss>
XML);

    try {
        $parser = new XmlParser;
        $parser->parse($path);
        $creator->createEntries('health', $collection, $parser, new AssetImporter, new BufferedOutput, new MetadataMapper, new ContentProcessor);
    } finally {
        unlink($path);
    }

    $found = ClinicalRelationshipMapper::hostEntries($collection, 'health', (string) $postId);

    expect($found)->toHaveCount(1);

    $id = $found[0] ?? null;

    if (! \is_string($id)) {
        throw new RuntimeException("The {$type} was not saved.");
    }

    locationSyncSaved($id);

    return locationSyncEntry($id);
}

/**
 * Read an entry fresh from the Stache.
 *
 * @param  mixed  $id  The entry id
 * @return Entry The entry
 */
function locationSyncEntry(mixed $id): Entry
{
    $entry = \is_string($id) ? EntryFacade::find($id) : null;

    if (! $entry instanceof Entry) {
        throw new RuntimeException('No entry for the id.');
    }

    return $entry;
}

/**
 * The ids an entry's relationship field holds.
 *
 * @param  string  $id  The entry id
 * @param  string  $field  The field handle
 * @return list<mixed> The linked ids
 */
function locationSyncLinks(string $id, string $field): array
{
    $links = locationSyncEntry($id)->get($field);

    return \is_array($links) ? array_values($links) : [];
}

/**
 * Record an entry the test saved, or hand back and forget every one recorded.
 *
 * @param  string|null  $id  The entry id to record
 * @param  bool  $clear  Whether to forget the recorded ids
 * @return list<string> The ids recorded, in save order
 */
function locationSyncSaved(?string $id = null, bool $clear = false): array
{
    static $saved = [];

    if ($id !== null) {
        $saved[] = $id;
    }

    $all = $saved;

    if ($clear) {
        $saved = [];
    }

    return $all;
}
