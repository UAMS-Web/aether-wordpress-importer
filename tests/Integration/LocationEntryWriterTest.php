<?php

declare(strict_types=1);

/**
 * Tests that the location entry writer saves an entry, verifies the file it wrote,
 * and puts the previous file back when a resave fails (#7).
 *
 * @command  php vendor/bin/pest tests/Integration/LocationEntryWriterTest.php
 */

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File as LocalFile;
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
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationEntryWriter;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    config(['statamic.search.indexes' => []]);
    Site::setSites(['default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/']]);

    $collection = CollectionFacade::make('clinical_locations');
    $collection->sites(['default']);
    $collection->save();

    $blueprint = BlueprintFacade::make('location');
    $blueprint->setNamespace('collections.clinical_locations');
    $blueprint->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]);
    $blueprint->save();
});

afterEach(function (): void {
    // Blueprints are not Stache items, so their YAML outlives the process unless deleted
    $blueprint = BlueprintFacade::find('collections.clinical_locations.location');

    if ($blueprint instanceof Blueprint) {
        $blueprint->delete();
    }
});

/**
 * A location entry, not yet saved.
 *
 * @param  string  $slug  The slug
 * @param  string  $phone  The phone number
 * @return Entry The entry
 */
function writerEntry(string $slug, string $phone = '+15015550100'): Entry
{
    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $entry->collection('clinical_locations');
    $entry->blueprint('location');
    $entry->locale('default');
    $entry->id("id-{$slug}");
    $entry->slug($slug);
    $entry->data(['title' => 'Main Clinic', 'phone' => $phone]);

    return $entry;
}

/**
 * An entry's file contents, as text.
 *
 * @param  Entry  $entry  The entry
 * @return string The contents
 */
function writerContents(Entry $entry): string
{
    $contents = $entry->fileContents();

    if (! \is_string($contents)) {
        throw new RuntimeException('The entry has no file contents.');
    }

    return $contents;
}

/**
 * An entry saved through the writer, with its file's path and contents.
 *
 * @param  string  $slug  The slug
 * @return array{entry: Entry, path: string, contents: string} The entry, its path and its contents
 */
function writerSaved(string $slug = 'main-clinic'): array
{
    $entry = writerEntry($slug);
    LocationEntryWriter::save($entry);

    // The writer is handed an entry as the import finds it: one read back from the Stache
    $found = EntryFacade::find("id-{$slug}");

    if (! $found instanceof Entry) {
        throw new RuntimeException('Could not read the entry back.');
    }

    $path = $found->path();
    \assert(\is_string($path));

    return ['entry' => $found, 'path' => $path, 'contents' => LocalFile::get($path)];
}

/**
 * The writer's backups left beside an entry file: every file there but an entry. Windows
 * keeps only three characters of the backup's name prefix, so a pattern on it finds none.
 *
 * @param  string  $path  The entry file
 * @return list<string> The backups
 */
function writerBackups(string $path): array
{
    $directory = \dirname($path);
    $listing = scandir($directory);
    $names = array_filter($listing === false ? [] : $listing, static fn (string $name): bool => ! in_array($name, ['.', '..'], true) && ! str_ends_with($name, '.md'));

    return array_values(array_map(static fn (string $name): string => "{$directory}/{$name}", $names));
}

it('saves a new entry and verifies its file', function (): void {
    $saved = writerSaved();

    expect($saved['contents'])->toContain('+15015550100')
        ->and(writerBackups($saved['path']))->toBe([]);
});

it('reports a new entry whose save is refused', function (): void {
    Event::listen(EntrySaving::class, static fn (): bool => false);

    expect(fn () => LocationEntryWriter::save(writerEntry('main-clinic')))
        ->toThrow(RuntimeException::class, "Could not save location 'main-clinic' in Statamic.");
});

it('reports a new entry whose file the save never wrote', function (): void {
    File::partialMock()->shouldReceive('put')
        ->with(Mockery::pattern('/main-clinic\.md$/'), Mockery::type('string'))
        ->once()
        ->andReturnTrue();

    expect(fn () => LocationEntryWriter::save(writerEntry('main-clinic')))
        ->toThrow(RuntimeException::class, "Could not save location 'main-clinic' in Statamic.");
});

