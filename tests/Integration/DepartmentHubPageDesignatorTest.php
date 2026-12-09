<?php

declare(strict_types=1);

/**
 * Integration tests for `DepartmentHubPageDesignator` (#68).
 *
 * Everything asserted here is reachable from a minimal Statamic: a `pages` collection with
 * two blueprints, the multisite settings global set, and entries whose ids carry a WordPress
 * post id the way the importer writes them (`{slug}-{wordpress_id}-{random}`).
 *
 * The stored shape is asserted as a bare id, `toBe($id)`, for the reason
 * `DepartmentOrganizationDesignatorTest` gives: `department_hub_page` is an `entries` field
 * with `max_items: 1`, and that is the shape the Control Panel writes.
 *
 * @command  php vendor/bin/pest tests/Integration/DepartmentHubPageDesignatorTest.php
 */

use Illuminate\Support\Facades\Event;
use Statamic\Entries\Entry as ConcreteEntry;
use Statamic\Events\EntrySaved;
use Statamic\Events\GlobalVariablesSaved;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint;
use Statamic\Globals\GlobalSet as ConcreteGlobalSet;
use Statamic\Globals\Variables as StatamicVariables;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\DepartmentHubPageDesignator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\DepartmentHubPageOutcome;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\DepartmentOrganizationDesignator;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Save a `pages` blueprint.
 *
 * @param  string  $handle  The blueprint handle
 */
function hubPageBlueprint(string $handle): void
{
    $blueprint = BlueprintFacade::make($handle);
    $blueprint->setNamespace('collections.pages');
    $blueprint->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]);
    $blueprint->save();
}

/**
 * Save a `pages` entry imported from a WordPress page, on the `page` blueprint.
 *
 * @param  string  $wordPressId  The WordPress post id the entry id carries
 * @param  string  $site  The site the entry is on
 * @return string The entry id
 */
function hubPage(string $wordPressId, string $site = 'default'): string
{
    $entry = EntryFacade::make();

    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $id = "news-{$wordPressId}-abc123{$site}";
    $entry->id($id);
    $entry->collection('pages');
    $entry->locale($site);
    $entry->slug('news');
    // The page importer writes the blueprint into the data as well as the property
    $entry->blueprint('page');
    $entry->data(['title' => 'News', 'blueprint' => 'page']);
    $entry->save();

    return $id;
}

/**
 * The blueprint a pages entry is on, as the Stache holds it.
 *
 * @param  string  $id  The entry id
 */
function hubPageBlueprintOf(string $id): string
{
    $entry = EntryFacade::find($id);

    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException("Entry '$id' was not found.");
    }

    $blueprint = $entry->blueprint();

    if (! $blueprint instanceof Blueprint) {
        throw new RuntimeException("Entry '$id' has no blueprint.");
    }

    return (string) $blueprint->handle();
}

/**
 * The blueprint a pages entry's file would record.
 *
 * @param  string  $id  The entry id
 */
function hubPageFileBlueprintOf(string $id): mixed
{
    $entry = EntryFacade::find($id);

    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException("Entry '$id' was not found.");
    }

    $fileData = $entry->fileData();

    return is_array($fileData) ? ($fileData['blueprint'] ?? null) : null;
}

/**
 * The localized multisite settings for a site.
 *
 * @param  string  $site  The site handle
 */
function hubSettings(string $site = 'default'): StatamicVariables
{
    $localized = GlobalSet::findByHandle(DepartmentOrganizationDesignator::GLOBAL_HANDLE)?->in($site);

    if (! $localized instanceof StatamicVariables) {
        throw new RuntimeException("The multisite settings global has no '$site' localization.");
    }

    return $localized;
}

beforeEach(function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'other' => ['name' => 'Other', 'locale' => 'en_US', 'url' => '/other/'],
    ]);

    $collection = CollectionFacade::make('pages');
    $collection->sites(['default', 'other']);
    $collection->save();

    hubPageBlueprint('page');
    hubPageBlueprint(DepartmentHubPageDesignator::HUB_BLUEPRINT);

    $global = new ConcreteGlobalSet;
    $global->handle(DepartmentOrganizationDesignator::GLOBAL_HANDLE);
    $global->sites(['default', 'other']);
    $global->save();
});

