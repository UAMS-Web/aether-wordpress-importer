<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Mockery\LegacyMockInterface;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Pins how a WP-Members-gated item maps its status (wordpress-importer-archive#1240).
 *
 * WP-Members stores `_wpmem_block` postmeta: `1` blocks an item for logged-out visitors, `2`
 * hides it, and `0` or no value leaves it open. `UAMS-Web/uams-statamic#207` decided that a
 * front-end account gates only per-person content, so these pages do not migrate behind login.
 * Importing one as published would make it public before its owner has decided how it
 * migrates, so a published gated item imports as Editors Only (#744) and the import names it.
 *
 * @command  php vendor/bin/pest tests/Integration/WpMembersGatedStatusTest.php
 */
beforeEach(function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
    ]);

    $collection = CollectionFacade::make('pages');
    $collection->sites(['default']);
    $collection->save();

    $blueprint = BlueprintFacade::make('pages');
    $blueprint->setNamespace('collections.pages');
    $blueprint->setContents([
        'fields' => [
            ['handle' => 'title', 'field' => ['type' => 'text']],
            ['handle' => 'editors_only', 'field' => ['type' => 'toggle']],
            ['handle' => 'password_protected', 'field' => ['type' => 'toggle']],
        ],
    ]);
    $blueprint->save();

    ProcessingContext::setWordPressPageLink('https://inside.uams.edu/clinicaleducation/epiccare-link-elearning/');
});

afterEach(function (): void {
    // Blueprints are not Stache items, so they are removed by hand
    foreach (['collections.pages.pages', 'collections.scheduled.scheduled'] as $handle) {
        $blueprint = BlueprintFacade::find($handle);

        if ($blueprint instanceof Blueprint) {
            $blueprint->delete();
        }
    }

    ImportWarningManager::clearWarnings();
});

/**
 * Make an undated collection that schedules through `publish_at`, as the host's
 * `people` collection does.
 *
 * @param  bool  $editorsOnly  Whether its blueprint has the `editors_only` switch
 */
function wpmemScheduledCollection(bool $editorsOnly): void
{
    $collection = CollectionFacade::make('scheduled');
    $collection->sites(['default']);
    $collection->save();

    $fields = [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'publish_at', 'field' => ['type' => 'date']],
    ];

    if ($editorsOnly) {
        $fields[] = ['handle' => 'editors_only', 'field' => ['type' => 'toggle']];
    }

    $blueprint = BlueprintFacade::make('scheduled');
    $blueprint->setNamespace('collections.scheduled');
    $blueprint->setContents(['fields' => $fields]);
    $blueprint->save();
}

it('imports a gated item scheduled through publish_at as Editors Only, keeping its schedule (#786)', function (string $block): void {
    wpmemScheduledCollection(true);
    $output = new BufferedOutput;
    $data = [];

    (new WpMembers1240Probe)->map('future', $block, $data, $output, 'scheduled');

    expect($data['published'])->toBeFalse()
        ->and($data['editors_only'])->toBeTrue()
        ->and($data['publish_at'])->toBe('2099-01-02 03:04')
        ->and($output->fetch())->toContain('Imported as Editors Only: WP-Members gates https://inside.uams.edu/clinicaleducation/epiccare-link-elearning/ (_wpmem_block='.$block.').')
        ->and(ImportWarningManager::getWarnings('content', 'gated_without_editors_only'))->toBe([]);
})->with(['blocked' => '1', 'hidden' => '2']);

it('leaves an open item scheduled through publish_at off Editors Only, and says nothing (#786)', function (string $block): void {
    wpmemScheduledCollection(true);
    $output = new BufferedOutput;
    $data = [];

    (new WpMembers1240Probe)->map('future', $block, $data, $output, 'scheduled');

    expect($data['published'])->toBeFalse()
        ->and($data['editors_only'])->toBeFalse()
        ->and($data['publish_at'])->toBe('2099-01-02 03:04')
        ->and($output->fetch())->not->toContain('Imported as');
})->with(['open' => '0', 'no value' => '']);

