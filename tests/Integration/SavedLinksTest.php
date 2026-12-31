<?php

declare(strict_types=1);

/**
 * Links in saved entries that hold the address of an imported entry (#1282), or an entry link in a form the field
 * cannot resolve (#1284).
 *
 * @command  php vendor/bin/pest tests/Integration/SavedLinksTest.php
 */

use App\Services\BardContentSanitizer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Statamic\Entries\Entry as ConcreteEntry;
use Statamic\Events\EntrySaved;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Facades\YAML;
use Statamic\Fields\Field;
use Statamic\Fields\Value;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\DeferredProcessingCoordinator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks\ImportedAddresses;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks\SavedLinkRewriter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\EndingLinkFieldtype;

// Running any command builds every command the addon registers, and the import command needs a host-app class
if (! class_exists(BardContentSanitizer::class)) {
    require_once __DIR__.'/../Support/IdeStubs/App/Services/BardContentSanitizer.php';
}

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'health' => ['name' => 'Health', 'locale' => 'en_US', 'url' => '/health/'],
    ]);

    $collection = CollectionFacade::make('pages');
    $collection->sites(['default', 'health']);
    $collection->routes('{slug}');
    $collection->save();

    ImportWarningManager::clearWarnings();
});

/**
 * Save an entry.
 *
 * @param  string  $id  Its id and slug
 * @param  ?string  $address  The WordPress address it came from, or null for one no import wrote
 * @param  array<string, mixed>  $data  Its other data
 * @param  ?ConcreteEntry  $origin  The entry it is a localization of
 * @param  string  $collection  Its collection
 */
function savedLinkEntry(string $id, ?string $address = null, array $data = [], ?ConcreteEntry $origin = null, string $collection = 'pages'): ConcreteEntry
{
    $entry = EntryFacade::make();

    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->id($id);
    $entry->collection($collection);
    $entry->locale($origin instanceof ConcreteEntry ? 'health' : 'default');
    $entry->slug($id);
    $entry->data([...$data, ...($address === null ? [] : ['original_wordpress_url' => $address])]);

    if ($origin instanceof ConcreteEntry) {
        $entry->origin($origin);
    }

    $entry->save();

    return $entry;
}

/**
 * Read one field from an entry's file.
 *
 * @param  ConcreteEntry  $entry  The entry
 * @param  string  $field  The field
 * @return mixed What the file holds
 */
function savedLinkField(ConcreteEntry $entry, string $field): mixed
{
    $path = $entry->path();

    return YAML::parse(File::get(is_string($path) ? $path : throw new RuntimeException('The entry has no path.')))[$field] ?? null;
}

/**
 * A paragraph of Bard text holding one link.
 *
 * @param  string  $href  The link's address
 * @return list<array<string, mixed>> The text
 */
function savedLinkText(string $href): array
{
    return [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $href, 'marks' => [['type' => 'bold'], ['type' => 'link', 'attrs' => ['href' => $href, 'target' => '_blank']]]]]]];
}

/**
 * Bard text as {@see savedLinkText()} gives it, with the link moved and the words kept.
 *
 * @param  string  $words  The words
 * @param  string  $href  The link's address
 * @return list<array<string, mixed>> The text
 */
function savedLinkMoved(string $words, string $href): array
{
    return [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $words, 'marks' => [['type' => 'bold'], ['type' => 'link', 'attrs' => ['href' => $href, 'target' => '_blank']]]]]]];
}

/**
 * Run the command.
 *
 * @param  array<string, mixed>  $options  Its options
 * @return array{int, string} The exit status and the output
 */
function savedLinkCommand(array $options = []): array
{
    $status = Artisan::call('statamic:import:link-imported-entries', $options);

    return [$status, Artisan::output()];
}

