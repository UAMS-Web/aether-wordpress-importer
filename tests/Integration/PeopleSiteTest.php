<?php

declare(strict_types=1);

use Statamic\Facades\Site;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\ClinicalRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\PeopleSite;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

/**
 * Tests that `people` entries belong to the default Statamic site whatever site a run
 * targets (#887): which site `PeopleSite` answers, and that a clinical item imported into
 * another site looks its providers up on the default site.
 *
 * The default site is named `main` here rather than `default`, so an answer that only
 * happened to spell the usual handle would fail.
 *
 * @command  php vendor/bin/pest tests/Integration/PeopleSiteTest.php
 */
beforeEach(function (): void {
    Site::setSites([
        'main' => ['name' => 'Main', 'locale' => 'en_US', 'url' => '/'],
        'health' => ['name' => 'Health', 'locale' => 'en_US', 'url' => '/health/'],
    ]);
});

it('answers the default site for people and the run site for anything else', function (string $collection, string $site, string $expected): void {
    expect(PeopleSite::for($collection, $site))->toBe($expected);
})->with([
    'people from another site' => ['people', 'health', 'main'],
    'people from the default site' => ['people', 'main', 'main'],
    'a clinical collection' => ['clinical_conditions', 'health', 'health'],
    'a collection named like people' => ['people_groups', 'health', 'health'],
]);

it('names the default site', function (): void {
    expect(PeopleSite::defaultHandle())->toBe('main');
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
