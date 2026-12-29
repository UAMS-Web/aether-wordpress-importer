<?php

declare(strict_types=1);

/**
 * Tests the entry half of `BaseEntryCreator`: WP-Members gating, status and
 * visibility, the dates it reads and writes, saving an entry under each
 * overwrite behavior, finding an entry an earlier import saved, and the page
 * data and unmapped-taxonomy report it keeps.
 *
 * A probe subclass exposes the protected steps, and every case saves into a real
 * collection whose blueprint carries the fields that case needs.
 *
 * @command  php vendor/bin/pest tests/Integration/BaseEntryCreatorTest.php
 */

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Statamic\Entries\Entry;
use Statamic\Events\EntryDeleted;
use Statamic\Events\EntrySaved;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\CompilesCleanly;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * What the probe `BaseEntryCreator` adds, so the probe can be built inside a test.
 *
 * A compile warning in the class (such as a `continue` mutated into a switch)
 * fails the first test a process runs, through {@see CompilesCleanly}, whichever
 * test file loaded the class first.
 */
interface BaseEntryTestProbe
{
    /**
     * Call a protected or private method.
     *
     * @param  string  $method  The method
     * @param  mixed  ...$arguments  Its arguments
     * @return mixed What it returns
     */
    public function call(string $method, mixed ...$arguments): mixed;

    /**
     * Call `mapStatusAndVisibility()`, returning the data it fills as well.
     *
     * @param  array<int|string, mixed>  $data  The data so far
     * @param  string  $status  The wp:status value
     * @param  string  $postPassword  The wp:post_password value
     * @param  string  $postDate  The wp:post_date value
     * @param  string  $collectionHandle  The collection
     * @param  OutputInterface  $output  Console output
     * @param  ?string  $postDateGmt  The wp:post_date_gmt value, or null to leave it out
     * @param  string  $wpmemBlock  The `_wpmem_block` value
     * @return array{0: bool, 1: array<int|string, mixed>} What it returns, and the data
     */
    public function mapStatus(array $data, string $status, string $postPassword, string $postDate, string $collectionHandle, OutputInterface $output, ?string $postDateGmt = '', string $wpmemBlock = ''): array;

    /**
     * Call `addUpdatedAtField()`, returning the data it fills.
     *
     * @param  array<int|string, mixed>  $data  The data so far
     * @param  SimpleXMLElement  $item  The item
     * @param  string  $methodName  The caller named in the log
     * @return array<int|string, mixed> The data
     */
    public function updatedAt(array $data, SimpleXMLElement $item, string $methodName): array;

    /**
     * Read a property, static or not.
     *
     * @param  string  $property  The property
     * @return mixed Its value
     */
    public function read(string $property): mixed;
}

/**
 * Build a probe `BaseEntryCreator`.
 *
 * @return BaseEntryCreator&BaseEntryTestProbe The probe
 */
function baseEntryProbe(): BaseEntryCreator&BaseEntryTestProbe
{
    return new class extends BaseEntryCreator implements BaseEntryTestProbe
    {
        /**
         * Create no entries.
         *
         * @param  string  $site  The site
         * @param  string  $collectionHandle  The collection
         * @param  XmlParser  $xmlParser  The parser
         * @param  AssetImporter  $assetImporter  The importer
         * @param  OutputInterface  $output  Console output
         * @param  MetadataMapper  $metadataMapper  The mapper
         * @param  ContentProcessor  $contentProcessor  The converter
         * @param  ?array<int|string, mixed>  $minervaKbSettings  The MinervaKB settings
         * @return array<int|string, mixed> No page data
         */
        public function createEntries(string $site, string $collectionHandle, XmlParser $xmlParser, AssetImporter $assetImporter, OutputInterface $output, MetadataMapper $metadataMapper, ContentProcessor $contentProcessor, ?array $minervaKbSettings = null): array
        {
            return [];
        }

        /**
         * No show-people shortcode.
         *
         * @return bool Always false
         */
        public function hasShowPeople(): bool
        {
            return false;
        }

        /**
         * No categories.
         *
         * @return array<int|string, mixed> Always empty
         */
        public function getPostCategories(): array
        {
            return [];
        }

        /**
         * No tags.
         *
         * @return array<int|string, mixed> Always empty
         */
        public function getPostTags(): array
        {
            return [];
        }

        /**
         * Validate nothing.
         *
         * @param  string  $collectionHandle  The collection
         * @param  string  $site  The site
         * @param  OutputInterface  $output  Console output
         */
        public function validateTaxonomies(string $collectionHandle, string $site, OutputInterface $output): void {}

        /**
         * Call a protected or private method.
         *
         * @param  string  $method  The method
         * @param  mixed  ...$arguments  Its arguments
         * @return mixed What it returns
         */
        public function call(string $method, mixed ...$arguments): mixed
        {
            $reflection = new ReflectionMethod(BaseEntryCreator::class, $method);

            return $reflection->invoke($reflection->isStatic() ? null : $this, ...$arguments);
        }

        /**
         * Call `mapStatusAndVisibility()`, returning the data it fills as well.
         *
         * @param  array<int|string, mixed>  $data  The data so far
         * @param  string  $status  The wp:status value
         * @param  string  $postPassword  The wp:post_password value
         * @param  string  $postDate  The wp:post_date value
         * @param  string  $collectionHandle  The collection
         * @param  OutputInterface  $output  Console output
         * @param  string  $postDateGmt  The wp:post_date_gmt value
         * @param  string  $wpmemBlock  The `_wpmem_block` value
         * @return array{0: bool, 1: array<int|string, mixed>} What it returns, and the data
         */
        public function mapStatus(array $data, string $status, string $postPassword, string $postDate, string $collectionHandle, OutputInterface $output, ?string $postDateGmt = '', string $wpmemBlock = ''): array
        {
            $scheduled = $postDateGmt === null
                ? $this->mapStatusAndVisibility($status, $postPassword, $postDate, $data, $collectionHandle, $output)
                : $this->mapStatusAndVisibility($status, $postPassword, $postDate, $data, $collectionHandle, $output, $postDateGmt, $wpmemBlock);

            return [$scheduled, $data];
        }

        /**
         * Call `addUpdatedAtField()`, returning the data it fills.
         *
         * @param  array<int|string, mixed>  $data  The data so far
         * @param  SimpleXMLElement  $item  The item
         * @param  string  $methodName  The caller named in the log
         * @return array<int|string, mixed> The data
         */
        public function updatedAt(array $data, SimpleXMLElement $item, string $methodName): array
        {
            $this->addUpdatedAtField($data, $item, $methodName);

            return $data;
        }

        /**
         * Read a property, static or not.
         *
         * @param  string  $property  The property
         * @return mixed Its value
         */
        public function read(string $property): mixed
        {
            $reflection = new ReflectionProperty(BaseEntryCreator::class, $property);

            return $reflection->getValue($reflection->isStatic() ? null : $this);
        }
    };
}

beforeEach(function (): void {
    CompilesCleanly::assert(BaseEntryCreator::class);
    config(['statamic.search.indexes' => []]);
    Site::setSites(['default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'], 'other' => ['name' => 'Other', 'locale' => 'en_US', 'url' => '/other/']]);
    BaseEntryCreator::clearTaxonomyCaches();
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearWordPressPageLink();
});

afterEach(function (): void {
    BaseEntryCreator::clearTaxonomyCaches();
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearWordPressPageLink();
    ProcessingContext::clearWordPressPostId();

    foreach (['collections.things.thing'] as $handle) {
        $blueprint = BlueprintFacade::find($handle);

        if ($blueprint instanceof Blueprint) {
            $blueprint->delete();
        }
    }

    Mockery::close();
});

/**
 * Save the `things` collection, with a blueprint carrying some fields.
 *
 * @param  array<mixed>  $fields  The field handles beyond the title
 * @param  bool  $dated  Whether the collection is dated
 */
function baseEntryCollection(array $fields = [], bool $dated = false, string $futureDateBehavior = 'public'): void
{
    $collection = CollectionFacade::make('things');
    $collection->sites(['default', 'other']);
    $collection->dated($dated);
    $collection->futureDateBehavior($futureDateBehavior);
    $collection->save();

    $contents = [['handle' => 'title', 'field' => ['type' => 'text']]];

    foreach ($fields as $field) {
        $field = \is_string($field) ? $field : '';
        $contents[] = ['handle' => $field, 'field' => ['type' => $field === 'date' ? 'date' : 'text']];
    }

    $blueprint = BlueprintFacade::make('thing');
    $blueprint->setNamespace('collections.things');
    $blueprint->setContents(['fields' => $contents]);
    $blueprint->save();
}

/**
 * Parse an item.
 *
 * @param  string  $inner  The item's elements
 * @return SimpleXMLElement The item
 */
function baseEntryItem(string $inner): SimpleXMLElement
{
    $item = \simplexml_load_string('<item xmlns:wp="http://wordpress.org/export/1.2/">'.$inner.'</item>');

    if ($item === false) {
        throw new RuntimeException('Could not parse the item.');
    }

    return $item;
}

/**
 * Save an entry into a collection, `things` unless named.
 *
 * @param  string  $id  The id
 * @param  string  $slug  The slug
 * @param  string  $site  The site
 * @param  string  $collection  The collection
 */
function baseEntryMake(string $id, string $slug, string $site = 'default', string $collection = 'things'): Entry
{
    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $entry->collection($collection);
    $entry->locale($site);
    $entry->slug($slug);
    $entry->id($id);
    $entry->data(['title' => $slug]);
    $entry->save();

    return $entry;
}

/**
 * The entries in `things`, as slug by id, sorted by slug.
 *
 * @return array<string, string> The slugs by id
 */
function baseEntrySlugs(): array
{
    $slugs = [];

    foreach (EntryFacade::all() as $entry) {
        if ($entry instanceof Entry && $entry->collectionHandle() === 'things' && \is_string($entry->id()) && \is_string($entry->slug())) {
            $slugs[$entry->id()] = $entry->slug();
        }
    }

    \asort($slugs);

    return $slugs;
}

