<?php

declare(strict_types=1);

/**
 * Architecture rules for the importer's namespaces (#664).
 *
 * Each rule keeps a structural decision true, and each name a rule forbids
 * has a control: a class known to use that name, asserted to use it, so a
 * rule whose matcher cannot see a name fails its control instead of passing
 * vacuously. `arch()` reads direct references only; a name built in a string
 * or reached by dynamic dispatch is not seen.
 *
 * A rule against the host app's `App\` namespace is not here: outside the
 * host app those classes do not exist, and the matcher does not report a
 * reference to them (a control on `ServiceProvider`, which imports
 * `App\Http\Middleware\ProtectEntry`, fails). The reasoning is on #664.
 *
 * @command  php vendor/bin/pest tests/Unit/ArchitectureTest.php
 */

// DIAGNOSTIC (#669): not registered on Windows, to test whether these cases cause the
// silent Windows Pest exit. Removed before review.
if (PHP_OS_FAMILY === 'Windows') {
    return;
}

// ---
// Rule: parsing and form mapping do no network or filesystem I/O
// ---

// Fetching goes through the guarded fetchers and writing through the asset,
// migration-API and verification classes; parsers and form mappers only
// transform what they are given.
arch('parsers and form mappers make no network or filesystem calls')
    ->expect([
        'UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers',
        'UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms',
    ])
    ->not->toUse([
        'Illuminate\Http\Client',
        'Illuminate\Support\Facades\Http',
        'Illuminate\Support\Facades\Storage',
        'Illuminate\Support\Facades\File',
        'file_get_contents',
        'file_put_contents',
        'fopen',
        'unlink',
        'mkdir',
    ]);

// Controls: the matcher sees each forbidden name where it is used
arch('the I/O rule sees the HTTP client where it is used')
    ->expect('UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\GuardedHttpFetcher')
    ->toUse('Illuminate\Http\Client');

arch('the I/O rule sees the Http facade where it is used')
    ->expect('UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client')
    ->toUse('Illuminate\Support\Facades\Http');

arch('the I/O rule sees the Storage and File facades where they are used')
    ->expect('UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\VerificationWorkspace')
    ->toUse(['Illuminate\Support\Facades\Storage', 'Illuminate\Support\Facades\File']);

arch('the I/O rule sees file reads and deletes where they are made')
    ->expect('UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetDownloader')
    ->toUse(['file_get_contents', 'unlink']);

arch('the I/O rule sees file writes where they are made')
    ->expect('UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\WxrMaterializer')
    ->toUse('file_put_contents');

arch('the I/O rule sees a stream opened where one is')
    ->expect('UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WxrSanitizedStream')
    ->toUse('fopen');

arch('the I/O rule sees a directory made where one is')
    ->expect('UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns\SourcesImportFromApi')
    ->toUse('mkdir');

// ---
// Rule: the pure helper namespaces use no framework
// ---

// These classes compute values from their arguments alone, which is what lets
// their tests run with nothing booted.
arch('the pure helper namespaces use no framework class or helper')
    ->expect([
        'UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Utilities',
        'UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Taxonomies\Validators',
        'UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Tiptap\Nodes\Sets',
    ])
    ->not->toUse(['Illuminate', 'Statamic', 'app', 'config']);

// Controls: the matcher sees each forbidden name where it is used
arch('the framework rule sees an Illuminate class where one is used')
    ->expect('UAMSWeb\Aether\WordPressImporter\ServiceProvider')
    ->toUse('Illuminate');

arch('the framework rule sees a Statamic class where one is used')
    ->expect('UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns\ChecksImportMemory')
    ->toUse('Statamic');

arch('the framework rule sees app() where it is called')
    ->expect('UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns\ImportsTaxonomyTerms')
    ->toUse('app');

arch('the framework rule sees config() where it is called')
    ->expect('UAMSWeb\Aether\WordPressImporter\Console\Commands\ImportWordPress')
    ->toUse('config');
