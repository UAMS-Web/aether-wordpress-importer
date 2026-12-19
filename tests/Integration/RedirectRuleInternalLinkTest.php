<?php

declare(strict_types=1);

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Globals\GlobalSet as ConcreteGlobalSet;
use Statamic\Globals\Variables;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\GlobalCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MaterializationScope;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\WxrMaterializer;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\TemporaryFileRegistry;

/**
 * A redirect rule whose target is an imported page is stored as a link to that page's entry,
 * in a run that imports nothing but redirect rules (#888).
 *
 * `LinkProcessor` finds a link's target in the export, by the path in `ProcessingContext`.
 * Only the entry passes named that path, so a run scoped to `redirect_rule` had none, from
 * either source: every internal target stayed a URL, with an `XML not provided` warning.
 * These tests run the real `GlobalCreator` and `LinkProcessor`, starting from no path, as the
 * command's process does.
 *
 * @command  php vendor/bin/pest tests/Integration/RedirectRuleInternalLinkTest.php
 */
uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Forget every link, path and scope a previous import left in the process.
 */
function redirectLinkForget(): void
{
    LinkProcessor::clearDeferredData();
    ProcessingContext::clearXmlPath();
    ProcessingContext::clearWordPressPageLink();
    MaterializationScope::clear();
    (new ReflectionProperty(LinkProcessor::class, 'cachedXmlPath'))->setValue(null, null);
}

beforeEach(function (): void {
    // A target that is not found in the export is looked up on its site, which must not happen
    Http::preventStrayRequests();
    redirectLinkForget();
    config(['statamic.search.indexes' => []]);

    Site::setSites(['default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/']]);

    $pages = CollectionFacade::make('pages');
    $pages->sites(['default']);
    $pages->save();

    // The page an earlier run imported
    $entry = EntryFacade::make();
    assert($entry instanceof Entry);
    $entry->collection('pages');
    $entry->locale('default');
    $entry->slug('about');
    $entry->id('about-entry');
    $entry->save();

    $global = new ConcreteGlobalSet;
    $global->handle('redirects');
    $global->sites(['default']);
    $global->save();
});

afterEach(function (): void {
    redirectLinkForget();
    TemporaryFileRegistry::sweep();
});

/**
 * The page and the rule that targets it, as a WXR export file holds them.
 */
function redirectLinkFileExport(): string
{
    $meta = static fn (string $key, string $value): string => "<wp:postmeta><wp:meta_key>{$key}</wp:meta_key>"
        ."<wp:meta_value>{$value}</wp:meta_value></wp:postmeta>";

    $path = TemporaryFileRegistry::create('redirect_link_', '.xml');
    file_put_contents(
        $path,
        '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/"><channel>'
        .'<wp:base_site_url>https://example.test</wp:base_site_url><wp:base_blog_url>https://example.test</wp:base_blog_url>'
        .'<item><link>https://example.test/about/</link><wp:post_id>201</wp:post_id><wp:post_name>about</wp:post_name>'
        .'<wp:post_parent>0</wp:post_parent><wp:status>publish</wp:status><wp:post_type>page</wp:post_type></item>'
        .'<item><link>https://example.test/rule/</link><wp:post_id>591</wp:post_id><wp:post_name>rule</wp:post_name>'
        .'<wp:post_parent>0</wp:post_parent><wp:status>publish</wp:status><wp:post_type>redirect_rule</wp:post_type>'
        .$meta('_redirect_rule_from', '/old/').$meta('_redirect_rule_to', 'https://example.test/about/')
        .'</item></channel></rss>'
    );

    return $path;
}

/**
 * The same page and rule, as a `--source=api --content-type=redirect_rule` run writes them.
 */
function redirectLinkApiExport(): string
{
    // Fake the site; the whole-site export this writes is not the one returned
    $whole = MigrationApiFixtures::wxr([
        'page' => [MigrationApiFixtures::post('page', [
            'id' => 201, 'slug' => 'about', 'link' => 'https://example.test/about/',
        ])],
        'redirect_rule' => [MigrationApiFixtures::post('redirect_rule', [
            'id' => 591,
            'meta' => ['_redirect_rule_from' => ['/old/'], '_redirect_rule_to' => ['https://example.test/about/']],
        ])],
    ]);

    // Read the faked site again, scoped as the command scopes it
    $paths = (new WxrMaterializer(new Client(MigrationApiFixtures::BASE_URL, 'example-secret'), dirname($whole)))
        ->materialize(1, null, [], 'redirect_rule');

    return $paths[0] ?? throw new LogicException('The scoped read wrote no part.');
}

/**
 * Import an export's redirect rules, and return the target fields of the one rule stored.
 *
 * @return array<string, mixed> The row's `target_*` fields
 */
function redirectLinkTarget(string $exportPath): array
{
    // The command streams its parts rather than loading them, so only the paths are set
    $parser = new XmlParser;
    $parser->setFilePaths([$exportPath]);

    $importer = new AssetImporter;
    $importer->setBaseBlogUrl('https://example.test');

    $creator = new GlobalCreator(
        new MetadataMapper,
        (new ReflectionClass(ContentProcessor::class))->newInstanceWithoutConstructor()
    );
    $creator->createGlobals('default', 'redirect_rule', 'redirects', $parser, $importer, new BufferedOutput);

    $variables = GlobalSet::findByHandle('redirects')?->in('default');
    assert($variables instanceof Variables);
    $rows = $variables->get('redirects');

    if (! is_array($rows) || count($rows) !== 1 || ! is_array($rows[0] ?? null)) {
        throw new LogicException('Expected one stored redirect.');
    }

    $target = [];

    foreach ($rows[0] as $field => $value) {
        if (str_starts_with((string) $field, 'target_')) {
            $target[(string) $field] = $value;
        }
    }

    return $target;
}

it('links a rule to the page entry when only redirect rules are imported', function (Closure $export): void {
    $warnings = [];
    Log::listen(static function (MessageLogged $message) use (&$warnings): void {
        $warnings[] = $message->message;
    });

    $path = $export();
    assert(is_string($path));

    expect(redirectLinkTarget($path))->toBe(['target_type' => 'entry', 'target_entry' => 'about-entry'])
        ->and($warnings)->toBe([]);
})->with([
    'file source' => [fn (): string => redirectLinkFileExport()],
    'API source' => [fn (): string => redirectLinkApiExport()],
]);

it('looks the target up in the export being imported, not the one a previous import named', function (): void {
    ProcessingContext::setXmlPath(sys_get_temp_dir().'/no-such-export.xml');

    expect(redirectLinkTarget(redirectLinkFileExport()))
        ->toBe(['target_type' => 'entry', 'target_entry' => 'about-entry']);
});

it('links a rule to the page the entry pass before it imported last', function (): void {
    ProcessingContext::setWordPressPageLink('https://example.test/about/');

    expect(redirectLinkTarget(redirectLinkFileExport()))
        ->toBe(['target_type' => 'entry', 'target_entry' => 'about-entry']);
});
