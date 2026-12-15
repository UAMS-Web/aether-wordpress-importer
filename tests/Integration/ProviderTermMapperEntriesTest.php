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
    providerEntriesSave('organizations', 'o-line', 'heart', ['organization_role' => 'service_line']);
    providerEntriesSave('organizations', 'o-flag', 'flagged', ['organization_role' => true]);
    providerEntriesSave('organizations', 'o-none', 'none');

    expect(ProviderTitleMapper::academicUnitIds())
        ->toBe(['pediatrics' => 'o-dept', 'neonatology' => 'o-div', 'genetics' => 'o-program', 'nursing' => 'o-degree']);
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

it('lists each origin clinical specialization with its id, trimmed code, slug and title (#92)', function (): void {
    providerEntriesSave('clinical_specializations', 'cs-pa', '363a00000x', ['code' => ' 363A00000X ', 'title' => 'Physician Assistant'], copySlug: 'asistente');
    providerEntriesSave('clinical_specializations', 'cs-nursing', 'nursing-staff', ['code_query' => false, 'title' => 'Nursing Staff']);

    expect(ProviderTermMapper::specializationEntries())->toEqualCanonicalizing([
        ['id' => 'cs-pa', 'code' => '363A00000X', 'slug' => '363a00000x', 'title' => 'Physician Assistant'],
        ['id' => 'cs-nursing', 'code' => '', 'slug' => 'nursing-staff', 'title' => 'Nursing Staff'],
    ]);

    // An uncoded term reaches the grouping by title through the default lister
    $unreadable = [];
    $titles = ['clinical_title' => ['9' => ['slug' => 'nurses', 'name' => 'Nursing Staff']]];

    expect(new ProviderTermMapper(serviceLines: new LocationServiceLineMatcher(static fn (): array => []))->specializations(
        ['physician_title' => '9'],
        'physician_title',
        static fn (string $taxonomy): array => $titles[$taxonomy] ?? [],
        static fn (): array => [],
        $unreadable
    ))->toBe(['cs-nursing'])
        ->and($unreadable)->toBe([]);
});
