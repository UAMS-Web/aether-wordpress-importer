<?php

declare(strict_types=1);

/**
 * Tests that an existing entry is updated in place, and is left as it was when its
 * save is refused or fails (#817).
 *
 * @command  php vendor/bin/pest tests/Integration/EntryOverwriterTest.php
 */

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File as LocalFile;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaved;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\File;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\EntryOverwriter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressTime;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    config(['statamic.search.indexes' => []]);
    Site::setSites(['default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/']]);

    $collection = CollectionFacade::make('things');
    $collection->sites(['default']);
    $collection->save();

    // The first by name is the collection's default
    foreach (['a_thing', 'b_thing'] as $handle) {
        $blueprint = BlueprintFacade::make($handle);
        $blueprint->setNamespace('collections.things');
        $blueprint->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]);
        $blueprint->save();
    }
});

afterEach(function (): void {
    // Blueprints are not Stache items, so their YAML outlives the process unless deleted
    foreach (['a_thing', 'b_thing'] as $handle) {
        BlueprintFacade::find("collections.things.{$handle}")?->delete();
    }
});

/**
 * Read an entry back from the Stache.
 *
 * @param  string  $id  The ID
 * @return Entry The entry
 */
function overwriterFind(string $id = 'thing-id'): Entry
{
    $entry = EntryFacade::find($id);

    return $entry instanceof Entry ? $entry : throw new RuntimeException("No entry '{$id}'.");
}

/**
 * Save an entry, then read it back as an import finds it.
 *
 * @param  array<string, mixed>  $data  More data
 * @return array{entry: Entry, path: string, contents: string} The entry, its file and its contents
 */
function overwriterSaved(array $data = []): array
{
    $entry = EntryFacade::make();
    \assert($entry instanceof Entry);
    $entry->collection('things');
    $entry->locale('default');
    $entry->id('thing-id');
    $entry->slug('thing');
    $entry->data(['title' => 'Before', ...$data]);
    $entry->save();

    // Read the entry from its file, so it holds what a fresh process would
    EntryOverwriter::forget($entry);

    $found = overwriterFind();
    $path = $found->path();
    \assert(\is_string($path));

    return ['entry' => $found, 'path' => $path, 'contents' => LocalFile::get($path)];
}

/**
 * A working copy carrying new data.
 *
 * @param  Entry  $entry  The entry
 * @param  string  $slug  The slug to write
 * @return Entry The working copy
 */
function overwriterCopy(Entry $entry, string $slug = 'thing'): Entry
{
    $copy = EntryOverwriter::prepare($entry);
    $copy->slug($slug);
    $copy->data(['title' => 'After']);

    return $copy;
}

/**
 * The handle of an entry's blueprint.
 *
 * @param  Entry  $entry  The entry
 * @return ?string The handle
 */
function overwriterBlueprint(Entry $entry): ?string
{
    $blueprint = $entry->blueprint();
    $handle = $blueprint instanceof Blueprint ? $blueprint->handle() : null;

    return \is_string($handle) ? $handle : null;
}

it('updates the entry in its own file, dropping what the new data leaves out', function (): void {
    $saved = overwriterSaved(['note' => 'By hand']);

    $result = EntryOverwriter::save(overwriterCopy($saved['entry']));

    expect($result)->toBeTrue()
        ->and(overwriterFind()->get('title'))->toBe('After')
        ->and(overwriterFind()->path())->toBe($saved['path'])
        ->and(LocalFile::get($saved['path']))->not->toContain('By hand');
});