it('resaves an entry in place and leaves no backup', function (): void {
    $saved = writerSaved();
    $saved['entry']->set('phone', '+15015550109');

    LocationEntryWriter::save($saved['entry']);

    expect(LocalFile::get($saved['path']))->toContain('+15015550109')
        ->and(writerBackups($saved['path']))->toBe([]);
});

it('moves a renamed entry to its new file, and leaves no backup', function (): void {
    $saved = writerSaved();
    $saved['entry']->slug('renamed-clinic');

    LocationEntryWriter::save($saved['entry']);

    $path = $saved['entry']->path();
    \assert(\is_string($path));

    expect($path)->not->toBe($saved['path'])
        ->and(LocalFile::exists($saved['path']))->toBeFalse()
        ->and(LocalFile::get($path))->toContain('+15015550100')
        ->and(writerBackups($path))->toBe([]);
});

it('refuses to move an entry onto a file that already exists', function (): void {
    $saved = writerSaved();
    $other = \dirname($saved['path']).'/renamed-clinic.md';
    LocalFile::put($other, 'someone else');
    $saved['entry']->slug('renamed-clinic');

    expect(fn () => LocationEntryWriter::save($saved['entry']))
        ->toThrow(RuntimeException::class, "Could not move location 'renamed-clinic'. '{$other}' already exists.");

    expect(LocalFile::get($saved['path']))->toBe($saved['contents'])
        ->and(LocalFile::get($other))->toBe('someone else')
        ->and(writerBackups($saved['path']))->toBe([]);
});

it('puts the previous file back when a resave is refused', function (string $slug): void {
    $saved = writerSaved();
    $saved['entry']->slug($slug);
    $saved['entry']->set('phone', '+15015550109');
    Event::listen(EntrySaving::class, static fn (): bool => false);

    expect(fn () => LocationEntryWriter::save($saved['entry']))
        ->toThrow(RuntimeException::class, "Could not save location '{$slug}' in Statamic.");

    expect(LocalFile::get($saved['path']))->toBe($saved['contents'])
        ->and(LocalFile::exists(\dirname($saved['path'])."/{$slug}.md"))->toBe($slug === 'main-clinic')
        ->and(writerBackups($saved['path']))->toBe([]);
})->with(['same path' => 'main-clinic', 'new path' => 'renamed-clinic']);

it('puts the previous file back when the saved file does not match the entry', function (string $slug): void {
    $saved = writerSaved();
    $replacement = \dirname($saved['path'])."/{$slug}.md";
    $saved['entry']->slug($slug);
    $saved['entry']->set('phone', '+15015550109');

    File::partialMock()->shouldReceive('put')
        ->with($replacement, Mockery::type('string'))
        ->once()
        ->andReturnUsing(static function (string $path, string $contents): bool {
            LocalFile::put($path, \substr($contents, 0, 30));

            return true;
        });

    expect(fn () => LocationEntryWriter::save($saved['entry']))
        ->toThrow(RuntimeException::class, "Could not save location '{$slug}' in Statamic.");

    expect(LocalFile::get($saved['path']))->toBe($saved['contents'])
        ->and(LocalFile::exists($replacement))->toBe($slug === 'main-clinic')
        ->and(writerBackups($saved['path']))->toBe([]);
})->with(['same path' => 'main-clinic', 'new path' => 'renamed-clinic']);

it('keeps the backup and says where it is when the previous file cannot be put back', function (): void {
    $saved = writerSaved();
    $saved['entry']->set('phone', '+15015550109');
    $path = $saved['path'];

    // A save that damages the previous file before it is refused, so the file needs putting back
    Event::listen(EntrySaving::class, static function () use ($path): bool {
        LocalFile::put($path, 'damaged');

        return false;
    });
    LocalFile::partialMock()->shouldReceive('move')->once()->andReturnFalse();

    expect(fn () => LocationEntryWriter::save($saved['entry']))
        ->toThrow(RuntimeException::class, "Could not restore '{$saved['path']}'. The original file is backed up at '");

    $backups = writerBackups($saved['path']);

    expect($backups)->toHaveCount(1)
        ->and(LocalFile::get($backups[0] ?? ''))->toBe($saved['contents']);

    array_map(unlink(...), $backups);
});