/**
 * An entry's data, as an array.
 *
 * @param  Entry  $entry  The entry
 * @return array<int|string, mixed> Its data
 */
function baseEntryData(Entry $entry): array
{
    $data = $entry->data();

    return $data instanceof Collection ? $data->all() : [];
}

/**
 * Collect every warning logged, as message and context.
 *
 * @return ArrayObject<int, array{0: mixed, 1: mixed}> The warnings, filled as they are logged
 */
function baseEntryWarnings(): ArrayObject
{
    /** @var ArrayObject<int, array{0: mixed, 1: mixed}> $warnings */
    $warnings = new ArrayObject;
    Log::shouldReceive('warning')->andReturnUsing(static function (mixed $message, mixed $context = []) use ($warnings): void {
        $warnings->append([$message, $context]);
    });
    Log::shouldReceive('error')->andReturnNull();
    Log::shouldReceive('info')->andReturnNull();
    Log::shouldReceive('debug')->andReturnNull();

    return $warnings;
}

/**
 * The messages and contexts of the warnings collected, as pairs.
 *
 * @param  ArrayObject<int, array{0: mixed, 1: mixed}>  $warnings  The warnings
 * @return list<array{0: mixed, 1: mixed}> The warnings
 */
function baseEntryLogged(ArrayObject $warnings): array
{
    return \array_values($warnings->getArrayCopy());
}

describe('WP-Members', function (): void {
    it('reads the block meta, trimmed, or nothing without it', function (string $inner, string $expected): void {
        expect(baseEntryProbe()->call('readWpMembersBlock', baseEntryItem($inner)))->toBe($expected);
    })->with([
        'a value' => ['<wp:postmeta><wp:meta_key>_other</wp:meta_key><wp:meta_value>9</wp:meta_value></wp:postmeta><wp:postmeta><wp:meta_key>_wpmem_block</wp:meta_key><wp:meta_value> 1 </wp:meta_value></wp:postmeta>', '1'],
        'none' => ['<wp:postmeta><wp:meta_key>_other</wp:meta_key><wp:meta_value>1</wp:meta_value></wp:postmeta>', ''],
    ]);

    it('gates an item blocked or hidden, and no other', function (string $value, bool $gated): void {
        expect(baseEntryProbe()->call('isWpMembersGated', $value))->toBe($gated);
    })->with([
        'blocked' => ['1', true],
        'hidden' => ['2', true],
        'blocked, with space' => [' 2 ', true],
        'open' => ['0', false],
        'blank' => ['', false],
        'another number' => ['3', false],
    ]);

    it('unpublishes a gated published item, naming it, and leaves the rest as they are', function (bool $published, string $block, bool $expected, bool $reported): void {
        $warnings = baseEntryWarnings();
        ProcessingContext::setWordPressPageLink('https://example.test/kb/9/');
        $output = new BufferedOutput;

        $result = baseEntryProbe()->call('publishUnlessWpMembersGated', $published, $block, 'Probe::save', $output);

        expect($result)->toBe($expected)
            ->and($output->fetch())->toBe($reported ? "Imported as unpublished: WP-Members gates https://example.test/kb/9/ (_wpmem_block={$block}).".PHP_EOL : '')
            ->and(baseEntryLogged($warnings))->toBe($reported ? [["Probe::save: WP-Members gates this item (_wpmem_block='{$block}'), importing it as unpublished rather than published (from entry: https://example.test/kb/9/)", ['wpmem_block' => $block, 'entry_url' => 'https://example.test/kb/9/']]] : []);
    })->with([
        'published and gated' => [true, '1', false, true],
        'published and open' => [true, '0', true, false],
        'a draft, gated' => [false, '2', false, false],
    ]);

    it('names a gated item with no page as this item', function (): void {
        baseEntryWarnings();
        $output = new BufferedOutput;

        baseEntryProbe()->call('publishUnlessWpMembersGated', true, '2', 'Probe::save', $output);

        expect($output->fetch())->toBe('Imported as unpublished: WP-Members gates this item (_wpmem_block=2).'.PHP_EOL);
    });
});