it('keeps the stored fields the new data leaves out, but not the keys that describe the entry (#1199)', function (): void {
    $saved = overwriterSaved(['note' => 'By hand', 'summary' => 'Imported before']);
    $stored = $saved['entry'];

    foreach (['id' => 'old', 'origin' => 'old', 'published' => false, 'blueprint' => 'b_thing', 'publish_at' => '2030-01-02 03:04'] as $key => $value) {
        $stored->set($key, $value);
    }

    $written = EntryOverwriter::merge($stored, ['title' => 'After', 'summary' => null]);
    $carried = EntryOverwriter::merge($stored, ['blueprint' => 'a_thing', 'published' => false, 'publish_at' => null]);

    expect($written)->toBe(['title' => 'After', 'note' => 'By hand', 'summary' => null])
        ->and($carried)->toBe(['title' => 'Before', 'note' => 'By hand', 'summary' => 'Imported before', 'blueprint' => 'a_thing', 'published' => false, 'publish_at' => null])
        ->and($stored->get('title'))->toBe('Before');
});

it('leaves the entry it copies alone, and does not carry its blueprint, template or layout over', function (): void {
    $saved = overwriterSaved(['blueprint' => 'b_thing', 'template' => 'hand/template', 'layout' => 'hand/layout']);
    $saved['entry']->template('hand/template');
    $saved['entry']->layout('hand/layout');
    $before = overwriterBlueprint($saved['entry']);

    $copy = overwriterCopy($saved['entry']);

    expect($before)->toBe('b_thing')
        ->and(overwriterBlueprint($copy))->toBe('a_thing')
        ->and($copy->template())->not->toBe('hand/template')
        ->and($copy->layout())->not->toBe('hand/layout')
        ->and($saved['entry']->get('title'))->toBe('Before')
        ->and($saved['entry']->template())->toBe('hand/template');
});

it('does not carry an origin over', function (): void {
    $saved = overwriterSaved();
    $other = EntryFacade::make();
    \assert($other instanceof Entry);
    $other->collection('things');
    $other->locale('default');
    $other->id('origin-id');
    $other->slug('origin');
    $other->data(['title' => 'Origin']);
    $other->save();
    $saved['entry']->origin($other);

    expect($saved['entry']->hasOrigin())->toBeTrue()
        ->and(EntryOverwriter::prepare($saved['entry'])->hasOrigin())->toBeFalse();
});

it('moves an entry to its new slug', function (): void {
    $saved = overwriterSaved();

    EntryOverwriter::save(overwriterCopy($saved['entry'], 'renamed'));

    expect(LocalFile::exists($saved['path']))->toBeFalse()
        ->and(overwriterFind()->slug())->toBe('renamed')
        ->and(LocalFile::exists(\dirname($saved['path']).'/renamed.md'))->toBeTrue();
});

it('reports a refused save and leaves the entry as it was', function (): void {
    $saved = overwriterSaved(['blueprint' => 'b_thing']);
    $copy = overwriterCopy($saved['entry'], 'renamed');

    // A listener that reads the blueprint makes Statamic remember it under the entry's ID
    Event::listen(EntrySaving::class, static function (EntrySaving $event): bool {
        overwriterBlueprint($event->entry instanceof Entry ? $event->entry : throw new RuntimeException('No entry.'));

        return false;
    });

    expect(EntryOverwriter::save($copy))->toBeFalse()
        ->and(LocalFile::get($saved['path']))->toBe($saved['contents'])
        ->and(LocalFile::exists(\dirname($saved['path']).'/renamed.md'))->toBeFalse()
        ->and(overwriterFind()->get('title'))->toBe('Before')
        ->and(overwriterBlueprint(overwriterFind()))->toBe('b_thing');
});

it('puts the file back when the write fails part way', function (string $slug): void {
    $saved = overwriterSaved();
    $target = \dirname($saved['path'])."/{$slug}.md";
    File::partialMock()->shouldReceive('put')
        ->with($target, Mockery::type('string'))
        ->once()
        ->andReturnUsing(static function (string $path): never {
            LocalFile::put($path, 'partial');

            throw new RuntimeException('Disk full.');
        });

    expect(fn () => EntryOverwriter::save(overwriterCopy($saved['entry'], $slug)))
        ->toThrow(RuntimeException::class, 'Disk full.');

    expect(LocalFile::get($saved['path']))->toBe($saved['contents'])
        ->and(LocalFile::exists($target))->toBe($slug === 'thing')
        ->and(overwriterFind()->slug())->toBe('thing')
        ->and(overwriterFind()->get('title'))->toBe('Before');
})->with(['same path' => 'thing', 'new path' => 'renamed']);

