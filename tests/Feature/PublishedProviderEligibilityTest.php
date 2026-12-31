<?php

declare(strict_types=1);

use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\UnresolvedFindADocLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ProviderEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;
use UAMSWeb\Aether\WordPressImporter\Tests\Feature\WordPressImportTestCase;

/**
 * An imported published provider that meets the other rules qualifies for a clinical profile (#1300, #1309).
 *
 * The rules are the host's, in `aether-clinical`, so the standalone suite cannot see them. The
 * export is a synthetic one-provider WXR for the root site.
 *
 * @command  php artisan test vendor/uams-web/aether-wordpress-importer/tests/Feature/PublishedProviderEligibilityTest.php
 */
uses(WordPressImportTestCase::class);

beforeEach(function (): void {
    $this->captureSubmoduleStates();
    publishedProviderLocation();
});

afterEach(function (): void {
    // Delete the provider before its location, so the host unlinks it first
    foreach (['people', 'clinical_locations'] as $collection) {
        publishedProviderFind($collection)?->delete();
    }

    UnresolvedFindADocLinks::clear();
    LinkProcessor::clearDeferredData();
    BaseEntryCreator::clearTaxonomyCaches();
    ImportWarningManager::clearWarnings();
    $this->assertSubmodulesUnchanged();
});

it('qualifies a published provider for a clinical profile, and no other', function (string $status, bool $qualifies, array $meta = ['physician_eligible_appointments' => '1']): void {
    publishedProviderImport($status, $meta);

    // The add-on is not a dependency of this package, so its class is named by a string
    $check = [app('UAMSWeb\Aether\Clinical\Support\ClinicalProviderProfileEligibility'), 'qualifies'];
    \assert(\is_callable($check));

    $provider = publishedProviderFind('people');

    expect($provider)->toBeInstanceOf(Entry::class)
        ->and($check($provider))->toBe($qualifies);
})->with([
    'published' => ['publish', true],
    'draft' => ['draft', false],
    'inactive' => ['inactive', false],
    // Without appointments, the M.D. qualifies the provider (#1309)
    'published, an M.D. who takes no appointments' => ['publish', true, ['physician_eligible_appointments' => '0', 'physician_degree' => 'a:1:{i:0;s:7:"9130003";}']],
    'published, with neither appointments nor a degree' => ['publish', false, ['physician_eligible_appointments' => '0']],
    'published, a resident with an M.D.' => ['publish', false, ['physician_eligible_appointments' => '0', 'physician_degree' => 'a:1:{i:0;s:7:"9130003";}', 'physician_trainee_type' => 'resident']],
]);

/**
 * Save the published location the provider practices at, as an import of that post would leave it.
 */
function publishedProviderLocation(): void
{
    $entry = EntryFacade::make();
    \assert($entry instanceof Entry);
    $entry->collection('clinical_locations');
    $entry->locale('health');
    $entry->slug('probe-1300');
    $entry->data(['title' => 'Probe Clinic 1300', 'wordpress_post_id' => 9_130_001] + WordPressSource::stamp('https://uamshealth.com', 9_130_001, WordPressSource::POST));
    $entry->published(true);
    $entry->save();
}

/**
 * Import one provider who practices at that location.
 *
 * @param  string  $status  The provider's WordPress status
 * @param  array<array-key, mixed>  $extra  More of the provider's postmeta
 */
function publishedProviderImport(string $status, array $extra): void
{
    $meta = '';

    foreach ([
        'physician_first_name' => 'Probe',
        'physician_last_name' => 'Provider',
        'physician_locations' => serialize(['9130001']),
        ...$extra,
    ] as $key => $value) {
        \assert(\is_string($value));
        $meta .= "  <wp:postmeta><wp:meta_key>{$key}</wp:meta_key><wp:meta_value><![CDATA[{$value}]]></wp:meta_value></wp:postmeta>\n";
    }

    $path = tempnam(sys_get_temp_dir(), 'prov1300');
    \assert(\is_string($path));

    file_put_contents($path, <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wp="http://wordpress.org/export/1.2/">
<channel>
<title>UAMS Health</title>
<link>https://uamshealth.com</link>
<wp:base_blog_url>https://uamshealth.com</wp:base_blog_url>
<wp:term><wp:term_id>9130003</wp:term_id><wp:term_taxonomy>degree</wp:term_taxonomy><wp:term_slug>m-d</wp:term_slug><wp:term_name><![CDATA[M.D.]]></wp:term_name></wp:term>
<item>
  <title>Probe Provider 1300</title>
  <link>https://uamshealth.com/provider/probe-1300/</link>
  <wp:post_id>9130002</wp:post_id>
  <wp:post_name>probe-1300</wp:post_name>
  <wp:post_date>2025-02-14 09:00:00</wp:post_date>
  <wp:status>{$status}</wp:status>
  <wp:menu_order>0</wp:menu_order>
  <wp:post_type>provider</wp:post_type>
{$meta}</item>
</channel>
</rss>
XML);

    try {
        $parser = new XmlParser;
        $parser->parse($path);
        $creator = new ProviderEntryCreator;
        // Providers are written to the default site, and their locations are on the site the run targets
        $creator->setRunSite('health');
        $creator->createEntries('default', 'people', $parser, new AssetImporter, new BufferedOutput, new MetadataMapper, new ContentProcessor);
    } finally {
        unlink($path);
    }
}

/**
 * Find the entry this test saved in a collection.
 *
 * @param  string  $collection  The collection handle
 */
function publishedProviderFind(string $collection): ?Entry
{
    foreach (EntryFacade::whereCollection($collection) as $entry) {
        if ($entry instanceof Entry && $entry->slug() === 'probe-1300') {
            return $entry;
        }
    }

    return null;
}
