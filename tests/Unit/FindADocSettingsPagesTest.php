<?php

declare(strict_types=1);

/**
 * Tests that the Find-a-Doc settings options pages are read from an `/options` payload (#692):
 * each settings page the payload serves is kept by its field names, a page not served or served
 * without names is left out, and a page no tab reads is ignored.
 *
 * @command  php vendor/bin/pest tests/Unit/FindADocSettingsPagesTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\FindADocSettingsPages;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

it('reads each settings page the committed fixture serves, by field name', function (): void {
    expect(FindADocSettingsPages::fromPayload(MigrationApiFixtures::options('fad-settings-tabs')))->toBe([
        'uamswp-fad-providers' => [
            'provider_single_name' => 'Example Clinician',
            'provider_plural_name' => 'Example Clinicians',
            'provider_fpage_intro_general' => "Example intro for\nthe clinicians page.",
        ],
        'uamswp-fad-locations' => [
            'location_single_name' => 'Example Clinic',
            'location_alert_heading_system' => '',
        ],
        'uamswp-fad-mychart' => [
            'mychart_scheduling_query_system' => '1',
        ],
    ]);
});

it('keeps a null value, which a field the page was never saved with answers', function (): void {
    $pages = FindADocSettingsPages::fromPayload(['acf' => ['uamswp-fad-mychart' => ['names' => ['mychart_scheduling_query_system' => null]]]]);

    expect($pages)->toBe(['uamswp-fad-mychart' => ['mychart_scheduling_query_system' => null]]);
});

it('reads a page the three taxonomy tabs share once', function (): void {
    $pages = FindADocSettingsPages::fromPayload(['acf' => ['uamswp-fad-tax' => ['names' => ['conditions_single_name' => 'Example Condition']]]]);

    expect($pages)->toBe(['uamswp-fad-tax' => ['conditions_single_name' => 'Example Condition']]);
});

it('keys a numeric field name as a string', function (): void {
    $pages = FindADocSettingsPages::fromPayload(['acf' => ['fad-settings' => ['names' => [7 => 'Example value']]]]);

    expect($pages)->toBe(['fad-settings' => ['7' => 'Example value']]);
});

it('reads nothing from a payload with no settings page', function (array $payload): void {
    expect(FindADocSettingsPages::fromPayload($payload))->toBe([]);
})->with([
    'no acf member' => [['options' => []]],
    'acf served as an empty list' => [['acf' => []]],
    'acf not an object' => [['acf' => 'none']],
    'only the removal rules page' => [['acf' => ['uamswp-fad-remove-ontology' => ['names' => ['remove_ontology_criteria' => null]]]]],
    'a page no tab reads' => [['acf' => ['some-other-page' => ['names' => ['a_field' => 'Example value']]]]],
    'a page served without names' => [['acf' => ['uamswp-fad-providers' => ['keys' => ['field_x' => 'Example value']]]]],
    'a page whose names are not an object' => [['acf' => ['uamswp-fad-providers' => ['names' => 'none']]]],
    'a page that is not an object' => [['acf' => ['uamswp-fad-providers' => 'none']]],
]);

it('maps every tab to an options page of the Find-a-Doc plugin', function (): void {
    expect(array_keys(FindADocSettingsPages::tabPages()))->toBe([
        'main',
        'clinical_providers',
        'clinical_locations',
        'clinical_areas_of_expertise',
        'clinical_resources',
        'conditions',
        'treatments',
        'conditions_and_treatments',
        'mychart_open_scheduling',
    ])->and(array_values(array_unique(FindADocSettingsPages::tabPages())))->toBe([
        'fad-settings',
        'uamswp-fad-providers',
        'uamswp-fad-locations',
        'uamswp-fad-expertise',
        'uamswp-fad-resources',
        'uamswp-fad-tax',
        'uamswp-fad-mychart',
    ]);
});
