<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\Schema\Blueprint as SchemaBlueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Statamic\Assets\AssetContainer as ConcreteAssetContainer;
use Statamic\Contracts\Assets\AssetContainer as AssetContainerContract;
use Statamic\Entries\Entry as ConcreteEntry;
use Statamic\Events\EntrySaved;
use Statamic\Events\StacheCleared;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Blink;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Fieldset;
use Statamic\Facades\Glide;
use Statamic\Facades\Path;
use Statamic\Facades\Stache;
use Statamic\Fields\BlueprintRepository;
use Statamic\Filesystem\FlysystemAdapter;
use Statamic\Globals\GlobalSet as ConcreteGlobalSet;
use Statamic\Stache\Stores\BasicStore;
use Statamic\Stache\Stores\Store;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\GravityForms\FormBlueprintCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentRoot;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\VerificationWorkspace;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\TemporaryFileRegistry;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Tests the `--verify` run of `statamic:import:wordpress` end to end on a real filesystem.
 *
 * The stores sit in the test's own directory and the Stache cache is file-backed, so a run
 * that reached the "host" directories, or that kept a path from the host's cached index, is
 * caught by a hash of those directories rather than by a stand-in.
 *
 * @command  php vendor/bin/pest tests/Integration/ImportWordPressVerificationRunTest.php
 */
beforeEach(function (): void {
    config([
        'wordpress-import.measure_filesize' => false,
        'filesystems.disks.verify_assets' => ['driver' => 'local', 'root' => verifyDiskRoot()],
        'cache.stores.verify_file' => ['driver' => 'file', 'path' => verifyDiskRoot().'-cache'],
        'statamic.stache.cache_store' => 'verify_file',
    ]);

    File::ensureDirectoryExists(verifyDiskRoot());
    \file_put_contents(verifyDiskRoot().'/kept.txt', 'an asset already on the disk');

    verifyContainer('verify', 'verify_assets');

    Collection::make('redirect_domains')->save();

    $global = new ConcreteGlobalSet;
    $global->handle('redirects');
    $global->sites(['default']);
    $global->save();

    // An entry this run updates, so the path index the host's cache holds is written through
    $existing = Entry::make();
    \assert($existing instanceof ConcreteEntry);
    $existing->collection('redirect_domains');
    $existing->locale('default');
    $existing->data(['title' => 'go.uams.edu/give', 'host' => 'go.uams.edu', 'source' => '/give', 'wordpress_post_id' => '11']);
    $existing->save();

    // Warm the file-backed index, as a host's cache holds it before a command starts
    Stache::warm();
});

afterEach(function (): void {
    File::deleteDirectory(verifyDiskRoot());
    File::deleteDirectory(verifyDiskRoot().'-cache');
    TemporaryFileRegistry::sweep();
});

/**
 * A model on a connection of its own, as the host's asset model is.
 */
class VerifyRow extends Model
{
    /**
     * @var string|UnitEnum|null The connection
     */
    protected $connection = 'verify_assets';
}

/**
 * A store that can misreport its directory or fail to clear, as an add-on's store could.
 */
class VerifyProbeStore extends BasicStore
{
    /**
     * @var ?Closure(string): string What the store says its directory is, given the true one
     */
    public ?Closure $reports = null;

    /**
     * @var bool Whether the next clear fails
     */
    public bool $failsToClear = false;

    /**
     * The store's key.
     */
    public function key(): string
    {
        return 'verify-probe';
    }

    /**
     * Build an item, which this store never holds.
     *
     * @param  mixed  $path  The file's path
     * @param  mixed  $contents  The file's contents
     */
    public function makeItemFromFile($path, $contents): null
    {
        return null;
    }

    /**
     * Read or set the directory.
     *
     * @param  ?string  $directory  The new directory
     * @return ($directory is null ? string : static) The directory, or the store when one was given
     */
    public function directory($directory = null)
    {
        if (\func_num_args() > 0) {
            parent::directory($directory);

            return $this;
        }

        /** @var string $held */
        $held = $this->directory;

        return $this->reports instanceof Closure ? ($this->reports)($held) : $held;
    }

    /**
     * Clear the store, unless it is set to fail.
     */
    public function clear(): void
    {
        if ($this->failsToClear) {
            throw new RuntimeException('the probe would not clear');
        }

        parent::clear();
    }
}

/**
 * The path of the first file a store holds.
 *
 * @param  Store  $store  The store
 */
function verifyFirstPath(Store $store): string
{
    $paths = $store->paths();
    \assert($paths instanceof Illuminate\Support\Collection);
    $path = $paths->first();

    return \is_string($path) ? $path : '';
}

/**
 * Register a probe store in a directory of its own.
 */
function verifyProbeStore(): VerifyProbeStore
{
    $store = new VerifyProbeStore;
    $store->directory(verifyDiskRoot().'/probe');
    Stache::registerStore($store);

    return $store;
}

/**
 * The root of the disk behind the test's asset container.
 */