it('finds the entry an address belongs to, whatever its scheme, case, trailing slash, query and fragment', function (string $address, ?string $id): void {
    savedLinkEntry('clinic', 'https://example.com/location/clinic/');
    savedLinkEntry('root', 'https://example.com/');
    savedLinkEntry('draft', 'https://example.com/?post_type=condition&p=5');
    savedLinkEntry('odd', 'https://example.com/odd/?p=6');
    savedLinkEntry('broken', 'not an address');
    savedLinkEntry('list', null, ['original_wordpress_url' => ['https://example.com/list/']]);

    expect(ImportedAddresses::read()->find($address))->toBe($id);
})->with([
    'as saved' => ['https://example.com/location/clinic/', 'clinic'],
    'another form' => ['HTTP://EXAMPLE.com/location/clinic', 'clinic'],
    'a query and a fragment' => ['https://example.com/location/clinic/?a=1#map', 'clinic'],
    'a fragment without a slash' => ['https://example.com/location/clinic#map', 'clinic'],
    'the root of the site' => ['https://example.com/', null],
    'the root without a slash' => ['https://example.com', null],
    'the root with a query' => ['https://example.com/?post_type=condition&p=5', null],
    'a saved address with a query' => ['https://example.com/odd/', null],
    'a page above' => ['https://example.com/location/', null],
    'a page below' => ['https://example.com/location/clinic/hours/', null],
    'another host' => ['https://www.example.com/location/clinic/', null],
    'no scheme' => ['/location/clinic/', null],
    'text around it' => ['see https://example.com/location/clinic/', null],
    'text after it' => ['https://example.com/location/clinic/ here', null],
    'a list' => ['https://example.com/list/', null],
]);

it('splits an address into the page, its host, and what follows', function (): void {
    expect(ImportedAddresses::split('https://Example.com/clinic/?a=1#map'))->toBe(['example.com/clinic', 'example.com', '?a=1#map']);
});

it('leaves HTML outside a table cell as it is', function (): void {
    savedLinkEntry('clinic', 'https://example.com/clinic/');
    $data = ['code' => ['html' => '<a href="https://example.com/clinic/">x</a>']];

    expect((new SavedLinkRewriter(ImportedAddresses::read()))->rewrite($data))->toBe(['data' => $data, 'changed' => 0, 'left' => [], 'rootPages' => []]);
});

it('takes no entry when two came from one address, unless they are localizations of one', function (): void {
    savedLinkEntry('one', 'https://example.com/both/');
    savedLinkEntry('two', 'https://example.com/both');
    $origin = savedLinkEntry('three', 'https://example.com/shared/');
    savedLinkEntry('four', 'https://example.com/shared/', [], $origin);

    $addresses = ImportedAddresses::read();

    expect($addresses->find('https://example.com/both/'))->toBeNull()
        ->and($addresses->find('https://example.com/shared/'))->toBe('three');
});

it('reads every entry, past one whose id or address cannot be used', function (): void {
    savedLinkEntry('first', 'https://example.com/first/');
    savedLinkEntry('authored');
    savedLinkEntry('second', 'https://example.com/second/');
    savedLinkEntry('broken', 'not an address');
    savedLinkEntry('third', 'https://example.com/third/');

    $addresses = ImportedAddresses::read();

    expect($addresses->find('https://example.com/first/'))->toBe('first')
        ->and($addresses->find('https://example.com/second/'))->toBe('second')
        ->and($addresses->find('https://example.com/third/'))->toBe('third');
});

it('finds a localization by its own address, when its origin came from another', function (): void {
    $origin = savedLinkEntry('origin', 'https://example.com/origin/');
    savedLinkEntry('localization', 'https://example.com/localization/', [], $origin);

    expect(ImportedAddresses::read()->find('https://example.com/localization/'))->toBe('localization');
});

it('knows the imported entries, their addresses and their hosts', function (): void {
    savedLinkEntry('clinic', 'https://Example.com/clinic/');
    savedLinkEntry('12', 'https://example.com/twelve/');
    savedLinkEntry('authored');

    $addresses = ImportedAddresses::read();

    // The index gives an all-digit id another number, so that entry is left out
    expect($addresses->find('https://example.com/twelve/'))->toBeNull()
        ->and($addresses->of('clinic'))->toBe('https://Example.com/clinic/')
        ->and($addresses->of('authored'))->toBeNull()
        ->and($addresses->isOnImportedHost('https://example.com/other/'))->toBeTrue()
        ->and($addresses->isOnImportedHost('https://example.org/clinic/'))->toBeFalse()
        ->and($addresses->isOnImportedHost('mailto:someone@example.com'))->toBeFalse();
});

