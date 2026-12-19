<?php

declare(strict_types=1);

/**
 * The command that writes `wordpress_source` on entries imported before the key existed (#930).
 *
 * Every assertion about an entry reads its file, since that is what the next process sees.
 *
 * @command  php vendor/bin/pest tests/Integration/BackfillWordPressSourceTest.php
 */

use App\Services\BardContentSanitizer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Statamic\Entries\Entry as ConcreteEntry;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Facades\YAML;
use Statamic\Stache\Repositories\EntryRepository;
use Statamic\Stache\Stache;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Backfill\WordPressSourceBackfill;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

// Running any command builds every command the addon registers, and the import command needs a host-app class
if (! class_exists(BardContentSanitizer::class)) {
    require_once __DIR__.'/../Support/IdeStubs/App/Services/BardContentSanitizer.php';
}

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Save an entry.
 *
 * @param  string  $id  The entry id, also its slug
 * @param  array<string, mixed>  $data  Its data, beside a title
 * @param  string  $collection  The collection handle
 * @param  string  $locale  The site
 */
function backfillEntry(string $id, array $data, string $collection = 'pages', string $locale = 'default'): ConcreteEntry
{
    $entry = EntryFacade::make();

    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->id($id);
    $entry->collection($collection);
    $entry->locale($locale);
    $entry->slug($id);
    $entry->data(['title' => $id, ...$data]);
    $entry->save();

    return $entry;
}

/**
 * Read an entry's file.
 *
 * @param  ConcreteEntry  $entry  The entry
 * @return array<mixed> What it holds
 */
function backfillFile(ConcreteEntry $entry): array
{
    $path = $entry->path();

    if (! \is_string($path)) {
        throw new RuntimeException('The entry has no path.');
    }

    return YAML::parse(File::get($path));
}

/**
 * Run the command.
 *
 * @param  array<string, mixed>  $options  Its options
 * @return array{int, string} The exit status and the output
 */
function runBackfill(array $options = ['--site-url' => ['https://uamshealth.com/', 'https://uamshealth.com/northwest/']]): array
{
    $status = Artisan::call('statamic:import:backfill-wordpress-source', $options);

    return [$status, Artisan::output()];
}

beforeEach(function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'health' => ['name' => 'Health', 'locale' => 'en_US', 'url' => '/health/'],
    ]);

    foreach (['pages', 'clinical_locations', 'redirect_domains'] as $handle) {
        $collection = CollectionFacade::make($handle);
        $collection->sites(['default', 'health']);
        $collection->save();
    }
});

it('stamps an entry from its bare id and the longest given site its URL is on, and keeps the bare id', function (): void {
    $root = backfillEntry('root', ['wordpress_post_id' => 10, 'original_wordpress_url' => 'https://uamshealth.com/about/']);
    $sub = backfillEntry('sub', ['wordpress_post_id' => '11', 'original_wordpress_url' => 'https://uamshealth.com/northwest/team/']);
    $home = backfillEntry('home', ['wordpress_post_id' => 12, 'original_wordpress_url' => 'https://uamshealth.com/northwest/']);
    $lookalike = backfillEntry('lookalike', ['wordpress_post_id' => 13, 'original_wordpress_url' => 'https://uamshealth.com/northwest-clinic/'], 'pages', 'health');

    [$status, $output] = runBackfill();

    expect($status)->toBe(0)
        ->and(\trim($output))->toBe('4 stamped, 0 wordpress_post_id removed, 0 unchanged, 0 reported, 0 failed.')
        ->and(backfillFile($root)['wordpress_source'])->toBe(['site' => 'uamshealth.com', 'id' => 10, 'type' => 'post'])
        ->and(backfillFile($root)['wordpress_post_id'])->toBe(10)
        ->and(backfillFile($sub)['wordpress_source'])->toBe(['site' => 'uamshealth.com/northwest', 'id' => 11, 'type' => 'post'])
        ->and(backfillFile($home)['wordpress_source'])->toBe(['site' => 'uamshealth.com/northwest', 'id' => 12, 'type' => 'post'])
        ->and(backfillFile($lookalike)['wordpress_source'])->toBe(['site' => 'uamshealth.com', 'id' => 13, 'type' => 'post']);
});