function verifyDiskRoot(): string
{
    return \rtrim(Path::tidy(\sys_get_temp_dir()), '/').'/wordpress-importer-verify-disk-'.\getmypid();
}

/**
 * Save an asset container on a disk.
 *
 * @param  string  $handle  The container handle
 * @param  string  $disk  The disk handle
 */
function verifyContainer(string $handle, string $disk): void
{
    $container = AssetContainer::make($handle);
    \assert($container instanceof ConcreteAssetContainer);

    $container->disk($disk);
    $container->save();
}

/**
 * A hash of every file a run could change, keyed by path.
 *
 * @return array<string, string>
 */
function verifyListing(): array
{
    $listing = [];

    foreach ([\dirname(ContentRoot::collections()), verifyDiskRoot(), verifyDiskRoot().'-cache'] as $directory) {
        foreach (File::allFiles($directory, true) as $file) {
            $listing[Path::tidy($file->getPathname())] = (string) \sha1_file($file->getPathname());
        }
    }

    \ksort($listing);

    return $listing;
}

/**
 * Write a redirect domain export of one rule that updates and one that creates.
 *
 * @return string The export's path
 */
function verifyExport(): string
{
    $meta = static fn (string $key, string $value): string => '<wp:postmeta><wp:meta_key><![CDATA['.$key.']]></wp:meta_key>'
        .'<wp:meta_value><![CDATA['.$value.']]></wp:meta_value></wp:postmeta>';

    $rule = static fn (string $id, string $source): string => '<item><title><![CDATA['.$source.']]></title>'
        .'<wp:post_id>'.$id.'</wp:post_id><wp:status><![CDATA[publish]]></wp:status><wp:menu_order>0</wp:menu_order>'
        .'<wp:post_type><![CDATA[redirect_rule]]></wp:post_type>'
        .$meta('_redirect_rule_from', $source)
        .$meta('_redirect_rule_to', 'https://new.test'.$source)
        .$meta('_redirect_rule_status_code', '301')
        .$meta('_redirect_rule_from_regex', '0')
        .'</item>';

    $path = TemporaryFileRegistry::create('verification_run_', '.xml');

    \file_put_contents($path, '<?xml version="1.0" encoding="UTF-8"?>'
        .'<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/">'
        .'<channel><title>Site</title><link>https://go.uams.edu</link><wp:wxr_version>1.2</wp:wxr_version>'
        .'<wp:base_site_url>https://go.uams.edu</wp:base_site_url><wp:base_blog_url>https://go.uams.edu</wp:base_blog_url>'
        .$rule('11', '/give').$rule('12', '/news')
        .'</channel></rss>');

    return $path;
}

/**
 * Run the command with no terminal attached.
 *
 * @param  bool  $verify  Whether to pass `--verify`
 * @return array{0: int, 1: string} The exit code and the output
 */
function verifyRun(bool $verify): array
{
    $output = new BufferedOutput;

    $status = Artisan::call('statamic:import:wordpress', \array_merge(
        ['file' => verifyExport(), '--content-type' => 'redirect_rule', '--no-interaction' => true],
        $verify ? ['--verify' => true] : []
    ), $output);

    return [$status, $output->fetch()];
}

/**
 * The output's lines that report what the run stored.
 *
 * @param  string  $output  The command's output
 * @return list<string>
 */
function verifyCounts(string $output): array
{
    $counts = [];

    foreach (\explode("\n", \str_replace("\r", '', $output)) as $line) {
        if (str_starts_with($line, 'Redirect domain ')) {
            $counts[] = $line;
        }
    }

    return $counts;
}

it('prints what a run would store and leaves the directories unchanged', function (): void {
    $before = verifyListing();

    [$status, $output] = verifyRun(true);

    expect($status)->toBe(0)
        ->and($output)->toContain("Verification run: writing to a temporary copy. This application's content and assets will not change.")
        ->and($output)->toContain('Redirect domain go.uams.edu: 1 created, 1 updated, 0 disabled, 0 unpublished skipped, 0 shadowed.')
        ->and($output)->toContain('Redirect domain go.uams.edu: 2 imported entries stored.')
        ->and($output)->toContain('Skipping search index rebuild')
        ->and($output)->not->toContain('Laravel cache cleared.')
        ->and($output)->toContain('the temporary copy was removed')
        ->and(verifyListing())->toBe($before);
});

it('changes the directories without the option, which is what the comparison detects', function (): void {
    $before = verifyListing();

    verifyRun(false);

    expect(verifyListing())->not->toBe($before);
});

it('prints the counts a real run prints on the same input', function (): void {
    [, $verified] = verifyRun(true);
    [, $real] = verifyRun(false);

    expect(verifyCounts($verified))->toHaveCount(2)
        ->and(verifyCounts($verified))->toBe(verifyCounts($real));
});