it('rewrites what the site resolves as a link, and nothing else', function (): void {
    savedLinkEntry('clinic', 'https://example.com/clinic/');
    $address = 'https://example.com/clinic/';

    $rewritten = (new SavedLinkRewriter(ImportedAddresses::read()))->rewrite([
        'original_wordpress_url' => $address,
        'external_website_url' => $address,
        'url' => $address,
        'enabled' => true,
        'about' => savedLinkText($address.'?a=1#map'),
        'header_hero' => [['id' => 'h', 'button_url' => $address]],
        'content' => [['type' => 'set', 'attrs' => ['values' => ['type' => 'list', 'items' => [['url' => $address, 'text' => $address]]]]]],
        'page_builder' => [
            ['id' => 'a', 'button_url' => $address, 'more_button_url' => 'http://example.com/clinic', 'logo_link' => $address, 'count' => 3],
            ['id' => 'b', 'url' => ['images/a.jpg'], 'link' => 'none', 'body' => savedLinkText($address)],
            ['id' => 'c', 'type' => 'link', 'attrs' => 'none', 'button_url' => $address],
            ['id' => 'd', 'type' => 'image', 'attrs' => ['href' => $address], 'url' => $address],
        ],
        'table' => ['table_data' => [['cells' => ['<a class="x" href="'.$address.'?a=1&amp;b=it&apos;s">x</a> '.$address, 4]]]],
    ]);

    expect($rewritten)->toBe([
        'data' => [
            'original_wordpress_url' => $address,
            'external_website_url' => $address,
            'url' => $address,
            'enabled' => true,
            'about' => savedLinkMoved($address.'?a=1#map', 'statamic://entry::clinic?a=1#map'),
            'header_hero' => [['id' => 'h', 'button_url' => 'entry::clinic']],
            'content' => [['type' => 'set', 'attrs' => ['values' => ['type' => 'list', 'items' => [['url' => 'entry::clinic', 'text' => $address]]]]]],
            'page_builder' => [
                ['id' => 'a', 'button_url' => 'entry::clinic', 'more_button_url' => 'entry::clinic', 'logo_link' => 'entry::clinic', 'count' => 3],
                ['id' => 'b', 'url' => ['images/a.jpg'], 'link' => 'none', 'body' => savedLinkMoved($address, 'statamic://entry::clinic')],
                ['id' => 'c', 'type' => 'link', 'attrs' => 'none', 'button_url' => 'entry::clinic'],
                ['id' => 'd', 'type' => 'image', 'attrs' => ['href' => $address], 'url' => 'entry::clinic'],
            ],
            'table' => ['table_data' => [['cells' => ['<a class="x" href="statamic://entry::clinic?a=1&amp;b=it&apos;s">x</a> '.$address, 4]]]],
        ],
        'changed' => 10,
        'left' => [],
        'rootPages' => [],
    ]);
});

it('corrects a Link field, and keeps an address the field cannot hold as an entry link', function (string $value, string $expected, int $changed, array $left): void {
    savedLinkEntry('clinic', 'https://example.com/clinic/');
    savedLinkEntry('authored');

    expect((new SavedLinkRewriter(ImportedAddresses::read()))->rewrite(['button_url' => $value]))
        ->toBe(['data' => ['button_url' => $expected], 'changed' => $changed, 'left' => $left, 'rootPages' => []]);
})->with([
    'the form for text' => ['statamic://entry::clinic', 'entry::clinic', 1, []],
    'the form for text, to an entry no import wrote' => ['statamic://entry::authored', 'entry::authored', 1, []],
    'the form for text with a fragment' => ['statamic://entry::clinic#map', 'https://example.com/clinic/#map', 1, ['https://example.com/clinic/#map']],
    'the form for text with a query' => ['statamic://entry::clinic?a=1#map', 'https://example.com/clinic/?a=1#map', 1, ['https://example.com/clinic/?a=1#map']],
    'a fragment, to an entry no import wrote' => ['statamic://entry::authored#map', 'statamic://entry::authored#map', 0, ['statamic://entry::authored#map']],
    'an address with a fragment' => ['http://example.com/clinic#map', 'http://example.com/clinic#map', 0, ['http://example.com/clinic#map']],
    'an address no entry has' => ['https://example.com/gone/', 'https://example.com/gone/', 0, ['https://example.com/gone/']],
    'a file' => ['https://example.com/uploads/a.pdf', 'https://example.com/uploads/a.pdf', 0, []],
    'a file with a space in its name' => ['https://example.com/uploads/a%20b.PDF?v=1', 'https://example.com/uploads/a%20b.PDF?v=1', 0, []],
    'a page named like a file' => ['https://example.com/old/index.html', 'https://example.com/old/index.html', 0, ['https://example.com/old/index.html']],
    'an old PHP page' => ['https://example.com/old.php?id=1', 'https://example.com/old.php?id=1', 0, ['https://example.com/old.php?id=1']],
    'a host alone' => ['https://example.com', 'https://example.com', 0, ['https://example.com']],
    'another site' => ['https://example.org/clinic/', 'https://example.org/clinic/', 0, []],
    'an entry link' => ['entry::clinic', 'entry::clinic', 0, []],
    'nothing' => ['', '', 0, []],
]);