it('imports a gated scheduled item unpublished and unscheduled where the blueprint has no editors_only, and records it (#786)', function (string $block): void {
    wpmemScheduledCollection(false);
    $output = new BufferedOutput;
    $data = [];

    (new WpMembers1240Probe)->map('future', $block, $data, $output, 'scheduled');

    expect($data['published'])->toBeFalse()
        ->and($data)->toHaveKey('publish_at', null)
        ->and($data)->not->toHaveKey('editors_only')
        ->and($output->fetch())->toContain('Imported as unpublished and unscheduled: WP-Members gates https://inside.uams.edu/clinicaleducation/epiccare-link-elearning/ (_wpmem_block='.$block.').')
        ->and(ImportWarningManager::getWarnings('content', 'gated_without_editors_only'))->toBe([[
            'collection' => 'scheduled',
            'item' => 'https://inside.uams.edu/clinicaleducation/epiccare-link-elearning/',
            'wpmem_block' => $block,
        ]]);
})->with(['blocked' => '1', 'hidden' => '2']);

it('keeps the schedule of an open item where the blueprint has no editors_only (#786)', function (string $block): void {
    wpmemScheduledCollection(false);
    $output = new BufferedOutput;
    $data = [];

    (new WpMembers1240Probe)->map('future', $block, $data, $output, 'scheduled');

    expect($data['published'])->toBeFalse()
        ->and($data['publish_at'])->toBe('2099-01-02 03:04')
        ->and($output->fetch())->not->toContain('Imported as')
        ->and(ImportWarningManager::getWarnings('content', 'gated_without_editors_only'))->toBe([]);
})->with(['open' => '0', 'no value' => '']);

it('imports a published item WP-Members blocks as Editors Only, and names it', function (string $block): void {
    $logSpy = wpmem1240SpyLog();
    $output = new BufferedOutput;
    $data = [];

    (new WpMembers1240Probe)->map('publish', $block, $data, $output);

    expect($data['published'])->toBeTrue()
        ->and($data['editors_only'])->toBeTrue()
        ->and($output->fetch())->toContain(
            'Imported as Editors Only: WP-Members gates https://inside.uams.edu/clinicaleducation/epiccare-link-elearning/ (_wpmem_block='.$block.').'
        );

    $logSpy->shouldHaveReceived('warning', [
        Mockery::on(
            static fn (mixed $message): bool => \is_string($message)
                && \str_contains($message, "WP-Members gates this item (_wpmem_block='{$block}'), importing it as Editors Only rather than published")
                && \str_contains($message, 'https://inside.uams.edu/clinicaleducation/epiccare-link-elearning/')
        ),
        Mockery::on(
            static fn (mixed $context): bool => \is_array($context)
                && ($context['wpmem_block'] ?? null) === $block
        ),
    ]);
})->with([
    'blocked for logged-out visitors' => '1',
    'hidden' => '2',
]);

it('reads a padded _wpmem_block value as the value it pads', function (): void {
    $data = [];

    (new WpMembers1240Probe)->map('publish', ' 1 ', $data, new BufferedOutput);

    expect($data['editors_only'])->toBeTrue();
});

it('names the item generically when no page link is known', function (?string $link): void {
    ProcessingContext::clearWordPressPageLink();

    if ($link !== null) {
        ProcessingContext::setWordPressPageLink($link);
    }

    $output = new BufferedOutput;
    $data = [];

    (new WpMembers1240Probe)->map('publish', '1', $data, $output);

    expect($output->fetch())->toContain('Imported as Editors Only: WP-Members gates this item (_wpmem_block=1).');
})->with([
    'no link' => [null],
    'empty link' => [''],
]);

it('keeps a published item published where WP-Members leaves it open', function (string $block): void {
    $logSpy = wpmem1240SpyLog();
    $output = new BufferedOutput;
    $data = [];

    (new WpMembers1240Probe)->map('publish', $block, $data, $output);

    expect($data['published'])->toBeTrue()
        ->and($data['editors_only'])->toBeFalse()
        ->and($output->fetch())->not->toContain('Imported as');

    $logSpy->shouldNotHaveReceived('warning');
})->with([
    'open' => '0',
    'no value' => '',
    'unrecognized' => '3',
]);