describe('status and visibility', function (): void {
    it('maps each status to Published and Editors Only, and holds a published item WP-Members gates as Editors Only', function (string $status, string $block, bool $published, bool $editorsOnly): void {
        baseEntryCollection(['editors_only']);
        baseEntryWarnings();
        $output = new BufferedOutput;

        [$scheduled, $data] = baseEntryProbe()->mapStatus([], $status, '', '', 'things', $output, '', $block);

        expect($data)->toBe(['published' => $published, 'editors_only' => $editorsOnly])
            ->and($scheduled)->toBeFalse();
    })->with([
        'a draft' => ['draft', '1', false, false],
        'pending' => ['pending', '', false, false],
        'private' => ['private', '', true, true],
        'published' => ['publish', '', true, false],
        'published and gated' => ['publish', '1', true, true],
        'unknown' => ['inherit', '', false, false],
    ]);

    it('writes no Editors Only where the blueprint has none, and leaves what would be Editors Only unpublished', function (string $status, string $block, bool $published): void {
        baseEntryCollection();
        baseEntryWarnings();
        ImportWarningManager::clearWarnings();

        [$scheduled, $data] = baseEntryProbe()->mapStatus([], $status, '', '', 'things', new BufferedOutput, '', $block);

        expect($data)->toBe(['published' => $published])
            ->and($scheduled)->toBeFalse();

        ImportWarningManager::clearWarnings();
    })->with([
        'a draft' => ['draft', '', false],
        'pending' => ['pending', '', false],
        'private' => ['private', '', false],
        'published' => ['publish', '', true],
        'published and gated' => ['publish', '2', false],
    ]);

    it('names a gated published item it holds as Editors Only', function (): void {
        baseEntryCollection(['editors_only']);
        $warnings = baseEntryWarnings();
        $output = new BufferedOutput;

        baseEntryProbe()->mapStatus([], 'publish', '', '', 'things', $output, '', '2');

        expect($output->fetch())->toBe('Imported as Editors Only: WP-Members gates this item (_wpmem_block=2).'.PHP_EOL)
            ->and(baseEntryLogged($warnings))->toBe([["BaseEntryCreator::mapStatusAndVisibility: WP-Members gates this item (_wpmem_block='2'), importing it as Editors Only rather than published", ['wpmem_block' => '2']]]);
    });

    it('names a gated published item it leaves unpublished where the blueprint has no Editors Only', function (): void {
        baseEntryCollection();
        $warnings = baseEntryWarnings();
        ImportWarningManager::clearWarnings();
        $output = new BufferedOutput;

        baseEntryProbe()->mapStatus([], 'publish', '', '', 'things', $output, '', '1');

        expect($output->fetch())->toBe('Imported as unpublished: WP-Members gates this item (_wpmem_block=1).'.PHP_EOL)
            ->and(baseEntryLogged($warnings))->toBe([["BaseEntryCreator::mapStatusAndVisibility: WP-Members gates this item (_wpmem_block='1'), importing it as unpublished rather than published", ['wpmem_block' => '1']]])
            ->and(ImportWarningManager::getWarnings('content', 'gated_without_editors_only'))->toBe([
                ['collection' => 'things', 'item' => 'this item', 'wpmem_block' => '1'],
            ])
            ->and(ImportWarningManager::getWarnings('content', 'private_without_editors_only'))->toBe([]);

        ImportWarningManager::clearWarnings();
    });

    it('names a gated item in the summary by its WordPress page, and only where it imports unpublished', function (array $fields, array $expected, string $link = 'https://example.test/gated/'): void {
        baseEntryCollection($fields);
        baseEntryWarnings();
        ImportWarningManager::clearWarnings();
        ProcessingContext::setWordPressPageLink($link);

        baseEntryProbe()->mapStatus([], 'publish', '', '', 'things', new BufferedOutput, '', ' 2 ');

        expect(ImportWarningManager::getWarnings('content', 'gated_without_editors_only'))->toBe($expected);

        ImportWarningManager::clearWarnings();
    })->with([
        'no switch' => [[], [['collection' => 'things', 'item' => 'https://example.test/gated/', 'wpmem_block' => '2']]],
        'the switch' => [['editors_only'], []],
        'an empty page link' => [[], [['collection' => 'things', 'item' => 'this item', 'wpmem_block' => '2']], ''],
    ]);

    it('reports a private item it leaves unpublished, in the log, the summary and the console', function (?string $link, string $item, string $logSuffix, array $context): void {
        baseEntryCollection();
        $warnings = baseEntryWarnings();
        ImportWarningManager::clearWarnings();

        if ($link !== null) {
            ProcessingContext::setWordPressPageLink($link);
        }

        $output = new BufferedOutput;

        baseEntryProbe()->mapStatus([], 'private', '', '', 'things', $output);

        expect(baseEntryLogged($warnings))->toBe([[
            "BaseEntryCreator::mapStatusAndVisibility: WordPress keeps this item private, and the 'things' blueprint has no editors_only, so it imports unpublished".$logSuffix,
            $context,
        ]])
            ->and(ImportWarningManager::getWarnings('content', 'private_without_editors_only'))->toBe([
                ['collection' => 'things', 'item' => $item],
            ])
            ->and($output->fetch())->toBe("Imported as unpublished: WordPress keeps {$item} private, and things has no Editors Only switch.".PHP_EOL);

        ImportWarningManager::clearWarnings();
    })->with([
        'no page link' => [null, 'this item', '', ['collection_handle' => 'things']],
        'a blank page link' => ['', 'this item', '', ['collection_handle' => 'things']],
        'a page link' => ['https://example.test/staff/', 'https://example.test/staff/', ' (from entry: https://example.test/staff/)', ['collection_handle' => 'things', 'entry_url' => 'https://example.test/staff/']],
    ]);

    it('does not report a private item it imports as Editors Only', function (): void {
        baseEntryCollection(['editors_only']);
        $warnings = baseEntryWarnings();
        ImportWarningManager::clearWarnings();
        $output = new BufferedOutput;

        baseEntryProbe()->mapStatus([], 'private', '', '', 'things', $output);

        expect(baseEntryLogged($warnings))->toBe([])
            ->and(ImportWarningManager::getWarnings('content', 'private_without_editors_only'))->toBe([])
            ->and($output->fetch())->toBe('');
    });

    it('warns of a status it does not know', function (): void {
        baseEntryCollection();
        $warnings = baseEntryWarnings();

        baseEntryProbe()->mapStatus([], 'inherit', '', '', 'things', new BufferedOutput);

        expect(baseEntryLogged($warnings))->toBe([["BaseEntryCreator::mapStatusAndVisibility: Unsupported wp:status='inherit', importing it unpublished", ['status' => 'inherit']]]);
    });

    it('holds a future post back through publish_at, by its entry date, or as a draft', function (array $fields, bool $dated, string $future, array $expected, bool $scheduled): void {
        baseEntryCollection($fields, $dated, $future);
        baseEntryWarnings();

        [$isScheduled, $data] = baseEntryProbe()->mapStatus([], 'future', '', '2030-01-02 03:04:05', 'things', new BufferedOutput, '2030-01-02 09:04:05');

        expect($data)->toBe($expected)
            ->and($isScheduled)->toBe($scheduled);
    })->with([
        'by entry date' => [[], true, 'private', ['published' => true, 'date' => '2030-01-02 09:04:05'], true],
        'unpublished, undated' => [[], false, 'private', ['published' => false], false],
        'unpublished, undated, with a date field' => [['date'], false, 'private', ['published' => false, 'date' => '2030-01-02 09:04:05'], false],
        'unpublished, dated but future entries public' => [[], true, 'public', ['published' => false, 'date' => '2030-01-02 09:04:05'], false],
        'unpublished, dated but future entries unlisted' => [[], true, 'unlisted', ['published' => false, 'date' => '2030-01-02 09:04:05'], false],
        'through publish_at' => [['publish_at', 'date'], true, 'private', ['publish_at' => '2030-01-02 09:04', 'published' => false], false],
    ]);

    it('writes an empty date for an item that is not scheduled, only where a schedule would write one (#1251)', function (array $fields, string $status, array $expected): void {
        baseEntryCollection($fields);

        [, $data] = baseEntryProbe()->mapStatus([], $status, '', '2030-01-02 03:04:05', 'things', new BufferedOutput);

        expect($data)->toBe($expected);
    })->with([
        'published, with a date field' => [['date'], 'publish', ['published' => true, 'date' => null]],
        'a draft, with a date field' => [['date'], 'draft', ['published' => false, 'date' => null]],
        'no date field' => [[], 'publish', ['published' => true]],
        'scheduled through publish_at' => [['publish_at', 'date'], 'publish', ['publish_at' => null, 'published' => true]],
    ]);

    it('keeps a future post unpublished when its date cannot be read, even where future entries are private', function (string $postDate): void {
        baseEntryCollection([], true, 'private');
        baseEntryWarnings();

        [$isScheduled, $data] = baseEntryProbe()->mapStatus([], 'future', '', $postDate, 'things', new BufferedOutput);

        expect($data['published'] ?? null)->toBeFalse()
            ->and($isScheduled)->toBeFalse();
    })->with([
        'no date' => [''],
        'an all-zero date' => ['0000-00-00 00:00:00'],
        'not a date' => ['soon'],
    ]);

    it('reports a future post it could only import as a draft, in the log, the summary and the console', function (): void {
        baseEntryCollection();
        $warnings = baseEntryWarnings();
        ImportWarningManager::clearWarnings();
        $output = new BufferedOutput;

        baseEntryProbe()->mapStatus([], 'future', '', '2030-01-02 03:04:05', 'things', $output);

        expect(baseEntryLogged($warnings))->toBe([[
            "BaseEntryCreator::mapStatusAndVisibility: Scheduled for '2030-01-02 03:04:05', but the 'things' blueprint has no publish_at and the collection does not hide future-dated entries, so it imports as a draft",
            ['collection_handle' => 'things', 'post_date' => '2030-01-02 03:04:05'],
        ]])
            ->and(ImportWarningManager::getWarnings('content', 'unscheduled_future_post'))->toBe([
                ['collection' => 'things', 'item' => 'this item', 'post_date' => '2030-01-02 03:04:05'],
            ])
            ->and($output->fetch())->toBe('Imported as draft: this item was scheduled for 2030-01-02 03:04:05, and things cannot schedule it; publish it then.'.PHP_EOL);

        ImportWarningManager::clearWarnings();
    });

    it('names the item by its WordPress page in each report', function (): void {
        baseEntryCollection();
        $warnings = baseEntryWarnings();
        ProcessingContext::setWordPressPageLink('https://example.test/later/');
        $output = new BufferedOutput;

        baseEntryProbe()->mapStatus([], 'future', '', '2030-01-02 03:04:05', 'things', $output);

        expect(baseEntryLogged($warnings))->toBe([[
            "BaseEntryCreator::mapStatusAndVisibility: Scheduled for '2030-01-02 03:04:05', but the 'things' blueprint has no publish_at and the collection does not hide future-dated entries, so it imports as a draft (from entry: https://example.test/later/)",
            ['collection_handle' => 'things', 'post_date' => '2030-01-02 03:04:05', 'entry_url' => 'https://example.test/later/'],
        ]])
            ->and(ImportWarningManager::getWarnings('content', 'unscheduled_future_post'))->toBe([
                ['collection' => 'things', 'item' => 'https://example.test/later/', 'post_date' => '2030-01-02 03:04:05'],
            ])
            ->and($output->fetch())->toBe('Imported as draft: https://example.test/later/ was scheduled for 2030-01-02 03:04:05, and things cannot schedule it; publish it then.'.PHP_EOL);
    });

    it('names the item generically when its WordPress page link is blank', function (): void {
        baseEntryCollection();
        baseEntryWarnings();
        ImportWarningManager::clearWarnings();
        ProcessingContext::setWordPressPageLink('');
        $output = new BufferedOutput;

        baseEntryProbe()->mapStatus([], 'future', '', '2030-01-02 03:04:05', 'things', $output);

        expect(ImportWarningManager::getWarnings('content', 'unscheduled_future_post'))->toBe([
            ['collection' => 'things', 'item' => 'this item', 'post_date' => '2030-01-02 03:04:05'],
        ])
            ->and($output->fetch())->toBe('Imported as draft: this item was scheduled for 2030-01-02 03:04:05, and things cannot schedule it; publish it then.'.PHP_EOL);

        ImportWarningManager::clearWarnings();
    });

    it('names an unreadable time in the console report', function (): void {
        baseEntryCollection();
        baseEntryWarnings();
        ImportWarningManager::clearWarnings();
        $output = new BufferedOutput;

        baseEntryProbe()->mapStatus([], 'future', '', '', 'things', $output);

        expect($output->fetch())->toBe('Imported as draft: this item was scheduled for an unreadable time, and things cannot schedule it; publish it then.'.PHP_EOL);

        ImportWarningManager::clearWarnings();
    });

    it('does not report a future post it holds back', function (bool $dated, array $fields): void {
        baseEntryCollection($fields, $dated, 'private');
        $warnings = baseEntryWarnings();
        ImportWarningManager::clearWarnings();
        $output = new BufferedOutput;

        baseEntryProbe()->mapStatus([], 'future', '', '2030-01-02 03:04:05', 'things', $output, '2030-01-02 09:04:05');

        expect(baseEntryLogged($warnings))->toBe([])
            ->and(ImportWarningManager::getWarnings('content', 'unscheduled_future_post'))->toBe([])
            ->and($output->fetch())->toBe('');
    })->with([
        'by entry date' => [true, []],
        'through publish_at' => [false, ['publish_at']],
    ]);

    it('imports no future item that is public before its time', function (array $fields, bool $dated, string $expectedStatus): void {
        baseEntryCollection($fields, $dated, 'private');
        baseEntryWarnings();
        ImportWarningManager::clearWarnings();
        $probe = baseEntryProbe();

        [$isScheduled, $data] = $probe->mapStatus(['title' => 'Later'], 'future', '', '2999-01-02 03:04:05', 'things', new BufferedOutput, '2999-01-02 09:04:05');
        $entry = $probe->call('saveEntry', 'things', 'default', 'later', $data, new BufferedOutput, $probe->call('createEntryDate', '2999-01-02 03:04:05', $isScheduled));

        expect($entry)->toBeInstanceOf(Entry::class);

        if (! $entry instanceof Entry) {
            return;
        }

        expect($entry->status())->toBe($expectedStatus)
            ->and($entry->status())->not->toBe('published');

        ImportWarningManager::clearWarnings();
    })->with([
        'a blueprint with publish_at' => [['publish_at'], false, 'draft'],
        'a dated blueprint without it' => [[], true, 'scheduled'],
        'an undated blueprint without it' => [[], false, 'draft'],
    ]);

    it('writes publish_at empty when no date can be read', function (): void {
        baseEntryCollection(['publish_at']);
        baseEntryWarnings();

        [, $data] = baseEntryProbe()->mapStatus([], 'future', '', '', 'things', new BufferedOutput);

        expect($data)->toBe(['publish_at' => null, 'published' => false]);
    });

    it('sets an empty date for a future post with no post date', function (): void {
        baseEntryCollection(['date']);
        baseEntryWarnings();

        [, $data] = baseEntryProbe()->mapStatus([], 'future', '', '', 'things', new BufferedOutput);

        expect($data)->toBe(['published' => false, 'date' => null]);
    });

    it('protects an item with a password, hashing it where the blueprint stores one', function (array $fields, string $password, array $keys): void {
        baseEntryCollection($fields);

        [, $data] = baseEntryProbe()->mapStatus([], 'draft', $password, '', 'things', new BufferedOutput);

        expect(\array_keys($data))->toBe($keys)
            ->and($data['password_protected'] ?? null)->toBe(\in_array('password_protected', $keys, true) ? $password !== '' : null);

        if (isset($data['visibility_password'])) {
            expect(\is_string($data['visibility_password']) && Hash::check($password, $data['visibility_password']))->toBeTrue()
                ->and($data['is_password_hashed'] ?? null)->toBeTrue();
        }
    })->with([
        'a password, stored' => [['password_protected', 'visibility_password'], 'secret', ['published', 'password_protected', 'visibility_password', 'is_password_hashed']],
        'a password, not stored' => [['password_protected'], 'secret', ['published', 'password_protected']],
        'no password' => [['password_protected', 'visibility_password'], '', ['published', 'password_protected']],
        'no field' => [['visibility_password'], 'secret', ['published']],
    ]);

    it('warns and maps nothing for a collection with no blueprint', function (): void {
        $warnings = baseEntryWarnings();

        [$scheduled, $data] = baseEntryProbe()->mapStatus(['kept' => 1], 'future', 'secret', '2030-01-02', 'missing', new BufferedOutput);

        expect($data)->toBe(['kept' => 1])
            ->and($scheduled)->toBeFalse()
            ->and(baseEntryLogged($warnings))->toBe([["BaseEntryCreator::mapStatusAndVisibility: No blueprint found for collection 'missing'", ['collection_handle' => 'missing']]]);
    });
});