it('chooses the longest site whatever order the sites are given in', function (): void {
    $sub = backfillEntry('sub', ['wordpress_post_id' => 11, 'original_wordpress_url' => 'https://uamshealth.com/northwest/team/']);

    runBackfill(['--site-url' => ['https://uamshealth.com/northwest', 'https://uamshealth.com']]);

    expect(backfillFile($sub)['wordpress_source'])->toBe(['site' => 'uamshealth.com/northwest', 'id' => 11, 'type' => 'post']);
});

it('takes the site a location already stores over its URL', function (): void {
    $location = backfillEntry('loc', [
        'wordpress_post_id' => 20,
        'wordpress_source_site' => 'stored.example',
        'original_wordpress_url' => 'https://uamshealth.com/location/loc/',
    ], 'clinical_locations');
    $blank = backfillEntry('blank', [
        'wordpress_post_id' => 21,
        'wordpress_source_site' => '',
        'original_wordpress_url' => 'https://uamshealth.com/location/blank/',
    ], 'clinical_locations');

    runBackfill();

    expect(backfillFile($location)['wordpress_source'])->toBe(['site' => 'stored.example', 'id' => 20, 'type' => 'post'])
        ->and(backfillFile($blank)['wordpress_source'])->toBe(['site' => 'uamshealth.com', 'id' => 21, 'type' => 'post']);
});

it('changes nothing on a rerun', function (): void {
    $entry = backfillEntry('root', ['wordpress_post_id' => 10, 'original_wordpress_url' => 'https://uamshealth.com/about/']);
    runBackfill();
    $path = $entry->path();
    $first = File::get(\is_string($path) ? $path : '');

    [$status, $output] = runBackfill();

    expect($status)->toBe(0)
        ->and($output)->toContain('0 stamped, 0 wordpress_post_id removed, 1 unchanged, 0 reported, 0 failed.')
        ->and(File::get(\is_string($path) ? $path : ''))->toBe($first);
});

it('reports each imported entry it cannot stamp, and leaves it as it was', function (): void {
    backfillEntry('no-id', ['original_wordpress_url' => 'https://uamshealth.com/a/'], 'pages', 'health');
    backfillEntry('zero', ['wordpress_post_id' => 0, 'original_wordpress_url' => 'https://uamshealth.com/b/']);
    backfillEntry('suffixed', ['wordpress_post_id' => '34abc', 'original_wordpress_url' => 'https://uamshealth.com/d/']);
    backfillEntry('prefixed', ['wordpress_post_id' => 'redirection-7']);
    $elsewhere = backfillEntry('elsewhere', ['wordpress_post_id' => 33, 'original_wordpress_url' => 'https://other.example/c/']);
    backfillEntry('no-url', ['wordpress_post_id' => 34]);
    backfillEntry('bad-url', ['wordpress_post_id' => 35, 'original_wordpress_url' => 'not an address']);

    [$status, $output] = runBackfill();

    expect($status)->toBe(0)
        ->and($output)->toContain('pages / health / no-id: it has no wordpress_post_id; import it again to stamp it.')
        ->and($output)->toContain('pages / default / zero: its wordpress_post_id is not a WordPress post id.')
        ->and($output)->toContain('pages / default / suffixed: its wordpress_post_id is not a WordPress post id.')
        ->and($output)->toContain('pages / default / prefixed: its wordpress_post_id is not a WordPress post id.')
        ->and($output)->toContain('pages / default / elsewhere: post 33: its original_wordpress_url is on none of the sites given.')
        ->and($output)->toContain('no-url: post 34: its original_wordpress_url is on none of the sites given.')
        ->and($output)->toContain('bad-url: post 35: its original_wordpress_url is on none of the sites given.')
        ->and($output)->toContain('0 stamped, 0 wordpress_post_id removed, 0 unchanged, 7 reported, 0 failed.')
        ->and(backfillFile($elsewhere))->not->toHaveKey('wordpress_source');
});

