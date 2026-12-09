<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators;

use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Taxonomy as TaxonomyFacade;
use Statamic\Facades\Term as TermFacade;
use Statamic\Fieldtypes\RowId;
use Statamic\Globals\Variables as StatamicVariables;
use Statamic\Taxonomies\LocalizedTerm;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\FindADocSettingsOutcome;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\FindADocSettingsResult;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\FindADocRemovalRules;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;

/**
 * Writes the Find-a-Doc medical ontology removal rules to `uams_fad_settings` (#71).
 *
 * WordPress keeps the rules in the `remove_ontology_criteria` repeater on an ACF options page
 * (read by {@see FindADocRemovalRules}).
 * The host app keeps them in the replicator of the same name on the `uams_fad_settings` global,
 * and the two sub-fields resolve through different mechanisms:
 *
 *   - **A service line is a term in WordPress and an entry here.** `remove_service_lines` names
 *     `service_line` terms; the blueprint wants an `organizations` entry whose
 *     `organization_role` is `service_line`. Nothing records a crosswalk, so a term matches the
 *     service-line organization titled with its name, either alone or followed by
 *     ` Service Line` ("Surgical Specialties" is "Surgical Specialties Service Line"), compared
 *     without regard to case.
 *   - **A region is a term on both sides.** `remove_regions` names `region` terms, and the
 *     blueprint wants a `regions` term. The slugs differ ("northwest" against
 *     "northwest-arkansas"), so a term matches the `regions` term titled with its name.
 *
 * Both WordPress sub-fields are checkboxes, so one WordPress rule can name several service lines
 * and several regions, and matches a provider in any of the service lines and any of the
 * regions. Each host sub-field holds one value, so a rule becomes one row per service line and
 * region pair, which suppresses the same providers.
 *
 * **A term with no host counterpart is reported, and no row is written with it.** Writing the
 * row without it would widen the rule: a rule for one service line in one region, with the
 * region left out, would suppress that service line everywhere. So every pair naming the term
 * is left out, which can only narrow what is suppressed, and the term is listed in the result.
 * A rule naming neither a service line nor a region matches nothing in WordPress, so it is
 * left out and counted.
 *
 * A title two host records share resolves to neither: picking one could suppress the wrong
 * providers, so the term is reported as ambiguous and left out like a term with no match.
 *
 * **A re-run writes nothing it already wrote.** The rules replace the replicator as a whole, so
 * nothing is appended twice, and a replicator already holding exactly the same rows, in the same
 * order, each enabled and holding one value per sub-field, is not saved again, which keeps its
 * row ids. Any other replicator is rewritten, so a row disabled or added in the Control Panel is
 * replaced on every run that reaches this site's rules, not only on a run whose rules changed.
 */
final class FindADocSettingsGlobalCreator
{
    /**
     * The global set the rules live on.
     */
    public const string GLOBAL_HANDLE = 'uams_fad_settings';

    /**
     * The replicator holding the rules.
     */
    public const string FIELD_HANDLE = 'remove_ontology_criteria';

    /**
     * The replicator set each rule is written as.
     */
    public const string SET_HANDLE = 'new_removal';

    /**
     * The collection the service-line organizations live in.
     */
    public const string ORGANIZATIONS_COLLECTION = 'organizations';

    /**
     * The `organization_role` a service-line organization carries.
     */
    public const string SERVICE_LINE_ROLE = 'service_line';

    /**
     * The taxonomy the regions live in.
     */
    public const string REGIONS_TAXONOMY = 'regions';

    /**
     * The suffix a service-line organization's title carries after the WordPress term's name.
     */
    private const string SERVICE_LINE_SUFFIX = ' service line';

    /**
     * Service-line organization ids, grouped by lowercased title, read once per write.
     *
     * @var array<string, list<string>>|null
     */
    private ?array $serviceLineOrganizations = null;

    /**
     * Region term slugs, grouped by lowercased title, read once per write.
     *
     * @var array<string, list<string>>|null
     */
    private ?array $regionTerms = null;

