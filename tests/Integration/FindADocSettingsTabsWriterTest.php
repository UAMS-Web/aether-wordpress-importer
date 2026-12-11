<?php

declare(strict_types=1);

/**
 * Tests that the Find-a-Doc settings options pages reach the tabs of `uams_fad_settings` (#692):
 * each text, textarea and toggle field is copied from its tab's page by name, or by the name
 * with ACF's `_system` suffix, an empty or unsaved WordPress value leaves the host field alone,
 * a value the host field cannot hold is reported, a tab whose page is not served is left as it
 * is, and a re-run writes nothing it already wrote.
 *
 * @command  php vendor/bin/pest tests/Integration/FindADocSettingsTabsWriterTest.php
 */

use Illuminate\Support\Facades\Event;
use Statamic\Events\GlobalVariablesSaved;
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
 * The default site's `uams_fad_settings` variables.
 */
function fadTabsVariables(): StatamicVariables
{
    $variables = GlobalSet::findByHandle(FindADocSettingsGlobalCreator::GLOBAL_HANDLE)?->in('default');

    return $variables instanceof StatamicVariables
        ? $variables
        : throw new RuntimeException('uams_fad_settings has no default localization.');
}

/**
 * Store one value on the global, as an editor would.
 *
 * @param  string  $handle  The field handle
 * @param  mixed  $value  The value
 */
function fadTabsStore(string $handle, mixed $value): void
{
    $variables = fadTabsVariables();
    $variables->set($handle, $value);
    $variables->save();
}

/**
 * Remove the global.
 */
function fadTabsDeleteGlobal(): void
{
    $global = GlobalSet::findByHandle(FindADocSettingsGlobalCreator::GLOBAL_HANDLE);

    if ($global instanceof ConcreteGlobalSet) {
        $global->delete();
    }
}

/**
 * Save the global's blueprint: a few fields of each kind, on three tabs.
 */
function fadTabsBlueprint(): void
{
    $blueprint = BlueprintFacade::make(FindADocSettingsGlobalCreator::GLOBAL_HANDLE);
    $blueprint->setNamespace('globals');
    $blueprint->setContents([
        'tabs' => [
            'clinical_providers' => ['sections' => [['fields' => [
                ['handle' => 'provider_single_name', 'field' => ['type' => 'text']],
                ['handle' => 'provider_plural_name', 'field' => ['type' => 'text']],
                ['handle' => 'provider_fpage_intro_general', 'field' => ['type' => 'textarea']],
                ['handle' => 'provider_archive_image', 'field' => ['type' => 'assets']],
            ]]]],
            'clinical_locations' => ['sections' => [['fields' => [
                ['handle' => 'location_alert_heading', 'field' => ['type' => 'text']],
                ['handle' => 'location_single_name', 'field' => ['type' => 'text']],
            ]]]],
            'mychart_open_scheduling' => ['sections' => [['fields' => [
                ['handle' => 'mychart_scheduling_query', 'field' => ['type' => 'toggle']],
            ]]]],
        ],
    ]);
    $blueprint->save();
}

/**
 * Write pages built from the committed fixture, with any value replaced.
 *
 * @param  array<string, array<string, mixed>>  $overrides  Values to replace, keyed by page and field name
 */
function fadTabsWrite(array $overrides = []): FindADocSettingsTabsResult
{
    $pages = FindADocSettingsPages::fromPayload(MigrationApiFixtures::options('fad-settings-tabs'));

    foreach ($overrides as $page => $values) {
        $pages[$page] = [...($pages[$page] ?? []), ...$values];
    }

    return new FindADocSettingsTabsWriter()->write($pages);
}

beforeEach(function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
    ]);

    fadTabsBlueprint();

    $global = new ConcreteGlobalSet;
    $global->handle(FindADocSettingsGlobalCreator::GLOBAL_HANDLE);
    $global->sites(['default']);
    $global->save();
});

it('copies text, textarea and toggle fields from each tab page by name', function (): void {
    $result = fadTabsWrite();
    $variables = fadTabsVariables();

    expect($result->outcome)->toBe(FindADocSettingsOutcome::Written)
        ->and($result->tabs)->toBe(['clinical_providers', 'clinical_locations', 'mychart_open_scheduling'])
        ->and($result->written)->toBe(5)
        ->and($result->unchanged)->toBe(0)
        ->and($result->unwritable)->toBe([])
        ->and($variables->get('provider_single_name'))->toBe('Example Clinician')
        ->and($variables->get('provider_plural_name'))->toBe('Example Clinicians')
        ->and($variables->get('provider_fpage_intro_general'))->toBe("Example intro for\nthe clinicians page.")
        ->and($variables->get('location_single_name'))->toBe('Example Clinic')
        ->and($variables->get('mychart_scheduling_query'))->toBeTrue();
});