it('does not count or change an entry no import wrote', function (): void {
    $before = backfillEntry('a-authored', []);
    $imported = backfillEntry('b-imported', ['wordpress_post_id' => 1, 'original_wordpress_url' => 'https://uamshealth.com/b/']);
    $after = backfillEntry('c-authored', []);

    expect(runBackfill()[1])->toContain('1 stamped, 0 wordpress_post_id removed, 0 unchanged, 0 reported, 0 failed.')
        ->and(backfillFile($before))->not->toHaveKey('wordpress_source')
        ->and(backfillFile($imported)['wordpress_source'])->toBe(['site' => 'uamshealth.com', 'id' => 1, 'type' => 'post'])
        ->and(backfillFile($after))->not->toHaveKey('wordpress_source');
});

it('replaces an incomplete key', function (): void {
    $entry = backfillEntry('partial', [
        'wordpress_post_id' => 10,
        'wordpress_source' => ['id' => 10],
        'original_wordpress_url' => 'https://uamshealth.com/about/',
    ]);

    runBackfill();

    expect(backfillFile($entry)['wordpress_source'])->toBe(['site' => 'uamshealth.com', 'id' => 10, 'type' => 'post']);
});

it('drops the bare id once the key is in the file, locations and redirect domain entries included (#990)', function (): void {
    $new = backfillEntry('new', ['wordpress_post_id' => 10, 'original_wordpress_url' => 'https://uamshealth.com/about/']);
    $stamped = backfillEntry('stamped', ['wordpress_post_id' => '11', 'wordpress_source' => ['site' => 'uamshealth.com', 'id' => 11, 'type' => 'post']]);
    $location = backfillEntry('loc', ['wordpress_post_id' => 12, 'original_wordpress_url' => 'https://uamshealth.com/location/loc/'], 'clinical_locations');
    $rule = backfillEntry('rule', ['wordpress_post_id' => '13', 'wordpress_source' => ['site' => 'go.example', 'id' => 13, 'type' => 'post']], 'redirect_domains');
    $options = ['--site-url' => ['https://uamshealth.com'], '--drop-post-id' => true];

    [$status, $output] = runBackfill($options);

    expect($status)->toBe(0)
        ->and($output)->toContain('3 stamped, 4 wordpress_post_id removed, 0 unchanged, 0 reported, 0 failed.')
        ->and(backfillFile($new))->not->toHaveKey('wordpress_post_id')
        ->and(backfillFile($new)['wordpress_source'])->toBe(['site' => 'uamshealth.com', 'id' => 10, 'type' => 'post'])
        ->and(backfillFile($stamped))->not->toHaveKey('wordpress_post_id')
        ->and(backfillFile($location))->not->toHaveKey('wordpress_post_id')
        ->and(backfillFile($location)['wordpress_source'])->toBe(['site' => 'uamshealth.com', 'id' => 12, 'type' => 'post'])
        ->and(backfillFile($rule))->not->toHaveKey('wordpress_post_id')
        ->and(backfillFile($rule)['wordpress_redirect_rule'])->toBe('13')
        ->and(runBackfill($options)[1])->toContain('0 stamped, 0 wordpress_post_id removed, 4 unchanged, 0 reported, 0 failed.');
});