it('reports the podcast speaker mappings a provider run would add, and writes none (#1265)', function (): void {
    config(['uams_health_talk.speaker_mappings' => ['global' => 'speakers', 'site' => 'default']]);
    Collection::make('people')->save();

    $global = new ConcreteGlobalSet;
    $global->handle('speakers');
    $global->sites(['default']);
    $global->save();

    $export = TemporaryFileRegistry::create('verification_provider_', '.xml');
    \file_put_contents($export, '<?xml version="1.0" encoding="UTF-8"?>'
        .'<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/">'
        .'<channel><title>Site</title><link>https://uamshealth.com</link><wp:wxr_version>1.2</wp:wxr_version>'
        .'<wp:base_site_url>https://uamshealth.com</wp:base_site_url><wp:base_blog_url>https://uamshealth.com</wp:base_blog_url>'
        .'<item><title>Lowry Barnes</title><link>https://uamshealth.com/provider/barnes/</link><wp:post_id>21</wp:post_id>'
        .'<wp:post_name>barnes</wp:post_name><wp:status>publish</wp:status><wp:post_type>provider</wp:post_type>'
        .'<wp:postmeta><wp:meta_key>physician_podcast_name</wp:meta_key><wp:meta_value>Barnes, C. Lowry</wp:meta_value></wp:postmeta></item>'
        .'</channel></rss>');

    $run = static function (array $options) use ($export): string {
        $output = new BufferedOutput;
        Artisan::call('statamic:import:wordpress', ['file' => $export, '--content-type' => 'provider', '--no-interaction' => true, ...$options], $output);

        return $output->fetch();
    };
    $before = verifyListing();
    $line = 'Podcast speaker mappings: 1 added, 0 unmapped row(s) set to the imported person.';

    expect($run(['--verify' => true]))->toContain($line)
        ->and(verifyListing())->toBe($before)
        ->and($run([]))->toContain($line)
        ->and(verifyListing())->not->toBe($before);
});

it('leaves the directories unchanged when the run fails partway', function (): void {
    $before = verifyListing();
    /** @var list<string> $savedTo */
    $savedTo = [];

    Event::listen(EntrySaved::class, function (EntrySaved $event) use (&$savedTo): void {
        $entry = $event->entry;
        \assert($entry instanceof ConcreteEntry);

        $path = $entry->path();
        $savedTo[] = \is_string($path) ? $path : '';

        // The second save fails, so the first has reached the workspace
        if (\count($savedTo) === 2) {
            throw new RuntimeException('the source failed mid-run');
        }
    });

    expect(fn (): array => verifyRun(true))->toThrow(RuntimeException::class, 'the source failed mid-run')
        ->and($savedTo)->toHaveCount(2)
        ->and($savedTo[0])->toContain('wordpress-import-verify-')
        ->and(\is_dir(\dirname($savedTo[0])))->toBeFalse()
        ->and(verifyListing())->toBe($before);
});

it('names the temporary copy it could not remove, so it can be deleted by hand', function (): void {
    // Only the workspace's own removal fails; every other directory is removed as usual
    $real = new Filesystem;
    File::partialMock()->shouldReceive('deleteDirectory')->andReturnUsing(
        static fn (string $directory, bool $preserve = false): bool => \str_contains($directory, 'wordpress-import-verify-')
            ? false
            : $real->deleteDirectory($directory, $preserve)
    );

    [$status, $output] = verifyRun(true);
    $matched = \preg_match("/Verification run: the temporary copy at '([^']+)' could not be removed\\. Delete it by hand\\./", $output, $match);
    $left = $matched === 1 ? $match[1] : '';

    try {
        expect($status)->toBe(0)
            ->and($left)->toContain('wordpress-import-verify-')
            ->and(\is_dir($left))->toBeTrue()
            ->and($output)->not->toContain('the temporary copy was removed');
    } finally {
        // The copy is the test's to remove, since the run could not
        if ($left !== '') {
            $real->deleteDirectory($left);
        }
    }
});

it('puts every location and setting back when the run ends', function (): void {
    $directories = Stache::stores()->map(fn ($store) => $store->directory())->all();
    $blueprints = Blueprint::directory();
    $fieldsets = Fieldset::directory();
    $forms = config('statamic.forms.forms');
    $cache = config('cache.default');

    verifyRun(true);

    expect(Stache::stores()->map(fn ($store) => $store->directory())->all())->toBe($directories)
        ->and(Blueprint::directory())->toBe($blueprints)
        ->and(Fieldset::directory())->toBe($fieldsets)
        ->and(config('statamic.forms.forms'))->toBe($forms)
        ->and(config('statamic.stache.cache_store'))->toBe('verify_file')
        ->and(config('cache.default'))->toBe($cache)
        ->and(config('filesystems.disks.verify_assets.root'))->toBe(verifyDiskRoot());
});

it('refuses an asset disk it cannot copy, and imports nothing', function (): void {
    config(['filesystems.disks.verify_assets' => ['driver' => 's3', 'bucket' => 'b']]);
    $before = verifyListing();

    [$status, $output] = verifyRun(true);

    expect($status)->toBe(1)
        ->and($output)->toContain("The verification run was refused: The asset disk 'verify_assets' is not a local disk")
        ->and($output)->toContain('Nothing was imported.')
        ->and($output)->not->toContain('Redirect domain')
        ->and(verifyListing())->toBe($before);
});

