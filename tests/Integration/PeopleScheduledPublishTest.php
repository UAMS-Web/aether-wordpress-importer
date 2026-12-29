<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Mockery\LegacyMockInterface;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Fieldtype;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Pins how a WordPress `future` post maps when its blueprint schedules through
 * `publish_at` (wordpress-importer-archive#1233).
 *
 * `UAMS-Web/uams-statamic-archive#2552` made the host app's `people` collection undated. A
 * scheduled person is now a `draft` with `publish_at` set, and a scheduled job
 * publishes it once that time passes. The importer used to map `future` to
 * `scheduled`, which the host treats as live, so a scheduled person was public at
 * import. Here the probe blueprint carries the host's `publish_at` field as
 * `person.yaml` declares it, and a dated `posts` collection without it, which
 * keeps future-dated entries private as the host's does, is the control that
 * holds the post back by its entry date instead (#742).
 *
 * @command  php vendor/bin/pest tests/Integration/PeopleScheduledPublishTest.php
 */
beforeEach(function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
    ]);

    // The host's undated people collection, with publish_at as person.yaml declares it
    people1233MakeCollection('people', false, [
        ['handle' => 'password_protected', 'field' => ['type' => 'toggle']],
        ['handle' => 'publish_at', 'field' => ['type' => 'date', 'mode' => 'single', 'time_enabled' => true]],
    ]);

    // A dated collection without publish_at, which holds a future post back by its entry date
    people1233MakeCollection('posts', true, [
        ['handle' => 'password_protected', 'field' => ['type' => 'toggle']],
        ['handle' => 'date', 'field' => ['type' => 'date']],
    ]);
});

afterEach(function (): void {
    // Blueprints are not Stache items, so they are removed by hand
    foreach (['collections.people.people', 'collections.posts.posts'] as $handle) {
        $blueprint = BlueprintFacade::find($handle);

        if ($blueprint instanceof Blueprint) {
            $blueprint->delete();
        }
    }
});

it('imports a future person as a draft with publish_at at its GMT post date', function (): void {
    $data = [];

    $scheduled = (new People1233Probe)->map('future', 'people', '2026-10-01 09:30:00', '2026-10-01 14:30:00', $data);

    expect($data['published'])->toBeFalse()
        ->and($data['publish_at'])->toBe('2026-10-01 14:30')
        ->and($data)->not->toHaveKey('date')
        ->and($scheduled)->toBeFalse();
});

it('writes a publish_at the host fieldtype reads back as the same UTC instant', function (): void {
    $data = [];

    (new People1233Probe)->map('future', 'people', '2026-10-01 09:30:00', '2026-10-01 14:30:00', $data);

    // The host job resolves publish_at through the field's own fieldtype, as here
    $blueprint = BlueprintFacade::find('collections.people.people');
    $field = $blueprint instanceof Blueprint ? $blueprint->field('publish_at') : null;

    if (! $field instanceof Field) {
        throw new RuntimeException('The probe blueprint has no publish_at field.');
    }

    $fieldtype = $field->fieldtype();

    if (! $fieldtype instanceof Fieldtype) {
        throw new RuntimeException('The publish_at field has no fieldtype.');
    }

    $time = $fieldtype->augment($data['publish_at']);

    expect($time)->toBeInstanceOf(Carbon::class);

    if (! $time instanceof Carbon) {
        return;
    }

    expect($time->toIso8601ZuluString())->toBe('2026-10-01T14:30:00Z');
});

it('falls back to the local post date read as Central time when WordPress wrote no GMT date, and says so (#1177)', function (): void {
    $logSpy = people1233SpyLog();
    $data = [];

    (new People1233Probe)->map('future', 'people', '2026-10-01 09:30:00', '0000-00-00 00:00:00', $data);

    expect($data['published'])->toBeFalse()
        ->and($data['publish_at'])->toBe('2026-10-01 14:30');

    $logSpy->shouldHaveReceived('warning', [
        Mockery::on(
            static fn (mixed $message): bool => \is_string($message)
                && \str_contains($message, 'reads wp:post_date as Central time')
        ),
        Mockery::any(),
    ]);
});

it('writes publish_at empty and keeps the person a draft when no date can be read', function (): void {
    $logSpy = people1233SpyLog();
    $data = [];

    (new People1233Probe)->map('future', 'people', '', '', $data);

    expect($data['published'])->toBeFalse()
        ->and($data)->toHaveKey('publish_at', null);

    $logSpy->shouldHaveReceived('warning', [
        Mockery::on(
            static fn (mixed $message): bool => \is_string($message)
                && \str_contains($message, 'publish_at is empty')
        ),
        Mockery::any(),
    ]);
});

it('never writes an already-due publish_at from WordPress zero dates', function (string $postDate): void {
    $data = [];

    (new People1233Probe)->map('future', 'people', $postDate, '0000-00-00 00:00:00', $data);

    expect($data['published'])->toBeFalse()
        ->and($data)->toHaveKey('publish_at', null);
})->with([
    'all-zero post date' => '0000-00-00 00:00:00',
    'all-zero pubDate' => 'Mon, 30 Nov -0001 00:00:00 +0000',
]);

it('does not warn when the GMT date is present', function (): void {
    $logSpy = people1233SpyLog();
    $data = [];

    (new People1233Probe)->map('future', 'people', '2026-10-01 09:30:00', '2026-10-01 14:30:00', $data);

    $logSpy->shouldNotHaveReceived('warning');
});