it('puts the file back when a listener fails after the write', function (string $slug): void {
    $saved = overwriterSaved();
    Event::listen(EntrySaved::class, static fn (): never => throw new RuntimeException('Listener failed.'));

    expect(fn () => EntryOverwriter::save(overwriterCopy($saved['entry'], $slug)))
        ->toThrow(RuntimeException::class, 'Listener failed.');

    expect(LocalFile::get($saved['path']))->toBe($saved['contents'])
        ->and(LocalFile::exists(\dirname($saved['path']).'/renamed.md'))->toBeFalse()
        ->and(overwriterFind()->slug())->toBe('thing')
        ->and(overwriterFind()->get('title'))->toBe('Before');
})->with(['same path' => 'thing', 'new path' => 'renamed']);

it('keeps a file that was already at the new path when the save fails', function (): void {
    $saved = overwriterSaved();
    $taken = \dirname($saved['path']).'/renamed.md';
    LocalFile::put($taken, 'someone else');
    Event::listen(EntrySaving::class, static fn (): never => throw new RuntimeException('Listener failed.'));

    expect(fn () => EntryOverwriter::save(overwriterCopy($saved['entry'], 'renamed')))
        ->toThrow(RuntimeException::class, 'Listener failed.');

    expect(LocalFile::get($taken))->toBe('someone else')
        ->and(LocalFile::get($saved['path']))->toBe($saved['contents']);
});

it('says so when the file cannot be put back', function (): void {
    $saved = overwriterSaved();
    Event::listen(EntrySaved::class, static fn (): never => throw new RuntimeException('Listener failed.'));
    LocalFile::partialMock()->shouldReceive('put')->with($saved['path'], $saved['contents'])->once()->andReturnFalse();

    expect(fn () => EntryOverwriter::save(overwriterCopy($saved['entry'])))
        ->toThrow(RuntimeException::class, "Could not restore '{$saved['path']}' after its save failed.");
});

it('saves an entry that has no file yet', function (): void {
    $entry = EntryFacade::make();
    \assert($entry instanceof Entry);
    $entry->collection('things');
    $entry->locale('default');
    $entry->id('new-id');
    $entry->slug('new');
    $entry->data(['title' => 'New']);

    expect(EntryOverwriter::save($entry))->toBeTrue()
        ->and(overwriterFind('new-id')->get('title'))->toBe('New');
});

it('does not rewrite a file the failed save never touched', function (): void {
    $saved = overwriterSaved(['blueprint' => 'b_thing']);
    Event::listen(EntrySaving::class, static function (EntrySaving $event): never {
        overwriterBlueprint($event->entry instanceof Entry ? $event->entry : throw new RuntimeException('No entry.'));

        throw new RuntimeException('Listener failed.');
    });
    LocalFile::partialMock()->shouldNotReceive('put');

    expect(fn () => EntryOverwriter::save(overwriterCopy($saved['entry'])))
        ->toThrow(RuntimeException::class, 'Listener failed.');

    // The working copy's blueprint is not left remembered under the entry's ID
    expect(overwriterBlueprint(overwriterFind()))->toBe('b_thing');
});

it('writes the file again when it has gone missing', function (): void {
    $saved = overwriterSaved();
    $copy = overwriterCopy($saved['entry']);
    \unlink($saved['path']);

    expect(EntryOverwriter::save($copy))->toBeTrue()
        ->and(LocalFile::get($saved['path']))->toContain('After');
});

