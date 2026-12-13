<?php

declare(strict_types=1);

/**
 * Tests that every Find-a-Doc options page an import reads reaches its tab of
 * `uams_fad_settings` (#692): one field on each of the nine tabs, from a fixture options
 * payload serving all seven pages, the three taxonomy tabs sharing `uamswp-fad-tax`. The
 * field names are the WordPress names the Find-a-Doc plugin's ACF groups save, which the
 * host blueprint uses unchanged.
 *
 * @command  php vendor/bin/pest tests/Integration/FindADocSettingsEveryPageTest.php
 */

use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Globals\GlobalSet as ConcreteGlobalSet;
use Statamic\Globals\Variables as StatamicVariables;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators\FindADocSettingsGlobalCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators\FindADocSettingsTabsWriter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\FindADocSettingsOutcome;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\FindADocSettingsTabsResult;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\FindADocSettingsPages;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Each tab, the field on it, and the value the fixture gives that field.
 *
 * @return array<string, array{0: string, 1: string|bool}>
 */
function fadEveryPageFields(): array
{
    return [
        'main' => ['fad_jump_links_title', 'Example jump links'],
        'clinical_providers' => ['provider_single_name', 'Example Clinician'],
        'clinical_locations' => ['location_single_name', 'Example Clinic'],
        'clinical_areas_of_expertise' => ['expertise_single_name', 'Example Specialty'],
        'clinical_resources' => ['clinical_resource_single_name', 'Example Resource'],
        'conditions' => ['conditions_single_name', 'Example Condition'],
        'treatments' => ['treatments_single_name', 'Example Treatment'],
        'conditions_and_treatments' => ['condition_treatment_single_name', 'Example Condition or Treatment'],
        'mychart_open_scheduling' => ['mychart_scheduling_query', true],
    ];
}

/**
 * The default site's `uams_fad_settings` variables.
 */
function fadEveryPageVariables(): StatamicVariables
{
    $variables = GlobalSet::findByHandle(FindADocSettingsGlobalCreator::GLOBAL_HANDLE)?->in('default');

    return $variables instanceof StatamicVariables
        ? $variables
        : throw new RuntimeException('uams_fad_settings has no default localization.');
}

/**
 * Write the pages the committed fixture serves, leaving out any named.
 *
 * @param  list<string>  $without  Options pages to leave out
 */
function fadEveryPageWrite(array $without = []): FindADocSettingsTabsResult
{
    $pages = FindADocSettingsPages::fromPayload(MigrationApiFixtures::options('fad-settings-every-page'));

    foreach ($without as $page) {
        unset($pages[$page]);
    }

    return new FindADocSettingsTabsWriter()->write($pages);
}

beforeEach(function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
    ]);

    // One field per tab, of the type the host blueprint gives it.
    $tabs = [];

    foreach (fadEveryPageFields() as $tab => [$handle, $value]) {
        $tabs[$tab] = ['sections' => [['fields' => [
            ['handle' => $handle, 'field' => ['type' => is_bool($value) ? 'toggle' : 'text']],
        ]]]];
    }

    $blueprint = BlueprintFacade::make(FindADocSettingsGlobalCreator::GLOBAL_HANDLE);
    $blueprint->setNamespace('globals');
    $blueprint->setContents(['tabs' => $tabs]);
    $blueprint->save();

    $global = new ConcreteGlobalSet;
    $global->handle(FindADocSettingsGlobalCreator::GLOBAL_HANDLE);
    $global->sites(['default']);
    $global->save();
});

it('serves a page for every tab the import fills', function (): void {
    expect(array_keys(FindADocSettingsPages::fromPayload(MigrationApiFixtures::options('fad-settings-every-page'))))
        ->toEqualCanonicalizing(array_values(array_unique(FindADocSettingsPages::tabPages())));
});

it('fills a field on every tab from its options page', function (): void {
    $result = fadEveryPageWrite();
    $variables = fadEveryPageVariables();

    expect($result->outcome)->toBe(FindADocSettingsOutcome::Written)
        ->and($result->tabs)->toBe(array_keys(fadEveryPageFields()))
        ->and($result->written)->toBe(count(fadEveryPageFields()))
        ->and($result->unwritable)->toBe([]);

    foreach (fadEveryPageFields() as [$handle, $value]) {
        expect($variables->get($handle))->toBe($value);
    }
});

it('leaves the tabs of a page the site does not serve as they are, and fills the rest', function (string $page, array $tabs): void {
    $result = fadEveryPageWrite([$page]);
    $variables = fadEveryPageVariables();

    foreach (fadEveryPageFields() as $tab => [$handle, $value]) {
        expect($variables->get($handle))->toBe(in_array($tab, $tabs, true) ? null : $value);
    }

    // The tabs still written, in the blueprint's order.
    $written = array_values(array_filter(
        array_keys(fadEveryPageFields()),
        fn (string $tab): bool => ! in_array($tab, $tabs, true),
    ));

    expect($result->tabs)->toBe($written);
})->with([
    'the general settings page' => ['fad-settings', ['main']],
    'the expertise page' => ['uamswp-fad-expertise', ['clinical_areas_of_expertise']],
    'the resources page' => ['uamswp-fad-resources', ['clinical_resources']],
    'the taxonomy page' => ['uamswp-fad-tax', ['conditions', 'treatments', 'conditions_and_treatments']],
]);

it('writes nothing on a re-run of every page', function (): void {
    fadEveryPageWrite();
    $result = fadEveryPageWrite();

    expect($result->outcome)->toBe(FindADocSettingsOutcome::Unchanged)
        ->and($result->written)->toBe(0)
        ->and($result->unchanged)->toBe(count(fadEveryPageFields()));
});