it('fills a field from the page value carrying the _system suffix', function (): void {
    fadTabsWrite(['uamswp-fad-locations' => ['location_alert_heading_system' => 'Weather closure']]);

    expect(fadTabsVariables()->get('location_alert_heading'))->toBe('Weather closure');
});

it('prefers the page value under the field name over the _system one', function (): void {
    fadTabsWrite(['uamswp-fad-locations' => ['location_alert_heading' => 'Own', 'location_alert_heading_system' => 'System']]);

    expect(fadTabsVariables()->get('location_alert_heading'))->toBe('Own');
});

it('leaves a field alone when WordPress left it empty or never saved it', function (mixed $value): void {
    fadTabsStore('provider_single_name', 'Kept');

    $result = fadTabsWrite(['uamswp-fad-providers' => ['provider_single_name' => $value]]);

    expect(fadTabsVariables()->get('provider_single_name'))->toBe('Kept')
        ->and($result->unwritable)->toBe([]);
})->with([
    'saved blank' => [''],
    'never saved' => [null],
]);

it('does not copy a field type it does not handle', function (): void {
    fadTabsWrite(['uamswp-fad-providers' => ['provider_archive_image' => '4521']]);

    expect(fadTabsVariables()->get('provider_archive_image'))->toBeNull();
});

it('writes a toggle WordPress saved off as false', function (mixed $value): void {
    fadTabsStore('mychart_scheduling_query', true);

    fadTabsWrite(['uamswp-fad-mychart' => ['mychart_scheduling_query_system' => $value]]);

    expect(fadTabsVariables()->get('mychart_scheduling_query'))->toBeFalse();
})->with([
    'string' => ['0'],
    'integer' => [0],
    'boolean' => [false],
]);

it('writes a toggle WordPress saved on as true', function (mixed $value): void {
    fadTabsWrite(['uamswp-fad-mychart' => ['mychart_scheduling_query_system' => $value]]);

    expect(fadTabsVariables()->get('mychart_scheduling_query'))->toBeTrue();
})->with([
    'string' => ['1'],
    'integer' => [1],
    'boolean' => [true],
]);

it('reports a value the host field cannot hold, and leaves the field alone', function (string $page, string $name, mixed $value, string $field, string $tab, string $type): void {
    fadTabsStore($field, 'Kept');

    $result = fadTabsWrite([$page => [$name => $value]]);

    expect($result->unwritable)->toBe([['tab' => $tab, 'field' => $field, 'type' => $type]])
        ->and(fadTabsVariables()->get($field))->toBe('Kept');
})->with([
    'a list in a text field' => ['uamswp-fad-providers', 'provider_plural_name', ['a', 'b'], 'provider_plural_name', 'clinical_providers', 'text'],
    'a number in a textarea' => ['uamswp-fad-providers', 'provider_fpage_intro_general', 12, 'provider_fpage_intro_general', 'clinical_providers', 'textarea'],
    'a word in a toggle' => ['uamswp-fad-mychart', 'mychart_scheduling_query_system', 'yes', 'mychart_scheduling_query', 'mychart_open_scheduling', 'toggle'],
]);

it('writes nothing on a re-run, and does not save the global again', function (): void {
    fadTabsWrite();
    Event::fake([GlobalVariablesSaved::class]);

    $result = fadTabsWrite();

    expect($result->outcome)->toBe(FindADocSettingsOutcome::Unchanged)
        ->and($result->written)->toBe(0)
        ->and($result->unchanged)->toBe(5);
    Event::assertNotDispatched(GlobalVariablesSaved::class);
});

it('saves the global once when a field changed', function (): void {
    fadTabsWrite();
    Event::fake([GlobalVariablesSaved::class]);

    $result = fadTabsWrite(['uamswp-fad-providers' => ['provider_single_name' => 'Doctor']]);

    expect($result->outcome)->toBe(FindADocSettingsOutcome::Written)
        ->and($result->written)->toBe(1)
        ->and($result->unchanged)->toBe(4)
        ->and(fadTabsVariables()->get('provider_single_name'))->toBe('Doctor');
    Event::assertDispatchedTimes(GlobalVariablesSaved::class, 1);
});