it('turns off what would act on the host later, and back on afterwards', function (): void {
    $presets = 'statamic.assets.image_manipulation.generate_presets_on_upload';

    config([
        'statamic.git.enabled' => true,
        'statamic.git.automatic' => true,
        $presets => true,
        'queue.default' => 'redis',
    ]);

    $workspace = VerificationWorkspace::enter();
    $during = [config('statamic.git.automatic'), config($presets), config('queue.default')];
    $workspace->leave();

    expect($during)->toBe([false, false, 'sync'])
        ->and(config('statamic.git.automatic'))->toBeTrue()
        ->and(config($presets))->toBeTrue()
        ->and(config('queue.default'))->toBe('redis');
});

it('does not take a dataless entry the host already has for one the run made', function (): void {
    $file = ContentRoot::collections().'/redirect_domains/default/already-here.md';
    File::ensureDirectoryExists(\dirname($file));
    \file_put_contents($file, "---\nid: already-here\n---\n");

    // A copy takes the current time, so this puts it in a later second than a stamp taken
    // before the workspace was set up, which a large site reaches without help
    Event::listen(TransactionBeginning::class, function (): void {
        \usleep(1_100_000);
    });

    [$status, $output] = verifyRun(true);

    expect($status)->toBe(0)
        ->and($output)->not->toContain('dataless entry file')
        ->and(\is_file($file))->toBeTrue();
});

it('sends the image cache to the copy and leaves the host cache as it was', function (): void {
    config(['cache.stores.glide' => ['driver' => 'file', 'path' => verifyDiskRoot().'-glide']]);
    Glide::cacheStore()->put('host-key', 'kept');
    $setting = config('statamic.assets.image_manipulation.cache');

    $workspace = VerificationWorkspace::enter();
    $during = Glide::cacheStore()->get('host-key');
    Glide::cacheStore()->put('run-key', 'dropped');
    Glide::cacheDisk()->put('derivative.jpg', 'written during the run');
    $reached = \is_file($workspace->root().'/image-cache/derivative.jpg');
    $workspace->leave();

    expect($during)->toBeNull()
        ->and($reached)->toBeTrue()
        ->and(Glide::cacheStore()->get('host-key'))->toBe('kept')
        ->and(Glide::cacheStore()->get('run-key'))->toBeNull()
        ->and(config('statamic.assets.image_manipulation.cache'))->toBe($setting);

    File::deleteDirectory(verifyDiskRoot().'-glide');
});

it('does nothing the second time it is left', function (): void {
    $workspace = VerificationWorkspace::enter();
    $workspace->leave();

    config(['statamic.stache.cache_store' => 'set-after-leaving']);
    $blueprints = Blueprint::directory().'-set-after-leaving';
    Blueprint::setDirectory($blueprints);
    $second = $workspace->leave();

    expect($second)->toBeTrue()
        ->and(config('statamic.stache.cache_store'))->toBe('set-after-leaving')
        ->and(Blueprint::directory())->toBe($blueprints);

    config(['statamic.stache.cache_store' => 'verify_file']);
});

it('leaves the store that has no directory alone', function (): void {
    // Statamic registers `assets` with no directory and tidies it to '/', which prefixes
    // every absolute path on macOS and Linux; the test case's fake directory hides that
    $store = Stache::store('assets');
    \assert($store instanceof Store);
    $store->directory(null);

    $workspace = VerificationWorkspace::enter();
    $moved = $store->directory();
    $workspace->leave();

    expect($moved)->toBe('/');
});

it('rolls back what a run writes to the database', function (): void {
    Schema::create('verify_rows', function (SchemaBlueprint $table): void {
        $table->string('value');
    });

    Event::listen(EntrySaved::class, function (): void {
        DB::table('verify_rows')->insert(['value' => 'saved']);
    });

    verifyRun(true);
    $afterVerification = DB::table('verify_rows')->count();

    verifyRun(false);

    expect($afterVerification)->toBe(0)
        ->and(DB::table('verify_rows')->count())->toBeGreaterThan(0);
});

it('holds the connection behind an Eloquent repository, and releases it', function (): void {
    config([
        'database.connections.verify_assets' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'statamic.eloquent-driver.assets' => ['driver' => 'eloquent', 'model' => VerifyRow::class],
        'statamic.eloquent-driver.terms' => ['driver' => 'eloquent', 'model' => VerifyRow::class],
        'statamic.eloquent-driver.entries' => ['driver' => 'file', 'model' => 'Not\A\Model'],
    ]);

    $workspace = VerificationWorkspace::enter();
    $during = DB::connection('verify_assets')->transactionLevel();
    $workspace->leave();

    expect($during)->toBe(1)
        ->and(DB::connection('verify_assets')->transactionLevel())->toBe(0);
});

