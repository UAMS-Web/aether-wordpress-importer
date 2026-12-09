<?php

declare(strict_types=1);

/**
 * Tests that the Find-a-Doc ontology removal rules reach `uams_fad_settings` (#71): each
 * WordPress rule becomes one replicator row per service line and region pair, a service line
 * resolves to an `organizations` entry and a region to a `regions` term, a term with no host
 * counterpart is reported rather than written, and a re-run writes nothing it already wrote.
 *
 * @command  php vendor/bin/pest tests/Integration/FindADocSettingsGlobalCreatorTest.php
 */

use Statamic\Entries\Entry as ConcreteEntry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy as TaxonomyFacade;
use Statamic\Facades\Term as TermFacade;
use Statamic\Globals\GlobalSet as ConcreteGlobalSet;
use Statamic\Globals\Variables as StatamicVariables;
use Statamic\Taxonomies\Taxonomy as ConcreteTaxonomy;
use Statamic\Taxonomies\Term as ConcreteTerm;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators\FindADocSettingsGlobalCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\FindADocSettingsOutcome;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\FindADocSettingsResult;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\FindADocRemovalRules;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * WordPress `service_line` term names, keyed by term id.
 *
 * @return array<int|string, string>
 */
function fadServiceLineNames(): array
{
    return ['5286' => 'Musculoskeletal', '5290' => 'Surgical Specialties', '7979' => 'Section of Pediatric Cardiology'];
}

/**
 * WordPress `region` term names, keyed by term id.
 *
 * @return array<int|string, string>
 */
function fadRegionNames(): array
{
    return ['5629' => 'Northwest Arkansas', '5625' => 'Central Arkansas', '9999' => 'Nowhere Arkansas'];
}

/**
 * Save an `organizations` entry.
 *
 * @param  string  $id  The entry id
 * @param  string  $title  The entry title
 * @param  string  $role  The entry's `organization_role`
 */
function fadOrganization(string $id, string $title, string $role = 'service_line'): void
{
    $entry = EntryFacade::make();

    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry.');
    }

    $entry->id($id);
    $entry->collection('organizations');
    $entry->locale('default');
    $entry->slug($id);
    $entry->data(['title' => $title, 'organization_role' => $role]);
    $entry->save();
}

/**
 * The default site's `uams_fad_settings` variables.
 */
function fadVariables(): StatamicVariables
{
    $variables = GlobalSet::findByHandle(FindADocSettingsGlobalCreator::GLOBAL_HANDLE)?->in('default');

    return $variables instanceof StatamicVariables
        ? $variables
        : throw new RuntimeException('uams_fad_settings has no default localization.');
}

/**
 * The stored rows, without the ids a write generates.
 *
 * @return list<array<mixed>>
 */
function fadRows(): array
{
    $rows = fadVariables()->get(FindADocSettingsGlobalCreator::FIELD_HANDLE);

    if (! is_array($rows)) {
        return [];
    }

    return array_values(array_map(
        static function (mixed $row): array {
            $row = is_array($row) ? $row : [];
            unset($row['id']);

            return $row;
        },
        $rows
    ));
}

/**
 * A stored row's service line and region, joined by a bar.
 *
 * @param  array<mixed>  $row  The stored row
 */
function fadPair(array $row): string
{
    $serviceLine = $row['remove_service_lines'] ?? '';
    $region = $row['remove_regions'] ?? '';

    return (is_string($serviceLine) ? $serviceLine : '?').'|'.(is_string($region) ? $region : '?');
}

/**
 * Write the rules with the standard term names.
 *
 * @param  list<array{service_lines: list<string>, regions: list<string>}>|null  $rules  The WordPress rules
 */
function fadWrite(?array $rules): FindADocSettingsResult
{
    return new FindADocSettingsGlobalCreator()->write($rules, fadServiceLineNames(), fadRegionNames());
}