it('leaves a tab alone when the site does not serve its page', function (): void {
    fadTabsStore('location_single_name', 'Kept');
    $pages = FindADocSettingsPages::fromPayload(MigrationApiFixtures::options('fad-settings-tabs'));
    unset($pages['uamswp-fad-locations']);

    $result = new FindADocSettingsTabsWriter()->write($pages);

    expect($result->tabs)->toBe(['clinical_providers', 'mychart_open_scheduling'])
        ->and(fadTabsVariables()->get('location_single_name'))->toBe('Kept');
});

it('answers that there is no options page when the site serves none of them', function (): void {
    Event::fake([GlobalVariablesSaved::class]);

    $result = new FindADocSettingsTabsWriter()->write([]);

    expect($result->outcome)->toBe(FindADocSettingsOutcome::NoOptionsPage)
        ->and($result->tabs)->toBe([]);
    Event::assertNotDispatched(GlobalVariablesSaved::class);
});

it('answers that the global is missing when it does not exist', function (): void {
    fadTabsDeleteGlobal();

    $result = fadTabsWrite();

    expect($result->outcome)->toBe(FindADocSettingsOutcome::GlobalMissing)
        ->and($result->tabs)->toBe(['clinical_providers', 'clinical_locations', 'mychart_open_scheduling'])
        ->and($result->written)->toBe(0)
        ->and($result->unchanged)->toBe(0)
        ->and($result->unwritable)->toBe([]);
});

it('ignores a tab the blueprint does not carry', function (): void {
    $result = new FindADocSettingsTabsWriter()->write([
        'uamswp-fad-expertise' => ['expertise_single_name' => 'Example Specialty'],
        'uamswp-fad-providers' => ['provider_single_name' => 'Example Clinician'],
    ]);

    expect($result->tabs)->toBe(['clinical_providers'])
        ->and($result->written)->toBe(1)
        ->and(fadTabsVariables()->get('expertise_single_name'))->toBeNull();
});

it('lists the carried tabs from the first, when a tab it does not carry comes before them', function (): void {
    $result = new FindADocSettingsTabsWriter()->write([
        'uamswp-fad-expertise' => ['expertise_single_name' => 'Example Specialty'],
        'uamswp-fad-mychart' => ['mychart_scheduling_query_system' => '1'],
    ]);

    expect($result->tabs)->toBe(['mychart_open_scheduling']);
});

it('keeps copying a tab after a value the host field cannot hold', function (): void {
    $result = fadTabsWrite(['uamswp-fad-providers' => ['provider_plural_name' => ['a', 'b']]]);

    expect($result->unwritable)->toHaveCount(1)
        ->and($result->written)->toBe(4)
        ->and(fadTabsVariables()->get('provider_fpage_intro_general'))->toBe("Example intro for\nthe clinicians page.");
});

it('answers that the global is missing when its blueprint carries none of the served tabs', function (): void {
    $result = new FindADocSettingsTabsWriter()->write(['uamswp-fad-expertise' => ['expertise_single_name' => 'Example Specialty']]);

    expect($result->outcome)->toBe(FindADocSettingsOutcome::GlobalMissing)
        ->and(fadTabsVariables()->get('expertise_single_name'))->toBeNull();
});

it('answers that there is no options page when every served page is unsaved', function (): void {
    Event::fake([GlobalVariablesSaved::class]);

    $result = new FindADocSettingsTabsWriter()->write([
        'uamswp-fad-providers' => ['provider_single_name' => null, 'provider_plural_name' => ''],
        'uamswp-fad-mychart' => ['mychart_scheduling_query_system' => null],
    ]);

    expect($result->outcome)->toBe(FindADocSettingsOutcome::NoOptionsPage)
        ->and($result->tabs)->toBe(['clinical_providers', 'mychart_open_scheduling']);
    Event::assertNotDispatched(GlobalVariablesSaved::class);
});

it('reads as unchanged when the only value is one the field cannot hold', function (): void {
    $result = new FindADocSettingsTabsWriter()->write(['uamswp-fad-mychart' => ['mychart_scheduling_query_system' => 'maybe']]);

    expect($result->outcome)->toBe(FindADocSettingsOutcome::Unchanged)
        ->and($result->unwritable)->toHaveCount(1);
});
