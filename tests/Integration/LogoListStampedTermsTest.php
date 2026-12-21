<?php

declare(strict_types=1);

/**
 * Tests that a Logo List block parsed on a page run, whose export holds no logo list term,
 * resolves its category and label filters to the entries an earlier run stamped with the
 * WordPress term ids, and reports an id no entry carries (#1080).
 *
 * @command  php vendor/bin/pest tests/Integration/LogoListStampedTermsTest.php
 */

use Statamic\Entries\Entry as ConcreteEntry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\LogoListParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Taxonomies\TermDestinationRegistry;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\StampedTermEntryResolver;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

require_once __DIR__.'/../Support/logo-list-test-support.php';
require_once __DIR__.'/../Support/incomplete-block-test-support.php';

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    LogoListParser::resetTermsUsed();
    BaseEntryCreator::clearDeferredTermQueue();
    TermDestinationRegistry::clear();
    ImportWarningManager::clearWarnings();
    ProcessingContext::setSourceSite('https://uamshealth.com/');
    ProcessingContext::setWordPressPageLink('https://uamshealth.com/partners/');

    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'second' => ['name' => 'Second', 'locale' => 'en_US', 'url' => '/second/'],
    ]);

    foreach (['logos_item_categories', 'logos_item_labels'] as $handle) {
        $collection = CollectionFacade::make($handle);
        $collection->sites(['default', 'second']);
        $collection->save();
    }
});

afterEach(function (): void {
    LogoListParser::resetTermsUsed();
    BaseEntryCreator::clearDeferredTermQueue();
    TermDestinationRegistry::clear();
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearSourceSite();
    ProcessingContext::clearWordPressPageLink();
});

/**
 * Save an entry stamped with a WordPress id.
 *
 * @param  string  $id  The entry id, also its slug
 * @param  string  $collection  The collection handle
 * @param  int  $wordPressId  The WordPress id
 * @param  string  $locale  The site
 * @param  string  $type  The type `wordpress_source` carries
 * @param  string  $sourceSite  The source site `wordpress_source` carries
 */
function logoListStampedEntry(string $id, string $collection, int $wordPressId, string $locale = 'default', string $type = 'term', string $sourceSite = 'uamshealth.com'): void
{
    $entry = EntryFacade::make();

    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->id($id);
    $entry->collection($collection);
    $entry->locale($locale);
    $entry->slug($id);
    $entry->data(['title' => $id, 'wordpress_source' => ['site' => $sourceSite, 'id' => $wordPressId, 'type' => $type]]);
    $entry->save();
}

/**
 * Parse a block as a page run does: with no logo list term in the export.
 *
 * @param  array<string, mixed>  $overrides  Data keys layered over `logoListAttributes()`
 * @return array<int|string, mixed> The set
 */
function logoListPageRunSet(array $overrides): array
{
    return (new LogoListParser)->parse(
        logoListAttributes($overrides),
        'default',
        logoListAssetImporter(),
        new BufferedOutput,
        [],
        'partners',
    );
}

/**
 * The warning for an id no entry carries.
 *
 * @param  string  $taxonomy  The WordPress taxonomy
 * @param  string  $termId  The term id
 * @return array<string, mixed> The warning
 */
function logoListUnresolvedWarning(string $taxonomy, string $termId): array
{
    $collection = $taxonomy === 'logo-list-label' ? 'logos_item_labels' : 'logos_item_categories';

    return [
        'site' => 'default',
        'page_slug' => 'partners',
        'page_url' => 'https://uamshealth.com/partners/',
        'taxonomy' => $taxonomy,
        'term_id' => $termId,
        'reason' => "No `{$collection}` entry carries WordPress term id {$termId}, and the page's export does "
            .'not hold it. The term is not imported yet, or it no longer exists. The block keeps the terms '
            .'that did resolve.',
    ];
}