it('moves the directory the host dual-writes asset metadata to', function (): void {
    File::ensureDirectoryExists(verifyDiskRoot().'-metadata');
    \file_put_contents(verifyDiskRoot().'-metadata/1.yml', 'alt: kept');
    config(['asset_metadata.yaml_directory' => verifyDiskRoot().'-metadata']);

    $workspace = VerificationWorkspace::enter();
    $during = config()->string('asset_metadata.yaml_directory');
    $copied = \file_get_contents($during.'/1.yml');
    $workspace->leave();

    expect(\str_starts_with($during, $workspace->root()))->toBeTrue()
        ->and($copied)->toBe('alt: kept')
        ->and(config('asset_metadata.yaml_directory'))->toBe(verifyDiskRoot().'-metadata');

    File::deleteDirectory(verifyDiskRoot().'-metadata');
});

it('sends an upload through a container to the copy', function (): void {
    $workspace = VerificationWorkspace::enter();
    $during = AssetContainer::findByHandle('verify');
    \assert($during instanceof ConcreteAssetContainer);
    $disk = $during->disk();
    \assert($disk instanceof FlysystemAdapter);
    $disk->put('uploaded.txt', 'written during the run');
    $copy = config()->string('filesystems.disks.verify_assets.root').'/uploaded.txt';
    $reached = \is_file($copy);
    $workspace->leave();

    expect($reached)->toBeTrue()
        ->and(\is_file(verifyDiskRoot().'/uploaded.txt'))->toBeFalse();
});

it('reports a copy that fails with a PHP warning as a refusal', function (): void {
    $calls = 0;

    Storage::shouldReceive('forgetDisk')->andReturnUsing(function () use (&$calls): void {
        if (++$calls === 1) {
            throw new ErrorException('copy(): Permission denied');
        }
    });

    try {
        VerificationWorkspace::enter();
        $thrown = null;
    } catch (RuntimeException $runtimeException) {
        $thrown = $runtimeException;
    }

    expect($thrown?->getMessage())->toBe('copy(): Permission denied')
        ->and($thrown?->getCode())->toBe(0)
        ->and($thrown?->getPrevious())->toBeInstanceOf(ErrorException::class);
});

it('passes any other failure of the setup on as it is', function (): void {
    $failure = new LogicException('a mistake in the code');
    $calls = 0;

    Storage::shouldReceive('forgetDisk')->andReturnUsing(function () use (&$calls, $failure): void {
        if (++$calls === 1) {
            throw $failure;
        }
    });

    try {
        VerificationWorkspace::enter();
        $thrown = null;
    } catch (Throwable $throwable) {
        $thrown = $throwable;
    }

    expect($thrown)->toBe($failure);
});