describe('the scheduled publish time', function (): void {
    it('reads the GMT date, in UTC, without a warning', function (string $gmt, string $expected): void {
        $warnings = baseEntryWarnings();

        expect(baseEntryProbe()->call('resolveScheduledPublishAt', $gmt, '2030-05-05 05:05:05'))->toBe($expected)
            ->and(baseEntryLogged($warnings))->toBe([]);
    })->with([
        'a plain date' => ['2030-01-02 09:04:59', '2030-01-02 09:04'],
        'a date with an offset' => ['2030-01-02T09:04:00+02:00', '2030-01-02 07:04'],
        'year 1000' => ['1000-01-01 00:00:00', '1000-01-01 00:00'],
    ]);

    it('falls back to the local date read as Central time, and warns (#1177)', function (string $gmt): void {
        $warnings = baseEntryWarnings();

        expect(baseEntryProbe()->call('resolveScheduledPublishAt', $gmt, '2030-05-05 05:05:05'))->toBe('2030-05-05 10:05')
            ->and(baseEntryLogged($warnings))->toBe([['BaseEntryCreator::resolveScheduledPublishAt: No usable wp:post_date_gmt, so publish_at reads wp:post_date as Central time', ['post_date_gmt' => $gmt, 'post_date' => '2030-05-05 05:05:05', 'publish_at' => '2030-05-05 10:05']]]);
    })->with([
        'all zero' => ['0000-00-00 00:00:00'],
        'year 999' => ['0999-12-31 23:59:59'],
        'blank' => [''],
        'space' => ['  '],
        'unreadable' => ['not a date'],
    ]);

    it('gives no time, warning so, when neither date can be read', function (): void {
        $warnings = baseEntryWarnings();

        expect(baseEntryProbe()->call('resolveScheduledPublishAt', '', 'not a date'))->toBeNull()
            ->and(baseEntryLogged($warnings))->toBe([['BaseEntryCreator::resolveScheduledPublishAt: No readable post date, so publish_at is empty and the entry stays a draft', ['post_date_gmt' => '', 'post_date' => 'not a date', 'publish_at' => null]]]);
    });
});

describe('dates', function (): void {
    it('reads the GMT, post and modified dates, the post date falling back to pubDate', function (string $inner, array $expected): void {
        $creator = baseEntryProbe();
        $item = baseEntryItem($inner);

        expect([$creator->call('extractPostDateGmtString', $item), $creator->call('extractPostDateString', $item), $creator->call('extractPostModifiedDateString', $item)])->toBe($expected);
    })->with([
        'all three' => ['<wp:post_date>2025-01-01 00:00:00</wp:post_date><wp:post_date_gmt>2025-01-01 06:00:00</wp:post_date_gmt><wp:post_modified>2025-02-01 00:00:00</wp:post_modified><pubDate>Mon, 01 Jan 2024 00:00:00 +0000</pubDate>', ['2025-01-01 06:00:00', '2025-01-01 00:00:00', '2025-02-01 00:00:00']],
        'pubDate alone' => ['<pubDate>Mon, 01 Jan 2024 00:00:00 +0000</pubDate>', ['', 'Mon, 01 Jan 2024 00:00:00 +0000', '']],
        'none' => ['', ['', '', '']],
    ]);

    it('adds the modified time as updated_at, or an empty one, warning of one it cannot read', function (string $modified, array $expected, bool $warned): void {
        $warnings = baseEntryWarnings();

        $data = baseEntryProbe()->updatedAt(['kept' => 1], baseEntryItem($modified === '' ? '' : "<wp:post_modified>{$modified}</wp:post_modified>"), 'Probe::create');

        expect($data)->toBe($expected)
            ->and(\array_map(static fn (array $warning): mixed => $warning[0], baseEntryLogged($warnings)))->toBe($warned ? ['Probe::create: Failed to parse post modified date string for updated_at field'] : []);
    })->with([
        'a date' => ['2025-02-01 00:00:00', ['kept' => 1, 'updated_at' => 1738389600], false],
        'none' => ['', ['kept' => 1, 'updated_at' => null], false],
        'unreadable' => ['not a date', ['kept' => 1, 'updated_at' => null], true],
    ]);

    it('logs the date and the error with an unreadable modified time', function (): void {
        $warnings = baseEntryWarnings();

        baseEntryProbe()->updatedAt([], baseEntryItem('<wp:post_modified>not a date</wp:post_modified>'), 'Probe::create');
        $context = baseEntryLogged($warnings)[0][1] ?? null;

        expect(\is_array($context) ? \array_keys($context) : null)->toBe(['post_modified_date', 'error'])
            ->and(\is_array($context) ? $context['post_modified_date'] : null)->toBe('not a date')
            ->and(\is_array($context) && \is_string($context['error']) ? $context['error'] : '')->toContain('not a date');
    });

    it('dates a scheduled post, and no other', function (string $date, bool $scheduled, ?string $expected): void {
        $result = baseEntryProbe()->call('createEntryDate', $date, $scheduled);

        expect($result instanceof DateTime ? $result->format('Y-m-d H:i:s') : null)->toBe($expected);
    })->with([
        'scheduled' => ['2030-01-02 03:04:05', true, '2030-01-02 09:04:05'],
        'not scheduled' => ['2030-01-02 03:04:05', false, null],
        'scheduled with no date' => ['', true, null],
    ]);

    it('generates the slug and id the slug generator does', function (): void {
        $result = baseEntryProbe()->call('generateSlugAndId', '', '42', 'A Title');

        expect(\is_array($result) ? $result[0] : null)->toBe('a-title')
            ->and(\is_array($result) && \is_string($result[1]) ? $result[1] : '')->toMatch('/^a-title-42-[A-Za-z0-9]{16}$/');
    });
});