it('finds the entries stamped with a term id, in one collection, site and source site only', function (): void {
    logoListStampedEntry('cat-b', 'logos_item_categories', 7255);
    logoListStampedEntry('cat-a', 'logos_item_categories', 7255);
    logoListStampedEntry('cat-post', 'logos_item_categories', 7255, type: 'post');
    logoListStampedEntry('cat-other-source', 'logos_item_categories', 7255, sourceSite: 'other.example');
    logoListStampedEntry('cat-second', 'logos_item_categories', 7255, 'second');
    logoListStampedEntry('label-7255', 'logos_item_labels', 7255);

    expect(StampedTermEntryResolver::hostEntries('logos_item_categories', 'default', 7255))->toBe(['cat-a', 'cat-b'])
        ->and(StampedTermEntryResolver::hostEntries('logos_item_categories', 'second', 7255))->toBe(['cat-second'])
        ->and(StampedTermEntryResolver::hostEntries('logos_item_categories', 'default', 7256))->toBe([]);
});

it('keeps the category and label filters of a page-run block, by the stamped ids (#1080)', function (): void {
    logoListStampedEntry('cat-7255', 'logos_item_categories', 7255);
    logoListStampedEntry('cat-7256', 'logos_item_categories', 7256);
    logoListStampedEntry('label-7257', 'logos_item_labels', 7257);
    logoListStampedEntry('label-7258', 'logos_item_labels', 7258);

    $set = logoListPageRunSet([
        'block_logo_list_filter_ids' => ['7255', 7256],
        'block_logo_list_labels_ids' => ['7257', '7258'],
    ]);

    expect($set['logo_list_filter_category'] ?? null)->toBe(['cat-7255', 'cat-7256'])
        ->and($set['logo_list_filter_label'] ?? null)->toBe(['label-7257', 'label-7258'])
        ->and($set['enabled'] ?? null)->toBeTrue()
        ->and(ImportWarningManager::getAllWarnings())->toBe([])
        ->and((new ReflectionProperty(BaseEntryCreator::class, 'deferredTermQueue'))->getValue())->toBe([]);
});

it('prefers what this run recorded to an earlier run stamp', function (): void {
    logoListStampedEntry('cat-7255-stamped', 'logos_item_categories', 7255);
    TermDestinationRegistry::registerCollectionEntry('logo-list-category', '7255', 'logos_item_categories', 'cat-7255-recorded');

    expect(logoListPageRunSet(['block_logo_list_filter_ids' => ['7255']])['logo_list_filter_category'] ?? null)
        ->toBe(['cat-7255-recorded']);
});

it('reports each id no entry carries with the page and the id, and keeps the block (#1080)', function (): void {
    logoListStampedEntry('label-7257', 'logos_item_labels', 7257);

    $set = logoListPageRunSet([
        'block_logo_list_filter_ids' => ['7939'],
        'block_logo_list_labels_ids' => ['7257', '7511'],
    ]);

    expect($set['logo_list_filter_category'] ?? null)->toBe([])
        ->and($set['logo_list_filter_label'] ?? null)->toBe(['label-7257'])
        ->and($set['enabled'] ?? null)->toBeFalse()
        ->and(ImportWarningManager::getWarnings('content', 'logo_list_unresolved_term'))->toBe([
            logoListUnresolvedWarning('logo-list-category', '7939'),
            logoListUnresolvedWarning('logo-list-label', '7511'),
        ])
        ->and(ImportWarningManager::getWarnings('content', 'block_kept_incomplete'))
        ->toBe([incompleteBlockWarning('acf/logo-list', 'logo_list_filter_category', 'Valid Heading', 'partners', 'https://uamshealth.com/partners/')]);
});

/**
 * Parse a page-run block with a resolver over fixed stamped entries, so no Statamic entry is read.
 *
 * @param  array<string, mixed>  $overrides  Data keys layered over `logoListAttributes()`
 * @param  array<string, list<string>>  $stamped  The stamped entry ids, by `collection:term id`
 * @param  array<int|string, mixed>  $terms  The export's term elements
 * @return array<int|string, mixed> The set
 */
function logoListInjectedSet(array $overrides, array $stamped, array $terms = []): array
{
    $resolver = new StampedTermEntryResolver(static fn (string $collection, string $site, int $termId): array => $stamped["{$collection}:{$termId}"] ?? []);

    return (new LogoListParser($resolver))->parse(
        logoListAttributes($overrides),
        'default',
        logoListAssetImporter(),
        new BufferedOutput,
        $terms,
        'partners',
    );
}

