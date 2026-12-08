<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Tests\Support;

use Illuminate\Support\Facades\Http;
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
     * A decoded fixture document.
     *
     * @param  string  $name  The path under `tests/Fixtures/migration-api/`, without `.json`
     * @return array<mixed> The decoded document
     */
    public static function document(string $name): array
    {
        $path = __DIR__.'/../Fixtures/migration-api/'.$name.'.json';
        $json = \file_get_contents($path);

        if ($json === false) {
            throw new UnexpectedValueException("{$path} could not be read.");
        }

        $decoded = \json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        if (! \is_array($decoded)) {
            throw new UnexpectedValueException("{$path} is not a JSON document.");
        }

        return $decoded;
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
     * Materialize posts and terms into WXR parts through a faked API.
     *
     * Only the given post types and taxonomies are exposed, and each serves exactly
     * the records passed for it, so the parts hold nothing a test did not ask for.
     *
     * @param  string  $directory  An existing directory the parts are written to
     * @param  array<string, list<array<string, mixed>>>  $posts  Records by post type
     * @param  array<string, list<array<string, mixed>>>  $terms  Records by taxonomy
     * @param  string  $baseBlogUrl  The site's `base_blog_url`
     * @return list<string> The written part paths
     */
    public static function materialize(
        string $directory,
        array $posts,
        array $terms = [],
        string $baseBlogUrl = self::BASE_URL.'/'
    ): array {
        // Expose exactly the given types; an unlisted type is never requested
        $routes = [
            '*/sites' => Http::response([[
                'id' => 1,
                'title' => 'Example Site',
                'link' => self::BASE_URL,
                'description' => 'Example description',
                'language' => 'en-US',
                'wxr_version' => '1.2',
                'base_site_url' => $baseBlogUrl,
                'base_blog_url' => $baseBlogUrl,
            ]], 200),
            '*/post-types*' => Http::response(\array_map(
                static fn (string $type): array => ['name' => $type, 'exposed' => true],
                \array_keys($posts)
            ), 200),
            '*/taxonomies*' => Http::response(\array_map(
                static fn (string $taxonomy): array => ['name' => $taxonomy, 'exposed' => true],
                \array_keys($terms)
            ), 200),
            '*/authors*' => Http::response([], 200, ['X-WP-Total' => '0']),
        ];

        // Serve each type's and taxonomy's records as one complete page
        foreach ($terms as $taxonomy => $records) {
            $routes["*/terms/{$taxonomy}*"] = Http::response($records, 200, ['X-WP-Total' => (string) \count($records)]);
        }

        foreach ($posts as $type => $records) {
            $routes["*/posts/{$type}*"] = Http::response($records, 200, ['X-WP-Total' => (string) \count($records)]);
        }

        Http::fake($routes);

        return (new WxrMaterializer(new Client(self::BASE_URL, 'example-secret'), $directory))->materialize(1);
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
     * @return string The path of the single part written
     */
    public static function wxr(array $posts, array $terms = [], string $baseBlogUrl = self::BASE_URL.'/'): string
    {
        // A directory of its own, so the manifest and part cannot meet another run's
        $directory = \sys_get_temp_dir().\DIRECTORY_SEPARATOR.\uniqid('migration_api_fixture_', true);

        if (! \mkdir($directory)) {
            throw new UnexpectedValueException("{$directory} could not be created.");
        }

        // Remove everything written there when the process ends
        \register_shutdown_function(static function () use ($directory): void {
            foreach (\glob($directory.\DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                \unlink($file);
            }

            \rmdir($directory);
        });

        $paths = self::materialize($directory, $posts, $terms, $baseBlogUrl);

        // One part is all a fixture this small produces; more would mean the read went wrong
        if (\count($paths) !== 1) {
            throw new UnexpectedValueException(\sprintf('Expected one materialized part, got %d.', \count($paths)));
        }

        return $paths[0];
    }
}