describe('saving an entry', function (): void {
    it('saves under the id in the data, or the slug when there is none', function (array $data, string $expected): void {
        baseEntryCollection();
        $output = new BufferedOutput;

        $entry = baseEntryProbe()->call('saveEntry', 'things', 'default', 'thing', ['title' => 'T', ...$data], $output);

        expect($entry instanceof Entry ? $entry->id() : null)->toBe($expected)
            ->and(baseEntrySlugs())->toBe([$expected => 'thing'])
            ->and($entry instanceof Entry ? baseEntryData($entry) : null)->toBe(['title' => 'T'])
            ->and($output->fetch())->toBe("  - Created entry 'thing' in Statamic for the 'default' site in the 'things' collection.".PHP_EOL);
    })->with([
        'an id' => [['id' => 'thing-7-AAAAAAAAAAAAAAAA'], 'thing-7-AAAAAAAAAAAAAAAA'],
        'a blank id' => [['id' => ''], 'thing'],
        'an id that is not a string' => [['id' => 7], 'thing'],
        'no id' => [[], 'thing'],
    ]);

    it('saves it in its site', function (): void {
        baseEntryCollection();

        $entry = baseEntryProbe()->call('saveEntry', 'things', 'other', 'thing', ['title' => 'T'], new BufferedOutput);

        expect($entry instanceof Entry ? $entry->locale() : null)->toBe('other');
    });

    it('publishes by the published flag, or not at all, unless told', function (array $data, ?bool $published, bool $expected): void {
        baseEntryCollection();

        $entry = baseEntryProbe()->call('saveEntry', 'things', 'default', 'thing', ['title' => 'T', ...$data], new BufferedOutput, null, $published);

        expect($entry instanceof Entry ? $entry->published() : null)->toBe($expected);
    })->with([
        'a published flag' => [['published' => true], null, true],
        'a draft flag' => [['published' => false], null, false],
        'a truthy flag that is not true' => [['published' => 1], null, false],
        'a retired status alone' => [['status_and_visibility' => 'published'], null, false],
        'nothing' => [[], null, false],
        'told to publish' => [['published' => false], true, true],
        'told not to' => [['published' => true], false, false],
    ]);

    it('stores a false published flag, and drops a true one', function (bool $flag, array $expected): void {
        baseEntryCollection();

        $entry = baseEntryProbe()->call('saveEntry', 'things', 'default', 'thing', ['title' => 'T', 'published' => $flag], new BufferedOutput);

        expect($entry instanceof Entry ? baseEntryData($entry) : null)->toBe($expected);
    })->with([
        'false' => [false, ['title' => 'T', 'published' => false]],
        'true' => [true, ['title' => 'T']],
    ]);

    it('skips an entry that exists, returning it', function (): void {
        baseEntryCollection();
        $existing = baseEntryMake('thing-7-AAAAAAAAAAAAAAAA', 'thing');
        $creator = baseEntryProbe();
        $creator->setEntryOverwriteBehavior('Skip matching files');

        $output = new BufferedOutput;

        $result = $creator->call('saveEntry', 'things', 'default', 'thing', ['title' => 'New', 'id' => 'thing-7-AAAAAAAAAAAAAAAA'], $output);

        expect($result)->toBe($existing)
            ->and(baseEntryData($existing))->toBe(['title' => 'thing'])
            ->and($output->fetch())->toBe("Skipped entry 'thing' as it already exists.".PHP_EOL);
    });

    it('overwrites an entry that exists, keeping its id', function (): void {
        baseEntryCollection();
        baseEntryMake('thing-7-AAAAAAAAAAAAAAAA', 'thing');
        $output = new BufferedOutput;

        $result = baseEntryProbe()->call('saveEntry', 'things', 'default', 'thing', ['title' => 'New', 'id' => 'thing-7-BBBBBBBBBBBBBBBB'], $output);

        expect($result instanceof Entry ? $result->id() : null)->toBe('thing-7-AAAAAAAAAAAAAAAA')
            ->and(baseEntrySlugs())->toBe(['thing-7-AAAAAAAAAAAAAAAA' => 'thing'])
            ->and($result instanceof Entry ? baseEntryData($result) : null)->toBe(['title' => 'New'])
            ->and($output->fetch())->toContain("Created entry 'thing'");
    });

    it('saves an additional entry under a slug of its own, leaving the entry on the slug next to it alone', function (): void {
        baseEntryCollection();
        baseEntryMake('thing-7-AAAAAAAAAAAAAAAA', 'thing');
        baseEntryMake('other-1', 'thing1');
        $creator = baseEntryProbe();
        $creator->setEntryOverwriteBehavior('Create an additional file');

        $output = new BufferedOutput;

        $result = $creator->call('saveEntry', 'things', 'default', 'thing', ['title' => 'New', 'id' => 'thing-7-BBBBBBBBBBBBBBBB'], $output);

        expect($result instanceof Entry ? [$result->id(), $result->slug()] : null)->toBe(['thing-7-BBBBBBBBBBBBBBBB', 'thing_copy-1'])
            ->and($result instanceof Entry ? baseEntryData($result) : null)->toBe(['title' => 'New'])
            ->and(baseEntrySlugs())->toBe(['thing-7-AAAAAAAAAAAAAAAA' => 'thing', 'other-1' => 'thing1', 'thing-7-BBBBBBBBBBBBBBBB' => 'thing_copy-1'])
            ->and($output->fetch())->toBe("  - Created entry 'thing_copy-1' in Statamic for the 'default' site in the 'things' collection.".PHP_EOL);
    });

    it('gives each additional entry a slug of its own, counting the slug Statamic stores', function (string $slug, string $stored): void {
        baseEntryCollection();
        baseEntryMake("$stored-7-AAAAAAAAAAAAAAAA", $slug);
        $creator = baseEntryProbe();
        $creator->setEntryOverwriteBehavior('Create an additional file');

        foreach (['BBBBBBBBBBBBBBBB', 'CCCCCCCCCCCCCCCC'] as $random) {
            $creator->call('saveEntry', 'things', 'default', $slug, ['title' => 'New', 'id' => "$stored-7-$random"], new BufferedOutput);
        }

        expect(baseEntrySlugs())->toBe([
            "$stored-7-AAAAAAAAAAAAAAAA" => $stored,
            "$stored-7-BBBBBBBBBBBBBBBB" => "{$stored}_copy-1",
            "$stored-7-CCCCCCCCCCCCCCCC" => "{$stored}_copy-2",
        ]);
    })->with([
        'a plain slug' => ['thing', 'thing'],
        'a slug that loses a dot' => ['thing.4', 'thing4'],
        'a slug Statamic spells in the site language' => ['thüng', 'thung'],
    ]);

    it('counts the slug a site in another language stores', function (): void {
        Site::setSites(['default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'], 'other' => ['name' => 'Other', 'locale' => 'de_DE', 'url' => '/de/']]);
        baseEntryCollection();
        baseEntryMake('thueng-7-AAAAAAAAAAAAAAAA', 'thüng', 'other');
        $creator = baseEntryProbe();
        $creator->setEntryOverwriteBehavior('Create an additional file');

        foreach (['BBBBBBBBBBBBBBBB', 'CCCCCCCCCCCCCCCC'] as $random) {
            $creator->call('saveEntry', 'things', 'other', 'thüng', ['title' => 'New', 'id' => "thueng-7-$random"], new BufferedOutput);
        }

        expect(baseEntrySlugs())->toBe([
            'thueng-7-AAAAAAAAAAAAAAAA' => 'thueng',
            'thueng-7-BBBBBBBBBBBBBBBB' => 'thueng_copy-1',
            'thueng-7-CCCCCCCCCCCCCCCC' => 'thueng_copy-2',
        ]);
    });

    it('slugs without a language for a site that is not configured', function (): void {
        Site::setSites(['default' => ['name' => 'Default', 'locale' => 'de_DE', 'url' => '/']]);

        expect(baseEntryProbe()->call('storedEntrySlug', 'thüng', 'default'))->toBe('thueng')
            ->and(baseEntryProbe()->call('storedEntrySlug', 'thüng', 'nowhere'))->toBe('thüng');
    });

    it('writes the slug of an additional entry into data that carries one', function (): void {
        baseEntryCollection();
        baseEntryMake('thing-7-AAAAAAAAAAAAAAAA', 'thing');
        $creator = baseEntryProbe();
        $creator->setEntryOverwriteBehavior('Create an additional file');

        $result = $creator->call('saveEntry', 'things', 'default', 'thing', ['title' => 'New', 'slug' => 'thing', 'id' => 'thing-7-BBBBBBBBBBBBBBBB'], new BufferedOutput);

        expect($result instanceof Entry ? baseEntryData($result) : null)->toBe(['title' => 'New', 'slug' => 'thing_copy-1']);
    });

    it('takes the entry on the slug itself over an additional copy of it, whichever comes first', function (string $behavior, array $expected): void {
        baseEntryCollection();
        baseEntryMake('thing-7-BBBBBBBBBBBBBBBB', 'thing_copy-1');
        baseEntryMake('thing-7-AAAAAAAAAAAAAAAA', 'thing');
        $creator = baseEntryProbe();
        $creator->setEntryOverwriteBehavior($behavior);

        $result = $creator->call('saveEntry', 'things', 'default', 'thing', ['title' => 'New', 'id' => 'thing-7-CCCCCCCCCCCCCCCC'], new BufferedOutput);

        expect($result instanceof Entry ? $result->id() : null)->toBe('thing-7-AAAAAAAAAAAAAAAA')
            ->and(baseEntrySlugs())->toBe($expected);
    })->with([
        'overwrite' => ['Overwrite matching files', ['thing-7-AAAAAAAAAAAAAAAA' => 'thing', 'thing-7-BBBBBBBBBBBBBBBB' => 'thing_copy-1']],
        'skip' => ['Skip matching files', ['thing-7-AAAAAAAAAAAAAAAA' => 'thing', 'thing-7-BBBBBBBBBBBBBBBB' => 'thing_copy-1']],
    ]);

    it('counts only the copies in the same collection and site', function (): void {
        baseEntryCollection();
        $others = CollectionFacade::make('others');
        $others->sites(['default']);
        $others->save();
        baseEntryMake('thing-7-AAAAAAAAAAAAAAAA', 'thing');
        baseEntryMake('other-site', 'thing_copy-1', 'other');
        baseEntryMake('other-collection', 'thing_copy-1', collection: 'others');
        $creator = baseEntryProbe();
        $creator->setEntryOverwriteBehavior('Create an additional file');

        $result = $creator->call('saveEntry', 'things', 'default', 'thing', ['title' => 'New', 'id' => 'thing-7-BBBBBBBBBBBBBBBB'], new BufferedOutput);

        expect($result instanceof Entry ? $result->slug() : null)->toBe('thing_copy-1');
    });

    it('gives an additional entry an id of its own when the entry it copies holds the id', function (array $data, string $id): void {
        baseEntryCollection();
        baseEntryMake($id, 'thing');
        $creator = baseEntryProbe();
        $creator->setEntryOverwriteBehavior('Create an additional file');

        $result = $creator->call('saveEntry', 'things', 'default', 'thing', $data, new BufferedOutput);
        $copyId = $result instanceof Entry ? $result->id() : null;

        expect($copyId)->toBeString()->not->toBe($id)->toMatch('/^thing_copy-1-[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/')
            ->and($result instanceof Entry ? \array_key_exists('id', baseEntryData($result)) : null)->toBeFalse()
            ->and(baseEntrySlugs())->toHaveCount(2)->toHaveKey($id, 'thing');
    })->with([
        'the slug as its id' => [['title' => 'New'], 'thing'],
        'the same generated id' => [['title' => 'New', 'id' => 'thing-7-AAAAAAAAAAAAAAAA'], 'thing-7-AAAAAAAAAAAAAAAA'],
    ]);

    it('dates an entry in a dated collection from its date, its post date, or now', function (?string $date, ?string $postDate, ?string $expected, bool $warned): void {
        baseEntryCollection(['date'], dated: true);
        $warnings = baseEntryWarnings();
        $output = new BufferedOutput;
        $before = new DateTime;

        $entry = baseEntryProbe()->call('saveEntry', 'things', 'default', 'thing', ['title' => 'T'], $output, $date === null ? null : new DateTime($date), true, $postDate);
        $saved = $entry instanceof Entry ? $entry->date() : null;

        expect($saved instanceof CarbonInterface)->toBeTrue()
            ->and(\array_map(static fn (array $warning): mixed => $warning[0], baseEntryLogged($warnings)))->toBe($warned ? ['BaseEntryCreator::saveEntry: Failed to parse post date string'] : []);

        if ($expected !== null) {
            expect($saved instanceof CarbonInterface ? $saved->format('Y-m-d H:i') : null)->toBe($expected)
                ->and($output->fetch())->toContain("Created entry 'thing' (date: {$expected}");
        } else {
            expect($saved instanceof CarbonInterface ? $saved->getTimestamp() : 0)->toBeGreaterThanOrEqual($before->getTimestamp() - 60);
        }
    })->with([
        'a date' => ['2024-03-04 05:06:07', '2020-01-01 00:00:00', '2024-03-04 05:06', false],
        'a post date' => [null, '2020-01-01 10:11:00', '2020-01-01 16:11', false],
        'neither' => [null, null, null, false],
        'a blank post date' => [null, '', null, false],
        'an unreadable post date' => [null, 'not a date', null, true],
    ]);

    it('logs the date it cannot read, and its error', function (): void {
        baseEntryCollection(['date'], dated: true);
        $warnings = baseEntryWarnings();

        baseEntryProbe()->call('saveEntry', 'things', 'default', 'thing', ['title' => 'T'], new BufferedOutput, null, true, 'not a date');
        $context = baseEntryLogged($warnings)[0][1] ?? null;

        expect(\is_array($context) ? \array_keys($context) : null)->toBe(['collection_handle', 'post_date_str', 'error'])
            ->and(\is_array($context) ? [$context['collection_handle'], $context['post_date_str']] : null)->toBe(['things', 'not a date']);
    });

    it('dates nothing in an undated collection, warning when given a date', function (?string $date, bool $warned): void {
        baseEntryCollection();
        $warnings = baseEntryWarnings();
        $output = new BufferedOutput;

        $entry = baseEntryProbe()->call('saveEntry', 'things', 'default', 'thing', ['title' => 'T'], $output, $date === null ? null : new DateTime($date), true, '2020-01-01');

        expect($entry instanceof Entry ? $entry->date() : 'no entry')->toBeNull()
            ->and(baseEntryLogged($warnings))->toBe($warned ? [['BaseEntryCreator::saveEntry: Skipping date setting - collection not dated', ['collection_handle' => 'things', 'collection_dated' => false]]] : [])
            ->and($output->fetch())->toBe($warned
                ? "  - Created entry 'thing' (date: 2024-03-04 05:06:07) in Statamic for the 'default' site in the 'things' collection.".PHP_EOL
                : "  - Created entry 'thing' in Statamic for the 'default' site in the 'things' collection.".PHP_EOL);
    })->with([
        'a date' => ['2024-03-04 05:06:07', true],
        'none' => [null, false],
    ]);
});