beforeEach(function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
    ]);

    $collection = CollectionFacade::make('organizations');
    $collection->sites(['default']);
    $collection->save();

    // Two service lines, titled with and without the suffix, and a department sharing a name
    fadOrganization('org-msk', 'Musculoskeletal Service Line');
    fadOrganization('org-surgical', 'Surgical Specialties');
    fadOrganization('org-dept', 'Section of Pediatric Cardiology', 'department_clinical');

    $taxonomy = TaxonomyFacade::make('regions');

    if (! $taxonomy instanceof ConcreteTaxonomy) {
        throw new RuntimeException('Taxonomy::make() did not return a concrete taxonomy.');
    }

    $taxonomy->sites(['default']);
    $taxonomy->save();

    foreach (['northwest-arkansas' => 'Northwest Arkansas', 'central-arkansas' => 'Central Arkansas'] as $slug => $title) {
        $term = TermFacade::make();

        if (! $term instanceof ConcreteTerm) {
            throw new RuntimeException('Term::make() did not return a concrete term.');
        }

        $term->taxonomy('regions');
        $term->slug($slug);
        $term->set('title', $title);
        $term->save();
    }

    $global = new ConcreteGlobalSet;
    $global->handle(FindADocSettingsGlobalCreator::GLOBAL_HANDLE);
    $global->sites(['default']);
    $global->save();
});

it('writes a rule naming both a service line and a region as one row', function (): void {
    $result = fadWrite([['service_lines' => ['5286'], 'regions' => ['5629']]]);

    expect($result->outcome)->toBe(FindADocSettingsOutcome::Written)
        ->and($result->rows)->toBe(1)
        ->and($result->unresolved)->toBe([])
        ->and(fadRows())->toBe([[
            'type' => 'new_removal',
            'enabled' => true,
            'remove_service_lines' => 'org-msk',
            'remove_regions' => 'northwest-arkansas',
        ]]);
});

it('resolves the service line to an organizations entry and the region to a regions term', function (): void {
    fadWrite([
        ['service_lines' => [], 'regions' => ['5625']],
        ['service_lines' => ['5290'], 'regions' => []],
    ]);

    // The region-only row names no service line, and the service-line-only row no region
    expect(fadRows())->toBe([
        ['type' => 'new_removal', 'enabled' => true, 'remove_regions' => 'central-arkansas'],
        ['type' => 'new_removal', 'enabled' => true, 'remove_service_lines' => 'org-surgical'],
    ]);
});

it('writes one row per service line and region pair for a rule naming several of each', function (): void {
    $result = fadWrite([['service_lines' => ['5286', '5290'], 'regions' => ['5629', '5625']]]);

    expect($result->rows)->toBe(4)
        ->and(array_map(
            static fn (array $row): string => fadPair($row),
            fadRows()
        ))->toBe([
            'org-msk|northwest-arkansas',
            'org-msk|central-arkansas',
            'org-surgical|northwest-arkansas',
            'org-surgical|central-arkansas',
        ]);
});

it('leaves out a rule naming neither, and counts it', function (): void {
    $result = fadWrite([
        ['service_lines' => [], 'regions' => []],
        ['service_lines' => ['5286'], 'regions' => []],
    ]);

    expect($result->emptyRules)->toBe(1)
        ->and($result->rows)->toBe(1)
        ->and(fadRows())->toHaveCount(1);
});

it('clears the rules when the options page holds none', function (): void {
    fadWrite([['service_lines' => ['5286'], 'regions' => ['5629']]]);

    $result = fadWrite([]);

    expect($result->outcome)->toBe(FindADocSettingsOutcome::Written)
        ->and($result->rows)->toBe(0)
        ->and($result->previousRows)->toBe(1)
        ->and(fadRows())->toBe([]);
});

it('leaves the rules alone for a site with no removal options page', function (): void {
    fadWrite([['service_lines' => ['5286'], 'regions' => ['5629']]]);

    $result = fadWrite(null);

    expect($result->outcome)->toBe(FindADocSettingsOutcome::NoOptionsPage)
        ->and(fadRows())->toHaveCount(1);
});

