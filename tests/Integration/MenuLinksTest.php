<?php

declare(strict_types=1);

/**
 * Custom menu links on a Statamic site that lives under a path, and on one at the root of its domain (#1307).
 *
 * @command  php vendor/bin/pest tests/Integration/MenuLinksTest.php
 */

use App\Services\BardContentSanitizer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Statamic\Entries\Entry;
use Statamic\Events\NavTreeSaved;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Nav as NavFacade;
use Statamic\Facades\Site;
use Statamic\Facades\URL;
use Statamic\Structures\Nav;
use Statamic\Structures\NavTree;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Navigation\NavigationMenuImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks\ImportedAddresses;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks\SiteLinks;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

// Running any command builds every command the addon registers, and the import command needs a host-app class
if (! class_exists(BardContentSanitizer::class)) {
    require_once __DIR__.'/../Support/IdeStubs/App/Services/BardContentSanitizer.php';
}

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => 'http://localhost/'],
        'health' => ['name' => 'Health', 'locale' => 'en_US', 'url' => 'http://localhost/health/'],
        'other' => ['name' => 'Other', 'locale' => 'en_US', 'url' => 'http://localhost/other/'],
    ]);

    $collection = CollectionFacade::make('pages');
    $collection->sites(['default', 'health', 'other']);
    $collection->routes('{slug}');
    $collection->save();

    $nav = NavFacade::make('primary_navigation');

    if (! $nav instanceof Nav) {
        throw new RuntimeException('Statamic did not return a concrete navigation.');
    }

    $nav->title('Primary Navigation');
    $nav->save();
});

/**
 * Save a page.
 *
 * @param  string  $id  Its id and slug
 * @param  string  $site  Its Statamic site
 * @param  ?string  $address  The WordPress address it came from, or null for one no import wrote
 * @param  string  $source  The key of the WordPress site it came from
 * @param  string  $collection  Its collection
 */
function menuLinkPage(string $id, string $site, ?string $address = null, string $source = 'example.com', string $collection = 'pages'): void
{
    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->id($id);
    $entry->collection($collection);
    $entry->locale($site);
    $entry->slug($id);
    $entry->data($address === null ? [] : [
        'original_wordpress_url' => $address,
        'wordpress_source' => ['site' => $source, 'id' => 5, 'type' => 'post'],
    ]);
    $entry->save();
}

/**
 * Save the menu of a site.
 *
 * @param  string  $site  The site
 * @param  list<array<string, mixed>>  $items  The items
 */
function menuLinkSave(string $site, array $items): void
{
    $nav = NavFacade::findByHandle('primary_navigation');
    $tree = $nav instanceof Nav ? $nav->makeTree($site) : null;

    if (! $tree instanceof NavTree) {
        throw new RuntimeException('Statamic did not make a tree.');
    }

    $tree->tree($items);
    $tree->save();
}

/**
 * The saved menu of a site.
 *
 * @param  string  $site  The site
 */
function menuLinkTree(string $site): mixed
{
    $nav = NavFacade::findByHandle('primary_navigation');
    $tree = $nav instanceof Nav ? $nav->in($site) : null;

    return $tree instanceof NavTree ? $tree->tree() : null;
}

/**
 * The file of a site's saved menu.
 *
 * @param  string  $site  The site
 */
function menuLinkFile(string $site): string
{
    $nav = NavFacade::findByHandle('primary_navigation');
    $tree = $nav instanceof Nav ? $nav->in($site) : null;
    $path = $tree instanceof NavTree ? $tree->path() : null;

    return is_string($path) ? $path : throw new RuntimeException('The menu has no file.');
}

/**
 * Run the command that corrects saved links.
 *
 * @param  array<string, mixed>  $options  Its options
 * @return string The output, with its line endings made plain
 */
function menuLinkCommand(array $options = []): string
{
    expect(Artisan::call('statamic:import:link-imported-entries', $options))->toBe(0);

    return str_replace("\r\n", "\n", Artisan::output());
}

it('reads the path of a site from its configuration', function (string $site, string $path): void {
    expect(SiteLinks::sitePath($site))->toBe($path);
})->with([
    'under a path' => ['health', '/health'],
    'at the root' => ['default', ''],
    'no such site' => ['missing', ''],
]);

it('gives the path without a trailing slash when the site ends its addresses with one', function (): void {
    URL::enforceTrailingSlashes();

    try {
        expect(SiteLinks::sitePath('health'))->toBe('/health');
    } finally {
        URL::enforceTrailingSlashes(false);
    }
});

