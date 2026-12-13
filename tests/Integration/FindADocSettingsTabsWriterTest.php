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
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators\FindADocBrandOrganizationMatcher;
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
            'main' => ['sections' => [['fields' => [
                ['handle' => 'fad_default_brand_organization_clinical', 'field' => ['type' => 'entries', 'collections' => ['organizations'], 'max_items' => 1]],
                ['handle' => 'fad_default_brand_organization_affiliation', 'field' => ['type' => 'entries', 'collections' => ['organizations']]],
                ['handle' => 'fad_default_brandorg_credit', 'field' => ['type' => 'entries', 'collections' => ['organizations']]],
            ]]]],
            'clinical_providers' => ['sections' => [['fields' => [
                ['handle' => 'provider_single_name', 'field' => ['type' => 'text']],
                ['handle' => 'provider_plural_name', 'field' => ['type' => 'text']],
                ['handle' => 'provider_fpage_intro_general', 'field' => ['type' => 'textarea']],
                ['handle' => 'provider_archive_image', 'field' => ['type' => 'assets']],
                ['handle' => 'provider_archive_headline', 'field' => ['type' => 'text']],
                ['handle' => 'provider_archive_columns', 'field' => ['type' => 'integer']],
            ]]]],
            'clinical_locations' => ['sections' => [['fields' => [
                ['handle' => 'location_alert_heading', 'field' => ['type' => 'text']],
                ['handle' => 'location_single_name', 'field' => ['type' => 'text']],
                ['handle' => 'location_alert_color', 'field' => ['type' => 'radio', 'options' => [
                    ['key' => 'alert-success', 'value' => 'Success'],
                    ['key' => 'alert-warning', 'value' => 'Warning'],
                ]]],
                ['handle' => 'location_alert_body', 'field' => ['type' => 'bard']],
                ['handle' => 'location_after_hours_description', 'field' => ['type' => 'bard']],
                ['handle' => 'location_telemed_description', 'field' => ['type' => 'bard']],
                ['handle' => 'location_prescription_pharmacy', 'field' => ['type' => 'bard']],
                ['handle' => 'location_bring_to_appointment_info', 'field' => ['type' => 'bard']],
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
    'saved as an empty list' => [[]],
]);

it('leaves an image field alone when the run has no image importer, and goes on to the next field', function (): void {
    fadTabsWrite(['uamswp-fad-providers' => ['provider_archive_image' => '4521', 'provider_archive_headline' => 'Find a clinician']]);

    expect(fadTabsVariables()->get('provider_archive_image'))->toBeNull()
        ->and(fadTabsVariables()->get('provider_archive_headline'))->toBe('Find a clinician');
});

it('copies no field of a type it does not handle, and reports none', function (): void {
    $result = fadTabsWrite(['uamswp-fad-providers' => ['provider_archive_columns' => '3']]);

    expect(fadTabsVariables()->get('provider_archive_columns'))->toBeNull()
        ->and($result->unwritable)->toBe([]);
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

/**
 * A writer whose brand organizations are the two UAMS brands, as the host titles them.
 */
function fadTabsBrandWriter(): FindADocSettingsTabsWriter
{
    return new FindADocSettingsTabsWriter(new FindADocBrandOrganizationMatcher(static fn (): array => [
        ['id' => 'org-health', 'slug' => 'uams-health', 'title' => "UAMS\u{00A0}Health"],
        ['id' => 'org-uams', 'slug' => 'university-of-arkansas-for-medical-sciences', 'title' => 'University of Arkansas for Medical Sciences'],
    ]));
}

/**
 * The `brand_organization_uams` terms the brand writer is given.
 *
 * @return array<string, string>
 */
function fadTabsBrandTerms(): array
{
    return [
        'uams-health' => 'UAMS Health',
        'uams' => 'University of Arkansas for Medical Sciences',
        'example-brand' => 'Example Brand',
    ];
}

it('copies a radio value that is one of the field options', function (): void {
    fadTabsWrite(['uamswp-fad-locations' => ['location_alert_color_system' => 'alert-success']]);

    expect(fadTabsVariables()->get('location_alert_color'))->toBe('alert-success');
});

it('reads the options of a radio written as a map', function (): void {
    $blueprint = BlueprintFacade::find('globals.'.FindADocSettingsGlobalCreator::GLOBAL_HANDLE) ?? throw new RuntimeException('No blueprint.');
    $blueprint->setContents(['tabs' => ['clinical_locations' => ['sections' => [['fields' => [
        ['handle' => 'location_alert_color', 'field' => ['type' => 'radio', 'options' => ['alert-info' => 'Info', 'alert-danger' => 'Danger']]],
    ]]]]]]);
    $blueprint->save();

    $result = new FindADocSettingsTabsWriter()->write(['uamswp-fad-locations' => ['location_alert_color_system' => 'alert-danger']]);

    expect($result->written)->toBe(1)
        ->and(fadTabsVariables()->get('location_alert_color'))->toBe('alert-danger');
});

it('reports a radio value that is not one of the field options', function (mixed $value): void {
    $result = fadTabsWrite(['uamswp-fad-locations' => ['location_alert_color_system' => $value]]);

    expect($result->unwritable)->toBe([['tab' => 'clinical_locations', 'field' => 'location_alert_color', 'type' => 'radio']])
        ->and(fadTabsVariables()->get('location_alert_color'))->toBeNull();
})->with([
    'an option the field does not offer' => ['alert-danger'],
    'a label rather than a key' => ['Success'],
    'not a string' => [['alert-success']],
]);

it('matches a default brand organization by slug, and writes one entry to a single field', function (): void {
    $result = fadTabsBrandWriter()->write(['fad-settings' => ['fad_default_brandorg_clinical' => 'uams-health']], fadTabsBrandTerms());

    expect($result->written)->toBe(1)
        ->and($result->unmatched)->toBe([])
        ->and(fadTabsVariables()->get('fad_default_brand_organization_clinical'))->toBe('org-health');
});

it('matches a default brand organization by its term name when the slugs differ', function (): void {
    fadTabsBrandWriter()->write(['fad-settings' => ['fad_default_brandorg_affiliation' => ['uams', 'uams-health']]], fadTabsBrandTerms());

    expect(fadTabsVariables()->get('fad_default_brand_organization_affiliation'))->toBe(['org-uams', 'org-health']);
});

it('writes the brand organizations that match and reports the rest', function (): void {
    $result = fadTabsBrandWriter()->write(['fad-settings' => ['fad_default_brandorg_affiliation' => ['uams', 'example-brand', 'gone']]], fadTabsBrandTerms());

    expect(fadTabsVariables()->get('fad_default_brand_organization_affiliation'))->toBe(['org-uams'])
        ->and($result->unmatched)->toBe([
            ['tab' => 'main', 'field' => 'fad_default_brand_organization_affiliation', 'slug' => 'example-brand', 'name' => 'Example Brand', 'reason' => 'no_match'],
            ['tab' => 'main', 'field' => 'fad_default_brand_organization_affiliation', 'slug' => 'gone', 'name' => null, 'reason' => 'no_match'],
        ]);
});

it('leaves a brand organization field alone when none of its slugs match', function (): void {
    fadTabsStore('fad_default_brand_organization_clinical', 'org-kept');

    $result = fadTabsBrandWriter()->write(['fad-settings' => ['fad_default_brandorg_clinical' => 'example-brand']], fadTabsBrandTerms());

    expect(fadTabsVariables()->get('fad_default_brand_organization_clinical'))->toBe('org-kept')
        ->and($result->outcome)->toBe(FindADocSettingsOutcome::Unchanged)
        ->and($result->unwritable)->toBe([])
        ->and($result->unmatched)->toHaveCount(1);
});

it('reports a title two brand organizations share', function (): void {
    $writer = new FindADocSettingsTabsWriter(new FindADocBrandOrganizationMatcher(static fn (): array => [
        ['id' => 'org-a', 'slug' => 'a', 'title' => 'UAMS Health'],
        ['id' => 'org-b', 'slug' => 'b', 'title' => 'uams  health'],
    ]));

    $result = $writer->write(['fad-settings' => ['fad_default_brandorg_clinical' => 'uams-health']], fadTabsBrandTerms());

    expect($result->unmatched)->toBe([
        ['tab' => 'main', 'field' => 'fad_default_brand_organization_clinical', 'slug' => 'uams-health', 'name' => 'UAMS Health', 'reason' => 'ambiguous'],
    ]);
});

it('reports a brand organization value the field cannot hold', function (mixed $value, string $field): void {
    $result = fadTabsBrandWriter()->write(['fad-settings' => [FindADocSettingsTabsWriter::NAME_ALIASES[$field] => $value]], fadTabsBrandTerms());

    expect($result->unwritable)->toBe([['tab' => 'main', 'field' => $field, 'type' => 'entries']])
        ->and($result->unmatched)->toBe([])
        ->and(fadTabsVariables()->get($field))->toBeNull();
})->with([
    'two slugs in a single field' => [['uams', 'uams-health'], 'fad_default_brand_organization_clinical'],
    'a number' => [7, 'fad_default_brand_organization_affiliation'],
    'a list holding a number' => [['uams', 7], 'fad_default_brand_organization_affiliation'],
    'a map' => [['a' => 'uams'], 'fad_default_brand_organization_affiliation'],
]);

it('writes a brand organization once when two slugs reach the same entry', function (): void {
    fadTabsBrandWriter()->write(['fad-settings' => ['fad_default_brandorg_affiliation' => ['uams-health', 'uams-health']]], fadTabsBrandTerms());

    expect(fadTabsVariables()->get('fad_default_brand_organization_affiliation'))->toBe(['org-health']);
});

it('copies no entries field it has no source for', function (): void {
    $result = fadTabsBrandWriter()->write(['fad-settings' => ['fad_default_brandorg_credit' => ['uams']]], fadTabsBrandTerms());

    expect(fadTabsVariables()->get('fad_default_brandorg_credit'))->toBeNull()
        ->and($result->outcome)->toBe(FindADocSettingsOutcome::NoOptionsPage);
});

it('writes nothing on a re-run of the brand organizations', function (): void {
    $pages = ['fad-settings' => ['fad_default_brandorg_clinical' => 'uams', 'fad_default_brandorg_affiliation' => ['uams-health']]];
    fadTabsBrandWriter()->write($pages, fadTabsBrandTerms());

    $result = fadTabsBrandWriter()->write($pages, fadTabsBrandTerms());

    expect($result->outcome)->toBe(FindADocSettingsOutcome::Unchanged)
        ->and($result->unchanged)->toBe(2);
});

it('fills each brand organization field from its WordPress name', function (string $field, string $name): void {
    $blueprint = BlueprintFacade::find('globals.'.FindADocSettingsGlobalCreator::GLOBAL_HANDLE) ?? throw new RuntimeException('No blueprint.');
    $blueprint->setContents(['tabs' => ['main' => ['sections' => [['fields' => [
        ['handle' => $field, 'field' => ['type' => 'entries', 'collections' => ['organizations']]],
    ]]]]]]);
    $blueprint->save();

    fadTabsBrandWriter()->write(['fad-settings' => [$name => ['uams-health']]], fadTabsBrandTerms());

    expect(fadTabsVariables()->get($field))->toBe(['org-health']);
})->with([
    ['fad_default_brand_organization_clinical', 'fad_default_brandorg_clinical'],
    ['fad_default_brand_organization_affiliation', 'fad_default_brandorg_affiliation'],
    ['fad_default_brand_organization_credit', 'fad_default_brandorg_credit'],
    ['fad_default_brand_organization_locationcreated', 'fad_default_brandorg_locationcreated'],
    ['fad_default_brand_organization_copyright', 'fad_default_brandorg_copyright'],
]);

it('goes on to the next brand organization field after one none of whose slugs match', function (): void {
    fadTabsBrandWriter()->write(['fad-settings' => ['fad_default_brandorg_clinical' => 'example-brand', 'fad_default_brandorg_affiliation' => ['uams']]], fadTabsBrandTerms());

    expect(fadTabsVariables()->get('fad_default_brand_organization_affiliation'))->toBe(['org-uams']);
});

it('goes on to the next field after an entries field it has no source for', function (): void {
    $blueprint = BlueprintFacade::find('globals.'.FindADocSettingsGlobalCreator::GLOBAL_HANDLE) ?? throw new RuntimeException('No blueprint.');
    $blueprint->setContents(['tabs' => ['clinical_providers' => ['sections' => [['fields' => [
        ['handle' => 'provider_unknown_entries', 'field' => ['type' => 'entries', 'collections' => ['organizations']]],
        ['handle' => 'provider_single_name', 'field' => ['type' => 'text']],
    ]]]]]]);
    $blueprint->save();

    new FindADocSettingsTabsWriter()->write(['uamswp-fad-providers' => ['provider_unknown_entries' => ['uams'], 'provider_single_name' => 'Doctor']]);

    expect(fadTabsVariables()->get('provider_single_name'))->toBe('Doctor');
});

it('compares a radio value with numeric option keys exactly', function (string $value, ?string $written): void {
    $blueprint = BlueprintFacade::find('globals.'.FindADocSettingsGlobalCreator::GLOBAL_HANDLE) ?? throw new RuntimeException('No blueprint.');
    $blueprint->setContents(['tabs' => ['clinical_locations' => ['sections' => [['fields' => [
        ['handle' => 'location_alert_color', 'field' => ['type' => 'radio', 'options' => [1 => 'One', 2 => 'Two']]],
    ]]]]]]);
    $blueprint->save();

    new FindADocSettingsTabsWriter()->write(['uamswp-fad-locations' => ['location_alert_color_system' => $value]]);

    expect(fadTabsVariables()->get('location_alert_color'))->toBe($written);
})->with([
    'a key' => ['2', '2'],
    'a key spelled another way' => ['02', null],
]);

it('writes each brand organization once, as a list, when a slug repeats before another', function (): void {
    fadTabsBrandWriter()->write(['fad-settings' => ['fad_default_brandorg_affiliation' => ['uams-health', 'uams-health', 'uams']]], fadTabsBrandTerms());

    expect(fadTabsVariables()->get('fad_default_brand_organization_affiliation'))->toBe(['org-health', 'org-uams']);
});

it('writes rich text WordPress kept as HTML to a Bard field', function (): void {
    $result = fadTabsWrite(['uamswp-fad-locations' => ['location_alert_body_system' => '<p>Closed <strong>today</strong>.</p>']]);

    expect(fadTabsVariables()->get('location_alert_body'))->toBe([
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'Closed '],
            ['type' => 'text', 'text' => 'today', 'marks' => [['type' => 'bold']]],
            ['type' => 'text', 'text' => '.'],
        ]],
    ])->and($result->unwritable)->toBe([]);
});

it('paragraphs rich text WordPress kept as plain lines', function (): void {
    fadTabsWrite(['uamswp-fad-locations' => ['location_alert_body_system' => "Line one\n\nLine two"]]);

    expect(fadTabsVariables()->get('location_alert_body'))->toBe([
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Line one']]],
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Line two']]],
    ]);
});

it('fills a location rich text field from the shorter WordPress name', function (string $handle, string $name): void {
    fadTabsWrite(['uamswp-fad-locations' => [
        $name => '<p>From the shorter name.</p>',
        $handle => '<p>Not this one.</p>',
    ]]);

    expect(fadTabsVariables()->get($handle))->toBe([
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'From the shorter name.']]],
    ]);
})->with([
    'after hours' => ['location_after_hours_description', 'location_afterhours_descr_system'],
    'telemedicine' => ['location_telemed_description', 'location_telemed_descr_system'],
    'prescription pharmacy' => ['location_prescription_pharmacy', 'location_prescription_pharm_system'],
]);