/**
 * @param  array{service_lines: list<string>, regions: list<string>}  $rule  The WordPress rule
 * @param  list<array<string, string|null>>  $unresolved  The terms expected to be reported
 * @param  list<string>  $pairs  The pairs expected to be written
 */
it('reports a term with no host counterpart and writes no row naming it', function (array $rule, array $unresolved, array $pairs): void {
    /** @var list<array{service_lines: list<string>, regions: list<string>}> $rules */
    $rules = [$rule];
    $result = fadWrite($rules);

    expect($result->unresolved)->toBe($unresolved)
        ->and(array_map(
            static fn (array $row): string => fadPair($row),
            fadRows()
        ))->toBe($pairs);
})->with([
    // Left out entirely rather than widened to the service line in every region
    'the only region has no term' => [
        ['service_lines' => ['5286'], 'regions' => ['9999']],
        [['taxonomy' => 'region', 'term_id' => '9999', 'name' => 'Nowhere Arkansas', 'reason' => 'no_match']],
        [],
    ],
    // A department is not a service line, even with the same title
    'the service line matches only a department' => [
        ['service_lines' => ['7979'], 'regions' => ['5629']],
        [['taxonomy' => 'service_line', 'term_id' => '7979', 'name' => 'Section of Pediatric Cardiology', 'reason' => 'no_match']],
        [],
    ],
    'a term id the terms endpoint did not serve' => [
        ['service_lines' => ['1234'], 'regions' => []],
        [['taxonomy' => 'service_line', 'term_id' => '1234', 'name' => null, 'reason' => 'not_a_term']],
        [],
    ],
    // The resolvable region still pairs with the service line
    'one of two regions has no term' => [
        ['service_lines' => ['5286'], 'regions' => ['9999', '5625']],
        [['taxonomy' => 'region', 'term_id' => '9999', 'name' => 'Nowhere Arkansas', 'reason' => 'no_match']],
        ['org-msk|central-arkansas'],
    ],
    // A value that is not a term id is left out with its rule, not read as "any region"
    'a region value that is not a term id' => [
        ['service_lines' => ['5286'], 'regions' => ['northwest']],
        [['taxonomy' => 'region', 'term_id' => 'northwest', 'name' => null, 'reason' => 'not_a_term']],
        [],
    ],
]);

it('leaves out a term whose title two host records share, rather than picking one', function (): void {
    fadOrganization('org-msk-2', 'Musculoskeletal Service Line');

    $result = fadWrite([['service_lines' => ['5286'], 'regions' => ['5629']], ['service_lines' => ['5290'], 'regions' => ['5629']]]);

    expect($result->unresolved)->toBe([['taxonomy' => 'service_line', 'term_id' => '5286', 'name' => 'Musculoskeletal', 'reason' => 'ambiguous']])
        ->and(array_map(static fn (array $row): string => fadPair($row), fadRows()))->toBe(['org-surgical|northwest-arkansas']);
});

it('rewrites a replicator holding a row this importer would not write', function (array $row): void {
    $variables = fadVariables();
    $variables->set(FindADocSettingsGlobalCreator::FIELD_HANDLE, [$row]);
    $variables->save();

    $result = fadWrite([['service_lines' => ['5286'], 'regions' => ['5629']]]);

    expect($result->outcome)->toBe(FindADocSettingsOutcome::Written)
        ->and($result->previousRows)->toBe(1)
        ->and(fadRows())->toHaveCount(1)
        ->and(fadRows()[0]['enabled'])->toBeTrue()
        ->and(fadPair(fadRows()[0]))->toBe('org-msk|northwest-arkansas');
})->with([
    'a disabled row' => [['id' => 'off', 'type' => 'new_removal', 'enabled' => false, 'remove_service_lines' => 'org-msk', 'remove_regions' => 'northwest-arkansas']],
    'a row of another set' => [['id' => 'other', 'type' => 'old_removal', 'enabled' => true, 'remove_service_lines' => 'org-msk', 'remove_regions' => 'northwest-arkansas']],
    'a row holding two service lines' => [['id' => 'two', 'type' => 'new_removal', 'enabled' => true, 'remove_service_lines' => ['org-msk', 'org-surgical'], 'remove_regions' => 'northwest-arkansas']],
]);