it('reports a previous file it cannot remove after a move, and puts it back', function (): void {
    $saved = writerSaved();
    $saved['entry']->slug('renamed-clinic');
    LocalFile::partialMock()->shouldReceive('delete')->with($saved['path'])->once()->andReturnFalse();

    expect(fn () => LocationEntryWriter::save($saved['entry']))
        ->toThrow(RuntimeException::class, "Could not remove the previous file for location 'renamed-clinic'.");

    expect(LocalFile::get($saved['path']))->toBe($saved['contents'])
        ->and(LocalFile::exists(\dirname($saved['path']).'/renamed-clinic.md'))->toBeFalse()
        ->and(writerBackups($saved['path']))->toBe([]);
});

it('reports a new file it cannot remove after putting the previous one back', function (): void {
    $saved = writerSaved();
    $replacement = \dirname($saved['path']).'/renamed-clinic.md';
    $saved['entry']->slug('renamed-clinic');
    Event::listen(EntrySaving::class, static function () use ($replacement): bool {
        LocalFile::put($replacement, 'partial');

        return false;
    });
    LocalFile::partialMock()->shouldReceive('delete')->with($replacement)->once()->andReturnFalse();

    expect(fn () => LocationEntryWriter::save($saved['entry']))
        ->toThrow(RuntimeException::class, "Restored '{$saved['path']}', but could not remove '{$replacement}'.");

    expect(LocalFile::get($saved['path']))->toBe($saved['contents'])
        ->and(writerBackups($saved['path']))->toBe([]);

    unlink($replacement);
});

it('keeps the previous file mode on the restored file', function (): void {
    $saved = writerSaved();
    chmod($saved['path'], 0755);
    $saved['entry']->set('phone', '+15015550109');
    $path = $saved['path'];
    Event::listen(EntrySaving::class, static function () use ($path): bool {
        LocalFile::put($path, 'damaged');

        return false;
    });

    expect(fn () => LocationEntryWriter::save($saved['entry']))->toThrow(RuntimeException::class);

    clearstatcache();

    expect(LocalFile::get($saved['path']))->toBe($saved['contents'])
        ->and(fileperms($saved['path']) & 0777)->toBe(0755);
})->skipOnWindows();

it('puts back a previous file the failed save removed', function (): void {
    $saved = writerSaved();
    $saved['entry']->set('phone', '+15015550109');
    $path = $saved['path'];
    Event::listen(EntrySaving::class, static function () use ($path): bool {
        unlink($path);

        return false;
    });

    expect(fn () => LocationEntryWriter::save($saved['entry']))
        ->toThrow(RuntimeException::class, "Could not save location 'main-clinic' in Statamic.");

    expect(LocalFile::get($saved['path']))->toBe($saved['contents'])
        ->and(writerBackups($saved['path']))->toBe([]);
});

it('reads the entry from its restored file after a failed resave', function (string $slug): void {
    $saved = writerSaved();
    $saved['entry']->slug($slug);
    $saved['entry']->set('phone', '+15015550109');
    $replacement = \dirname($saved['path'])."/{$slug}.md";
    Event::listen(EntrySaving::class, static function () use ($replacement): bool {
        LocalFile::put($replacement, 'partial');

        return false;
    });

    expect(fn () => LocationEntryWriter::save($saved['entry']))->toThrow(RuntimeException::class);

    $found = EntryFacade::find('id-main-clinic');

    expect($found instanceof Entry ? [$found->slug(), $found->path(), $found->get('phone')] : null)
        ->toBe(['main-clinic', $saved['path'], '+15015550100']);
})->with(['same path' => 'main-clinic', 'new path' => 'renamed-clinic']);

it('says a listener refused the save when the save returns false', function (): void {
    Event::listen(EntrySaving::class, static fn (): bool => false);

    expect(fn () => LocationEntryWriter::save(writerEntry('main-clinic')))
        ->toThrow(RuntimeException::class, "Could not save location 'main-clinic' in Statamic. A listener refused the save.");
});