afterEach(function (): void {
    // Blueprints are not Stache items, so they are removed by hand
    foreach (['collections.pages.page', 'collections.pages.'.DepartmentHubPageDesignator::HUB_BLUEPRINT] as $handle) {
        $blueprint = BlueprintFacade::find($handle);

        if ($blueprint instanceof Blueprint) {
            $blueprint->delete();
        }
    }
});

it('designates the posts page as a bare id and moves it onto the hub blueprint', function (): void {
    $id = hubPage('9101');

    $result = new DepartmentHubPageDesignator()->designate('default', '9101');

    expect($result->outcome)->toBe(DepartmentHubPageOutcome::Designated)
        ->and($result->wordPressPageId)->toBe('9101')
        ->and($result->blueprintMissing)->toBeFalse()
        ->and(hubSettings()->get(DepartmentHubPageDesignator::FIELD_HANDLE))->toBe($id)
        ->and(hubPageBlueprintOf($id))->toBe(DepartmentHubPageDesignator::HUB_BLUEPRINT)
        // The file records the hub blueprint too, not the one the page was imported on
        ->and(hubPageFileBlueprintOf($id))->toBe(DepartmentHubPageDesignator::HUB_BLUEPRINT);
});

it('leaves a site with no posts page undesignated, and touches no page', function (): void {
    $id = hubPage('9101');

    $result = new DepartmentHubPageDesignator()->designate('default', null);

    expect($result->outcome)->toBe(DepartmentHubPageOutcome::NoPostsPage)
        ->and(hubSettings()->get(DepartmentHubPageDesignator::FIELD_HANDLE))->toBeNull()
        ->and(hubPageBlueprintOf($id))->toBe('page');
});

it('does not clear a hand-set designation when the site has no posts page', function (): void {
    $id = hubPage('9101');
    $settings = hubSettings();
    $settings->set(DepartmentHubPageDesignator::FIELD_HANDLE, $id);
    $settings->save();

    new DepartmentHubPageDesignator()->designate('default', null);

    expect(hubSettings()->get(DepartmentHubPageDesignator::FIELD_HANDLE))->toBe($id);
});

it('reports a posts page that did not import, and writes nothing', function (): void {
    $id = hubPage('9101');

    $result = new DepartmentHubPageDesignator()->designate('default', '4242');

    expect($result->outcome)->toBe(DepartmentHubPageOutcome::DanglingReference)
        ->and($result->outcome->isReportable())->toBeTrue()
        ->and($result->wordPressPageId)->toBe('4242')
        ->and(hubSettings()->get(DepartmentHubPageDesignator::FIELD_HANDLE))->toBeNull()
        ->and(hubPageBlueprintOf($id))->toBe('page');
});

it('does not match a WordPress id that only prefixes the page id', function (): void {
    hubPage('91010');

    expect(new DepartmentHubPageDesignator()->designate('default', '9101')->outcome)
        ->toBe(DepartmentHubPageOutcome::DanglingReference);
});

it('finds the posts page only on the site being designated', function (): void {
    hubPage('9101', 'other');

    expect(new DepartmentHubPageDesignator()->designate('default', '9101')->outcome)
        ->toBe(DepartmentHubPageOutcome::DanglingReference)
        ->and(hubSettings('other')->get(DepartmentHubPageDesignator::FIELD_HANDLE))->toBeNull();
});

it('writes nothing on a re-run', function (): void {
    $id = hubPage('9101');
    $designator = new DepartmentHubPageDesignator;
    $designator->designate('default', '9101');

    $second = $designator->designate('default', '9101');

    expect($second->outcome)->toBe(DepartmentHubPageOutcome::AlreadyDesignated)
        ->and($second->outcome->isReportable())->toBeFalse()
        ->and(hubSettings()->get(DepartmentHubPageDesignator::FIELD_HANDLE))->toBe($id)
        ->and(hubPageBlueprintOf($id))->toBe(DepartmentHubPageDesignator::HUB_BLUEPRINT);
});