it('writes nothing on a re-run, keeping the row ids', function (): void {
    $rules = [['service_lines' => ['5286'], 'regions' => ['5629']], ['service_lines' => [], 'regions' => ['5625']]];
    fadWrite($rules);
    $before = fadVariables()->get(FindADocSettingsGlobalCreator::FIELD_HANDLE);

    $result = fadWrite($rules);

    expect($result->outcome)->toBe(FindADocSettingsOutcome::Unchanged)
        ->and($result->rows)->toBe(2)
        ->and(fadVariables()->get(FindADocSettingsGlobalCreator::FIELD_HANDLE))->toBe($before);
});

it('recognizes rows an editor stored as one-element lists', function (): void {
    $variables = fadVariables();
    $variables->set(FindADocSettingsGlobalCreator::FIELD_HANDLE, [
        ['id' => 'kept', 'type' => 'new_removal', 'enabled' => true, 'remove_service_lines' => ['org-msk'], 'remove_regions' => ['northwest-arkansas']],
    ]);
    $variables->save();

    $result = fadWrite([['service_lines' => ['5286'], 'regions' => ['5629']]]);

    expect($result->outcome)->toBe(FindADocSettingsOutcome::Unchanged);
});

it('replaces rows that differ rather than appending to them', function (): void {
    fadWrite([['service_lines' => ['5286'], 'regions' => ['5629']]]);

    fadWrite([['service_lines' => ['5290'], 'regions' => ['5629']]]);

    expect(fadRows())->toHaveCount(1)
        ->and(fadRows()[0]['remove_service_lines'])->toBe('org-surgical');
});

it('reports a missing global and writes nothing', function (): void {
    $global = GlobalSet::findByHandle(FindADocSettingsGlobalCreator::GLOBAL_HANDLE);

    if ($global instanceof ConcreteGlobalSet) {
        $global->delete();
    }

    $result = fadWrite([['service_lines' => ['5286'], 'regions' => ['5629']]]);

    expect($result->outcome)->toBe(FindADocSettingsOutcome::GlobalMissing);
});

it('writes the fixture payload\'s rules: both criteria, region only and service line only, leaving out the empty one', function (): void {
    $result = new FindADocSettingsGlobalCreator()->write(
        FindADocRemovalRules::fromPayload(MigrationApiFixtures::options('fad-removal-rules')),
        ['11' => 'Musculoskeletal', '12' => 'Surgical Specialties'],
        ['21' => 'Northwest Arkansas', '22' => 'Central Arkansas']
    );

    expect($result->outcome)->toBe(FindADocSettingsOutcome::Written)
        ->and($result->emptyRules)->toBe(1)
        ->and($result->unresolved)->toBe([])
        ->and(fadRows())->toBe([
            ['type' => 'new_removal', 'enabled' => true, 'remove_service_lines' => 'org-msk', 'remove_regions' => 'northwest-arkansas'],
            ['type' => 'new_removal', 'enabled' => true, 'remove_regions' => 'central-arkansas'],
            ['type' => 'new_removal', 'enabled' => true, 'remove_service_lines' => 'org-surgical'],
        ]);
});

it('writes no rows for the fixture payload with no rules', function (): void {
    $result = new FindADocSettingsGlobalCreator()->write(
        FindADocRemovalRules::fromPayload(MigrationApiFixtures::options('fad-no-removal-rules')),
        [],
        []
    );

    expect($result->rows)->toBe(0)
        ->and($result->emptyRules)->toBe(0)
        ->and(fadRows())->toBe([]);
});
