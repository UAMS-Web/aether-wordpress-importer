<?php

declare(strict_types=1);

/**
 * Tests that the recognition mapper reads the host's `recognition_lists` entries when it is
 * given no lookup (#708).
 *
 * @command  php vendor/bin/pest tests/Integration/ProviderRecognitionHostListsTest.php
 */

use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRecognitionMapper;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    config(['statamic.search.indexes' => []]);
    Site::setSites(['default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'], 'other' => ['name' => 'Other', 'locale' => 'en_US', 'url' => '/other/']]);
});

/**
 * Save an entry, and optionally a localized copy of it in the other site.
 *
 * @param  string  $collection  The collection handle, created when missing
 * @param  string  $id  The entry id
 * @param  string  $slug  The slug
 * @param  mixed  $title  The title
 * @param  ?string  $copySlug  The localized copy's slug; no copy when null
 */
function providerRecognitionEntry(string $collection, string $id, string $slug, mixed $title, ?string $copySlug = null): void
{
    if (CollectionFacade::find($collection) === null) {
        $made = CollectionFacade::make($collection);
        $made->sites(['default', 'other']);
        $made->save();
    }

    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $entry->collection($collection);
    $entry->locale('default');
    $entry->id($id);
    $entry->slug($slug);
    $entry->data(['title' => $title]);
    $entry->save();

    if ($copySlug !== null) {
        $copy = $entry->makeLocalization('other');

        if (! $copy instanceof Entry) {
            throw new RuntimeException('Could not make a localized entry.');
        }

        $copy->id("{$id}-other");
        $copy->slug($copySlug);
        $copy->save();
    }
}

it('lists the origin recognition lists by slug, with their titles and ids', function (): void {
    providerRecognitionEntry('recognition_lists', 'rl-a', 'best-doctors', 'Best Doctors', copySlug: 'mejores-medicos');
    providerRecognitionEntry('recognition_lists', 'rl-b', 'top-docs', 'Top Docs');
    providerRecognitionEntry('recognition_lists', 'rl-c', 'untitled', 5);
    providerRecognitionEntry('recognition_lists', 'rl-d', '', 'No Slug');
    providerRecognitionEntry('other_lists', 'ol-a', 'elsewhere', 'Elsewhere');

    $lists = ProviderRecognitionMapper::hostLists();
    ksort($lists['titles']);
    ksort($lists['ids']);

    expect($lists)->toBe([
        'titles' => ['best-doctors' => 'Best Doctors', 'top-docs' => 'Top Docs', 'untitled' => ''],
        'ids' => ['best-doctors' => 'rl-a', 'top-docs' => 'rl-b', 'untitled' => 'rl-c'],
    ]);
});

it('lists nothing when the host has no recognition lists', function (): void {
    expect(ProviderRecognitionMapper::hostLists())->toBe(['titles' => [], 'ids' => []]);
});