it('marks a redirect domain entry with its rule id, and keeps the bare id until asked (#990)', function (): void {
    $plugin = backfillEntry('a-plugin', ['wordpress_post_id' => 'redirection-7'], 'redirect_domains');
    $post = backfillEntry('b-post', ['wordpress_post_id' => '13'], 'redirect_domains');
    $marked = backfillEntry('c-marked', ['wordpress_redirect_rule' => 'pretty-links-4'], 'redirect_domains');
    $authored = backfillEntry('d-authored', ['source' => '/by-hand'], 'redirect_domains');
    $options = ['--site-url' => ['https://uamshealth.com'], '--drop-post-id' => true];

    expect(runBackfill([...$options, '--dry-run' => true])[1])->toContain('2 stamped, 2 wordpress_post_id removed, 1 unchanged, 0 reported, 0 failed.')
        ->and(backfillFile($plugin))->not->toHaveKey('wordpress_redirect_rule')
        ->and(runBackfill()[1])->toContain('2 stamped, 0 wordpress_post_id removed, 1 unchanged, 0 reported, 0 failed.')
        ->and(backfillFile($plugin)['wordpress_redirect_rule'])->toBe('redirection-7')
        ->and(backfillFile($plugin)['wordpress_post_id'])->toBe('redirection-7')
        ->and(backfillFile($plugin))->not->toHaveKey('wordpress_source')
        ->and(backfillFile($post)['wordpress_redirect_rule'])->toBe('13')
        ->and(runBackfill()[1])->toContain('0 stamped, 0 wordpress_post_id removed, 3 unchanged, 0 reported, 0 failed.')
        ->and(runBackfill($options)[1])->toContain('0 stamped, 2 wordpress_post_id removed, 1 unchanged, 0 reported, 0 failed.')
        ->and(backfillFile($plugin))->not->toHaveKey('wordpress_post_id')
        ->and(backfillFile($plugin)['wordpress_redirect_rule'])->toBe('redirection-7')
        ->and(backfillFile($marked)['wordpress_redirect_rule'])->toBe('pretty-links-4')
        ->and(backfillFile($authored))->not->toHaveKey('wordpress_redirect_rule');
});

it('reports a redirect domain entry whose ids it cannot use, and leaves it as it was (#990)', function (int|string $postId, ?string $rule, string $problem): void {
    $data = ['wordpress_post_id' => $postId, ...($rule === null ? [] : ['wordpress_redirect_rule' => $rule])];
    $entry = backfillEntry('rule', $data, 'redirect_domains');
    $before = backfillFile($entry);

    [$status, $output] = runBackfill(['--site-url' => ['https://uamshealth.com'], '--drop-post-id' => true]);

    expect($status)->toBe(0)
        ->and($output)->toContain("redirect_domains / default / rule: {$problem}.")
        ->and($output)->toContain('0 stamped, 0 wordpress_post_id removed, 0 unchanged, 1 reported, 0 failed.')
        ->and(backfillFile($entry))->toBe($before);
})->with([
    'a blank id' => ['', null, 'its wordpress_post_id names no redirect rule'],
    'an id that is not text' => [13, null, 'its wordpress_post_id names no redirect rule'],
    'another rule' => ['13', '14', 'its wordpress_redirect_rule does not match its wordpress_post_id; both were kept'],
]);

it('keeps a bare id the key does not carry', function (int $id, string $type): void {
    $source = ['site' => 'uamshealth.com', 'id' => $id, 'type' => $type];
    $entry = backfillEntry('mismatch', ['wordpress_post_id' => 10, 'wordpress_source' => $source]);

    [$status, $output] = runBackfill(['--site-url' => ['https://uamshealth.com'], '--drop-post-id' => true]);

    expect($status)->toBe(0)
        ->and($output)->toContain("its wordpress_source names {$type} {$id}, which its wordpress_post_id does not match; both were kept.")
        ->and($output)->toContain('1 reported')
        ->and(backfillFile($entry)['wordpress_post_id'])->toBe(10)
        ->and(backfillFile($entry)['wordpress_source'])->toBe($source);
})->with([
    'another id' => [99, 'post'],
    'a term' => [10, 'term'],
]);

it('writes nothing in a dry run, and reports what it would do', function (): void {
    $entry = backfillEntry('root', ['wordpress_post_id' => 10, 'original_wordpress_url' => 'https://uamshealth.com/about/']);

    [$status, $output] = runBackfill(['--site-url' => ['https://uamshealth.com'], '--drop-post-id' => true, '--dry-run' => true]);

    expect($status)->toBe(0)
        ->and($output)->toContain('Dry run, nothing written: 1 stamped, 1 wordpress_post_id removed, 0 unchanged, 0 reported, 0 failed.')
        ->and(backfillFile($entry))->not->toHaveKey('wordpress_source')
        ->and(backfillFile($entry)['wordpress_post_id'])->toBe(10);
});

