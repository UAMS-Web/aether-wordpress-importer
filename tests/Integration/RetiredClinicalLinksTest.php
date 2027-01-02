<?php

declare(strict_types=1);

/**
 * Links to conditions and services, which have no page, hold the old address that the site redirects (#1386).
 *
 * @command  php vendor/bin/pest tests/Integration/RetiredClinicalLinksTest.php
 */

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators\RedirectRuleGlobalCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks\ImportedAddresses;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks\RetiredClinicalAddress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks\SavedLinkRewriter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks\SiteLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    LinkProcessor::clearDeferredData();
    config(['statamic.system.multisite' => true]);
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => 'http://localhost/'],
        'health' => ['name' => 'Health', 'locale' => 'en_US', 'url' => 'http://localhost/health/'],
        'nicu' => ['name' => 'NICU', 'locale' => 'en_US', 'url' => 'http://localhost/health/nicu/'],
    ]);

    foreach (['pages', 'clinical_conditions', 'clinical_services'] as $handle) {
        $collection = CollectionFacade::make($handle);
        $collection->sites($handle === 'pages' ? ['default', 'health', 'nicu'] : ['health']);
        $collection->routes($handle === 'pages' ? '{slug}' : null);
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
 * @param  string  $collection  Its collection
 * @param  ?string  $address  The WordPress address it came from, or null for one no import wrote
 * @param  array<string, mixed>  $data  Its other data
 * @param  string  $site  Its Statamic site
 * @param  string  $source  The key of the WordPress site it came from
 */
function retiredLinkEntry(string $id, string $collection, ?string $address, array $data = [], string $site = 'health', string $source = 'uamshealth.com'): void
{
    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->id($id);
    $entry->collection($collection);
    $entry->locale($site);
    $entry->slug($id);
    $entry->data([...$data, ...($address === null ? [] : ['original_wordpress_url' => $address, 'wordpress_source' => ['site' => $source, 'id' => 5, 'type' => 'post']])]);
    $entry->save();
}

/**
 * Bard text holding one link.
 *
 * @param  string  $href  The link's address
 * @return list<array<string, mixed>> The text
 */
function retiredLinkText(string $href): array
{
    return [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'x', 'marks' => [['type' => 'link', 'attrs' => ['href' => $href]]]]]]];
}

it('gives a link the old address on the site of the clinical entries (#1386)', function (string $address, ?string $stored): void {
    expect(RetiredClinicalAddress::stored($address))->toBe($stored);
})->with([
    'a condition' => ['https://uamshealth.com/condition/stroke/', '/health/condition/stroke/'],
    'a service, without a slash' => ['http://www.uamshealth.com/treatment/mri', '/health/treatment/mri'],
    'the list of conditions' => ['https://uamshealth.com/condition/', '/health/condition/'],
    'the list of services' => ['https://uamshealth.com/treatment', '/health/treatment'],
    'a query and a fragment' => ['https://uamshealth.com/condition/stroke/?a=1#b', '/health/condition/stroke/?a=1#b'],
    'another letter case' => ['HTTPS://UAMSHealth.com/Treatment/MRI/', '/health/Treatment/MRI/'],
    'an address already in this form' => ['/health/condition/stroke/', '/health/condition/stroke/'],
    'that address in full' => ['https://uamshealth.com/health/condition/stroke/', '/health/condition/stroke/'],
    // Which WordPress site a link from the root was typed on is not known here
    'a link from the root' => ['/condition/stroke/', null],
    'another site' => ['https://cancer.uams.edu/treatment/surgery/', null],
    'a host that ends the same' => ['https://notuamshealth.com/treatment/surgery/', null],
    'a page below one' => ['https://uamshealth.com/condition/stroke/more/', null],
    'another path in front' => ['https://uamshealth.com/nicu/condition/stroke/', null],
    'a page with a similar name' => ['https://uamshealth.com/conditions/stroke/', null],
    'an address in a query' => ['https://uamshealth.com/clinic/?next=/condition/stroke/', null],
    'text before it' => ['see https://uamshealth.com/condition/stroke/', null],
]);

it('leaves the links of a site that has no conditions or services (#1386)', function (): void {
    CollectionFacade::findByHandle('clinical_conditions')?->delete();

    expect(RetiredClinicalAddress::stored('https://uamshealth.com/condition/stroke/'))->toBeNull()
        ->and(RetiredClinicalAddress::stored('https://uamshealth.com/treatment/mri/'))->toBe('/health/treatment/mri/');
});

it('keeps the old address in text and a button while importing (#1386)', function (): void {
    $output = new BufferedOutput;
    $html = '<a href="https://uamshealth.com/condition/stroke/">a</a> <a href="https://uamshealth.com/treatment/">b</a>';

    expect((new LinkProcessor)->process($html, 'health', new AssetImporter('https://uamshealth.com'), $output))
        ->toBe('<a href="/health/condition/stroke/">a</a> <a href="/health/treatment/">b</a>')
        ->and(LinkProcessor::processLinkField('https://uamshealth.com/treatment/mri/#prepare', 'health', new AssetImporter('https://uamshealth.com'), $output))
        ->toBe('/health/treatment/mri/#prepare');
});