describe('finding an entry an earlier import saved', function (): void {
    it('finds one by its id, in its collection and site', function (string $site, ?string $expected): void {
        baseEntryCollection();
        baseEntryMake('exact', 'exact');

        $found = baseEntryProbe()->call('findExistingEntry', 'things', $site, 'exact', 'exact');

        expect($found instanceof Entry ? $found->id() : null)->toBe($expected);
    })->with([
        'its site' => ['default', 'exact'],
        'another site' => ['other', null],
    ]);

    it('finds one with the same post id and base slug and another random part', function (string $existingId, string $existingSlug, string $id, ?string $expected): void {
        baseEntryCollection();
        baseEntryMake($existingId, $existingSlug);
        baseEntryMake('decoy-9-CCCCCCCCCCCCCCCC', 'my-page-9');

        $found = baseEntryProbe()->call('findExistingEntry', 'things', 'default', $id, 'my-page');

        expect($found instanceof Entry ? $found->id() : null)->toBe($expected);
    })->with([
        'the same base' => ['my-page-7-AAAAAAAAAAAAAAAA', 'my-page', 'my-page-7-BBBBBBBBBBBBBBBB', 'my-page-7-AAAAAAAAAAAAAAAA'],
        'a numbered slug' => ['my-page2-7-AAAAAAAAAAAAAAAA', 'my-page.2', 'my-page-7-BBBBBBBBBBBBBBBB', 'my-page2-7-AAAAAAAAAAAAAAAA'],
        'another post id' => ['my-page-8-AAAAAAAAAAAAAAAA', 'my-page', 'my-page-7-BBBBBBBBBBBBBBBB', null],
        'a short random part' => ['my-page-7-AAAAAAAAAAAAAAA', 'my-page', 'my-page-7-BBBBBBBBBBBBBBBB', null],
        'another base' => ['my-pages-7-AAAAAAAAAAAAAAAA', 'my-pagesx', 'my-page-7-BBBBBBBBBBBBBBBB', null],
        'an id of two parts' => ['my-page-7-AAAAAAAAAAAAAAAA', 'my-page', 'page-7', null],
        'an existing id of two parts' => ['page-AAAAAAAAAAAAAAAA', 'my-page', 'my-page-7-BBBBBBBBBBBBBBBB', null],
    ]);
});

describe('what it keeps', function (): void {
    it('reports each unmapped taxonomy once per site', function (): void {
        $creator = baseEntryProbe();
        $output = new BufferedOutput;

        $creator->call('reportUnmappedTaxonomies', ['genre' => 3, 'mood' => 1], 'default', $output);
        $creator->call('reportUnmappedTaxonomies', ['genre' => 3], 'default', $output);
        $creator->call('reportUnmappedTaxonomies', ['genre' => 2], 'other', $output);

        expect($output->fetch())->toBe(
            "  - Skipping 'genre': recorded as having no Statamic destination. 3 term(s) not imported.".PHP_EOL
            ."  - Skipping 'mood': recorded as having no Statamic destination. 1 term(s) not imported.".PHP_EOL
            ."  - Skipping 'genre': recorded as having no Statamic destination. 2 term(s) not imported.".PHP_EOL
        )
            ->and(ImportWarningManager::getWarnings('content', 'taxonomy_deliberately_unmapped'))->toBe([
                ['taxonomy' => 'genre', 'term_count' => 3, 'site' => 'default'],
                ['taxonomy' => 'mood', 'term_count' => 1, 'site' => 'default'],
                ['taxonomy' => 'genre', 'term_count' => 2, 'site' => 'other'],
            ]);
    });

    it('records page data, by the entry id it was saved as, with its link and entry when given', function (): void {
        baseEntryCollection();
        $entry = baseEntryMake('saved-id', 'saved');
        $creator = baseEntryProbe();

        $creator->call('addPageData', '7', 'generated-id', '3', 2, 'Seven', 'https://example.test/7/', $entry);
        $creator->call('addPageData', '8', 'eight-id', '0', 0, 'Eight');

        expect($creator->getPageData())->toBe([
            '7' => ['entry' => 'saved-id', 'parent' => '3', 'menu_order' => 2, 'title' => 'Seven', 'link' => 'https://example.test/7/', 'entry_object' => $entry],
            '8' => ['entry' => 'eight-id', 'parent' => '0', 'menu_order' => 0, 'title' => 'Eight'],
        ]);
    });

    it('reads content as empty when it has nothing or only the empty note', function (array $content, bool $empty): void {
        expect(baseEntryProbe()->call('isEmptyContent', $content))->toBe($empty);
    })->with([
        'nothing' => [[], true],
        'the empty note' => [[['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Imported from WordPress XML. Content empty.']]]], true],
        'other text' => [[['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Body.']]]], false],
    ]);

    it('starts with no page data and no people groups, and keeps its overwrite behaviors', function (): void {
        $creator = baseEntryProbe();
        $creator->setEntryOverwriteBehavior('Skip matching files');
        $creator->setTaxonomyOverwriteBehavior('Skip matching terms');

        expect($creator->getPageData())->toBe([])
            ->and($creator->getPeopleGroups())->toBe([])
            ->and($creator->read('entryOverwriteBehavior'))->toBe('Skip matching files')
            ->and($creator->read('taxonomyOverwriteBehavior'))->toBe('Skip matching terms');
    });
});

