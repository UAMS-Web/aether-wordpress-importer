<?php

declare(strict_types=1);

/**
 * Links typed from the root in page content, on a Statamic site under a path and on one at the root (#1308).
 *
 * @command  php vendor/bin/pest tests/Integration/SavedRootLinksTest.php
 */

use App\Services\BardContentSanitizer;
use Illuminate\Support\Facades\Artisan;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\DeferredProcessingCoordinator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks\ImportedAddresses;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks\SavedLinkRewriter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks\SiteLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\EndingLinkFieldtype;

// Running any command builds every command the addon registers, and the import command needs a host-app class
if (! class_exists(BardContentSanitizer::class)) {
    require_once __DIR__.'/../Support/IdeStubs/App/Services/BardContentSanitizer.php';
}

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    LinkProcessor::clearDeferredData();
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => 'http://localhost/'],
        'health' => ['name' => 'Health', 'locale' => 'en_US', 'url' => 'http://localhost/health/'],
        'other' => ['name' => 'Other', 'locale' => 'en_US', 'url' => 'http://localhost/other/'],
    ]);

    foreach (['pages', 'people'] as $handle) {
        $collection = CollectionFacade::make($handle);
        $collection->sites(['default', 'health', 'other']);
        $collection->routes($handle === 'pages' ? '{slug}' : 'people/{slug}');
        $collection->save();
    }
});

afterEach(function (): void {
    LinkProcessor::clearDeferredData();
});

/**
 * Save an entry.
 *
 * @param  string  $id  Its id and slug
 * @param  string  $site  Its Statamic site
 * @param  ?string  $address  The WordPress address it came from, or null for one no import wrote
 * @param  array<string, mixed>  $data  Its other data
 * @param  ?string  $source  The key of the WordPress site it came from, or null for an entry that has none
 * @param  string  $collection  Its collection
 */
function rootLinkEntry(string $id, string $site, ?string $address = null, array $data = [], ?string $source = 'example.com', string $collection = 'pages'): void
{
    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->id($id);
    $entry->collection($collection);
    $entry->locale($site);
    $entry->slug($id);
    $entry->data([
        ...$data,
        ...($address === null ? [] : ['original_wordpress_url' => $address]),
        ...($address === null || $source === null ? [] : ['wordpress_source' => ['site' => $source, 'id' => 5, 'type' => 'post']]),
    ]);
    $entry->save();
}

/**
 * A field of a saved entry.
 *
 * @param  string  $id  The entry's id
 * @param  string  $field  The field
 */
function rootLinkField(string $id, string $field = 'button_url'): mixed
{
    $entry = EntryFacade::find($id);

    return $entry instanceof Entry ? $entry->get($field) : null;
}

/**
 * A paragraph of Bard text holding one link.
 *
 * @param  string  $href  The link's address
 * @return list<array<string, mixed>> The text
 */
function rootLinkText(string $href): array
{
    return [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'x', 'marks' => [['type' => 'link', 'attrs' => ['href' => $href]]]]]]];
}

/**
 * Run the command that corrects saved links.
 *
 * @return string The output, with its line endings made plain
 */
function rootLinkCommand(): string
{
    expect(Artisan::call('statamic:import:link-imported-entries'))->toBe(0);

    return str_replace("\r\n", "\n", Artisan::output());
}

/**
 * Rewrite data of an entry from `https://example.com`.
 *
 * @param  array<int|string, mixed>  $data  The data
 * @param  string  $path  The path of the Statamic site
 * @return array{data: array<int|string, mixed>, changed: int, left: list<string>, rootPages: list<string>}
 */
function rootLinkRewrite(array $data, string $path = '/health'): array
{
    $addresses = ImportedAddresses::read();

    return (new SavedLinkRewriter($addresses))->rewrite($data, new SiteLinks($addresses, 'https://example.com', $path));
}

it('gives a link typed from the root its place in text, a button, a link item and a table cell (#1308)', function (string $path, string $prefix, int $changed): void {
    rootLinkEntry('clinic', 'health', 'https://example.com/clinic/');
    $cell = static fn (string $href): array => ['table_data' => [['cells' => ['<a href="'.$href.'">x</a>']]]];
    $build = static fn (string $button, string $text, string $rest): array => [
        'page_builder' => [['id' => 'a', 'button_url' => $button, 'items' => [['url' => $rest]]]],
        'about' => rootLinkText($text),
        'more' => rootLinkText($rest),
        'table' => $cell($text),
        'grid' => $cell(htmlspecialchars($rest)),
        'website' => $rest,
        'url' => $rest,
    ];
    $data = $build('/clinic/', '/clinic/?a=1#map', '/provider/?a=1&b=2#map');
    $expected = $build('entry::clinic', 'statamic://entry::clinic?a=1#map', $prefix.'/provider/?a=1&b=2#map');
    // Plain fields that hold an address are not links
    $expected['website'] = $data['website'];
    $expected['url'] = $data['url'];

    $first = rootLinkRewrite($data, $path);

    expect($first)->toEqual(['data' => $expected, 'changed' => $changed, 'left' => [], 'rootPages' => []])
        ->and(rootLinkRewrite($first['data'], $path)['changed'])->toBe(0)
        ->and(rootLinkRewrite($first['data'], $path)['data'])->toBe($first['data']);
})->with([
    'under a path' => ['/health', '/health', 6],
    'at the root' => ['', '', 3],
]);