it('names the path it found no file at when the save wrote none', function (): void {
    File::partialMock()->shouldReceive('put')
        ->with(Mockery::pattern('/main-clinic\.md$/'), Mockery::type('string'))
        ->once()
        ->andReturnTrue();
    $entry = writerEntry('main-clinic');

    try {
        LocationEntryWriter::save($entry);
        $message = '';
    } catch (RuntimeException $runtimeException) {
        $message = $runtimeException->getMessage();
    }

    $path = $entry->path();
    \assert(\is_string($path));

    expect($message)->toBe("Could not save location 'main-clinic' in Statamic. No file was found at '{$path}' after the save.");
});

it('reports where two files first differ, in bytes', function (string $onDisk, string $expected, string $message): void {
    expect(LocationEntryWriter::describeDifference($onDisk, $expected))->toBe($message);
})->with([
    'first byte and last byte differ' => ['abc', 'xbd', 'first difference at byte 0 (file 0x61, entry 0x78), file 3 bytes, entry 3 bytes'],
    'a middle byte differs' => ['abcd', 'abxd', 'first difference at byte 2 (file 0x63, entry 0x78), file 4 bytes, entry 4 bytes'],
    'the file stops short' => ['ab', 'abc', 'first difference at byte 2 (file end of text, entry 0x63), file 2 bytes, entry 3 bytes'],
    'the file runs long' => ['abc', 'ab', 'first difference at byte 2 (file 0x63, entry end of text), file 3 bytes, entry 2 bytes'],
]);

it('names the first differing byte and both lengths when a listener changes the entry after the write', function (string $phone): void {
    $entry = writerEntry('main-clinic');
    $before = writerContents($entry);
    // What the listener leaves the entry holding, so its contents no longer match the file just written
    Event::listen(EntrySaved::class, static function (EntrySaved $event) use ($phone): void {
        if ($event->entry instanceof Entry) {
            $event->entry->set('phone', $phone);
        }
    });

    $changed = writerContents(writerEntry('main-clinic', $phone));
    // The first index at which the two contents hold different bytes, or the end of the shorter
    $offset = \array_key_first(\array_diff_assoc(\str_split($changed), \str_split($before))) ?? \strlen($before);
    $expected = "differs from the entry: first difference at byte {$offset} (file 0x".\bin2hex($before[$offset]).', entry 0x'.\bin2hex($changed[$offset]).'), file '.\strlen($before).' bytes, entry '.\strlen($changed).' bytes.';

    expect(fn () => LocationEntryWriter::save($entry))
        ->toThrow(RuntimeException::class, $expected);
})->with(['same length' => '+15015550109', 'shorter' => '+1501555', 'longer' => '+150155501009']);

it('does not put the entry data into the message', function (): void {
    $entry = writerEntry('main-clinic', '+15015550177');
    Event::listen(EntrySaved::class, static function (EntrySaved $event): void {
        if ($event->entry instanceof Entry) {
            $event->entry->set('phone', '+15015550188');
        }
    });

    try {
        LocationEntryWriter::save($entry);
        $message = '';
    } catch (RuntimeException $runtimeException) {
        $message = $runtimeException->getMessage();
    }

    expect($message)->toContain('differs from the entry')
        ->and($message)->not->toContain('+15015550177')
        ->and($message)->not->toContain('+15015550188');
});

it('accepts a file a listener re-quoted so a non-breaking space reads back as one', function (): void {
    $entry = writerEntry('main-clinic');
    $entry->set('text', 'Parking is available\_adjacent to the building.');
    // What the host's Bard sanitizer does on save: the single-quoted `\_` value becomes double-quoted
    Event::listen(EntrySaved::class, static function (EntrySaved $event): void {
        $path = $event->entry instanceof Entry ? $event->entry->path() : null;
        \assert(\is_string($path));
        $requoted = \str_replace("text: 'Parking is available\\_adjacent to the building.'", 'text: "Parking is available\\_adjacent to the building."', LocalFile::get($path));
        // The rewrite must have happened, or the test would pass on an untouched file
        expect($requoted)->not->toBe(LocalFile::get($path));
        LocalFile::put($path, $requoted);
    });

    LocationEntryWriter::save($entry);

    $path = $entry->path();
    \assert(\is_string($path));
    expect(LocalFile::get($path))->toContain('text: "Parking is available\_adjacent to the building."');
});