describe('the entry half, more closely', function (): void {
    it('names a gated item with a blank page link as this item', function (): void {
        baseEntryWarnings();
        ProcessingContext::setWordPressPageLink('');
        $output = new BufferedOutput;

        baseEntryProbe()->call('publishUnlessWpMembersGated', true, '1', 'Probe::save', $output);

        expect($output->fetch())->toBe('Imported as unpublished: WP-Members gates this item (_wpmem_block=1).'.PHP_EOL);
    });

    it('reads no GMT date when none is given', function (): void {
        baseEntryCollection(['publish_at']);
        $warnings = baseEntryWarnings();

        [, $data] = baseEntryProbe()->mapStatus([], 'future', '', '2030-01-02 03:04:05', 'things', new BufferedOutput, null);

        expect($data)->toBe(['publish_at' => '2030-01-02 09:04', 'published' => false])
            ->and(baseEntryLogged($warnings)[0][1] ?? null)->toBe(['post_date_gmt' => '', 'post_date' => '2030-01-02 03:04:05', 'publish_at' => '2030-01-02 09:04']);
    });

    it('updates the entry it overwrites in place, keeping a field it does not write (#1199)', function (): void {
        baseEntryCollection(['note']);
        $existing = baseEntryMake('thing-7-AAAAAAAAAAAAAAAA', 'thing');
        $existing->set('note', 'By hand');
        $existing->save();
        $deleted = new ArrayObject;
        Event::listen(EntryDeleted::class, static function () use ($deleted): void {
            $deleted->append(true);
        });

        $output = new BufferedOutput;
        baseEntryProbe()->call('saveEntry', 'things', 'default', 'thing', ['title' => 'New', 'id' => 'thing-7-BBBBBBBBBBBBBBBB'], $output);
        $saved = EntryFacade::find('thing-7-AAAAAAAAAAAAAAAA');

        expect($deleted->getArrayCopy())->toBe([])
            ->and(baseEntrySlugs())->toBe(['thing-7-AAAAAAAAAAAAAAAA' => 'thing'])
            ->and($saved instanceof Entry ? [$saved->get('title'), $saved->get('note')] : null)->toBe(['New', 'By hand'])
            ->and($output->fetch())->toContain("Created entry 'thing'");
    });

    it('keeps the editors-only switch, page password and schedule an editor set when it overwrites (#1175)', function (): void {
        baseEntryCollection(['editors_only', 'password_protected', 'visibility_password', 'is_password_hashed', 'unpublish_at', 'note']);
        $existing = baseEntryMake('thing-7-AAAAAAAAAAAAAAAA', 'thing');
        $existing->set('editors_only', true);
        $existing->set('password_protected', true);
        $existing->set('visibility_password', 'hash');
        $existing->set('is_password_hashed', true);
        $existing->set('unpublish_at', '2027-01-01 09:00');
        $existing->set('note', 'By hand');
        $existing->save();

        baseEntryProbe()->call('saveEntry', 'things', 'default', 'thing', ['title' => 'New', 'editors_only' => false, 'id' => 'thing-7-BBBBBBBBBBBBBBBB'], new BufferedOutput);
        $saved = EntryFacade::find('thing-7-AAAAAAAAAAAAAAAA');

        // The protections stay, and so does an ordinary field the import does not write
        expect($saved instanceof Entry ? [$saved->get('editors_only'), $saved->get('password_protected'), $saved->get('visibility_password'), $saved->get('is_password_hashed'), $saved->get('unpublish_at'), $saved->get('note')] : null)
            ->toBe([true, true, 'hash', true, '2027-01-01 09:00', 'By hand']);
    });

    it('clears a stored field the import writes as empty when it overwrites (#1199)', function (): void {
        baseEntryCollection(['note', 'summary', 'links']);
        $existing = baseEntryMake('thing-7-AAAAAAAAAAAAAAAA', 'thing');
        $existing->set('note', 'By hand');
        $existing->set('summary', 'Imported before');
        $existing->set('links', ['one', 'two']);
        $existing->save();

        baseEntryProbe()->call('saveEntry', 'things', 'default', 'thing', ['title' => 'New', 'summary' => null, 'links' => [], 'id' => 'thing-7-BBBBBBBBBBBBBBBB'], new BufferedOutput);
        $saved = EntryFacade::find('thing-7-AAAAAAAAAAAAAAAA');

        expect($saved instanceof Entry ? [$saved->get('note'), $saved->get('summary'), $saved->get('links')] : null)
            ->toBe(['By hand', null, []]);
    });

    it('publishes an entry an earlier overwrite in the same run left unpublished (#1199)', function (): void {
        baseEntryCollection();
        baseEntryMake('thing-7-AAAAAAAAAAAAAAAA', 'thing');
        $probe = baseEntryProbe();

        // The first save leaves `published: false` in the data of the entry held in memory
        $probe->call('saveEntry', 'things', 'default', 'thing', ['title' => 'Draft', 'published' => false, 'id' => 'thing-7-BBBBBBBBBBBBBBBB'], new BufferedOutput);
        $draft = EntryFacade::find('thing-7-AAAAAAAAAAAAAAAA');
        $probe->call('saveEntry', 'things', 'default', 'thing', ['title' => 'Live', 'published' => true, 'id' => 'thing-7-CCCCCCCCCCCCCCCC'], new BufferedOutput);
        $live = EntryFacade::find('thing-7-AAAAAAAAAAAAAAAA');

        expect($draft instanceof Entry ? $draft->published() : null)->toBeFalse()
            ->and($live instanceof Entry ? [$live->published(), $live->get('published')] : null)->toBe([true, null]);
    });

    it('clears the date of a schedule WordPress has since published, moved to draft or left undated when it overwrites (#1251)', function (string $status, string $postDate): void {
        baseEntryCollection(['date']);
        baseEntryWarnings();
        baseEntryMake('thing-7-AAAAAAAAAAAAAAAA', 'thing');
        $probe = baseEntryProbe();

        // The first import finds the item scheduled, and the second no longer does
        [, $scheduled] = $probe->mapStatus(['title' => 'T', 'id' => 'thing-7-BBBBBBBBBBBBBBBB'], 'future', '', '2030-01-02 03:04:05', 'things', new BufferedOutput);
        $probe->call('saveEntry', 'things', 'default', 'thing', $scheduled, new BufferedOutput);
        $entry = EntryFacade::find('thing-7-AAAAAAAAAAAAAAAA');
        $first = $entry instanceof Entry ? $entry->get('date') : null;

        [, $data] = $probe->mapStatus(['title' => 'T', 'id' => 'thing-7-BBBBBBBBBBBBBBBB'], $status, '', $postDate, 'things', new BufferedOutput);
        $probe->call('saveEntry', 'things', 'default', 'thing', $data, new BufferedOutput);
        $saved = EntryFacade::find('thing-7-AAAAAAAAAAAAAAAA');

        expect($first)->toBe('2030-01-02 09:04:05')
            ->and($saved instanceof Entry ? $saved->get('date') : 'no entry')->toBeNull();
    })->with([
        'published' => ['publish', '2025-01-02 03:04:05'],
        'a draft' => ['draft', '2030-01-02 03:04:05'],
        'scheduled with no date' => ['future', ''],
    ]);

    it('clears the modified time of an earlier import when WordPress gives none it can read (#1251)', function (string $inner): void {
        baseEntryCollection();
        baseEntryWarnings();
        baseEntryMake('thing-7-AAAAAAAAAAAAAAAA', 'thing');
        $probe = baseEntryProbe();

        $dated = $probe->updatedAt(['title' => 'T', 'id' => 'thing-7-BBBBBBBBBBBBBBBB'], baseEntryItem('<wp:post_modified>2025-02-01 00:00:00</wp:post_modified>'), 'Probe::create');
        $probe->call('saveEntry', 'things', 'default', 'thing', $dated, new BufferedOutput);
        $entry = EntryFacade::find('thing-7-AAAAAAAAAAAAAAAA');
        $first = $entry instanceof Entry ? $entry->get('updated_at') : null;

        $probe->call('saveEntry', 'things', 'default', 'thing', $probe->updatedAt(['title' => 'T', 'id' => 'thing-7-BBBBBBBBBBBBBBBB'], baseEntryItem($inner), 'Probe::create'), new BufferedOutput);
        $saved = EntryFacade::find('thing-7-AAAAAAAAAAAAAAAA');

        // Statamic then reads the time from the entry's file
        $modified = $saved instanceof Entry ? $saved->lastModified() : null;

        expect($first)->toBe(1738389600)
            ->and($saved instanceof Entry ? $saved->get('updated_at') : 'no entry')->toBeNull()
            ->and($modified instanceof CarbonInterface ? $modified->isToday() : null)->toBeTrue();
    })->with([
        'none' => [''],
        'unreadable' => ['<wp:post_modified>not a date</wp:post_modified>'],
    ]);

    it('writes a new entry with nothing but the data it was given (#1199)', function (): void {
        baseEntryCollection(['note']);
        $existing = baseEntryMake('thing-7-AAAAAAAAAAAAAAAA', 'thing');
        $existing->set('note', 'By hand');
        $existing->save();

        baseEntryProbe()->call('saveEntry', 'things', 'default', 'another', ['title' => 'Another', 'id' => 'another-8-BBBBBBBBBBBBBBBB'], new BufferedOutput);
        $saved = EntryFacade::find('another-8-BBBBBBBBBBBBBBBB');

        expect($saved instanceof Entry ? [$saved->get('title'), $saved->has('note')] : null)->toBe(['Another', false]);
    });

    it('keeps the protections on a localized entry on a second site, and reports a dropped publish date (#1175)', function (): void {
        baseEntryCollection(['editors_only', 'unpublish_at', 'publish_at']);
        baseEntryMake('thing-7-AAAAAAAAAAAAAAAA', 'thing');
        $other = baseEntryMake('thing-7-CCCCCCCCCCCCCCCC', 'thing', 'other');
        $other->set('editors_only', true);
        $other->set('unpublish_at', '2027-01-01 09:00');
        $other->set('publish_at', '2030-01-02 03:04');
        $other->save();
        ImportWarningManager::clearWarnings();

        // An earlier item's body conversion left another post in the processing context
        ProcessingContext::setWordPressPostId('999');

        baseEntryProbe()->call('saveEntry', 'things', 'other', 'thing', ['title' => 'New', 'editors_only' => false, 'id' => 'thing-7-DDDDDDDDDDDDDDDD'], new BufferedOutput);
        $saved = EntryFacade::find('thing-7-CCCCCCCCCCCCCCCC');
        $untouched = EntryFacade::find('thing-7-AAAAAAAAAAAAAAAA');
        $warnings = ImportWarningManager::getWarnings('content', 'editor_protections_to_check');

        expect($saved instanceof Entry ? [$saved->get('editors_only'), $saved->get('unpublish_at'), $saved->get('publish_at')] : null)
            ->toBe([true, '2027-01-01 09:00', null])
            ->and($untouched instanceof Entry ? $untouched->get('editors_only') : 'missing')->toBeNull()
            ->and($warnings)->toHaveCount(1)
            ->and(\array_column($warnings, 'site'))->toBe(['other'])
            ->and(\array_column($warnings, 'post_id'))->toBe(['7'])
            ->and(\array_column($warnings, 'notes'))->toBe([[
                'editors_only: kept true although WordPress no longer sets it; an earlier import may have set it, so check whether the entry should stay hidden',
                "publish_at: dropped the stored date 2030-01-02 03:04, because WordPress no longer schedules it; set it again if it was an editor's",
            ]]);
    });

    it('leaves the existing entry as it was and reports it when the overwrite is refused', function (): void {
        baseEntryCollection(['publish_at']);
        $existing = baseEntryMake('thing-7-AAAAAAAAAAAAAAAA', 'thing');

        // A stored date the refused overwrite would have dropped, so a note would be wrong
        $existing->set('publish_at', '2030-01-02 03:04');
        $existing->save();
        ImportWarningManager::clearWarnings();
        $warnings = baseEntryWarnings();
        Event::listen(EntrySaving::class, static fn (): bool => false);
        $output = new BufferedOutput;

        $result = baseEntryProbe()->call('saveEntry', 'things', 'default', 'thing', ['title' => 'New', 'id' => 'thing-7-BBBBBBBBBBBBBBBB'], $output);
        $details = ['collection' => 'things', 'slug' => 'thing', 'entry_id' => 'thing-7-AAAAAAAAAAAAAAAA'];
        $saved = EntryFacade::find('thing-7-AAAAAAAAAAAAAAAA');

        expect($result instanceof Entry ? [$result->id(), $result->get('title')] : null)->toBe(['thing-7-AAAAAAAAAAAAAAAA', 'thing'])
            ->and($saved instanceof Entry ? $saved->get('title') : null)->toBe('thing')
            ->and(ImportWarningManager::getWarnings('content', 'overwrite_refused'))->toBe([$details])
            ->and(ImportWarningManager::getWarnings('content', 'editor_protections_to_check'))->toBe([])
            ->and(baseEntryLogged($warnings)[0][0] ?? null)->toContain('BaseEntryCreator::saveEntry: The site refused the overwrite, so the existing entry was left as it was')
            ->and(baseEntryLogged($warnings)[0][1] ?? null)->toMatchArray($details)
            ->and($output->fetch())->toBe("Left entry 'thing' in 'things' as it was: the site refused the overwrite.".PHP_EOL);
    });

    it('leaves the existing entry as it was when its overwrite fails', function (): void {
        baseEntryCollection();
        baseEntryMake('thing-7-AAAAAAAAAAAAAAAA', 'thing');
        Event::listen(EntrySaved::class, static fn (): never => throw new RuntimeException('Listener failed.'));

        expect(fn () => baseEntryProbe()->call('saveEntry', 'things', 'default', 'thing', ['title' => 'New', 'id' => 'thing-7-BBBBBBBBBBBBBBBB'], new BufferedOutput))
            ->toThrow(RuntimeException::class, 'Listener failed.');

        $saved = EntryFacade::find('thing-7-AAAAAAAAAAAAAAAA');

        expect($saved instanceof Entry ? $saved->get('title') : null)->toBe('thing');
    });

    it('reports a new entry the site refused to save, not as created and not as a refused overwrite (#837)', function (): void {
        baseEntryCollection();
        ImportWarningManager::clearWarnings();
        $warnings = baseEntryWarnings();
        Event::listen(EntrySaving::class, static fn (): bool => false);
        $output = new BufferedOutput;

        $result = baseEntryProbe()->call('saveEntry', 'things', 'default', 'thing', ['title' => 'New', 'id' => 'thing-7-BBBBBBBBBBBBBBBB'], $output);
        $details = ['collection' => 'things', 'slug' => 'thing', 'entry_id' => 'thing-7-BBBBBBBBBBBBBBBB'];

        expect($result)->toBeNull()
            ->and(EntryFacade::find('thing-7-BBBBBBBBBBBBBBBB'))->toBeNull()
            ->and(ImportWarningManager::getWarnings('content', 'save_refused'))->toBe([$details])
            ->and(ImportWarningManager::getWarnings('content', 'overwrite_refused'))->toBe([])
            ->and(baseEntryLogged($warnings)[0][0] ?? null)->toContain('BaseEntryCreator::saveEntry: The site refused to save the new entry, so it was not created')
            ->and(baseEntryLogged($warnings)[0][1] ?? null)->toMatchArray($details)
            ->and($output->fetch())->toBe("Did not create entry 'thing' in 'things': the site refused the save.".PHP_EOL);
    });

    it('reports a refused additional copy under the copy slug it would have taken (#837)', function (): void {
        baseEntryCollection();
        baseEntryMake('thing-7-AAAAAAAAAAAAAAAA', 'thing');
        ImportWarningManager::clearWarnings();
        Event::listen(EntrySaving::class, static fn (): bool => false);

        $creator = baseEntryProbe();
        $creator->setEntryOverwriteBehavior('Create an additional file');

        $result = $creator->call('saveEntry', 'things', 'default', 'thing', ['title' => 'New', 'id' => 'thing-7-BBBBBBBBBBBBBBBB'], new BufferedOutput);

        expect($result)->toBeNull()
            ->and(baseEntrySlugs())->toBe(['thing-7-AAAAAAAAAAAAAAAA' => 'thing'])
            ->and(ImportWarningManager::getWarnings('content', 'save_refused'))->toBe([['collection' => 'things', 'slug' => 'thing_copy-1', 'entry_id' => 'thing-7-BBBBBBBBBBBBBBBB']]);
    });

    it('reports a new unmapped taxonomy after one already reported', function (): void {
        $creator = baseEntryProbe();
        $output = new BufferedOutput;
        $creator->call('reportUnmappedTaxonomies', ['genre' => 3], 'default', $output);

        $creator->call('reportUnmappedTaxonomies', ['genre' => 3, 'mood' => 1], 'default', $output);

        expect($output->fetch())->toBe(
            "  - Skipping 'genre': recorded as having no Statamic destination. 3 term(s) not imported.".PHP_EOL
            ."  - Skipping 'mood': recorded as having no Statamic destination. 1 term(s) not imported.".PHP_EOL
        );
    });

    it('looks for an earlier entry only in its collection, its site, and slugs that start with its base', function (Closure $setup): void {
        baseEntryCollection();
        $others = CollectionFacade::make('others');
        $others->sites(['default', 'other']);
        $others->save();
        $setup();

        $found = baseEntryProbe()->call('findExistingEntry', 'things', 'default', 'my-page-7-BBBBBBBBBBBBBBBB', 'my-page');

        expect($found)->toBeNull();
    })->with([
        'another collection' => [static function (): void {
            $entry = EntryFacade::make();

            if (! $entry instanceof Entry) {
                throw new RuntimeException('Could not make an entry.');
            }

            $entry->collection('others');
            $entry->locale('default');
            $entry->slug('my-page');
            $entry->id('my-page-7-AAAAAAAAAAAAAAAA');
            $entry->save();
        }],
        'another site' => [static fn (): Entry => baseEntryMake('my-page-7-AAAAAAAAAAAAAAAA', 'my-page', 'other')],
        'another slug' => [static fn (): Entry => baseEntryMake('my-page-7-AAAAAAAAAAAAAAAA', 'unrelated')],
    ]);

    it('matches an earlier entry by its id base alone, or by its slug with numbers removed', function (string $existingId, string $existingSlug, string $id, ?string $expected): void {
        baseEntryCollection();
        baseEntryMake($existingId, $existingSlug);

        $found = baseEntryProbe()->call('findExistingEntry', 'things', 'default', $id, 'ignored');

        expect($found instanceof Entry ? $found->id() : null)->toBe($expected);
    })->with([
        'the id base, under a longer slug' => ['my-page-7-AAAAAAAAAAAAAAAA', 'my-pageextra', 'my-page-7-BBBBBBBBBBBBBBBB', 'my-page-7-AAAAAAAAAAAAAAAA'],
        'a numbered base' => ['my-page-7-AAAAAAAAAAAAAAAA', 'my-page2', 'my-page2-7-BBBBBBBBBBBBBBBB', 'my-page-7-AAAAAAAAAAAAAAAA'],
        'an id of two parts, beside a slug of numbers' => ['q-x-AAAAAAAAAAAAAAAA', '12', 'x-7', null],
        'an existing id of two parts' => ['x-AAAAAAAAAAAAAAAA', 'q', 'q-x-BBBBBBBBBBBBBBBB', null],
    ]);

    it('finds an entry by its id only in its collection', function (): void {
        baseEntryCollection();
        $others = CollectionFacade::make('others');
        $others->sites(['default', 'other']);
        $others->save();

        $entry = EntryFacade::make();

        if (! $entry instanceof Entry) {
            throw new RuntimeException('Could not make an entry.');
        }

        $entry->collection('others');
        $entry->locale('default');
        $entry->slug('exact');
        $entry->id('exact');
        $entry->save();

        $found = baseEntryProbe()->call('findExistingEntry', 'things', 'default', 'exact', 'exact');

        expect($found)->toBeNull();
    });

    it('reads an earlier entry with no slug as having an empty one', function (): void {
        baseEntryCollection();
        $entry = EntryFacade::make();

        if (! $entry instanceof Entry) {
            throw new RuntimeException('Could not make an entry.');
        }

        $entry->collection('things');
        $entry->locale('default');
        $entry->id('other-7-AAAAAAAAAAAAAAAA');
        $entry->data(['title' => 'No slug']);
        $entry->save();

        $found = baseEntryProbe()->call('findExistingEntry', 'things', 'default', '-7-BBBBBBBBBBBBBBBB', 'ignored');

        expect($entry->slug())->toBeNull()
            ->and($found instanceof Entry ? $found->id() : null)->toBe('other-7-AAAAAAAAAAAAAAAA');
    });
});

