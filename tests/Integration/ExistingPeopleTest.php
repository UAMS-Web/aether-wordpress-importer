<?php

declare(strict_types=1);

use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People\ExistingPeople;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Which entry made by hand is taken for a provider, and what is said when none can be (#1303).
 *
 * @command  php vendor/bin/pest tests/Integration/ExistingPeopleTest.php
 */
beforeEach(function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'health' => ['name' => 'Health', 'locale' => 'en_US', 'url' => '/health/'],
    ]);

    foreach (['people', 'pages'] as $handle) {
        $collection = Collection::make($handle);
        $collection->sites(['default', 'health']);
        $collection->save();
    }
});

it('finds an entry by its NPI, then by its clinical profile address', function (array $data): void {
    existingPerson('someone-else', ['npi' => '1111111111', 'clinical_profile_url' => 'https://example.test/provider/other/']);
    existingPerson('by-hand', $data);

    expect(existingPeopleFind())->toBe(['by-hand', null]);
})->with([
    'the NPI' => [['npi' => '1234567890']],
    'the NPI as a number' => [['npi' => 1234567890]],
    'the NPI between spaces' => [['npi' => ' 1234567890 ']],
    'the NPI, with another address' => [['npi' => '1234567890', 'clinical_profile_url' => 'https://example.test/provider/x/']],
    'the address' => [['clinical_profile_url' => 'https://example.test/provider/leonard-mccoy/']],
    'the address without a final slash' => [['clinical_profile_url' => 'https://example.test/provider/leonard-mccoy']],
    'the address with another scheme' => [['clinical_profile_url' => ' HTTP://example.test/provider/leonard-mccoy/']],
]);

it('finds nobody by another value, collection or site', function (array $data, string $collection = 'people', string $site = 'default'): void {
    existingPerson('by-hand', $data, $collection, $site);

    expect(existingPeopleFind())->toBe([null, null]);
})->with([
    'another NPI' => [['npi' => '1234567891']],
    'another address' => [['clinical_profile_url' => 'https://example.test/provider/leonard-mccoy-2/']],
    'another host' => [['clinical_profile_url' => 'https://other.test/provider/leonard-mccoy/']],
    'another collection' => [['npi' => '1234567890'], 'pages'],
    'another site' => [['npi' => '1234567890'], 'people', 'health'],
]);

it('keeps the people of each collection and site apart', function (): void {
    existingPerson('on-health', ['npi' => '1234567890'], 'people', 'health');
    $people = new ExistingPeople;

    expect($people->find('people', 'default', null, '1234567890', '')['entry'])->toBeNull()
        ->and($people->find('people', 'health', null, '1234567890', '')['entry']?->id())->toBe('on-health')
        ->and($people->find('pages', 'health', null, '1234567890', '')['entry'])->toBeNull();
});

it('reads the entries of a collection and site once', function (): void {
    $people = new ExistingPeople;
    $find = static fn (ExistingPeople $people): ?Entry => $people->find('people', 'default', null, '1234567890', '')['entry'];

    expect($find($people))->toBeNull();

    existingPerson('by-hand', ['npi' => '1234567890']);

    expect($find($people))->toBeNull()
        ->and($find(new ExistingPeople)?->id())->toBe('by-hand');
});

it('finds nobody by a value the provider does not have', function (): void {
    existingPerson('by-hand', ['npi' => '', 'clinical_profile_url' => '']);

    expect(existingPeopleFind('', ''))->toBe([null, null]);
});

it('takes the NPI before the address', function (): void {
    existingPerson('by-address', ['clinical_profile_url' => 'https://example.test/provider/leonard-mccoy/']);
    existingPerson('by-npi', ['npi' => '1234567890']);

    expect(existingPeopleFind())->toBe(['by-npi', null]);
});

it('finds an entry by its address when the provider has no NPI', function (): void {
    existingPerson('by-hand', ['npi' => '1111111111', 'clinical_profile_url' => 'https://example.test/provider/leonard-mccoy/']);

    expect(existingPeopleFind(''))->toBe(['by-hand', null]);
});

