<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Statamic\Entries\Entry as ConcreteEntry;
use Statamic\Events\EntryBlueprintFound;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\ServiceProvider;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\ClinicalRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSourceIndex;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\SourceIndexes;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Tests that a `wordpress_source` lookup builds its indexes without resolving a blueprint for each entry, the
 * slow stage of the first location of a pilot import (#907).
 *
 * @command  php vendor/bin/pest tests/Integration/WordPressSourceIndexTest.php
 */
beforeEach(function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'second' => ['name' => 'Second', 'locale' => 'en_US', 'url' => '/second/'],
    ]);

    $collection = CollectionFacade::make('people');
    $collection->sites(['default', 'second']);
    $collection->save();

    ProcessingContext::setSourceSite('https://uamshealth.com');
});

afterEach(function (): void {
    ProcessingContext::clearSourceSite();
});

/**
 * Save a person stamped with a WordPress post.
 *
 * @param  string  $id  The entry id, also its slug
 * @param  int  $postId  The WordPress post id
 */
function indexedPerson(string $id, int $postId): ConcreteEntry
{
    $entry = EntryFacade::make();

    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->id($id);
    $entry->collection('people');
    $entry->locale('default');
    $entry->slug($id);
    $entry->data(['title' => $id, 'wordpress_source' => ['site' => 'uamshealth.com', 'id' => $postId, 'type' => 'post']]);
    $entry->save();

    return $entry;
}

it('finds an entry without asking any entry for its blueprint', function (): void {
    foreach (range(1, 25) as $number) {
        indexedPerson("person-{$number}", $number);
    }

    SourceIndexes::forget('people');
    $asked = 0;
    Event::listen(EntryBlueprintFound::class, static function () use (&$asked): void {
        $asked++;
    });

    expect(ClinicalRelationshipMapper::hostEntries('people', 'default', '7'))->toBe(['person-7'])
        ->and($asked)->toBe(0);

    // The listener does hear an entry that is asked, so the zero above is a count and not a deaf listener
    $found = EntryFacade::find('person-7');
    expect($found instanceof ConcreteEntry ? $found->blueprint() : null)->not->toBeNull();
    expect($asked)->toBe(1);
});

it('finds a localized entry by the value it inherits from its origin', function (): void {
    $localized = indexedPerson('person-1', 1)->makeLocalization('second');

    if (! $localized instanceof ConcreteEntry) {
        throw new RuntimeException('The localization is not a concrete entry.');
    }

    $localized->id('person-1-second');
    $localized->save();

    SourceIndexes::forget('people');

    expect(ClinicalRelationshipMapper::hostEntries('people', 'second', '1'))->toBe(['person-1-second'])
        ->and(ClinicalRelationshipMapper::hostEntries('people', 'default', '1'))->toBe(['person-1']);
});

it('indexes nothing for an entry that carries no value', function (): void {
    $entry = indexedPerson('person-1', 1);
    $entry->data(['title' => 'No stamp']);
    $entry->save();

    $index = SourceIndexes::of('people', 'wordpress_source->id');

    if (! $index instanceof WordPressSourceIndex) {
        throw new RuntimeException('The lookup does not read the registered index.');
    }

    expect($index->getItemValue($entry))->toBeNull()
        ->and($index->getItemValue($entry->set('wordpress_source', ['site' => 'uamshealth.com'])))->toBeNull();
});

it('keeps the indexes a site configured, its own choice for a column included', function (): void {
    config(['statamic.stache.stores.entries.indexes' => ['author', 'wordpress_source->id' => 'App\\OwnIndex']]);

    (new ServiceProvider(app()))->bootAddon();

    expect(config('statamic.stache.stores.entries.indexes'))->toBe([
        'wordpress_source->id' => 'App\\OwnIndex',
        'wordpress_source->type' => WordPressSourceIndex::class,
        'wordpress_source->site' => WordPressSourceIndex::class,
        0 => 'author',
    ]);
});

it('adds no entries store to a site that has none', function (): void {
    config(['statamic.stache.stores' => ['terms' => []]]);

    (new ServiceProvider(app()))->bootAddon();

    expect(config('statamic.stache.stores'))->toBe(['terms' => []]);
});