it('saves the designation and the page once, and neither again on a re-run', function (): void {
    hubPage('9101');
    $saves = ['global' => 0, 'entry' => 0];
    Event::listen(GlobalVariablesSaved::class, function () use (&$saves): void {
        $saves['global']++;
    });
    Event::listen(EntrySaved::class, function () use (&$saves): void {
        $saves['entry']++;
    });

    $designator = new DepartmentHubPageDesignator;
    $designator->designate('default', '9101');
    $designator->designate('default', '9101');

    expect($saves)->toBe(['global' => 1, 'entry' => 1]);
});

it('recognizes a designation authored as a single-element array, and leaves it as authored', function (): void {
    $id = hubPage('9101');
    $settings = hubSettings();
    $settings->set(DepartmentHubPageDesignator::FIELD_HANDLE, [$id]);
    $settings->save();

    $result = new DepartmentHubPageDesignator()->designate('default', '9101');

    // The page still moves onto the hub blueprint, which is a change
    expect($result->outcome)->toBe(DepartmentHubPageOutcome::Designated)
        ->and(hubSettings()->get(DepartmentHubPageDesignator::FIELD_HANDLE))->toBe([$id]);
});

it('replaces a designation naming another page', function (): void {
    $old = hubPage('8000');
    $id = hubPage('9101');
    $settings = hubSettings();
    $settings->set(DepartmentHubPageDesignator::FIELD_HANDLE, $old);
    $settings->save();

    $result = new DepartmentHubPageDesignator()->designate('default', '9101');

    expect($result->outcome)->toBe(DepartmentHubPageOutcome::Designated)
        ->and(hubSettings()->get(DepartmentHubPageDesignator::FIELD_HANDLE))->toBe($id);
});

it('counts moving the page onto the hub blueprint as a change when the designation already stands', function (): void {
    $id = hubPage('9101');
    $settings = hubSettings();
    $settings->set(DepartmentHubPageDesignator::FIELD_HANDLE, $id);
    $settings->save();

    $result = new DepartmentHubPageDesignator()->designate('default', '9101');

    expect($result->outcome)->toBe(DepartmentHubPageOutcome::Designated)
        ->and(hubPageBlueprintOf($id))->toBe(DepartmentHubPageDesignator::HUB_BLUEPRINT);
});

it('designates without the hub blueprint when the pages collection has none, and says so', function (): void {
    BlueprintFacade::find('collections.pages.'.DepartmentHubPageDesignator::HUB_BLUEPRINT)?->delete();
    $id = hubPage('9101');

    $result = new DepartmentHubPageDesignator()->designate('default', '9101');

    expect($result->outcome)->toBe(DepartmentHubPageOutcome::Designated)
        ->and($result->blueprintMissing)->toBeTrue()
        ->and(hubSettings()->get(DepartmentHubPageDesignator::FIELD_HANDLE))->toBe($id)
        ->and(hubPageBlueprintOf($id))->toBe('page');
});

it('reports a missing global set', function (): void {
    hubPage('9101');
    $global = GlobalSet::findByHandle(DepartmentOrganizationDesignator::GLOBAL_HANDLE);

    if (! $global instanceof ConcreteGlobalSet) {
        throw new RuntimeException('The multisite settings global was not created.');
    }

    $global->delete();

    expect(new DepartmentHubPageDesignator()->designate('default', '9101')->outcome)
        ->toBe(DepartmentHubPageOutcome::GlobalMissing);
});

it('reports a global set not localized for the site', function (): void {
    hubPage('9101');
    $global = GlobalSet::findByHandle(DepartmentOrganizationDesignator::GLOBAL_HANDLE);

    if (! $global instanceof ConcreteGlobalSet) {
        throw new RuntimeException('The multisite settings global was not created.');
    }

    $global->sites(['other']);
    $global->save();

    expect(new DepartmentHubPageDesignator()->designate('default', '9101')->outcome)
        ->toBe(DepartmentHubPageOutcome::SiteUnavailable);
});

it('reports every outcome that leaves a site undesignated for a reason to act on', function (): void {
    expect(array_values(array_map(
        static fn (DepartmentHubPageOutcome $outcome): string => $outcome->value,
        array_filter(DepartmentHubPageOutcome::cases(), static fn (DepartmentHubPageOutcome $outcome): bool => $outcome->isReportable())
    )))->toBe(['dangling_reference', 'global_missing', 'site_unavailable']);
});