it('does not take an entry that holds the address and another NPI', function (): void {
    existingPerson('by-hand', ['npi' => '1111111111', 'clinical_profile_url' => 'https://example.test/provider/leonard-mccoy/']);

    expect(existingPeopleFind())->toBe([null, "clinical_profile_url 'example.test/provider/leonard-mccoy' is held by entry by-hand, which has another npi"]);
});

it('takes no entry by a value that two hold, nor by the address after that', function (string $other): void {
    existingPerson('a-by-hand', ['npi' => '1234567890']);
    existingPerson($other, ['npi' => '1234567890']);
    existingPerson('by-address', ['clinical_profile_url' => 'https://example.test/provider/leonard-mccoy/']);

    expect(existingPeopleFind())->toBe([null, "npi '1234567890' is held by entries a-by-hand and {$other}, so none was taken as this provider"]);
})->with(['another made by hand' => 'b-by-hand', 'one an import wrote' => 'person-12-abcdefghijklmnop']);

it('leaves an entry that an import wrote to its own post, and says nothing', function (): void {
    existingPerson('person-12-abcdefghijklmnop', ['npi' => '1234567890', 'wordpress_source' => existingPeopleSource(12)]);

    expect(existingPeopleFind())->toBe([null, null]);
});

it('finds the entry an earlier import matched by the WordPress post it holds', function (): void {
    existingPerson('by-npi', ['npi' => '1234567890']);
    existingPerson('matched', ['wordpress_source' => existingPeopleSource(301)]);

    expect(existingPeopleFind())->toBe(['matched', null]);
});

it('does not find an entry by another post of the same WordPress site', function (): void {
    existingPerson('matched', ['wordpress_source' => existingPeopleSource(302)]);

    expect(existingPeopleFind())->toBe([null, null]);
});

it('does not take an entry that holds another WordPress post, one matched since the entries were read included', function (): void {
    $entry = existingPerson('by-hand', ['npi' => '1234567890']);
    $people = new ExistingPeople;

    expect($people->find('people', 'default', existingPeopleSource(301), '1234567890', '')['entry']?->id())->toBe('by-hand');

    $entry->set('wordpress_source', existingPeopleSource(301));
    $entry->save();

    expect($people->find('people', 'default', existingPeopleSource(302), '1234567890', ''))
        ->toBe(['entry' => null, 'conflict' => "npi '1234567890' is held by entry by-hand, which is another WordPress post's"]);
});

/**
 * Look for the provider of the tests.
 *
 * @param  string  $npi  Its NPI
 * @param  string  $address  Its address
 * @return array{mixed, ?string} The ID of the entry found, and what stood in the way
 */
function existingPeopleFind(string $npi = '1234567890', string $address = 'https://example.test/provider/leonard-mccoy/'): array
{
    $match = (new ExistingPeople)->find('people', 'default', existingPeopleSource(301), $npi, $address);

    return [$match['entry']?->id(), $match['conflict']];
}

/**
 * Name a WordPress post of the test site.
 *
 * @param  int  $id  The post ID
 * @return array{site: string, id: int, type: string} The value
 */
function existingPeopleSource(int $id): array
{
    return WordPressSource::make('example.test', $id, WordPressSource::POST);
}

/**
 * Save an entry.
 *
 * @param  string  $id  Its ID and slug
 * @param  array<array-key, mixed>  $data  What it holds
 * @param  string  $collection  Its collection
 * @param  string  $site  Its site
 */
function existingPerson(string $id, array $data, string $collection = 'people', string $site = 'default'): Entry
{
    $entry = EntryFacade::make();
    \assert($entry instanceof Entry);
    $entry->collection($collection);
    $entry->locale($site);
    $entry->id($id);
    $entry->slug($id);
    $entry->data($data);
    $entry->save();

    return $entry;
}