it('raises no save events, so no listener changes the entry', function (): void {
    backfillEntry('root', ['wordpress_post_id' => 10, 'original_wordpress_url' => 'https://uamshealth.com/about/']);
    $saves = 0;
    Event::listen(EntrySaving::class, function () use (&$saves): void {
        $saves++;
    });

    runBackfill(['--site-url' => ['https://uamshealth.com'], '--drop-post-id' => true]);

    expect($saves)->toBe(0);
});

it('refuses to run without a usable site address', function (array $urls, string $message): void {
    $entry = backfillEntry('loc', ['wordpress_post_id' => 10, 'wordpress_source_site' => 'uamshealth.com']);

    [$status, $output] = runBackfill(['--site-url' => $urls]);

    expect($status)->toBe(1)
        ->and($output)->toContain($message)
        ->and($output)->not->toContain('stamped')
        ->and(backfillFile($entry))->not->toHaveKey('wordpress_source');
})->with([
    'none' => [[], 'Give the address of every WordPress site'],
    'no host' => [['https://uamshealth.com', 'northwest'], 'Each --site-url must be a full address'],
]);

it('carries on past an entry it cannot write, and exits non-zero', function (): void {
    $broken = backfillEntry('a-broken', ['wordpress_post_id' => 10, 'original_wordpress_url' => 'https://uamshealth.com/a/']);
    $fine = backfillEntry('b-fine', ['wordpress_post_id' => 11, 'original_wordpress_url' => 'https://uamshealth.com/b/']);

    // A repository that refuses one entry, as a file that cannot be written does
    EntryFacade::swap(new class(app(Stache::class)) extends EntryRepository
    {
        /**
         * {@inheritDoc}
         *
         * @param  mixed  $entry  The entry to save
         */
        public function save($entry): void
        {
            if ($entry instanceof ConcreteEntry && $entry->id() === 'a-broken') {
                throw new RuntimeException('The disk is full');
            }

            parent::save($entry);
        }
    });

    [$status, $output] = runBackfill(['--site-url' => ['https://uamshealth.com'], '--drop-post-id' => true]);

    expect($status)->toBe(1)
        ->and($output)->toContain('pages / default / a-broken: it could not be written: The disk is full.')
        ->and($output)->toContain('1 stamped, 1 wordpress_post_id removed, 0 unchanged, 0 reported, 1 failed.')
        ->and(backfillFile($broken)['wordpress_post_id'])->toBe(10)
        ->and(backfillFile($fine)['wordpress_source'])->toBe(['site' => 'uamshealth.com', 'id' => 11, 'type' => 'post']);
});

it('keeps the bare id when the file does not hold the key', function (?string $path): void {
    // An entry whose save reaches no file, as one a storage driver silently refuses
    $entry = new class($path) extends ConcreteEntry
    {
        public function __construct(private readonly ?string $file)
        {
            parent::__construct();
        }

        /**
         * @return bool Always true, though nothing is written
         */
        public function saveQuietly()
        {
            return true;
        }

        /**
         * @return ?string The file given
         */
        public function path()
        {
            return $this->file;
        }
    };
    $entry->collection('pages');

    if ($path !== null) {
        File::put($path, "---\ntitle: Old\nwordpress_post_id: 10\n---\n");
    }

    $entry->data(['wordpress_post_id' => 10, 'original_wordpress_url' => 'https://uamshealth.com/a/']);

    $result = new WordPressSourceBackfill(['uamshealth.com'], true, false)->backfill($entry);

    if ($path !== null) {
        File::delete($path);
    }

    expect($result?->failed)->toBeTrue()
        ->and($result?->stamped)->toBeFalse()
        ->and($result?->problem)->toBe('its file does not hold the wordpress_source written to it')
        ->and($entry->get('wordpress_post_id'))->toBe(10);
})->with([
    'a file without the key' => [\sys_get_temp_dir().'/backfill-930-entry.md'],
    'no file' => [null],
]);