it('puts everything back when the setup fails partway', function (): void {
    $directories = Stache::stores()->map(fn ($store) => $store->directory())->all();
    $calls = 0;

    Storage::shouldReceive('forgetDisk')->andReturnUsing(function () use (&$calls): void {
        if (++$calls === 1) {
            throw new RuntimeException('the disk would not move');
        }
    });

    expect(fn (): VerificationWorkspace => VerificationWorkspace::enter())->toThrow(RuntimeException::class, 'the disk would not move')
        ->and(Stache::stores()->map(fn ($store) => $store->directory())->all())->toBe($directories)
        ->and(config('statamic.stache.cache_store'))->toBe('verify_file')
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('still deletes the copy and restores when the final clear fails', function (): void {
    $workspace = VerificationWorkspace::enter();

    Event::listen(StacheCleared::class, function (): void {
        throw new RuntimeException('the clear failed');
    });
    Log::shouldReceive('warning')->once()->with('Verification workspace: the Stache could not be cleared: the clear failed');

    expect($workspace->leave())->toBeTrue()
        ->and(\is_dir($workspace->root()))->toBeFalse()
        ->and(config('statamic.stache.cache_store'))->toBe('verify_file');
});

it('removes a nested disk with the disk that holds it, sharing one copy', function (): void {
    config(['filesystems.disks.verify_nested' => ['driver' => 'local', 'root' => verifyDiskRoot().'/nested']]);
    File::ensureDirectoryExists(verifyDiskRoot().'/nested');
    \file_put_contents(verifyDiskRoot().'/nested/inner.txt', 'held by both disks');

    verifyContainer('verify_nested', 'verify_nested');

    $workspace = VerificationWorkspace::enter();
    $root = $workspace->root();
    $outer = config()->string('filesystems.disks.verify_assets.root');
    $inner = config()->string('filesystems.disks.verify_nested.root');

    try {
        expect($inner)->toBe($outer.'/nested')
            ->and(\file_get_contents($inner.'/inner.txt'))->toBe('held by both disks');
    } finally {
        $removed = $workspace->leave();
    }

    expect($removed)->toBeTrue()
        ->and(\is_dir($root))->toBeFalse();
});

it('names the workspace with one separator when the temporary directory ends in one', function (string $trailing): void {
    // PHP's fallback temporary directory on macOS is `/var/tmp/`, and a doubled separator in the
    // root made every copied directory read as outside the workspace (#404)
    $parent = verifyDiskRoot().'-parent';
    File::ensureDirectoryExists($parent);

    try {
        $workspace = VerificationWorkspace::enter($parent.$trailing);
        $root = $workspace->root();
        $assets = config()->string('filesystems.disks.verify_assets.root');
        $removed = $workspace->leave();

        expect($root)->toStartWith($parent.'/wordpress-import-verify-')
            ->and(\substr_count($root, '//'))->toBe(0)
            ->and($assets)->toStartWith($root.'/')
            ->and($removed)->toBeTrue();
    } finally {
        File::deleteDirectory($parent);
    }
})->with([
    'no trailing separator' => [''],
    'a trailing separator' => ['/'],
    'two trailing separators' => ['//'],
]);

/**
 * Give the host a list of blueprint directories, as `statamic.system.blueprints_path` allows.
 *
 * @param  array<string, string>  $directories  The directories, keyed by namespace
 */
function verifyBlueprintDirectories(array $directories): void
{
    config(['statamic.system.blueprints_path' => $directories]);
    resolve(BlueprintRepository::class)->setDirectories($directories);
}

/**
 * Where a blueprint namespace is stored now.
 *
 * @param  string  $namespace  The namespace
 * @return string The directory
 */
function verifyBlueprintDirectory(string $namespace): string
{
    /** @var string $directory */
    $directory = resolve(BlueprintRepository::class)->namespaceDirectory($namespace);

    return $directory;
}

describe('a host with a directory of its own for form blueprints (#1375)', function (): void {
    dataset('form blueprint directories', [
        'inside the forms directory' => ['forms/blueprints'],
        'beside the other blueprints' => ['form-blueprints'],
        'inside the blueprints directory' => ['blueprints/of-forms'],
    ]);

    it('reads and writes the copy of that directory, and puts it back', function (string $path): void {
        $default = Blueprint::directory();
        $forms = Path::tidy(\dirname($default).'/'.$path);
        $creator = new FormBlueprintCreator;

        // The form directory first, or Statamic takes one inside the default directory for part of that
        verifyBlueprintDirectories(['forms' => $forms, 'default' => $default]);
        $creator->createBasicBlueprint('kept_form', 'Kept');
        $saved = (string) \file_get_contents($forms.'/kept_form.yaml');

        $workspace = VerificationWorkspace::enter();

        try {
            $copy = verifyBlueprintDirectory('forms');
            $found = $creator->blueprintExists('kept_form');
            \file_put_contents($copy.'/kept_form.yaml', 'title: Changed');
            $creator->createBasicBlueprint('new_form', 'New');

            expect($copy)->toStartWith($workspace->root().'/')
                ->and(Blueprint::directory())->toStartWith($workspace->root().'/')
                ->and($found)->toBeTrue()
                ->and(\is_file($copy.'/new_form.yaml'))->toBeTrue();
        } finally {
            $workspace->leave();
        }

        expect(verifyBlueprintDirectory('forms'))->toBe($forms)
            ->and(Blueprint::directory())->toBe($default)
            ->and(\file_get_contents($forms.'/kept_form.yaml'))->toBe($saved)
            ->and(\is_file($forms.'/new_form.yaml'))->toBeFalse();
    })->with('form blueprint directories');

    it('keeps one copy of a directory inside the forms directory', function (): void {
        $default = Blueprint::directory();
        verifyBlueprintDirectories(['default' => $default, 'forms' => \dirname($default).'/forms/blueprints']);

        $workspace = VerificationWorkspace::enter();
        $nested = verifyBlueprintDirectory('forms');
        $forms = config()->string('statamic.forms.forms');
        $workspace->leave();

        expect($nested)->toBe($forms.'/blueprints');
    });

    it('puts every directory back when the setup fails partway', function (): void {
        $default = Blueprint::directory();
        $forms = Path::tidy(\dirname($default).'/form-blueprints');
        verifyBlueprintDirectories(['default' => $default, 'forms' => $forms]);

        // The disks move after the blueprints
        $calls = 0;
        $moved = '';
        Storage::shouldReceive('forgetDisk')->andReturnUsing(function () use (&$calls, &$moved): void {
            if (++$calls === 1) {
                $moved = verifyBlueprintDirectory('forms');

                throw new RuntimeException('the disk would not move');
            }
        });

        expect(fn (): VerificationWorkspace => VerificationWorkspace::enter())->toThrow(RuntimeException::class, 'the disk would not move')
            ->and($moved)->not->toBe($forms)
            ->and(verifyBlueprintDirectory('forms'))->toBe($forms)
            ->and(Blueprint::directory())->toBe($default);
    });

    it('names no copy so that it begins the name of another', function (): void {
        // Statamic takes the first blueprint directory a file's path begins with, so a copy named
        // `1` would claim the files of a copy named `10`
        $default = Blueprint::directory();
        $directories = ['default' => $default];

        foreach (\range('a', 'n') as $name) {
            $directories[$name] = \dirname($default).'/only-'.$name;
        }

        verifyBlueprintDirectories($directories);

        $workspace = VerificationWorkspace::enter();
        $copies = \glob($workspace->root().'/*');
        \assert($copies !== false);
        $workspace->leave();

        $claimed = [];

        foreach ($copies as $copy) {
            foreach ($copies as $other) {
                if ($other !== $copy && str_starts_with($other, $copy)) {
                    $claimed[] = $other;
                }
            }
        }

        expect(\count($copies))->toBeGreaterThan(14)
            ->and($claimed)->toBe([]);
    });

    it('saves the blueprint of an imported form there, and finds it on the next import', function (string $path): void {
        $default = Blueprint::directory();
        $forms = Path::tidy(\dirname($default).'/'.$path);
        verifyBlueprintDirectories(['forms' => $forms, 'default' => $default]);

        $creator = new FormBlueprintCreator;
        $before = $creator->blueprintExists('new_form');
        $creator->createBasicBlueprint('new_form', 'New');

        expect($before)->toBeFalse()
            ->and(\is_file($forms.'/new_form.yaml'))->toBeTrue()
            ->and(\is_file($default.'/forms/new_form.yaml'))->toBeFalse()
            ->and((new FormBlueprintCreator)->blueprintExists('new_form'))->toBeTrue();
    })->with('form blueprint directories');
});

describe('what the setup refuses', function (): void {
    it('refuses an asset disk without a local directory', function (array $disk): void {
        config(['filesystems.disks.verify_assets' => $disk]);

        expect(fn (): VerificationWorkspace => VerificationWorkspace::enter())
            ->toThrow(RuntimeException::class, "The asset disk 'verify_assets' is not a local disk, so it cannot be copied.");
    })->with([
        'a remote disk with a prefix' => [['driver' => 's3', 'bucket' => 'b', 'root' => 'prefix']],
        'a local disk with no root' => [['driver' => 'local']],
        'a local disk with an empty root' => [['driver' => 'local', 'root' => '']],
    ]);

    it('refuses an asset container of a class it does not know', function (): void {
        AssetContainer::shouldReceive('all')->andReturn(collect([Mockery::mock(AssetContainerContract::class)]));

        expect(fn (): VerificationWorkspace => VerificationWorkspace::enter())
            ->toThrow(RuntimeException::class, 'An asset container of an unknown class cannot be copied.');
    });

    it('refuses a host that names no forms directory', function (?string $forms): void {
        config(['statamic.forms.forms' => $forms]);

        expect(fn (): VerificationWorkspace => VerificationWorkspace::enter())
            ->toThrow(RuntimeException::class, "The setting 'statamic.forms.forms' names no directory, so the forms cannot be copied.")
            ->and(config('statamic.stache.cache_store'))->toBe('verify_file');
    })->with(['none' => [null], 'an empty one' => ['']]);

    it('refuses a store that stays outside the copy', function (string $reported): void {
        $store = verifyProbeStore();
        $reported = \str_replace('{temporary}', \rtrim(Path::tidy(\sys_get_temp_dir()), '/'), $reported);
        // Only once the store has moved, so the copy itself is made as usual
        $store->reports = static fn (string $held): string => (string) \preg_replace('~^.*/(wordpress-import-verify-[^/]+)/.*$~', $reported, $held);

        expect(fn (): VerificationWorkspace => VerificationWorkspace::enter())
            ->toThrow(RuntimeException::class, 'is outside the verification workspace.');
    })->with([
        'in the host' => ['/host/$1/probe'],
        'beside the copy, with a name that begins as its own' => ['{temporary}/$1-other'],
    ]);

    it('refuses an asset disk that does not stay where it was moved', function (bool $inHost): void {
        $root = $inHost ? verifyDiskRoot() : null;
        $calls = 0;

        Storage::shouldReceive('forgetDisk')->andReturnUsing(function () use (&$calls, $root): void {
            if (++$calls === 1) {
                config(['filesystems.disks.verify_assets.root' => $root]);
            }
        });

        expect(fn (): VerificationWorkspace => VerificationWorkspace::enter())
            ->toThrow(RuntimeException::class, "'{$root}' is outside the verification workspace.");
    })->with(['back in the host' => [true], 'with no root' => [false]]);
});

describe('what the setup passes over', function (): void {
    it('copies the disks after a container that names none', function (?string $disk): void {
        // A name before and after the first container's, whichever order they are read in
        foreach (['a_none', 'w_none'] as $handle) {
            $container = AssetContainer::make($handle);
            \assert($container instanceof ConcreteAssetContainer);

            if ($disk !== null) {
                $container->disk($disk);
            }

            $container->save();
        }

        config(['filesystems.disks.verify_second' => ['driver' => 'local', 'root' => verifyDiskRoot().'/second']]);
        verifyContainer('zz_second', 'verify_second');

        $workspace = VerificationWorkspace::enter();
        $roots = [config()->string('filesystems.disks.verify_assets.root'), config()->string('filesystems.disks.verify_second.root')];
        $root = $workspace->root();
        $workspace->leave();

        expect($roots)->each->toStartWith($root.'/');
    })->with(['no disk' => [null], 'an empty disk name' => ['']]);

    it('leaves the connection of a repository that is not Eloquent alone', function (): void {
        config([
            'database.connections.verify_assets' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'statamic.eloquent-driver.assets' => ['driver' => 'file', 'model' => VerifyRow::class],
        ]);

        $workspace = VerificationWorkspace::enter();
        $during = DB::connection('verify_assets')->transactionLevel();
        $workspace->leave();

        expect($during)->toBe(0);
    });

    it('takes an empty asset metadata setting for none', function (): void {
        config(['asset_metadata.yaml_directory' => '']);

        $workspace = VerificationWorkspace::enter();
        $during = config('asset_metadata.yaml_directory');
        $workspace->leave();

        expect($during)->toBe('');
    });

    it('copies a disk that shares its name with a blueprint namespace', function (): void {
        config(['filesystems.disks.default' => ['driver' => 'local', 'root' => verifyDiskRoot().'-default']]);
        verifyContainer('verify_default', 'default');

        $workspace = VerificationWorkspace::enter();
        $root = config()->string('filesystems.disks.default.root');
        $workspace->leave();

        expect($root)->toStartWith($workspace->root().'/');
    });
});

it('creates the temporary directory when it is not there yet', function (): void {
    $parent = verifyDiskRoot().'-not';
    $workspace = VerificationWorkspace::enter($parent.'/yet');
    $made = \is_dir($workspace->root());
    $removed = $workspace->leave();
    File::deleteDirectory($parent);

    expect($made)->toBeTrue()
        ->and($removed)->toBeTrue();
});

it('keeps what the host held in memory out of the run, and what the run held out of the host', function (): void {
    config(['cache.default' => 'verify_file']);
    Cache::store('array')->put('host-key', 'host');
    Blink::put('host-key', 'host');
    $cleared = 0;
    Event::listen(StacheCleared::class, function () use (&$cleared): void {
        $cleared++;
    });

    $workspace = VerificationWorkspace::enter();
    $during = [config('cache.default'), Cache::store('array')->get('host-key'), Blink::get('host-key'), $cleared];
    Cache::store('array')->put('run-key', 'run');
    Blink::put('run-key', 'run');
    $moved = Storage::disk('verify_assets')->path('kept.txt');
    Storage::disk('wordpress_import_verification_images')->put('derivative.jpg', 'written during the run');
    $workspace->leave();

    expect($during)->toBe(['array', null, null, 1])
        ->and(Path::tidy($moved))->toStartWith($workspace->root().'/')
        ->and(config('cache.default'))->toBe('verify_file')
        ->and(Cache::store('array')->get('run-key'))->toBeNull()
        ->and(Blink::get('run-key'))->toBeNull()
        ->and($cleared)->toBe(2)
        ->and(Path::tidy(Storage::disk('verify_assets')->path('kept.txt')))->toBe(verifyDiskRoot().'/kept.txt')
        ->and(config('filesystems.disks.wordpress_import_verification_images'))->toBeNull()
        ->and(fn (): mixed => Storage::disk('wordpress_import_verification_images'))->toThrow(InvalidArgumentException::class);
});

it('leaves the image cache as Statamic sets it up, when nothing had used it before the run', function (): void {
    config(['cache.stores' => Arr::except(config()->array('cache.stores'), 'glide')]);

    $workspace = VerificationWorkspace::enter();
    $workspace->leave();

    expect(config('cache.stores.glide.driver'))->toBe('file');
});

it('reads the host again when a store could not be cleared', function (): void {
    $store = verifyProbeStore();
    $containers = Stache::store('asset-containers');
    \assert($containers instanceof Store);

    $workspace = VerificationWorkspace::enter();
    $during = verifyFirstPath($containers);
    $store->failsToClear = true;
    Log::shouldReceive('warning')->once()->with('Verification workspace: the Stache could not be cleared: the probe would not clear');
    $workspace->leave();
    $store->failsToClear = false;

    expect($during)->toStartWith($workspace->root().'/')
        ->and(verifyFirstPath($containers))->toStartWith(\dirname(ContentRoot::collections()).'/');
});

it('goes on putting the host back when a transaction cannot be rolled back', function (): void {
    $workspace = VerificationWorkspace::enter();
    $name = DB::connection()->getName();

    Event::listen(TransactionRolledBack::class, function (): void {
        throw new RuntimeException('the connection was lost');
    });
    Log::shouldReceive('warning')->once()
        ->with("Verification workspace: the transaction on '{$name}' could not be rolled back: the connection was lost");

    expect($workspace->leave())->toBeTrue()
        ->and(config('statamic.stache.cache_store'))->toBe('verify_file')
        ->and(config('filesystems.disks.verify_assets.root'))->toBe(verifyDiskRoot());
});