it('points a Link field that can hold an ending at the entry, once (#1288)', function (string $value, string $expected, int $changed, array $left): void {
    EndingLinkFieldtype::register();
    savedLinkEntry('clinic', 'https://example.com/clinic/');
    savedLinkEntry('authored');
    $rewriter = new SavedLinkRewriter(ImportedAddresses::read());

    expect($rewriter->rewrite(['button_url' => $value]))->toBe(['data' => ['button_url' => $expected], 'changed' => $changed, 'left' => $left, 'rootPages' => []])
        ->and($rewriter->rewrite(['button_url' => $expected]))->toBe(['data' => ['button_url' => $expected], 'changed' => 0, 'left' => $left, 'rootPages' => []]);
})->with([
    'an address with a fragment' => ['http://example.com/clinic#map', 'entry::clinic#map', 1, []],
    'an address with a query' => ['https://example.com/clinic/?a=b c', 'entry::clinic?a=b%20c', 1, []],
    'an address with both' => ['https://example.com/clinic/?a=1#map', 'entry::clinic?a=1#map', 1, []],
    'the form for text, to an entry no import wrote' => ['statamic://entry::authored#map', 'entry::authored#map', 1, []],
    'an address no entry has' => ['https://example.com/gone/#map', 'https://example.com/gone/#map', 0, ['https://example.com/gone/#map']],
    'text after an address' => ['https://example.com/clinic/ #map', 'https://example.com/clinic/ #map', 0, []],
    'a fragment with a line break' => ["https://example.com/clinic/#a\nb", 'entry::clinic#a%0Ab', 1, []],
]);

it('counts each entry it is given on its own', function (): void {
    savedLinkEntry('clinic', 'https://example.com/clinic/');
    $rewriter = new SavedLinkRewriter(ImportedAddresses::read());
    $rewriter->rewrite(['button_url' => 'https://example.com/clinic/', 'logo_link' => 'https://example.com/gone/']);

    expect($rewriter->rewrite(['about' => savedLinkText('https://example.com/lost/')]))
        ->toBe(['data' => ['about' => savedLinkText('https://example.com/lost/')], 'changed' => 0, 'left' => ['https://example.com/lost/'], 'rootPages' => []]);
});

it('saves a button in the form a Link field resolves to the entry\'s address (#1284)', function (): void {
    savedLinkEntry('clinic', 'https://example.com/clinic/');
    $page = savedLinkEntry('page', 'https://example.com/page/', ['button_url' => 'statamic://entry::clinic']);

    savedLinkCommand();

    $field = new Field('button_url', ['type' => 'link']);
    $field->setValue(savedLinkField($page, 'button_url'));
    $resolved = $field->augment();
    $augmented = $resolved instanceof Field ? $resolved->value() : null;
    $value = $augmented instanceof Value ? $augmented->value() : null;

    expect($value instanceof Stringable || is_string($value) ? (string) $value : null)->toBe('/clinic');
});

