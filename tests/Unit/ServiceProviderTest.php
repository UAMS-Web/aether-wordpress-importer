<?php

declare(strict_types=1);

/**
 * Tests for what the addon's service provider registers.
 *
 * It registers the console commands and the shared container bindings, and
 * attaches no middleware to a route group (wordpress-importer-archive#327). It
 * registers no middleware alias either: the `protect.entry` alias pointed at a
 * host class that no longer exists and was retired (#1178).
 *
 * @command  php vendor/bin/pest tests/Unit/ServiceProviderTest.php
 */

use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\BackfillWordPressSource;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\ImportWordPress;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\LinkImportedEntries;
use UAMSWeb\Aether\WordPressImporter\ServiceProvider;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\FormidableForms\DataManager as FormidableFormsDataManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\GravityForms\DataManager as GravityFormsDataManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\NinjaForms\DataManager as NinjaFormsDataManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders\FormidableFormsLoader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders\GravityFormsLoader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders\NinjaFormsLoader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\MinervaKbSettings\Loader as MinervaKbSettingsLoader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\CollectionStructureManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\SiteManager;

it('registers no middleware alias', function (): void {
    // Build an application with a router, so an alias would have somewhere to land
    $app = new Application;
    $router = new Router(new Dispatcher($app), $app);
    $app->instance('router', $router);

    (new ServiceProvider($app))->register();

    // The retired protect.entry alias, or any other, would appear here (#1178)
    expect($router->getMiddleware())->toBe([]);
});

it('attaches no middleware group', function (): void {
    // Read the middlewareGroups default the parent's bootMiddleware() iterates
    $defaults = (new ReflectionClass(ServiceProvider::class))->getDefaultProperties();

    // The addon declares no groups, so bootMiddleware() pushes nothing
    expect($defaults['middlewareGroups'] ?? null)->toBe([]);
});

it('shares one instance of each service the command and its collaborators must agree on', function (string $service): void {
    // Build an application with nothing bound but what the addon registers
    $app = new Application;

    (new ServiceProvider($app))->register();

    // A binding that is not shared hands each consumer its own instance, so a source the
    // command configures would never reach the selector that reads it (#102)
    expect($app->isShared($service))->toBeTrue();
})->with([
    SiteManager::class,
    CollectionStructureManager::class,
    MinervaKbSettingsLoader::class,
    GravityFormsLoader::class,
    NinjaFormsLoader::class,
    FormidableFormsLoader::class,
    GravityFormsDataManager::class,
    FormidableFormsDataManager::class,
    NinjaFormsDataManager::class,
]);

it('registers the import command', function (): void {
    // Statamic registers the commands this list names, so the list is what is asserted
    $defaults = (new ReflectionClass(ServiceProvider::class))->getDefaultProperties();

    expect($defaults['commands'] ?? null)->toBe([BackfillWordPressSource::class, ImportWordPress::class, LinkImportedEntries::class]);
});
