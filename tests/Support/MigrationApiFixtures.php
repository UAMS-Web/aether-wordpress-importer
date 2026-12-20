<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\WxrMaterializer;
use UnexpectedValueException;

/**
 * The synthetic migration API fixtures under `tests/Fixtures/migration-api/` (#70),
 * as base payloads for the tests of the API path.
 *
 * A test takes a record whole and overrides only the members its case is about, so
 * every member it does not name keeps the shape the API serves. `materialize()`
 * turns records into WXR through the production `WxrMaterializer`, which is how a
 * parser test reads API content without a WXR fixture file.
 */
final class MigrationApiFixtures
{
    /**
     * The REST root the faked API answers on.
     */
    public const string BASE_URL = 'https://example.test';

    /**
     * Each document decoded so far, by name.
     *
     * @var array<string, array<mixed>>
     */
    private static array $documents = [];

    /**
     * The API the last export built serves: each URL pattern with its body, status and headers.
     *
     * @var array<string, array{body: array<mixed>, status: int, headers: array<string, string>}>
     */
    private static array $served = [];

    /**
     * The HTTP clients already answering from `$served`, so each gets its fake once.
     *
     * @var \WeakMap<Factory, true>|null
     */
    private static ?\WeakMap $answering = null;

    /**
     * A decoded fixture document.
     *
     * @param  string  $name  The path under `tests/Fixtures/migration-api/`, without `.json`
     * @return array<mixed> The decoded document
     */
    public static function document(string $name): array
    {
        // Decoded once per process; arrays are copied on return, so a caller cannot change it
        if (isset(self::$documents[$name])) {
            return self::$documents[$name];
        }

        $path = __DIR__.'/../Fixtures/migration-api/'.$name.'.json';
        $json = \file_get_contents($path);

        if ($json === false) {
            throw new UnexpectedValueException("{$path} could not be read.");
        }

        $decoded = \json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        if (! \is_array($decoded)) {
            throw new UnexpectedValueException("{$path} is not a JSON document.");
        }

        return self::$documents[$name] = $decoded;
    }

    /**
     * One record of a list fixture, with the given members replaced.
     *
     * The replacement is shallow: an override of `meta` replaces the whole `meta`
     * map, so a case states every meta key it depends on and inherits none.
     *
     * @param  string  $name  The fixture, such as `posts/page` or `terms/category`
     * @param  array<string, mixed>  $overrides  Members to replace or add
     * @param  int  $index  Which record to start from
     * @return array<string, mixed> The record
     */
    public static function record(string $name, array $overrides = [], int $index = 0): array
    {
        $record = self::document($name)[$index] ?? null;

        if (! \is_array($record)) {
            throw new UnexpectedValueException("{$name} has no record {$index}.");
        }

        /** @var array<string, mixed> $record */
        return \array_replace($record, $overrides);
    }

    /**
     * A post record of the given type, with the given members replaced.
     *
     * Starts from that type's fixture where one exists, and from `posts/post` with
     * `type` replaced where the capture had none, so every member the API serves
     * is present whatever the type.
     *
     * @param  string  $type  The post type
     * @param  array<string, mixed>  $overrides  Members to replace or add
     * @return array<string, mixed> The record
     */
    public static function post(string $type, array $overrides = []): array
    {
        $name = \is_file(__DIR__.'/../Fixtures/migration-api/posts/'.$type.'.json') ? 'posts/'.$type : 'posts/post';

        return self::record($name, \array_replace(['type' => $type], $overrides));
    }

    /**
     * The form a plugin's forms fixture holds, with the given members replaced.
     *
     * @param  string  $plugin  `gravity`, `formidable` or `ninja`
     * @param  array<string, mixed>  $overrides  Members to replace or add
     * @return array<string, mixed> The form
     */
    public static function form(string $plugin, array $overrides = []): array
    {
        return self::record('forms/'.$plugin, $overrides);
    }

    /**
     * The first action of a plugin's fixture form, with the given members replaced.
     *
     * @param  string  $plugin  `formidable` or `ninja`
     * @param  array<string, mixed>  $overrides  Members to replace or add
     * @return array<string, mixed> The action
     */
    public static function formAction(string $plugin, array $overrides = []): array
    {
        $actions = self::form($plugin)['actions'] ?? null;
        $action = \is_array($actions) ? ($actions[0] ?? null) : null;

        if (! \is_array($action)) {
            throw new UnexpectedValueException("forms/{$plugin} has no action.");
        }

        /** @var array<string, mixed> $action */
        return \array_replace($action, $overrides);
    }

    /**
     * An options fixture's settings document.
     *
     * @param  string  $name  The fixture under `options/`, such as `minervakb-v2`
     * @return array<mixed> The document
     */
    public static function options(string $name): array
    {
        return self::document('options/'.$name);
    }

    /**
     * One `wp_options` row an options fixture serves.
     *
     * @param  string  $name  The fixture under `options/`, such as `minervakb-v1`
     * @param  string  $row  The option name
     * @return mixed The row's value, as served
     */
    public static function option(string $name, string $row): mixed
    {
        $options = self::options($name)['options'] ?? null;

        if (! \is_array($options) || ! \array_key_exists($row, $options)) {
            throw new UnexpectedValueException("options/{$name} serves no {$row} row.");
        }

        return $options[$row];
    }

