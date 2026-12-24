<?php

declare(strict_types=1);

/**
 * Tests that a Find-a-Doc reference naming a revision id resolves, through the stored entries,
 * to the entry its parent post became, whether that entry is published or not (#1068).
 *
 * @command  php vendor/bin/pest tests/Integration/FindADocRevisionParentEntryTest.php
 */

use Statamic\Entries\Entry as ConcreteEntry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\RevisionParents;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FindADocEntryResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    Site::setSites(['default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/']]);

    $collection = CollectionFacade::make('clinical_locations');
    $collection->sites(['default']);
    $collection->save();

    ProcessingContext::setSourceSite('https://uamshealth.com/');
    ImportWarningManager::clearWarnings();
    RevisionParents::set(static fn (int $id): array => $id === 9876
        ? ['id' => 9876, 'kind' => 'revision', 'post' => ['id' => 1234, 'type' => 'location']]
        : ['id' => $id, 'kind' => 'missing', 'post' => null]);
});

afterEach(function (): void {
    ProcessingContext::clearSourceSite();
    ImportWarningManager::clearWarnings();
    RevisionParents::clear();
});

/**
 * Save a location entry carrying a WordPress post id.
 *
 * @param  string  $id  The entry id, also its slug
 * @param  int  $postId  The WordPress post id
 * @param  bool  $published  Whether the entry is published
 */
function revisionParentLocation(string $id, int $postId, bool $published): void
{
    $entry = EntryFacade::make();

    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->id($id);
    $entry->collection('clinical_locations');
    $entry->locale('default');
    $entry->slug($id);
    $entry->published($published);
    $entry->data(['title' => $id, 'wordpress_source' => ['site' => 'uamshealth.com', 'id' => $postId, 'type' => 'post']]);
    $entry->save();
}

it('resolves a revision id to the entry its parent became, published or not', function (bool $published): void {
    revisionParentLocation('clinic-1234', 1234, $published);

    expect(new FindADocEntryResolver()->entryIdFor('location', '9876', 'default'))->toBe('clinic-1234')
        ->and(ImportWarningManager::getWarnings('content', 'find_a_doc_revision_resolved'))->toHaveCount(1);
})->with(['published' => [true], 'unpublished' => [false]]);

it('still resolves the parent post id itself, and drops an id with no row', function (): void {
    revisionParentLocation('clinic-1234', 1234, true);
    $resolver = new FindADocEntryResolver;

    expect($resolver->entryIdFor('location', '1234', 'default'))->toBe('clinic-1234')
        ->and($resolver->entryIdFor('location', '5555', 'default'))->toBeNull()
        ->and(ImportWarningManager::getWarnings('content', 'find_a_doc_revision_resolved'))->toBe([]);
});