it('reads stamped entries through the resolver it is given', function (): void {
    $set = logoListInjectedSet(
        ['block_logo_list_filter_ids' => ['7255'], 'block_logo_list_labels_ids' => ['7257']],
        ['logos_item_categories:7255' => ['cat-injected'], 'logos_item_labels:7257' => ['label-injected']],
    );

    expect($set['logo_list_filter_category'] ?? null)->toBe(['cat-injected'])
        ->and($set['logo_list_filter_label'] ?? null)->toBe(['label-injected'])
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
});

it('looks past an empty recorded entry to the stamped one, then to the export', function (): void {
    TermDestinationRegistry::registerCollectionEntry('logo-list-category', '7255', 'logos_item_categories', '');
    TermDestinationRegistry::registerCollectionEntry('logo-list-category', '7908', 'logos_item_categories', '');
    TermDestinationRegistry::registerCollectionEntry('logo-list-label', '7257', 'logos_item_labels', '');

    $set = logoListInjectedSet(
        ['block_logo_list_filter_ids' => ['7255', '7908'], 'block_logo_list_labels_ids' => ['7257']],
        ['logos_item_categories:7255' => ['cat-7255'], 'logos_item_labels:7257' => ['label-7257']],
        logoListFixtureTerms(),
    );

    expect($set['logo_list_filter_category'] ?? null)->toBe(['cat-7255', 'default_2024-best-of-northwest-arkansas'])
        ->and($set['logo_list_filter_label'] ?? null)->toBe(['label-7257'])
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
});

it('stores a category entry once, comparing entry ids strictly', function (): void {
    $set = logoListInjectedSet(
        ['block_logo_list_filter_ids' => ['7255', '7256', '7908']],
        ['logos_item_categories:7255' => ['1'], 'logos_item_categories:7256' => ['01'], 'logos_item_categories:7908' => ['1']],
    );

    expect($set['logo_list_filter_category'] ?? null)->toBe(['1', '01']);
});

it('reports an unresolved label id given as a number with the id as text', function (): void {
    logoListInjectedSet(['block_logo_list_labels_ids' => [7511]], ['logos_item_categories:7908' => ['cat-7908']]);

    expect(ImportWarningManager::getWarnings('content', 'logo_list_unresolved_term'))
        ->toBe([logoListUnresolvedWarning('logo-list-label', '7511')]);
});

it('uses the lowest of several entries carrying one id, and reports the tie', function (): void {
    $resolver = new StampedTermEntryResolver(static fn (string $collection, string $site, int $termId): array => ['cat-b', 'cat-a']);

    expect($resolver->entryIdFor('logos_item_categories', '7255', 'default'))->toBe('cat-a')
        ->and(ImportWarningManager::getWarnings('content', 'ambiguous_wordpress_term_id'))->toBe([[
            'collection' => 'logos_item_categories',
            'site' => 'default',
            'wordpress_term_id' => '7255',
            'entry_ids' => ['cat-a', 'cat-b'],
            'page_url' => 'https://uamshealth.com/partners/',
            'reason' => 'More than one `logos_item_categories` entry carries this WordPress term id, so a '
                .'block that names it is ambiguous. The lowest entry id was used. Remove '
                .'whichever entry is the stale one.',
        ]]);
});

it('looks nothing up for a value that is not a term id, and asks again after a miss', function (): void {
    $lookups = [];
    $resolver = new StampedTermEntryResolver(function (string $collection, string $site, int $termId) use (&$lookups): array {
        $lookups[] = $termId;

        return $termId === 5 && \count($lookups) > 1 ? ['cat-5'] : [];
    });

    expect($resolver->entryIdFor('logos_item_categories', 'abc', 'default'))->toBeNull()
        ->and($resolver->entryIdFor('logos_item_categories', ' 5 ', 'default'))->toBeNull()
        ->and($resolver->entryIdFor('logos_item_categories', '5', 'default'))->toBeNull()
        ->and($resolver->entryIdFor('logos_item_categories', 5, 'default'))->toBe('cat-5')
        ->and($resolver->entryIdFor('logos_item_categories', '5', 'default'))->toBe('cat-5')
        ->and($lookups)->toBe([5, 5]);
});
