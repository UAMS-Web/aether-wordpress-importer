<?php

declare(strict_types=1);

use Statamic\Facades\Site;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\ClinicalRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\DefaultSiteCollections;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

/**
 * Tests that the default-site collections (`people`, `points_of_interest` and the read-only lookups)
 * belong to the default Statamic site whatever site a run targets (#887): which site
 * `DefaultSiteCollections` answers, and that a clinical item imported into another site
 * looks its providers up on the default site, as a provider's link to another person is (#891).
 *
 * The default site is named `main` here rather than `default`, so an answer that only
 * happened to spell the usual handle would fail.
 *
 * @command  php vendor/bin/pest tests/Integration/DefaultSiteCollectionsTest.php
 */
beforeEach(function (): void {
    Site::setSites([
        'main' => ['name' => 'Main', 'locale' => 'en_US', 'url' => '/'],
        'health' => ['name' => 'Health', 'locale' => 'en_US', 'url' => '/health/'],
    ]);
});

it('answers the default site for a default-site collection from another site', function (string $collection): void {
    expect(DefaultSiteCollections::for($collection, 'health'))->toBe('main')
        ->and(DefaultSiteCollections::for($collection, 'main'))->toBe('main')
        ->and(DefaultSiteCollections::contains($collection))->toBeTrue();
})->with(['people', 'points_of_interest', 'organizations', 'recognition_lists', 'patient_types', 'geographic_locations', 'lookup_options']);

it('answers the run site for any other collection', function (string $collection): void {
    expect(DefaultSiteCollections::for($collection, 'health'))->toBe('health')
        ->and(DefaultSiteCollections::contains($collection))->toBeFalse();
})->with([
    'a clinical collection' => ['clinical_conditions'],
    'a collection named like people' => ['people_groups'],
    'pages' => ['pages'],
    'a handle differing only in case' => ['People'],
]);

it('names the default site', function (): void {
    expect(DefaultSiteCollections::defaultHandle())->toBe('main');
});

it('names no default site, and answers the run site, when no site is configured', function (): void {
    Site::setSites([]);

    expect(DefaultSiteCollections::defaultHandle())->toBeNull()
        ->and(DefaultSiteCollections::for('people', 'health'))->toBe('health');
});

it('names no default site, and answers the run site, when the first site has a blank handle', function (): void {
    Site::setSites(['' => ['name' => 'Blank', 'locale' => 'en_US', 'url' => '/']]);

    expect(DefaultSiteCollections::defaultHandle())->toBeNull()
        ->and(DefaultSiteCollections::for('people', 'health'))->toBe('health');
});

it('looks a provider up on the default site, and a location on the run site', function (): void {
    $asked = [];
    $mapper = new ClinicalRelationshipMapper(
        [
            'physician_locations' => ['field' => 'physician_locations', 'collection' => 'people'],
            'location_parent' => ['field' => 'clinical_locations', 'collection' => 'clinical_locations'],
        ],
        static function (string $collection, string $site, string $postId) use (&$asked): array {
            $asked[] = [$collection, $site, $postId];

            return ["{$collection}-{$site}-{$postId}"];
        }
    );

    $mapped = $mapper->map(['physician_locations' => '5', 'location_parent' => '9'], 'health');

    expect($asked)->toBe([['people', 'main', '5'], ['clinical_locations', 'health', '9']])
        ->and($mapped['data'])->toBe([
            'physician_locations' => ['people-main-5'],
            'clinical_locations' => ['clinical_locations-health-9'],
        ]);
});

it('looks a provider\'s link to a person up on the default site, and one to a location on the run site (#891)', function (): void {
    $mapper = new ProviderRelationshipMapper(
        static fn (string $collection, string $site, string $postId): array => ["{$collection}-{$site}-{$postId}"],
        [
            'physician_colleagues' => ['field' => 'colleagues', 'collection' => 'people'],
            'physician_locations' => ['field' => 'clinical_locations', 'collection' => 'clinical_locations'],
        ]
    );

    expect($mapper->map(['physician_colleagues' => '5', 'physician_locations' => '9'], 'health')['data'])->toBe([
        'colleagues' => ['people-main-5'],
        'clinical_locations' => ['clinical_locations-health-9'],
    ]);
});