it('leaves a Bard field alone when the rich text parses to nothing, and goes on to the next field', function (string $value): void {
    fadTabsStore('location_alert_body', [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Kept']]]]);

    $result = fadTabsWrite(['uamswp-fad-locations' => [
        'location_alert_body_system' => $value,
        'location_afterhours_descr_system' => '<p>After it.</p>',
    ]]);

    expect(fadTabsVariables()->get('location_alert_body'))->toBe([['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Kept']]]])
        ->and(fadTabsVariables()->get('location_after_hours_description'))->toBe([['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'After it.']]]])
        ->and($result->unwritable)->toBe([])
        ->and($result->written)->toBe(6);
})->with([
    'an empty paragraph' => ['<p></p>'],
    'whitespace' => [' '],
]);

it('reports rich text that is not a string, and leaves the field alone', function (): void {
    $result = fadTabsWrite(['uamswp-fad-locations' => ['location_alert_body_system' => ['<p>Closed</p>']]]);

    expect(fadTabsVariables()->get('location_alert_body'))->toBeNull()
        ->and($result->unwritable)->toBe([['tab' => 'clinical_locations', 'field' => 'location_alert_body', 'type' => 'bard']]);
});

it('copies no Bard field it has no WordPress value for', function (): void {
    fadTabsWrite(['uamswp-fad-locations' => ['location_alert_body_system' => '<p>Closed</p>']]);

    expect(fadTabsVariables()->get('location_bring_to_appointment_info'))->toBeNull();
});

it('writes nothing on a re-run of the rich text', function (): void {
    $pages = ['uamswp-fad-locations' => ['location_alert_body_system' => '<p>Closed <em>today</em>.</p>']];

    fadTabsWrite($pages);

    Event::fake([GlobalVariablesSaved::class]);

    $result = fadTabsWrite($pages);

    expect($result->written)->toBe(0)
        ->and($result->unchanged)->toBe(6)
        ->and($result->outcome)->toBe(FindADocSettingsOutcome::Unchanged);

    Event::assertNotDispatched(GlobalVariablesSaved::class);
});

/**
 * Write pages built from the committed fixture through an image importer that records each id.
 *
 * @param  array<string, array<string, mixed>>  $overrides  Values to replace, keyed by page and field name
 * @param  array<int, string|null>  $paths  The path each attachment id imports to, keyed by id, or null when it cannot
 * @param  list<string>  $asked  The ids the importer was asked for, in order
 */
function fadTabsWriteImages(array $overrides, array $paths, array &$asked = []): FindADocSettingsTabsResult
{
    $pages = FindADocSettingsPages::fromPayload(MigrationApiFixtures::options('fad-settings-tabs'));

    foreach ($overrides as $page => $values) {
        $pages[$page] = [...($pages[$page] ?? []), ...$values];
    }

    return new FindADocSettingsTabsWriter()->write($pages, [], static function (string $id) use ($paths, &$asked): ?string {
        $asked[] = $id;

        return $paths[$id] ?? null;
    });
}

it('fills an image field with the path its attachment imports to', function (mixed $id): void {
    $asked = [];
    $result = fadTabsWriteImages(['uamswp-fad-providers' => ['provider_archive_image' => $id]], ['4521' => 'fad/provider-archive.jpg'], $asked);

    expect(fadTabsVariables()->get('provider_archive_image'))->toBe('fad/provider-archive.jpg')
        ->and($asked)->toBe(['4521'])
        ->and($result->unimported)->toBe([])
        ->and($result->unwritable)->toBe([]);
})->with([
    'an id ACF answers as a string' => ['4521'],
    'an id ACF answers as an integer' => [4521],
]);

it('imports the attachment with the smallest id there is', function (mixed $id): void {
    $asked = [];
    fadTabsWriteImages(['uamswp-fad-providers' => ['provider_archive_image' => $id]], ['1' => 'fad/first.jpg'], $asked);

    expect(fadTabsVariables()->get('provider_archive_image'))->toBe('fad/first.jpg')
        ->and($asked)->toBe(['1']);
})->with([
    'as a string' => ['1'],
    'as an integer' => [1],
]);

it('reports an image that could not be imported, leaves its field alone, and goes on', function (): void {
    fadTabsStore('provider_archive_image', 'fad/kept.jpg');

    $result = fadTabsWriteImages(['uamswp-fad-providers' => ['provider_archive_image' => '77', 'provider_archive_headline' => 'Find a clinician']], []);

    expect(fadTabsVariables()->get('provider_archive_image'))->toBe('fad/kept.jpg')
        ->and(fadTabsVariables()->get('provider_archive_headline'))->toBe('Find a clinician')
        ->and($result->unimported)->toBe([['tab' => 'clinical_providers', 'field' => 'provider_archive_image', 'attachment' => '77']])
        ->and($result->unwritable)->toBe([]);
});

it('reports an image value that is not an attachment id, asks the importer for nothing, and goes on', function (mixed $value): void {
    $asked = [];
    $result = fadTabsWriteImages(['uamswp-fad-providers' => ['provider_archive_image' => $value, 'provider_archive_headline' => 'Find a clinician']], ['4521' => 'fad/provider-archive.jpg'], $asked);

    expect(fadTabsVariables()->get('provider_archive_image'))->toBeNull()
        ->and(fadTabsVariables()->get('provider_archive_headline'))->toBe('Find a clinician')
        ->and($asked)->toBe([])
        ->and($result->unwritable)->toBe([['tab' => 'clinical_providers', 'field' => 'provider_archive_image', 'type' => 'assets']])
        ->and($result->unimported)->toBe([]);
})->with([
    'a word' => ['photo'],
    'a zero string' => ['0'],
    'a zero' => [0],
    'a negative id' => [-4521],
    'a leading zero' => ['04521'],
    'a trailing letter' => ['4521a'],
    'a leading letter' => ['a4521'],
    'a float' => [45.21],
    'an image array' => [['id' => 4521]],
]);

it('asks the importer for nothing when WordPress left the image empty', function (mixed $value): void {
    $asked = [];
    $result = fadTabsWriteImages(['uamswp-fad-providers' => ['provider_archive_image' => $value]], [], $asked);

    expect($asked)->toBe([])
        ->and($result->unimported)->toBe([])
        ->and($result->unwritable)->toBe([]);
})->with([
    'unsaved' => [null],
    'saved blank' => [''],
]);

it('writes nothing on a re-run of an image it already wrote', function (): void {
    fadTabsWriteImages(['uamswp-fad-providers' => ['provider_archive_image' => '4521']], ['4521' => 'fad/provider-archive.jpg']);
    Event::fake([GlobalVariablesSaved::class]);

    $result = fadTabsWriteImages(['uamswp-fad-providers' => ['provider_archive_image' => '4521']], ['4521' => 'fad/provider-archive.jpg']);

    expect($result->written)->toBe(0)
        ->and($result->unchanged)->toBeGreaterThan(0);
    Event::assertNotDispatched(GlobalVariablesSaved::class);
});

it('reads as unchanged when the only image could not be imported', function (): void {
    $pages = ['uamswp-fad-providers' => ['provider_archive_image' => '77']];

    $result = new FindADocSettingsTabsWriter()->write($pages, [], static fn (string $id): ?string => null);

    expect($result->outcome)->toBe(FindADocSettingsOutcome::Unchanged)
        ->and($result->written)->toBe(0)
        ->and($result->unchanged)->toBe(0)
        ->and($result->unimported)->toBe([['tab' => 'clinical_providers', 'field' => 'provider_archive_image', 'attachment' => '77']]);
});