it('writes publish_at empty, over any value given, for a status that schedules nothing (#1218)', function (string $status, bool $published): void {
    $data = ['publish_at' => '2030-01-02 03:04'];

    (new People1233Probe)->map($status, 'people', '2026-10-01 09:30:00', '2026-10-01 14:30:00', $data);

    expect($data['published'])->toBe($published)
        ->and($data)->toHaveKey('publish_at', null);
})->with([
    'publish' => ['publish', true],
    'draft' => ['draft', false],
    'pending' => ['pending', false],
    // The blueprint has no Editors Only switch, so a private person imports unpublished
    'private' => ['private', false],
    'an unsupported status' => ['inherit', false],
]);

it('gives a blueprint without publish_at no such key, whatever the status (#1218)', function (string $status): void {
    $data = [];

    (new People1233Probe)->map($status, 'posts', '2026-10-01 09:30:00', '2026-10-01 14:30:00', $data);

    expect($data)->toHaveKey('published')
        ->and($data)->not->toHaveKey('publish_at');
})->with(['publish', 'draft', 'pending', 'private', 'inherit', 'future']);

it('publishes it with its entry date where the blueprint has no publish_at and the collection hides future entries', function (): void {
    $data = [];

    $scheduled = (new People1233Probe)->map('future', 'posts', '2026-10-01 09:30:00', '2026-10-01 14:30:00', $data);

    expect($data['published'])->toBeTrue()
        ->and($data['date'])->toBe('2026-10-01 14:30:00')
        ->and($data)->not->toHaveKey('publish_at')
        ->and($scheduled)->toBeTrue();
});

it('reads wp:post_date_gmt from a WXR item', function (): void {
    $item = new SimpleXMLElement(
        '<item xmlns:wp="http://wordpress.org/export/1.2/">'
        .'<wp:post_date>2026-10-01 09:30:00</wp:post_date>'
        .'<wp:post_date_gmt>2026-10-01 14:30:00</wp:post_date_gmt>'
        .'</item>'
    );

    expect((new People1233Probe)->gmt($item))->toBe('2026-10-01 14:30:00');
});

/**
 * Create a collection with a single entry blueprint.
 *
 * @param  string  $handle  The collection handle, also used as the blueprint handle
 * @param  bool  $dated  Whether the collection is dated
 * @param  list<array<string, mixed>>  $fields  The blueprint's fields
 */
function people1233MakeCollection(string $handle, bool $dated, array $fields): void
{
    $collection = CollectionFacade::make($handle);
    $collection->sites(['default']);
    $collection->dated($dated);

    // A dated collection keeps future-dated entries private, as the host's posts collection does
    if ($dated) {
        $collection->futureDateBehavior('private');
    }

    $collection->save();

    $blueprint = BlueprintFacade::make($handle);
    $blueprint->setNamespace('collections.'.$handle);
    $blueprint->setContents([
        'fields' => [
            ['handle' => 'title', 'field' => ['type' => 'text']],
            ...$fields,
        ],
    ]);
    $blueprint->save();
}

/**
 * Spy on the Log facade.
 */
function people1233SpyLog(): LegacyMockInterface
{
    return Log::spy();
}

/**
 * Exposes `mapStatusAndVisibility()` so its status mapping can be driven directly.
 */
final class People1233Probe extends BaseEntryCreator
{
    /**
     * Map a WordPress status through the real `mapStatusAndVisibility()`.
     *
     * @param  string  $status  The wp:status value
     * @param  string  $collectionHandle  The collection handle
     * @param  string  $postDate  The wp:post_date value
     * @param  string  $postDateGmt  The wp:post_date_gmt value
     * @param  array<int|string, mixed>  &$data  The entry data array to populate
     * @return bool Whether the entry is dated as a scheduled post
     */
    public function map(
        string $status,
        string $collectionHandle,
        string $postDate,
        string $postDateGmt,
        array &$data
    ): bool {
        return $this->mapStatusAndVisibility(
            $status,
            '',
            $postDate,
            $data,
            $collectionHandle,
            new NullOutput,
            $postDateGmt
        );
    }

    /**
     * Read the GMT post date through the real `extractPostDateGmtString()`.
     *
     * @param  SimpleXMLElement  $item  The WXR item
     * @return string The wp:post_date_gmt value
     */
    public function gmt(SimpleXMLElement $item): string
    {
        return $this->extractPostDateGmtString($item);
    }

    /**
     * Not exercised here.
     *
     * @param  string  $site  The Statamic site handle
     * @param  string  $collectionHandle  The collection handle
     * @param  XmlParser  $xmlParser  Parser for the export
     * @param  mixed  $assetImporter  Unused
     * @param  OutputInterface  $output  Console output
     * @param  mixed  $metadataMapper  Unused
     * @param  mixed  $contentProcessor  Unused
     * @param  ?array<int|string, mixed>  $minervaKbSettings  Unused
     * @return array<int|string, mixed> Always empty
     */
    public function createEntries(
        string $site,
        string $collectionHandle,
        XmlParser $xmlParser,
        $assetImporter,
        OutputInterface $output,
        $metadataMapper,
        $contentProcessor,
        ?array $minervaKbSettings = null
    ): array {
        return [];
    }

    /**
     * Not exercised here.
     */
    public function hasShowPeople(): bool
    {
        return false;
    }

    /**
     * Not exercised here.
     *
     * @return array<int|string, mixed> Always empty
     */
    public function getPostCategories(): array
    {
        return [];
    }

    /**
     * Not exercised here.
     *
     * @return array<int|string, mixed> Always empty
     */
    public function getPostTags(): array
    {
        return [];
    }

    /**
     * Not exercised here.
     *
     * @param  string  $collectionHandle  The collection handle
     * @param  string  $site  The Statamic site handle
     * @param  OutputInterface  $output  Console output
     */
    public function validateTaxonomies(
        string $collectionHandle,
        string $site,
        OutputInterface $output
    ): void {}
}