it('keeps the mapped state of an item that is not plainly published', function (string $status, bool $published, bool $editorsOnly): void {
    $output = new BufferedOutput;
    $data = [];

    (new WpMembers1240Probe)->map($status, '1', $data, $output);

    expect($data['published'])->toBe($published)
        ->and($data['editors_only'])->toBe($editorsOnly)
        ->and($output->fetch())->not->toContain('Imported as');
})->with([
    'draft' => ['draft', false, false],
    'pending' => ['pending', false, false],
    'private' => ['private', true, true],
]);

it('reads _wpmem_block from a WXR item, and nothing where it is absent', function (): void {
    $gated = new SimpleXMLElement(
        '<item xmlns:wp="http://wordpress.org/export/1.2/">'
        .'<wp:postmeta><wp:meta_key>_thumbnail_id</wp:meta_key><wp:meta_value>12</wp:meta_value></wp:postmeta>'
        .'<wp:postmeta><wp:meta_key>_wpmem_block</wp:meta_key><wp:meta_value> 2 </wp:meta_value></wp:postmeta>'
        .'</item>'
    );
    $open = new SimpleXMLElement(
        '<item xmlns:wp="http://wordpress.org/export/1.2/">'
        .'<wp:postmeta><wp:meta_key>_thumbnail_id</wp:meta_key><wp:meta_value>12</wp:meta_value></wp:postmeta>'
        .'</item>'
    );

    expect((new WpMembers1240Probe)->read($gated))->toBe('2')
        ->and((new WpMembers1240Probe)->read($open))->toBe('');
});

it('passes each item\'s _wpmem_block wherever a creator maps status', function (): void {
    $creators = \glob(\dirname(__DIR__, 2).'/src/Services/WordPressImport/Entries/Creators/*.php');
    \assert(\is_array($creators));

    // Every call site, so a creator added later is held to the same wiring
    $calls = [];
    foreach ($creators as $path) {
        $source = (string) \file_get_contents($path);
        \preg_match_all('/->mapStatusAndVisibility\((.*?)\);/s', $source, $matches);

        foreach ($matches[1] as $arguments) {
            $calls[\basename($path)][] = $arguments;
        }
    }

    // Pages, posts, people, logo list items and TablePress tables map status today
    expect(\array_keys($calls))->toContain(
        'LogoListItemEntryCreator.php',
        'PageEntryCreator.php',
        'PeopleEntryCreator.php',
        'PostEntryCreator.php',
        'TablePressEntryCreator.php'
    );

    foreach ($calls as $file => $sites) {
        foreach ($sites as $arguments) {
            expect(\str_contains($arguments, 'wpmemBlock: $this->readWpMembersBlock('))
                ->toBeTrue("{$file} maps status without passing _wpmem_block");
        }
    }
});

/**
 * Spy on the Log facade.
 */
function wpmem1240SpyLog(): LegacyMockInterface
{
    return Log::spy();
}

/**
 * Exposes `mapStatusAndVisibility()` and `readWpMembersBlock()` so they can be driven directly.
 */
final class WpMembers1240Probe extends BaseEntryCreator
{
    /**
     * Map a WordPress status through the real `mapStatusAndVisibility()`.
     *
     * @param  string  $status  The wp:status value
     * @param  string  $wpmemBlock  The `_wpmem_block` postmeta value
     * @param  array<int|string, mixed>  &$data  The entry data array to populate
     * @param  OutputInterface  $output  Console output interface
     * @param  string  $collection  The collection handle
     */
    public function map(
        string $status,
        string $wpmemBlock,
        array &$data,
        OutputInterface $output,
        string $collection = 'pages'
    ): void {
        $this->mapStatusAndVisibility(
            $status,
            '',
            '2026-09-28 12:00:00',
            $data,
            $collection,
            $output,
            postDateGmt: '2099-01-02 03:04:05',
            wpmemBlock: $wpmemBlock
        );
    }

    /**
     * Read `_wpmem_block` through the real `readWpMembersBlock()`.
     *
     * @param  SimpleXMLElement  $item  The WordPress item
     * @return string The meta value
     */
    public function read(
        SimpleXMLElement $item
    ): string {
        return $this->readWpMembersBlock($item);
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