describe('the unmapped report, more closely', function (): void {
    it('keeps a site and taxonomy apart however their names run together', function (): void {
        $creator = baseEntryProbe();
        $output = new BufferedOutput;

        $creator->call('reportUnmappedTaxonomies', ['bc' => 1], 'a', $output);
        $creator->call('reportUnmappedTaxonomies', ['c' => 2], 'ab', $output);

        expect($output->fetch())->toBe(
            "  - Skipping 'bc': recorded as having no Statamic destination. 1 term(s) not imported.".PHP_EOL
            ."  - Skipping 'c': recorded as having no Statamic destination. 2 term(s) not imported.".PHP_EOL
        );
    });
});

describe('what the review asked about', function (): void {
    it('keeps a taxonomy and site apart however their names run together, the other way round', function (): void {
        $creator = baseEntryProbe();
        $output = new BufferedOutput;

        $creator->call('reportUnmappedTaxonomies', ['a' => 1], 'bc', $output);
        $creator->call('reportUnmappedTaxonomies', ['ab' => 2], 'c', $output);

        expect($output->fetch())->toBe(
            "  - Skipping 'a': recorded as having no Statamic destination. 1 term(s) not imported.".PHP_EOL
            ."  - Skipping 'ab': recorded as having no Statamic destination. 2 term(s) not imported.".PHP_EOL
        );
    });

    it('reads a GMT date of NUL bytes as none', function (): void {
        baseEntryWarnings();

        expect(baseEntryProbe()->call('resolveScheduledPublishAt', "\x00", '2030-05-05 05:05:05'))->toBe('2030-05-05 10:05');
    });
});