it('still refuses a file a listener rewrote to hold a different value', function (): void {
    $entry = writerEntry('main-clinic');
    Event::listen(EntrySaved::class, static function (EntrySaved $event): void {
        $path = $event->entry instanceof Entry ? $event->entry->path() : null;
        \assert(\is_string($path));
        LocalFile::put($path, \str_replace("'+15015550100'", "'+15015550109'", LocalFile::get($path)));
    });

    expect(fn () => LocationEntryWriter::save($entry))
        ->toThrow(RuntimeException::class, "Could not save location 'main-clinic' in Statamic. The file at");
});

it('checks that a saved file holds every value the entry does', function (string $onDisk, string $expected, bool $same): void {
    expect(LocationEntryWriter::holdsEntryData($onDisk, $expected))->toBe($same);
})->with([
    'a double-quoted escape and a single-quoted pair' => ["---\ntext: \"a\\_b\"\n---\n", "---\ntext: 'a\\_b'\n---\n", true],
    'a quote written two ways' => ["---\ntext: \"it's\"\n---\n", "---\ntext: 'it''s'\n---\n", true],
    'a nested value' => ["---\nrows:\n  -\n    text: \"a\\_b\"\n---\n", "---\nrows:\n  -\n    text: 'a\\_b'\n---\n", true],
    'a different value' => ["---\ntext: 'a b'\n---\n", "---\ntext: 'a c'\n---\n", false],
    'a value missing' => ["---\ntitle: x\n---\n", "---\ntitle: x\ntext: y\n---\n", false],
    'a plain space for the escape' => ["---\ntext: 'a b'\n---\n", "---\ntext: 'a\\_b'\n---\n", false],
    'a body that differs' => ["---\ntitle: x\n---\none", "---\ntitle: x\n---\ntwo", false],
    'a file that does not parse' => ["---\ntext: 'a\n  b: [\n---\n", "---\ntext: a\n---\n", false],
    'a number for a string' => ["---\nn: 1\n---\n", "---\nn: '1'\n---\n", false],
    'the same keys in another order' => ["---\na: 1\nb: 2\n---\n", "---\nb: 2\na: 1\n---\n", true],
    'a key the host added' => ["---\ntitle: x\nregions: southeast-arkansas\n---\n", "---\ntitle: x\n---\n", true],
    'a nested key in another order' => ["---\nmap:\n  lat: 1\n  lng: 2\n---\n", "---\nmap:\n  lng: 2\n  lat: 1\n---\n", false],
    'a body the host dropped' => ["---\ntitle: x\n---\n", "---\ntitle: x\n---\nbody", false],
    'front matter that is not a mapping' => ["---\n---\nbody", "---\ntitle: x\n---\nbody", false],
    'front matter that is a number' => ["---\n42\n---\nx", "---\ntitle: x\n---\nx", false],
    'front matter that is a number, with no body' => ["---\n42\n---\n", "---\ntitle: x\n---\n", false],
    'a scalar file with no front matter' => ['42', "---\ntitle: x\n---\n", false],
    'an entry that reads as a scalar' => ["---\ntitle: x\n---\n", '42', false],
]);

it('accepts a file a listener added a derived key to', function (): void {
    $entry = writerEntry('main-clinic');
    // What the host's region step does on save with a sync queue: it adds `regions` to the file
    Event::listen(EntrySaved::class, static function (EntrySaved $event): void {
        $path = $event->entry instanceof Entry ? $event->entry->path() : null;
        \assert(\is_string($path));
        $added = \preg_replace('/\R---\R$/', "\nregions: southeast-arkansas\n---\n", LocalFile::get($path), 1);
        \assert(\is_string($added));
        // The key must have been added, or the test would pass on an untouched file
        expect($added)->toContain('regions: southeast-arkansas');
        LocalFile::put($path, $added);
    });

    LocationEntryWriter::save($entry);

    $path = $entry->path();
    \assert(\is_string($path));
    expect(LocalFile::get($path))->toContain('regions: southeast-arkansas');
});