it('leaves a file, and what is no link from the root, as it is (#1308)', function (string $link): void {
    expect(rootLinkRewrite(['button_url' => $link]))->toBe(['data' => ['button_url' => $link], 'changed' => 0, 'left' => [], 'rootPages' => []]);
})->with([
    'an upload' => '/wp-content/uploads/2024/01/a.pdf',
    'a folder of uploads' => '/wp-content/uploads/',
    'a stored file' => '/files/health/2024-01-a.pdf?v=1',
    'a file at the root' => '/a.pdf',
    'another host' => '//example.org/provider/',
    'an anchor' => '#map',
]);

it('takes a page named like a file for a page (#1308)', function (): void {
    expect(rootLinkRewrite(['button_url' => '/old/index.html'])['data'])->toBe(['button_url' => '/health/old/index.html']);
});

it('keeps the ending of a button, whatever the Link field can hold (#1308)', function (): void {
    rootLinkEntry('clinic', 'health', 'https://example.com/clinic/');

    expect(rootLinkRewrite(['button_url' => '/clinic/#map']))->toBe(['data' => ['button_url' => '/health/clinic/#map'], 'changed' => 1, 'left' => [], 'rootPages' => []]);

    EndingLinkFieldtype::register();

    expect(rootLinkRewrite(['button_url' => '/clinic/#map'])['data'])->toBe(['button_url' => 'entry::clinic#map']);
});

it('corrects saved entries once, and leaves a link that opens a page of the root site (#1308)', function (): void {
    rootLinkEntry('news', 'default');
    rootLinkEntry('about', 'default');
    rootLinkEntry('clinic', 'health', 'https://example.com/clinic/', ['button_url' => '/provider/', 'logo_link' => '/news/']);
    rootLinkEntry('page', 'health', 'https://example.com/page/', ['button_url' => '/clinic/', 'logo_link' => '/news/', 'more_button_url' => '/about/']);
    rootLinkEntry('authored', 'health', null, ['button_url' => '/provider/']);
    rootLinkEntry('unknown', 'health', 'https://example.com/unknown/', ['button_url' => '/provider/'], null);
    $left = "Left as it is, 1 time(s), the root site has a page at it: /about/\nLeft as it is, 2 time(s), the root site has a page at it: /news/\n";

    expect(rootLinkCommand())->toBe($left."2 link(s) corrected in 2 entries, 0 left with a WordPress address.\n")
        ->and(rootLinkField('clinic'))->toBe('/health/provider/')
        ->and(rootLinkField('clinic', 'logo_link'))->toBe('/news/')
        ->and(rootLinkField('page'))->toBe('entry::clinic')
        ->and(rootLinkField('authored'))->toBe('/provider/')
        ->and(rootLinkField('unknown'))->toBe('/provider/')
        ->and(rootLinkCommand())->toBe($left."0 link(s) corrected in 0 entries, 0 left with a WordPress address.\n");
});

it('places the link of a person on the site its WordPress pages went to (#1308)', function (string $second, string $expected): void {
    rootLinkEntry('clinic', 'health', 'https://example.com/clinic/');
    rootLinkEntry('hours', $second, 'https://example.com/hours/');
    rootLinkEntry('contact', 'health', 'https://example.com/contact/');
    rootLinkEntry('lab', 'other', 'https://example.org/lab/', ['button_url' => '/provider/'], 'example.org');
    rootLinkEntry('person', 'other', 'https://example.com/person/', ['button_url' => '/provider/'], 'example.com', 'people');

    rootLinkCommand();

    expect(rootLinkField('person'))->toBe($expected)
        ->and(rootLinkField('lab'))->toBe('/other/provider/');
})->with([
    'one site' => ['health', '/health/provider/'],
    // Then only the person's own site is known
    'two sites' => ['default', '/other/provider/'],
]);

it('places a link the run read from WordPress, even where the root site has a page (#1308)', function (): void {
    rootLinkEntry('news', 'default');
    rootLinkEntry('about', 'default');
    rootLinkEntry('page', 'health', 'https://example.com/page/', ['button_url' => '/news/', 'more_button_url' => '/about/']);
    $output = new BufferedOutput;

    LinkProcessor::processLinkField('/news/', 'health', new AssetImporter, $output);
    LinkProcessor::processLinkField('https://example.org/x/', 'health', new AssetImporter, $output);

    expect(LinkProcessor::getRootLinks())->toBe(['/news/' => true]);

    (new DeferredProcessingCoordinator)->processFinal('health', $output);

    // An editor may have typed the other one, which this run did not read
    expect(rootLinkField('page'))->toBe('/health/news/')
        ->and(rootLinkField('page', 'more_button_url'))->toBe('/about/')
        ->and($output->fetch())->toContain('Corrected 1 link(s) in 1 saved entries.')
        ->and(LinkProcessor::getRootLinks())->toBe([]);
});
