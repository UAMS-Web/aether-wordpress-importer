<?php

declare(strict_types=1);

/**
 * The options fixtures under `tests/Fixtures/migration-api/options/` hold only
 * options the importer reads, in the shape `/options` serves (#70).
 *
 * This is the name half of the options fixture check, and it needs no secret,
 * so it runs everywhere. The value half, which compares committed values with
 * hashes of the private capture, is `scripts/check-option-fixture-values.mjs`.
 *
 * The names the importer reads are listed once, in
 * `tests/Fixtures/migration-api/options-policy.json`, which that script reads
 * too. The first test holds the list to the constants the code reads by, so a
 * name the code starts reading is not refused here, and one it stops reading
 * is not kept.
 *
 * @command  php vendor/bin/pest tests/Unit/MigrationApiOptionsFixtureTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\FindADocRemovalRules;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\FindADocSettingsPages;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\PostsPageOption;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\MinervaKbSettings\Loader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\NavigationMenuSelector;

/**
 * Decode a JSON file strictly.
 *
 * @param  string  $path  The file
 * @return array<mixed> The decoded document
 */
function migrationApiOptionsJson(string $path): array
{
    $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    if (! is_array($decoded)) {
        throw new UnexpectedValueException("{$path} is not a JSON object.");
    }

    return $decoded;
}

/**
 * The committed policy's two name lists.
 *
 * @return array{readOptions: list<string>, themeModsFor: list<string>} The lists
 */
function migrationApiOptionsPolicy(): array
{
    $policy = migrationApiOptionsJson(__DIR__.'/../Fixtures/migration-api/options-policy.json');

    $lists = [];
    foreach (['readOptions', 'themeModsFor'] as $list) {
        $names = $policy[$list] ?? null;
        if (! is_array($names) || ! array_is_list($names)) {
            throw new UnexpectedValueException("The options policy has no {$list} list.");
        }
        $lists[$list] = array_map(static fn (mixed $name): string => is_string($name) ? $name : throw new UnexpectedValueException("{$list} holds a non-string."), $names);
    }

    return ['readOptions' => $lists['readOptions'], 'themeModsFor' => $lists['themeModsFor']];
}

/**
 * The option names in a payload that the policy says the importer does not read.
 *
 * @param  array<mixed>  $payload  An `/options` payload
 * @return list<string> The unread names, in payload order
 */
function migrationApiUnreadOptionNames(array $payload): array
{
    $policy = migrationApiOptionsPolicy();
    $options = $payload['options'] ?? null;
    if (! is_array($options)) {
        throw new UnexpectedValueException('The payload has no options map.');
    }

    $unread = [];
    foreach (array_keys($options) as $name) {
        $name = (string) $name;
        $themeMods = str_starts_with($name, 'theme_mods_') && in_array(substr($name, strlen('theme_mods_')), $policy['themeModsFor'], true);
        if (! $themeMods && ! in_array($name, $policy['readOptions'], true)) {
            $unread[] = $name;
        }
    }

    return $unread;
}

/**
 * Read a private class constant.
 *
 * @param  class-string  $class  The class
 * @param  string  $constant  The constant's name
 * @return array<mixed> Its value
 */
function migrationApiOptionsConstant(string $class, string $constant): array
{
    $value = new ReflectionClassConstant($class, $constant)->getValue();
    if (! is_array($value)) {
        throw new UnexpectedValueException("{$class}::{$constant} is not an array.");
    }

    return $value;
}

/**
 * Narrow a list of values to strings, refusing anything else.
 *
 * @param  array<mixed>  $values  The values
 * @return list<string> The same values, as strings
 */
function migrationApiOptionsStrings(array $values): array
{
    return array_values(array_map(static fn (mixed $value): string => is_string($value) ? $value : throw new UnexpectedValueException('Expected only strings.'), $values));
}

/**
 * Every options fixture, keyed by file name.
 *
 * @return array<string, array{0: string}> A dataset of file paths
 */
function migrationApiOptionsFixtures(): array
{
    $directory = __DIR__.'/../Fixtures/migration-api/options';
    $files = glob($directory.'/*.json');

    // No fixtures is a failing case, not an empty dataset: Pest refuses to run a
    // test whose dataset is empty, which would read as nothing to check
    if ($files === false || $files === []) {
        return ['no options fixture found' => [$directory.'/(none).json']];
    }

    $dataset = [];
    foreach ($files as $file) {
        $dataset[basename($file)] = [$file];
    }

    return $dataset;
}

it('lists exactly the option names the importer reads by', function (): void {
    $policy = migrationApiOptionsPolicy();

    // The MinervaKB rows, the active plugins it identifies the generation by, the live theme, and the posts page
    $read = array_values(array_unique([
        ...migrationApiOptionsStrings(migrationApiOptionsConstant(Loader::class, 'OPTION_KEYS')),
        ...array_values(Loader::DECLARABLE_GENERATIONS),
        'active_plugins',
        'stylesheet',
        // The posts page the site's news page is designated from (#68)
        PostsPageOption::PAGE_FOR_POSTS,
        PostsPageOption::SHOW_ON_FRONT,
        // The Find-a-Doc removal rules' row count, checked against the assembled rows (#71)
        FindADocRemovalRules::COUNT_OPTION,
    ]));

    expect($policy['readOptions'])->toEqualCanonicalizing($read)
        ->and($policy['themeModsFor'])->toEqualCanonicalizing(migrationApiOptionsStrings(array_keys(migrationApiOptionsConstant(NavigationMenuSelector::class, 'PRIMARY_NAVIGATION_LOCATIONS'))));
});

it('refuses an option the importer does not read', function (): void {
    // The control: a planted name is reported, so an empty result below means something
    expect(migrationApiUnreadOptionNames(['options' => ['stylesheet' => 'x', 'admin_email' => 'x', 'theme_mods_other' => []]]))
        ->toBe(['admin_email', 'theme_mods_other']);
});

it('holds only options the importer reads', function (string $file): void {
    expect(migrationApiUnreadOptionNames(migrationApiOptionsJson($file)))->toBe([]);
})->with(migrationApiOptionsFixtures());

it('has the shape /options serves', function (string $file): void {
    $payload = migrationApiOptionsJson($file);

    expect(array_keys($payload))->toEqualCanonicalizing(['options', 'acf', 'denylist', 'denied', 'plugins'])
        // Options-page ACF only for the pages the importer reads: the Find-a-Doc removal rules (#71) and settings tabs (#692)
        ->and(array_diff($payload['acf'] === [] ? [] : array_keys((array) $payload['acf']), [FindADocRemovalRules::OPTIONS_PAGE, ...array_values(FindADocSettingsPages::tabPages())]))->toBe([])
        ->and($payload['denied'])->toBeArray()->toHaveKeys(['total', 'by_name', 'by_shape'])
        ->and($payload['denylist'])->toBeArray()->toHaveKeys(['reviewed_against', 'current', 'stale', 'added', 'removed'])
        ->and($payload['plugins'])->toBeList();

    /** @var list<mixed> $plugins */
    $plugins = $payload['plugins'];
    foreach ($plugins as $plugin) {
        expect($plugin)->toBeArray()->toHaveKeys(['path', 'scope', 'header']);
        /** @var array{path: mixed, scope: mixed, header: mixed} $plugin */
        expect($plugin['scope'])->toBeIn(['site', 'network']);
        if ($plugin['header'] !== null) {
            expect($plugin['header'])->toBeArray()->toHaveKeys(['Name', 'Version', 'TextDomain']);
        }
    }
})->with(migrationApiOptionsFixtures());