it('gives a link its place on the site', function (string $source, string $path, string $url, array $item): void {
    menuLinkPage('clinic', 'health', 'https://example.com/clinic/');
    menuLinkPage('patients', 'other', 'https://example.com/patients/');

    expect((new SiteLinks(ImportedAddresses::read(), $source, $path))->item($url))->toBe($item);
})->with([
    'an imported page, from the root' => ['https://example.com', '/health', '/clinic/', ['entry' => 'clinic']],
    'an imported page, in full' => ['https://example.com', '/health', 'http://Example.com/clinic', ['entry' => 'clinic']],
    'an imported page of another site of the network' => ['https://example.com', '/health', '/patients/', ['entry' => 'patients']],
    'an imported page, on a site at the root' => ['https://example.com', '', '/clinic/', ['entry' => 'clinic']],
    'an imported page with a fragment' => ['https://example.com', '/health', '/clinic/#map', ['url' => '/health/clinic/#map']],
    'from the root' => ['https://example.com', '/health', '/provider/', ['url' => '/health/provider/']],
    'from the root, with a query and a fragment' => ['https://example.com', '/health', '/provider/?a=1#b', ['url' => '/health/provider/?a=1#b']],
    'from the root, without a slash at the end' => ['https://example.com', '/health', '/provider', ['url' => '/health/provider']],
    'the root itself' => ['https://example.com', '/health', '/', ['url' => '/health/']],
    'in full' => ['https://example.com', '/health', 'HTTP://EXAMPLE.com/provider/?a=1#b', ['url' => '/health/provider/?a=1#b']],
    'the source site itself' => ['https://example.com/', '/health', 'https://example.com', ['url' => '/health/']],
    'the source site with a query' => ['https://example.com', '/health', 'https://example.com?p=5', ['url' => '/health/?p=5']],
    'the path of the site already there' => ['https://example.com', '/health', '/health/provider/', ['url' => '/health/provider/']],
    'the path of the site alone' => ['https://example.com', '/health', '/health', ['url' => '/health']],
    'the path of the site there, in full' => ['https://example.com', '/health', 'https://example.com/health/provider/', ['url' => '/health/provider/']],
    'a path that only begins like the site' => ['https://example.com', '/health', '/healthy/', ['url' => '/health/healthy/']],
    'on a site at the root' => ['https://example.com', '', '/provider/', ['url' => '/provider/']],
    'in full, on a site at the root' => ['https://example.com', '', 'https://example.com/provider/', ['url' => 'https://example.com/provider/']],
    'no known source' => ['', '/health', '/provider/', ['url' => '/health/provider/']],
    'in full, no known source' => ['', '/health', 'https://example.com/provider/', ['url' => 'https://example.com/provider/']],
    'a source under a path, from the root' => ['https://example.com/faculty', '/faculty-affairs', '/faculty/news/', ['url' => '/faculty-affairs/news/']],
    'a source under a path, in full' => ['https://example.com/faculty/', '/faculty-affairs', 'https://example.com/faculty/news/?a=1', ['url' => '/faculty-affairs/news/?a=1']],
    'a source under a path, itself' => ['https://example.com/faculty', '/faculty-affairs', '/faculty', ['url' => '/faculty-affairs/']],
    'a source under a path, a link outside it' => ['https://example.com/faculty', '/faculty-affairs', '/news/', ['url' => '/faculty-affairs/news/']],
    'a source under a path, another site in full' => ['https://example.com/faculty', '/faculty-affairs', 'https://example.com/news/', ['url' => 'https://example.com/news/']],
    'another host' => ['https://example.com', '/health', 'https://example.org/provider/', ['url' => 'https://example.org/provider/']],
    'a host named without a scheme' => ['https://example.com', '/health', '//example.org/provider/', ['url' => '//example.org/provider/']],
    'an anchor' => ['https://example.com', '/health', '#main', ['url' => '#main']],
    'a mail address' => ['https://example.com', '/health', 'mailto:someone@example.com', ['url' => 'mailto:someone@example.com']],
    'a phone number' => ['https://example.com', '/health', 'tel:5015551234', ['url' => 'tel:5015551234']],
    'a file' => ['https://example.com', '/health', 'https://example.com/wp-content/uploads/a.pdf', ['url' => 'https://example.com/wp-content/uploads/a.pdf']],
    'the sign-in page' => ['https://example.com', '/health', '/wp-login.php', ['url' => '/wp-login.php']],
    'the dashboard' => ['https://example.com', '/health', '/wp-admin/', ['url' => '/wp-admin/']],
]);

it('imports custom links by the path of the site the menu goes to, one importer after another', function (): void {
    menuLinkPage('clinic', 'health', 'https://example.com/clinic/');
    $item = static fn (int $id, string $url): string => '<item><title>T</title><category domain="nav_menu" nicename="main"/><wp:post_id>'.$id.'</wp:post_id><wp:post_type>nav_menu_item</wp:post_type><wp:status>publish</wp:status><wp:menu_order>'.$id.'</wp:menu_order>'
        .'<wp:postmeta><wp:meta_key>_menu_item_type</wp:meta_key><wp:meta_value>custom</wp:meta_value></wp:postmeta><wp:postmeta><wp:meta_key>_menu_item_url</wp:meta_key><wp:meta_value>'.$url.'</wp:meta_value></wp:postmeta><wp:postmeta><wp:meta_key>_menu_item_menu_item_parent</wp:meta_key><wp:meta_value>0</wp:meta_value></wp:postmeta></item>';
    $path = (string) tempnam(sys_get_temp_dir(), 'wxr_menulinks_');
    file_put_contents($path, '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/"><channel><wp:base_blog_url>https://example.com</wp:base_blog_url>'.$item(1, '/clinic/').$item(2, 'https://example.com/provider/').'</channel></rss>');
    $parser = new XmlParser;
    $parser->parse($path);
    $output = new BufferedOutput;
    $importer = new NavigationMenuImporter;

    // One importer serves both sites, so what it read for the first must not reach the second
    $importer->importNavigationMenu($parser, 'main', 'health', $output);
    $importer->importNavigationMenu($parser, 'main', 'other', $output);
    unlink($path);

    $targets = static fn (string $site): array => array_map(
        static fn (mixed $branch): mixed => is_array($branch) ? $branch['entry'] ?? $branch['url'] ?? null : null,
        (array) menuLinkTree($site)
    );

    expect($targets('health'))->toBe(['clinic', '/health/provider/'])
        ->and($targets('other'))->toBe(['clinic', '/other/provider/'])
        ->and($output->fetch())->toContain("Created link to entry: 'clinic'")->toContain("Created nav item: '/health/provider/'");
});