    /**
     * Write the rules to the global.
     *
     * @param  list<array{service_lines: list<string>, regions: list<string>}>|null  $rules  The WordPress rules, or null when the site has no removal options page
     * @param  array<int|string, string>  $serviceLineNames  WordPress `service_line` term names, keyed by term id
     * @param  array<int|string, string>  $regionNames  WordPress `region` term names, keyed by term id
     * @return FindADocSettingsResult What happened, and what was left out
     */
    public function write(
        ?array $rules,
        array $serviceLineNames,
        array $regionNames
    ): FindADocSettingsResult {
        // A site with no removal options page leaves the rules another site wrote alone
        if ($rules === null) {
            return new FindADocSettingsResult(FindADocSettingsOutcome::NoOptionsPage);
        }

        // Take the global's default-site variables, which its fields are not localized from
        $global = GlobalSet::findByHandle(self::GLOBAL_HANDLE);
        $variables = $global?->inDefaultSite();

        if (! $variables instanceof StatamicVariables) {
            return new FindADocSettingsResult(FindADocSettingsOutcome::GlobalMissing);
        }

        // Resolve every rule into the host's pairs, collecting what has no counterpart
        $this->serviceLineOrganizations = null;
        $this->regionTerms = null;
        $pairs = [];
        $unresolved = [];
        $emptyRules = 0;

        foreach ($rules as $rule) {
            // A rule naming nothing matches nothing in WordPress
            if ($rule['service_lines'] === [] && $rule['regions'] === []) {
                $emptyRules++;

                continue;
            }

            // An absent sub-field matches any value, which one empty option stands for
            $serviceLines = $this->resolveAll($rule['service_lines'], 'service_line', $serviceLineNames, $unresolved);
            $regions = $this->resolveAll($rule['regions'], 'region', $regionNames, $unresolved);

            foreach ($serviceLines as $serviceLine) {
                foreach ($regions as $region) {
                    // Two rules naming the same pair write it once
                    $pairs[\serialize([$serviceLine, $region])] = [$serviceLine, $region];
                }
            }
        }

        $pairs = \array_values($pairs);
        $stored = $variables->get(self::FIELD_HANDLE);
        $previousRows = \is_array($stored) ? \count($stored) : 0;
        $result = static fn (FindADocSettingsOutcome $outcome): FindADocSettingsResult => new FindADocSettingsResult(
            $outcome,
            \count($pairs),
            \array_values($unresolved),
            $emptyRules,
            $previousRows
        );

        // A replicator already holding these pairs keeps its rows and their ids
        if ($this->storedPairs($stored) === $pairs) {
            return $result(FindADocSettingsOutcome::Unchanged);
        }

        // Replace the replicator with one row per pair
        $rows = [];

        foreach ($pairs as [$serviceLine, $region]) {
            $row = [
                'id' => (new RowId)->generate(),
                'type' => self::SET_HANDLE,
                'enabled' => true,
            ];

            if ($serviceLine !== null) {
                $row['remove_service_lines'] = $serviceLine;
            }

            if ($region !== null) {
                $row['remove_regions'] = $region;
            }

            $rows[] = $row;
        }

        $variables->set(self::FIELD_HANDLE, $rows);
        $variables->save();

        return $result(FindADocSettingsOutcome::Written);
    }

    /**
     * Resolve one sub-field's term ids to the host values a row stores.
     *
     * @param  list<string>  $termIds  The WordPress term ids
     * @param  'service_line'|'region'  $taxonomy  The WordPress taxonomy they belong to
     * @param  array<int|string, string>  $names  The taxonomy's term names, keyed by term id
     * @param  array<string, array{taxonomy: string, term_id: string, name: string|null, reason: string}>  $unresolved  The terms with no counterpart, added to
     * @return list<string|null> The host values, or a single null for an empty sub-field
     */
    private function resolveAll(
        array $termIds,
        string $taxonomy,
        array $names,
        array &$unresolved
    ): array {
        // An empty sub-field places no condition on its side of the rule
        if ($termIds === []) {
            return [null];
        }

        $values = [];

        foreach ($termIds as $termId) {
            $name = $names[$termId] ?? null;

            // A value the taxonomy has no term for cannot be matched by title
            if ($name === null) {
                $unresolved["{$taxonomy}|{$termId}"] = ['taxonomy' => $taxonomy, 'term_id' => $termId, 'name' => null, 'reason' => FindADocSettingsResult::NOT_A_TERM];

                continue;
            }

            $candidates = $this->candidates($taxonomy, $name);

            // Exactly one host record is a match; none, or two sharing the title, is reported
            if (\count($candidates) !== 1) {
                $unresolved["{$taxonomy}|{$termId}"] = [
                    'taxonomy' => $taxonomy,
                    'term_id' => $termId,
                    'name' => $name,
                    'reason' => $candidates === [] ? FindADocSettingsResult::NO_MATCH : FindADocSettingsResult::AMBIGUOUS,
                ];

                continue;
            }

            $values[] = $candidates[0];
        }

        return $values;
    }