    /**
     * Materialize posts and terms into WXR parts through a faked API.
     *
     * Only the given post types and taxonomies are exposed, and each serves exactly
     * the records passed for it, so the parts hold nothing a test did not ask for.
     *
     * @param  string  $directory  An existing directory the parts are written to
     * @param  array<string, list<array<string, mixed>>>  $posts  Records by post type
     * @param  array<string, list<array<string, mixed>>>  $terms  Records by taxonomy
     * @param  string  $baseBlogUrl  The site's `base_blog_url`
     * @param  ?string  $baseSiteUrl  The network root's `base_site_url`; the site's own when null
     * @return list<string> The written part paths
     */
    public static function materialize(
        string $directory,
        array $posts,
        array $terms = [],
        string $baseBlogUrl = self::BASE_URL.'/',
        ?string $baseSiteUrl = null
    ): array {
        // Expose exactly the given types; an unlisted type is never requested
        $routes = [
            '*/sites' => self::served([[
                'id' => 1,
                'title' => 'Example Site',
                'link' => self::BASE_URL,
                'description' => 'Example description',
                'language' => 'en-US',
                'wxr_version' => '1.2',
                'base_site_url' => $baseSiteUrl ?? $baseBlogUrl,
                'base_blog_url' => $baseBlogUrl,
            ]], 200),
            '*/post-types*' => self::served(\array_map(
                static fn (string $type): array => ['name' => $type, 'exposed' => true],
                \array_keys($posts)
            ), 200),
            '*/taxonomies*' => self::served(\array_map(
                static fn (string $taxonomy): array => ['name' => $taxonomy, 'exposed' => true],
                \array_keys($terms)
            ), 200),
            '*/authors*' => self::served([], 200, ['X-WP-Total' => '0']),
        ];

        // Serve each type's and taxonomy's records as one complete page
        foreach ($terms as $taxonomy => $records) {
            $routes["*/terms/{$taxonomy}*"] = self::served($records, 200, ['X-WP-Total' => (string) \count($records)]);
        }

        foreach ($posts as $type => $records) {
            $routes["*/posts/{$type}*"] = self::served($records, 200, ['X-WP-Total' => (string) \count($records)]);
        }

        // Serve this export alone: an earlier one's records would otherwise answer first (#1026)
        self::$served = $routes;
        self::answerFromServed();

        return (new WxrMaterializer(new Client(self::BASE_URL, 'example-secret'), $directory))->materialize(1);
    }

    /**
     * A response for the faked API to serve.
     *
     * @param  array<mixed>  $body  The JSON body
     * @param  int  $status  The status code
     * @param  array<string, string>  $headers  The headers
     * @return array{body: array<mixed>, status: int, headers: array<string, string>} The response
     */
    private static function served(array $body, int $status, array $headers = []): array
    {
        return ['body' => $body, 'status' => $status, 'headers' => $headers];
    }

    /**
     * Have the current HTTP client answer the faked API from `$served`.
     *
     * Laravel keeps every fake a client is given and answers with the first that matches,
     * so one fake per client reads whatever export was built last. A request it does not
     * match falls through to the fakes a test set up itself.
     */
    private static function answerFromServed(): void
    {
        $factory = Http::getFacadeRoot();

        if (! $factory instanceof Factory) {
            throw new UnexpectedValueException('The HTTP client is not a Laravel client factory.');
        }

        self::$answering ??= new \WeakMap;

        if (isset(self::$answering[$factory])) {
            return;
        }

        self::$answering[$factory] = true;

        $factory->fake(static function (Request $request): ?PromiseInterface {
            foreach (self::$served as $pattern => $response) {
                if (Str::is($pattern, $request->url())) {
                    return Factory::response($response['body'], $response['status'], $response['headers']);
                }
            }

            return null;
        });
    }

    /**
     * Materialize posts and terms into one WXR file in a fresh temporary directory.
     *
     * The directory is removed when the process exits, so a file built once can be
     * shared by every test in a file.
     *
     * @param  array<string, list<array<string, mixed>>>  $posts  Records by post type
     * @param  array<string, list<array<string, mixed>>>  $terms  Records by taxonomy
     * @param  string  $baseBlogUrl  The site's `base_blog_url`
     * @param  ?string  $baseSiteUrl  The network root's `base_site_url`; the site's own when null
     * @return string The path of the single part written
     */
    public static function wxr(array $posts, array $terms = [], string $baseBlogUrl = self::BASE_URL.'/', ?string $baseSiteUrl = null): string
    {
        // A directory of its own, so the manifest and part cannot meet another run's
        $directory = \sys_get_temp_dir().\DIRECTORY_SEPARATOR.\uniqid('migration_api_fixture_', true);

        if (! \mkdir($directory)) {
            throw new UnexpectedValueException("{$directory} could not be created.");
        }

        // Remove everything written there when the process ends
        \register_shutdown_function(static function () use ($directory): void {
            $files = \glob($directory.\DIRECTORY_SEPARATOR.'*');

            foreach ($files === false ? [] : $files as $file) {
                \unlink($file);
            }

            \rmdir($directory);
        });

        $paths = self::materialize($directory, $posts, $terms, $baseBlogUrl, $baseSiteUrl);

        // One part is all a fixture this small produces; more would mean the read went wrong
        if (\count($paths) !== 1) {
            throw new UnexpectedValueException(\sprintf('Expected one materialized part, got %d.', \count($paths)));
        }

        return $paths[0];
    }
}