it('corrects saved menus once, and only those of a site with imported pages', function (): void {
    menuLinkPage('clinic', 'health', 'https://example.com/clinic/');
    menuLinkPage('hours', 'health', 'https://example.com/hours/');
    menuLinkPage('about', 'health');

    // A post from another WordPress site does not say where the menu is from
    $posts = CollectionFacade::make('posts');
    $posts->sites(['health']);
    $posts->save();
    menuLinkPage('post', 'health', 'https://example.org/post/', 'example.org', 'posts');
    menuLinkPage('news', 'default');
    $before = [
        ['id' => 'a', 'title' => 'Doctors', 'url' => '/provider/', 'children' => [['id' => 'b', 'title' => 'Clinic', 'url' => '/clinic/']]],
        ['id' => 'c', 'title' => 'News', 'url' => '/news/'],
        ['id' => 'd', 'entry' => 'about'],
        ['id' => 'e', 'title' => 'Text'],
    ];
    menuLinkSave('health', $before);
    menuLinkSave('other', [['id' => 'f', 'url' => '/provider/']]);
    Event::fake([NavTreeSaved::class]);
    $left = "Menu link left as it is, the root site has a page at it: /news/\n";

    expect(menuLinkCommand(['--dry-run' => true]))->toBe($left."Dry run, nothing written: 2 menu link(s) corrected.\nDry run, nothing written: 0 link(s) corrected in 0 entries, 0 left with a WordPress address.\n")
        ->and(menuLinkTree('health'))->toBe($before)
        ->and(menuLinkCommand())->toBe($left."2 menu link(s) corrected.\n0 link(s) corrected in 0 entries, 0 left with a WordPress address.\n");

    $after = [
        ['id' => 'a', 'title' => 'Doctors', 'children' => [['id' => 'b', 'title' => 'Clinic', 'entry' => 'clinic']], 'url' => '/health/provider/'],
        ...array_slice($before, 1),
    ];

    $file = menuLinkFile('health');

    expect(menuLinkTree('health'))->toEqual($after)
        ->and(File::get($file))->toContain('/health/provider/')
        ->and(menuLinkTree('other'))->toBe([['id' => 'f', 'url' => '/provider/']]);

    // A comment stays in the file only when the menu is not written again
    File::append($file, "# as it was\n");

    expect(menuLinkCommand())->toBe($left."0 link(s) corrected in 0 entries, 0 left with a WordPress address.\n")
        ->and(menuLinkTree('health'))->toEqual($after)
        ->and(File::get($file))->toContain('# as it was');

    Event::assertNotDispatched(NavTreeSaved::class);
});

it('corrects a saved link from the root of a site whose pages came from two WordPress sites, and finds no entry for it', function (): void {
    menuLinkPage('clinic', 'health', 'https://example.com/clinic/');
    menuLinkPage('lab', 'health', 'https://example.org/lab/', 'example.org');
    menuLinkSave('health', [['id' => 'a', 'url' => '/clinic/'], ['id' => 'b', 'url' => 'https://example.com/provider/']]);

    expect(menuLinkCommand())->toStartWith("1 menu link(s) corrected.\n")
        ->and(menuLinkTree('health'))->toBe([['id' => 'a', 'url' => '/health/clinic/'], ['id' => 'b', 'url' => 'https://example.com/provider/']]);
});

it('moves a link typed in full, even where the root site has a page at it on the same host (#1308)', function (): void {
    menuLinkPage('news', 'default');
    menuLinkPage('clinic', 'health', 'http://localhost/clinic/', 'localhost');
    menuLinkSave('health', [['id' => 'a', 'url' => 'http://localhost/news/']]);

    menuLinkCommand();

    expect(menuLinkTree('health'))->toBe([['id' => 'a', 'url' => '/health/news/']]);
});

it('says nothing about menus when there is none', function (): void {
    $nav = NavFacade::findByHandle('primary_navigation');

    if ($nav instanceof Nav) {
        $nav->delete();
    }

    expect(menuLinkCommand())->toBe("0 link(s) corrected in 0 entries, 0 left with a WordPress address.\n");
});