    /**
     * The host values titled with one WordPress term name.
     *
     * @param  'service_line'|'region'  $taxonomy  The WordPress taxonomy
     * @param  string  $name  The WordPress term name
     * @return list<string> The matching host values; more than one means the title is shared
     */
    private function candidates(
        string $taxonomy,
        string $name
    ): array {
        $key = \mb_strtolower(\trim($name));

        if ($taxonomy === 'region') {
            return $this->regionTerms()[$key] ?? [];
        }

        $organizations = $this->serviceLineOrganizations();

        return $organizations[$key.self::SERVICE_LINE_SUFFIX] ?? $organizations[$key] ?? [];
    }

    /**
     * Service-line organization ids, grouped by lowercased title.
     *
     * @return array<string, list<string>>
     */
    private function serviceLineOrganizations(): array
    {
        // The memo only saves a second read of the same records, which answers the same
        if ($this->serviceLineOrganizations !== null) {
            // @pest-mutate-ignore: RemoveEarlyReturn
            return $this->serviceLineOrganizations;
        }

        $query = EntryQueryHelper::query();
        $query->where('collection', self::ORGANIZATIONS_COLLECTION);
        $query->where('organization_role', self::SERVICE_LINE_ROLE);

        $organizations = [];

        // A Stache query always answers a collection; each entry is still checked below
        /** @var Collection<int, mixed> $found */
        $found = $query->get();

        foreach ($found->all() as $entry) {
            // An entry query returns only entries, so each check only types the value
            // @pest-mutate-ignore: InstanceOfToTrue
            $title = $entry instanceof Entry ? $entry->get('title') : null;
            // @pest-mutate-ignore: InstanceOfToTrue
            $id = $entry instanceof Entry ? $entry->id() : null;

            if (\is_string($title) && \is_string($id)) {
                $organizations[\mb_strtolower(\trim($title))][] = $id;
            }
        }

        return $this->serviceLineOrganizations = $organizations;
    }

    /**
     * Region term slugs, grouped by lowercased title.
     *
     * @return array<string, list<string>>
     */
    private function regionTerms(): array
    {
        // The memo only saves a second read of the same records, which answers the same
        if ($this->regionTerms !== null) {
            // @pest-mutate-ignore: RemoveEarlyReturn
            return $this->regionTerms;
        }

        $terms = [];

        // whereTaxonomy() throws for a taxonomy that does not exist, which leaves every region unresolved
        $found = TaxonomyFacade::find(self::REGIONS_TAXONOMY) === null ? [] : TermFacade::whereTaxonomy(self::REGIONS_TAXONOMY);

        foreach ($found as $term) {
            // A term query returns only localized terms, so each check only types the value
            // @pest-mutate-ignore: InstanceOfToTrue
            $title = $term instanceof LocalizedTerm ? $term->get('title') : null;
            // @pest-mutate-ignore: InstanceOfToTrue
            $slug = $term instanceof LocalizedTerm ? $term->slug() : null;

            if (\is_string($title) && \is_string($slug)) {
                $terms[\mb_strtolower(\trim($title))][] = $slug;
            }
        }

        return $this->regionTerms = $terms;
    }

    /**
     * The pairs a stored replicator holds, in order.
     *
     * Reads both stored shapes of a one-item relationship, a bare value and a one-element list,
     * since the Control Panel writes the first and a hand-authored row may hold the second. A
     * disabled row, or one of another set, makes the replicator read as holding no pairs at all;
     * a row holding several values reads as a pair holding false. Either way it matches no
     * resolved pairs, so it is rewritten.
     *
     * @param  mixed  $stored  The replicator's stored value
     * @return list<array{0: string|false|null, 1: string|false|null}>|null The pairs, or null when a row is disabled or of another set
     */
    private function storedPairs(
        mixed $stored
    ): ?array {
        if (! \is_array($stored)) {
            return [];
        }

        $pairs = [];

        foreach ($stored as $row) {
            // Only an enabled row of the removal set is one this importer writes
            if (! \is_array($row) || ($row['type'] ?? null) !== self::SET_HANDLE || ($row['enabled'] ?? true) === false) {
                return null;
            }

            // A row holding several values reads as false, which no resolved pair equals
            $pairs[] = [
                $this->storedValue($row['remove_service_lines'] ?? null),
                $this->storedValue($row['remove_regions'] ?? null),
            ];
        }

        return $pairs;
    }

    /**
     * One stored relationship value, null when the row holds none, or false when it holds several.
     *
     * @param  mixed  $value  The stored value
     */
    private function storedValue(
        mixed $value
    ): string|false|null {
        if (\is_array($value)) {
            // A list of several values is not a row this importer writes
            if (\count($value) > 1) {
                return false;
            }

            $value = $value === [] ? null : \reset($value);
        }

        return \is_string($value) && $value !== '' ? $value : null;
    }
}
