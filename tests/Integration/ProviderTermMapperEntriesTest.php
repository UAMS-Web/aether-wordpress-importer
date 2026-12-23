<?php

declare(strict_types=1);

use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy as TaxonomyFacade;
use Statamic\Facades\Term as TermFacade;
use Statamic\Taxonomies\Taxonomy;
use Statamic\Taxonomies\Term;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationServiceLineMatcher;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderResidentMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderTermMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderTitleMapper;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

beforeEach(function (): void {
    config(['statamic.search.indexes' => []]);
    Site::setSites(['default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'], 'other' => ['name' => 'Other', 'locale' => 'en_US', 'url' => '/other/']]);
});

/**
 * Save an entry, and optionally a localized copy of it in the other site.
 *
 * @param  string  $collection  The collection handle, created when missing
 * @param  string  $id  The entry id
 * @param  string  $slug  The slug
 * @param  array<string, mixed>  $data  The entry's values
 * @param  ?string  $copySlug  The localized copy's slug; no copy when null
 */
function providerEntriesSave(string $collection, string $id, string $slug, array $data = [], ?string $copySlug = null): void
{
    if (CollectionFacade::find($collection) === null) {
        $made = CollectionFacade::make($collection);
        $made->sites(['default', 'other']);
        $made->save();
    }

    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $entry->collection($collection);
    $entry->locale('default');
    $entry->id($id);
    $entry->slug($slug);
    $entry->data(['title' => $slug, ...$data]);
    $entry->save();

    if ($copySlug !== null) {
        $copy = $entry->makeLocalization('other');

        if (! $copy instanceof Entry) {
            throw new RuntimeException('Could not make a localized entry.');
        }

        $copy->id("{$id}-other");
        $copy->slug($copySlug);
        $copy->save();
    }
}

it('lists every origin entry carrying each value (#92)', function (): void {
    providerEntriesSave('clinical_specializations', 'cs-pa-one', 'physician-assistant', ['code' => '363A00000X'], copySlug: 'asistente');
    providerEntriesSave('clinical_specializations', 'cs-pa-two', '363a00000x', ['code' => '363A00000X']);
    providerEntriesSave('clinical_specializations', 'cs-im', 'internal-medicine', ['code' => '207R00000X']);
    providerEntriesSave('clinical_specializations', 'cs-grouping', 'nursing-staff');

    $lists = ProviderTermMapper::entryIdLists('clinical_specializations', static fn (Entry $entry): mixed => $entry->get('code'));
    \ksort($lists);
    $lists = \array_map(static function (array $ids): array {
        \sort($ids);

        return $ids;
    }, $lists);

    expect($lists)->toBe(['207R00000X' => ['cs-im'], '363A00000X' => ['cs-pa-one', 'cs-pa-two']]);
});

it('reports a clinical title whose code two entries carry, through the entries Statamic holds (#92)', function (): void {
    providerEntriesSave('clinical_specializations', 'cs-pa-one', 'physician-assistant', ['code' => '363A00000X']);
    providerEntriesSave('clinical_specializations', 'cs-pa-two', '363a00000x', ['code' => '363A00000X']);
    $terms = ['clinical_title' => ['3' => ['slug' => 'pa', 'name' => 'Certified PA']]];

    $mapped = new ProviderTermMapper(serviceLines: new LocationServiceLineMatcher(static fn (): array => []))->map(
        ['physician_title' => '3'],
        static fn (string $taxonomy): array => $terms[$taxonomy] ?? [],
        static fn (string $taxonomy, string $key): array => $taxonomy === 'clinical_title' && $key === 'clinical_specialization_code' ? ['3' => '363A00000X'] : []
    );

    expect($mapped['data'])->toBe([])
        ->and($mapped['unreadable'])->toHaveCount(1)
        ->and($mapped['unreadable'][0] ?? '')->toStartWith("physician_title: clinical title 'pa' (Certified PA) has the taxonomy code 363A00000X, which 2 clinical_specializations entries carry (");
});

it('lists only the origin entries of a collection that have a value, by that value', function (): void {
    providerEntriesSave('patient_types', 'pt-adults', 'adults', copySlug: 'adultos');
    providerEntriesSave('patient_types', 'pt-children', 'children');
    providerEntriesSave('other_things', 'other-1', 'elsewhere');

    expect(ProviderTermMapper::entryIds('patient_types', static fn (Entry $entry): mixed => $entry->slug()))
        ->toBe(['adults' => 'pt-adults', 'children' => 'pt-children'])
        ->and(ProviderTermMapper::entryIds('patient_types', static fn (Entry $entry): mixed => $entry->slug() === 'adults' ? '' : 5))
        ->toBe([])
        ->and(ProviderTermMapper::entryIds('no_such_collection', static fn (Entry $entry): mixed => $entry->slug()))
        ->toBe([]);
});