it('corrects saved links in text, buttons, link items and table cells, once (#1386)', function (string $site, string $source): void {
    // The slug of the entry differs from the one in its address, and the last entry has no address
    retiredLinkEntry('ischemic-stroke', 'clinical_conditions', 'https://uamshealth.com/condition/stroke/');
    retiredLinkEntry('mri', 'clinical_services', 'https://uamshealth.com/?p=12');
    retiredLinkEntry('by-hand', 'clinical_services', null);
    $cell = static fn (string ...$links): array => ['table_data' => [['cells' => [implode(' ', array_map(static fn (string $link): string => "<a href=\"{$link}\">x</a>", $links))]]]];
    $relations = ['clinical_conditions' => ['ischemic-stroke'], 'clinical_services' => ['mri', 'by-hand']];
    retiredLinkEntry('page', 'pages', "https://{$source}/page/", [
        ...$relations,
        'page_builder' => [['id' => 'a', 'button_url' => 'entry::ischemic-stroke', 'items' => [
            ['url' => 'https://uamshealth.com/treatment/mri/'],
            ['url' => '/condition/'],
            ['url' => 'entry::by-hand#prepare'],
            ['url' => 'entry::page'],
        ]]],
        'about' => retiredLinkText('statamic://entry::mri?a=1#b'),
        'more' => retiredLinkText('/condition/stroke/'),
        'again' => retiredLinkText('https://uamshealth.com/condition/'),
        'table' => $cell('statamic://entry::ischemic-stroke', 'https://uamshealth.com/treatment/', 'statamic://entry::page'),
    ], $site, $source);

    expect(Artisan::call('statamic:import:link-imported-entries'))->toBe(0)
        ->and(Artisan::output())->toContain('9 link(s) corrected in 1 entries, 0 left with a WordPress address.');

    $expected = [
        ...$relations,
        'page_builder' => [['id' => 'a', 'button_url' => '/health/condition/stroke/', 'items' => [
            ['url' => '/health/treatment/mri/'],
            ['url' => '/health/condition/'],
            ['url' => '/health/treatment/by-hand/#prepare'],
            ['url' => 'entry::page'],
        ]]],
        'about' => retiredLinkText('/health/treatment/mri/?a=1#b'),
        'more' => retiredLinkText('/health/condition/stroke/'),
        'again' => retiredLinkText('/health/condition/'),
        'table' => $cell('/health/condition/stroke/', '/health/treatment/', 'statamic://entry::page'),
    ];
    $page = EntryFacade::find('page');
    $saved = static fn (string $field): mixed => $page instanceof Entry ? $page->get($field) : null;

    expect(array_map($saved, array_combine(array_keys($expected), array_keys($expected))))->toBe($expected);

    Artisan::call('statamic:import:link-imported-entries');

    expect(Artisan::output())->toContain('0 link(s) corrected in 0 entries, 0 left with a WordPress address.');
})->with([
    'a page beside them' => ['health', 'uamshealth.com'],
    // Its own path is no part of the address, and the redirect is not on its site
    'a page of another site on the host' => ['nicu', 'uamshealth.com/nicu'],
]);

it('leaves a stored address on a page from another host (#1386)', function (): void {
    $addresses = ImportedAddresses::read();
    $links = new SiteLinks($addresses, 'https://cancer.uams.edu', '/cancer');
    $data = ['button_url' => '/health/condition/stroke/', 'more_button_url' => '/treatment/surgery/'];

    expect((new SavedLinkRewriter($addresses))->rewrite($data, $links)['data'])
        ->toBe(['button_url' => '/health/condition/stroke/', 'more_button_url' => '/cancer/treatment/surgery/']);
});

it('keeps the old address in a menu item (#1386)', function (string $link): void {
    retiredLinkEntry('stroke', 'clinical_conditions', 'https://uamshealth.com/condition/stroke/');

    expect((new SiteLinks(ImportedAddresses::read(), 'https://uamshealth.com', '/health'))->item($link))->toBe(['url' => '/health/condition/stroke/']);
})->with(['in full' => 'https://uamshealth.com/condition/stroke/', 'from the root' => '/condition/stroke/']);

it('leaves the path of its own site out of a redirect target (#1386)', function (string $site, string $expected): void {
    $target = (new ReflectionMethod(RedirectRuleGlobalCreator::class, 'resolveTarget'))->invoke(
        (new ReflectionClass(RedirectRuleGlobalCreator::class))->newInstanceWithoutConstructor(),
        'https://uamshealth.com/condition/stroke/',
        false,
        $site,
        new AssetImporter('https://uamshealth.com'),
        new BufferedOutput
    );

    expect($target)->toBe(['target_type' => 'url', 'target_url' => $expected]);
})->with([
    'on the site of the entries' => ['health', '/condition/stroke/'],
    'on the root site' => ['default', '/health/condition/stroke/'],
]);