it('forgets the blueprint a failed save gave an entry that names none', function (): void {
    $saved = overwriterSaved();

    // Statamic writes the blueprint to every file it saves; a file written by hand may name none
    LocalFile::put($saved['path'], "---\nid: thing-id\ntitle: Before\n---\n");
    EntryOverwriter::forget($saved['entry']);
    $copy = overwriterCopy(overwriterFind());
    $copy->blueprint('b_thing');
    Event::listen(EntrySaving::class, static function () use ($copy): never {
        overwriterBlueprint($copy);

        throw new RuntimeException('Listener failed.');
    });

    expect(fn () => EntryOverwriter::save($copy))->toThrow(RuntimeException::class, 'Listener failed.');

    expect(overwriterBlueprint(overwriterFind()))->toBe('a_thing');
});

/**
 * Make the things collection dated, with a timed date field, and route it by date.
 */
function overwriterDated(): void
{
    $collection = CollectionFacade::find('things');
    \assert($collection instanceof Collection);
    $collection->dated(true);
    $collection->routes('/{year}/{month}/{day}/{slug}');
    $collection->save();

    $blueprint = BlueprintFacade::find('collections.things.a_thing');
    \assert($blueprint instanceof Blueprint);
    $blueprint->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'date', 'field' => ['type' => 'date', 'time_enabled' => true]],
    ]]);
    $blueprint->save();
}

it('moves a dated entry to its new file when a rerun corrects its date, keeping one entry with the same id (#1177)', function (): void {
    overwriterDated();

    // An earlier import stored 8 p.m. Central as 20:00 UTC
    $entry = EntryFacade::make();
    \assert($entry instanceof Entry);
    $entry->collection('things');
    $entry->locale('default');
    $entry->id('dated-id');
    $entry->slug('dated');
    $entry->date('2019-03-07-2000');
    $entry->data(['title' => 'Before']);
    $entry->save();
    EntryOverwriter::forget($entry);

    $found = overwriterFind('dated-id');
    $oldPath = $found->path();
    \assert(\is_string($oldPath));

    // The rerun stores the same moment in UTC, which falls on the next day
    $copy = overwriterCopy($found, 'dated');
    $copy->date(Carbon::instance(WordPressTime::fromLocal('2019-03-07 20:00:00')));
    EntryOverwriter::save($copy);

    $saved = overwriterFind('dated-id');
    $newPath = $saved->path();
    $savedDate = $saved->date();
    $sameSlug = EntryFacade::whereCollection('things')
        ->filter(fn (mixed $item): bool => $item instanceof Entry && $item->slug() === 'dated');

    expect(\str_contains($oldPath, '2019-03-07'))->toBeTrue()
        ->and(LocalFile::exists($oldPath))->toBeFalse()
        ->and(\is_string($newPath) && \str_contains($newPath, '2019-03-08'))->toBeTrue()
        ->and(\is_string($newPath) && LocalFile::exists($newPath))->toBeTrue()
        ->and($savedDate instanceof CarbonInterface ? $savedDate->format('Y-m-d H:i') : null)->toBe('2019-03-08 02:00')
        ->and($sameSlug->count())->toBe(1);
});

it('keeps the WordPress day in a dated address for early-morning and evening posts (#1177)', function (string $local, string $uri): void {
    config(['statamic.system.display_timezone' => 'America/Chicago']);
    overwriterDated();

    $entry = EntryFacade::make();
    \assert($entry instanceof Entry);
    $entry->collection('things');
    $entry->locale('default');
    $entry->slug('post');
    $entry->date(Carbon::instance(WordPressTime::fromLocal($local)));
    $entry->data(['title' => 'Post']);

    expect($entry->uri())->toBe($uri);
})->with([
    'three in the morning' => ['2025-01-15 03:00:00', '/2025/01/15/post'],
    'eight in the evening' => ['2025-01-15 20:00:00', '/2025/01/15/post'],
    'eight in the evening, summer time' => ['2025-07-15 20:00:00', '/2025/07/15/post'],
]);