it('lists the academic units, by slug, and nothing with another role', function (): void {
    providerEntriesSave('organizations', 'o-dept', 'pediatrics', ['organization_role' => 'department_academic']);
    providerEntriesSave('organizations', 'o-div', 'neonatology', ['organization_role' => 'division_academic']);
    providerEntriesSave('organizations', 'o-program', 'genetics', ['organization_role' => 'program_academic']);
    providerEntriesSave('organizations', 'o-degree', 'nursing', ['organization_role' => 'program_academic_degree']);
    providerEntriesSave('organizations', 'o-fellowship', 'cardiology-fellowship', ['organization_role' => 'program_academic_fellowship']);
    providerEntriesSave('organizations', 'o-residency', 'surgery-residency', ['organization_role' => 'program_academic_residency']);
    providerEntriesSave('organizations', 'o-line', 'heart', ['organization_role' => 'service_line']);
    providerEntriesSave('organizations', 'o-flag', 'flagged', ['organization_role' => true]);
    providerEntriesSave('organizations', 'o-none', 'none');

    expect(ProviderTitleMapper::academicUnitIds())
        ->toBe(['pediatrics' => 'o-dept', 'neonatology' => 'o-div', 'genetics' => 'o-program', 'nursing' => 'o-degree', 'cardiology-fellowship' => 'o-fellowship', 'surgery-residency' => 'o-residency']);
});

it('lists the units an academic leadership row takes, a college and a campus among them, and nothing with another role (#1102)', function (): void {
    providerEntriesSave('organizations', 'o-com', 'college-of-medicine', ['organization_role' => 'college']);
    providerEntriesSave('organizations', 'o-dept', 'pediatrics', ['organization_role' => 'department_academic']);
    providerEntriesSave('organizations', 'o-rc', 'regional-campuses', ['organization_role' => 'campus']);
    providerEntriesSave('organizations', 'o-dean', 'office-of-the-dean', ['organization_role' => 'department_institutional']);
    providerEntriesSave('organizations', 'o-none', 'none');

    expect(ProviderTitleMapper::academicUnitIds(ProviderTitleMapper::ACADEMIC_LEADERSHIP_UNIT_ROLES))
        ->toBe(['college-of-medicine' => 'o-com', 'pediatrics' => 'o-dept', 'regional-campuses' => 'o-rc'])
        ->and(ProviderTitleMapper::academicUnitIds())->toBe(['pediatrics' => 'o-dept'])
        ->and(ProviderTitleMapper::academicUnitIds(ProviderResidentMapper::RESIDENT_UNIT_ROLES))->toBe(['pediatrics' => 'o-dept', 'regional-campuses' => 'o-rc']);
});

it('lists the institutional departments, by slug, and nothing with another role (#1076)', function (): void {
    providerEntriesSave('organizations', 'o-dean', 'office-of-the-dean', ['organization_role' => 'department_institutional']);
    providerEntriesSave('organizations', 'o-hr', 'human-resources', ['organization_role' => 'department_institutional']);
    providerEntriesSave('organizations', 'o-com', 'college-of-medicine', ['organization_role' => 'college']);
    providerEntriesSave('organizations', 'o-dept', 'pediatrics', ['organization_role' => 'department_academic']);
    providerEntriesSave('organizations', 'o-none', 'none');

    expect(ProviderTitleMapper::institutionalUnitIds())
        ->toBe(['office-of-the-dean' => 'o-dean', 'human-resources' => 'o-hr']);
});

it('reads credentials, patient types and clinical specializations from Statamic by default', function (): void {
    $taxonomy = TaxonomyFacade::make('credentials');

    if (! $taxonomy instanceof Taxonomy) {
        throw new RuntimeException('Could not make a taxonomy.');
    }

    $taxonomy->sites(['default']);
    $taxonomy->save();

    $term = TermFacade::make();

    if (! $term instanceof Term) {
        throw new RuntimeException('Could not make a term.');
    }

    $term->taxonomy('credentials');
    $term->slug('m-d');
    $term->in('default');
    $term->set('title', 'M.D.');
    $term->save();

    providerEntriesSave('patient_types', 'pt-adults', 'adults');
    providerEntriesSave('clinical_specializations', 'cs-im', 'internal-medicine', ['code' => '207R00000X']);

    $terms = [
        'degree' => ['1' => ['slug' => 'm-d', 'name' => 'M.D.']],
        'patient_type' => ['2' => ['slug' => 'adults', 'name' => 'Adults']],
        'clinical_title' => ['3' => ['slug' => 'internist', 'name' => 'Internist']],
    ];

    $mapped = new ProviderTermMapper(serviceLines: new LocationServiceLineMatcher(static fn (): array => []))->map(
        ['physician_degree' => '1', 'physician_patient_types' => '2', 'physician_title' => '3'],
        static fn (string $taxonomy): array => $terms[$taxonomy] ?? [],
        static fn (string $taxonomy, string $key): array => $taxonomy === 'clinical_title' && $key === 'clinical_specialization_code' ? ['3' => '207R00000X'] : []
    );

    expect($mapped['data'])->toBe(['credentials' => ['m-d'], 'patient_types' => ['pt-adults'], 'clinical_specializations' => ['cs-im']])
        ->and($mapped['unreadable'])->toBe([]);
});