it('corrects the saved entries, reports what is left, and changes nothing a second time', function (): void {
    // Each collection is read once, so a second one counts nothing twice
    CollectionFacade::make('articles')->save();
    savedLinkEntry('clinic', 'https://example.com/clinic/');
    $page = savedLinkEntry('page', 'https://example.com/page/', [
        'button_url' => 'https://example.com/clinic/',
        'about' => savedLinkText('https://example.com/clinic/#map'),
        'logo_link' => 'https://example.com/gone/',
    ]);
    savedLinkEntry('other', 'https://example.com/other/', ['button_url' => 'https://example.com/gone/', 'logo_link' => 'https://example.com/found/#a']);
    $authored = savedLinkEntry('authored', null, ['button_url' => 'https://example.com/clinic/']);
    $left = "Left as it is, 1 time(s): https://example.com/found/#a\nLeft as it is, 2 time(s): https://example.com/gone/\n";

    [$status, $output] = savedLinkCommand(['--dry-run' => true]);

    expect($status)->toBe(0)
        ->and(str_replace("\r\n", "\n", $output))->toBe($left."Dry run, nothing written: 2 link(s) corrected in 1 entries, 3 left with a WordPress address.\n")
        ->and(savedLinkField($page, 'button_url'))->toBe('https://example.com/clinic/');

    [$status, $output] = savedLinkCommand();

    expect($status)->toBe(0)
        ->and(str_replace("\r\n", "\n", $output))->toBe($left."2 link(s) corrected in 1 entries, 3 left with a WordPress address.\n")
        ->and(savedLinkField($page, 'button_url'))->toBe('entry::clinic')
        ->and(savedLinkField($page, 'about'))->toBe(savedLinkMoved('https://example.com/clinic/#map', 'statamic://entry::clinic#map'))
        ->and(savedLinkField($page, 'original_wordpress_url'))->toBe('https://example.com/page/')
        ->and(savedLinkField($authored, 'button_url'))->toBe('https://example.com/clinic/');

    [$status, $output] = savedLinkCommand();

    expect($status)->toBe(0)
        ->and($output)->toContain('0 link(s) corrected in 0 entries');
});

it('saves the links of an entry whose other fields the site would refuse, raising no event', function (): void {
    savedLinkEntry('clinic', 'https://example.com/clinic/');
    $page = savedLinkEntry('page', 'https://example.com/page/', ['button_url' => 'https://example.com/clinic/']);
    Event::listen(EntrySaving::class, static fn (): never => throw new RuntimeException('Another field is missing.'));
    Event::listen(EntrySaved::class, static fn (): never => throw new RuntimeException('No event is expected.'));

    [$status, $output] = savedLinkCommand();

    expect($status)->toBe(0)
        ->and($output)->toContain('1 link(s) corrected in 1 entries, 0 left with a WordPress address.')
        ->and(savedLinkField($page, 'button_url'))->toBe('entry::clinic');
});

it('links an entry saved by an earlier import to one a later import adds, at the end of that import', function (): void {
    $location = savedLinkEntry('location', 'https://example.com/location/', ['about' => savedLinkText('https://example.com/treatment/#risks')]);
    $output = new BufferedOutput;

    (new DeferredProcessingCoordinator)->processFinal('default', $output);

    expect(savedLinkField($location, 'about'))->toBe(savedLinkText('https://example.com/treatment/#risks'))
        ->and($output->fetch())->toBe('');

    savedLinkEntry('treatment', 'https://example.com/treatment/');
    (new DeferredProcessingCoordinator)->processFinal('default', $output);

    expect(savedLinkField($location, 'about'))->toBe(savedLinkMoved('https://example.com/treatment/#risks', 'statamic://entry::treatment#risks'))
        ->and($output->fetch())->toBe('Corrected 1 link(s) in 1 saved entries.'.PHP_EOL)
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
});

it('links the biography of a person saved on the default site in a run for another one (#1289)', function (): void {
    CollectionFacade::make('people')->save();
    $person = savedLinkEntry('person', 'https://example.com/provider/person/', ['bio_clinical' => savedLinkText('https://example.com/awards/')], null, 'people');
    savedLinkEntry('awards', 'https://example.com/awards/');

    (new DeferredProcessingCoordinator)->processFinal('health', new BufferedOutput);

    expect(savedLinkField($person, 'bio_clinical'))->toBe(savedLinkMoved('https://example.com/awards/', 'statamic://entry::awards'));
});
