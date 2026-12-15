<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

use Closure;
use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationLanguageMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationServiceLineMatcher;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationTermMatcher;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;

/**
 * Maps a Find-a-Doc provider's term fields onto the `person` blueprint (wordpress-importer#8).
 *
 * WordPress keeps each as a list of term ids in postmeta, in the order an editor chose,
 * so each id is resolved through the export's term list and the order is kept:
 *
 * - `physician_languages` becomes `language`, BCP 47 codes from the same table the
 *   location import uses.
 * - `physician_degree` becomes `credentials`, matched to existing `credentials` terms by
 *   slug or title; none is created. The host splits Ph.D. in two, so a Ph.D. held beside
 *   another doctorate becomes `phd_nonclinical` and a Ph.D. held alone `phd_clinical`,
 *   and either is noted for an editor's check.
 * - `physician_patient_types` becomes `patient_types`, the `patient_types` entries with
 *   the term's slug.
 * - `physician_service_line` becomes `service_line`, the one `organizations` entry with
 *   the service-line role it matches.
 * - `physician_title` becomes `clinical_specializations`, the entry carrying the NUCC
 *   taxonomy code the `clinical_title` term stores as `clinical_specialization_code`,
 *   whatever either title says. A term with no code (a grouping or a UAMS extension)
 *   matches by slug, then by title (#92). No entry is created, so a term the host does
 *   not have, or one more than one entry could be, is reported.
 * - `physician_associations`, `physician_affiliation` and `physician_gmb_cat` become
 *   `member_of`, `clinical_hospital_affiliation` and
 *   `google_business_profile_clinical_category`, matched to existing terms by slug or
 *   title; none is created. Only the first ten categories are kept, the field's limit.
 *
 * A term with no match, an id the export does not define, and a value that is not a
 * list of ids are reported.
 */
final class ProviderTermMapper
{
    /**
     * The credential a Ph.D. held beside another doctorate becomes.
     */
    public const string PHD_NONCLINICAL = 'phd_nonclinical';

    /**
     * The credential a Ph.D. held alone becomes.
     */
    public const string PHD_CLINICAL = 'phd_clinical';

    /**
     * The WordPress degree slugs that are doctorates, beside which a Ph.D. is a research degree.
     *
     * @var list<string>
     */
    public const array DOCTORATES = ['m-d', 'd-o', 'pharm-d', 'psy-d', 'au-d', 'o-d', 'd-d-s', 'dpm', 'dpt', 'dc'];

    /**
     * The term fields matched to existing terms: each meta key, as its WordPress taxonomy.
     *
     * @var array<string, string>
     */
    public const array MATCHED = [
        'physician_associations' => 'association',
        'physician_affiliation' => 'affiliation',
        'physician_gmb_cat' => 'gmb_cat_provider',
    ];

    /**
     * Each `MATCHED` taxonomy's field and Statamic taxonomy.
     *
     * @var array<string, array{field: string, taxonomy: string, single: bool}>
     */
    public const array MATCHED_TARGETS = [
        'association' => ['field' => 'member_of', 'taxonomy' => 'membership_organizations', 'single' => false],
        'affiliation' => ['field' => 'clinical_hospital_affiliation', 'taxonomy' => 'affiliations_hospital', 'single' => false],
        'gmb_cat_provider' => ['field' => 'google_business_profile_clinical_category', 'taxonomy' => 'google_business_profile_categories', 'single' => false],
    ];

    /**
     * The most Google Business Profile categories the field holds.
     */
    public const int MAX_CATEGORIES = 10;

    /**
     * Lists the `patient_types` entries as slug to id.
     *
     * @var Closure(): array<string, string>
     */
    private readonly Closure $patientTypes;

    /**
     * The `patient_types` entries, once read.
     *
     * @var ?array<string, string>
     */
    private ?array $patientTypeIds = null;

    /**
     * Lists the `clinical_specializations` entries, each with its id, code, slug and title.
     *
     * @var Closure(): list<array{id: string, code: string, slug: string, title: string}>
     */
    private readonly Closure $specializations;

    /**
     * The `clinical_specializations` entry ids by code, by slug and by normalized title, once read.
     *
     * @var ?array{codes: array<string, list<string>>, slugs: array<string, list<string>>, titles: array<string, list<string>>}
     */
    private ?array $specializationIndex = null;

    /**
     * Create the mapper.
     *
     * @param  LocationTermMatcher  $credentials  Matches degrees to `credentials` terms
     * @param  LocationServiceLineMatcher  $serviceLines  Matches service lines to `organizations` entries
     * @param  (Closure(): array<string, string>)|null  $patientTypes  Lists the `patient_types` entries as slug to id; reads Statamic when null
     * @param  (Closure(): list<array{id: string, code: string, slug: string, title: string}>)|null  $specializations  Lists the `clinical_specializations` entries with their id, code, slug and title; reads Statamic when null
     * @param  LocationTermMatcher  $matched  Matches the `MATCHED` taxonomies to existing terms
     */
    public function __construct(
        private readonly LocationTermMatcher $credentials = new LocationTermMatcher(null, ['degree' => ['field' => 'credentials', 'taxonomy' => 'credentials', 'single' => false]]),
        private readonly LocationServiceLineMatcher $serviceLines = new LocationServiceLineMatcher,
        ?Closure $patientTypes = null,
        ?Closure $specializations = null,
        private readonly LocationTermMatcher $matched = new LocationTermMatcher(null, self::MATCHED_TARGETS)
    ) {
        $this->patientTypes = $patientTypes ?? static fn (): array => self::entryIds('patient_types', static fn (Entry $entry): mixed => $entry->slug());
        $this->specializations = $specializations ?? self::specializationEntries(...);
    }

    /**
     * Map a provider's term fields.
     *
     * @param  array<string, string>  $meta  The provider's postmeta, one value per key
     * @param  Closure(string): array<array-key, array{slug: string, name: string}>  $terms  The export's terms in one taxonomy, by term id
     * @param  (Closure(string, string): array<array-key, string>)|null  $termMeta  One meta value of the export's terms in a taxonomy, by term id; none when null
     * @param  string  $collection  The collection the provider is imported to, named in the report of a missing category
     * @return array{data: array<string, string|list<string>>, unreadable: list<string>, notes: list<string>} The term fields, each value left out, and each value to check
     */
    public function map(array $meta, Closure $terms, ?Closure $termMeta = null, string $collection = 'people'): array
    {
        $data = [];
        $unreadable = [];
        $notes = [];

        // Languages, as BCP 47 codes
        $codes = [];

        foreach (self::resolve($meta, 'physician_languages', $terms('language'), $unreadable) as $term) {
            $code = LocationLanguageMapper::CODES[$term['slug']] ?? null;

            if ($code === null) {
                $unreadable[] = "physician_languages: language '{$term['slug']}' ({$term['name']}) has no BCP 47 code";
            } else {
                $codes[] = $code;
            }
        }

        if ($codes !== []) {
            $data['language'] = array_values(array_unique($codes));
        }

        // Credentials, in the provider's order, with the Ph.D. split decided
        $degrees = self::resolve($meta, 'physician_degree', $terms('degree'), $unreadable);
        // Codes, slugs and ids are strings, which no loose comparison confuses with each other
        // @pest-mutate-ignore: TrueToFalse
        $doctorate = array_filter($degrees, static fn (array $term): bool => \in_array($term['slug'], self::DOCTORATES, true)) !== [];
        $credentials = [];

        foreach ($degrees as $term) {
            if ($term['slug'] === 'ph-d') {
                $slug = $doctorate ? self::PHD_NONCLINICAL : self::PHD_CLINICAL;
                $notes[] = "physician_degree: Ph.D. imported as {$slug}, ".($doctorate ? 'beside another doctorate' : 'the only doctorate');
            } else {
                $matched = $this->credentials->map([['taxonomy' => 'degree', 'slug' => $term['slug'], 'name' => $term['name']]]);
                $unreadable = [...$unreadable, ...$matched['unreadable']];
                $slug = $matched['data']['credentials'][0] ?? null;
            }

            // Codes, slugs and ids are strings, which no loose comparison confuses with each other
            // @pest-mutate-ignore: TrueToFalse
            if (\is_string($slug) && ! \in_array($slug, $credentials, true)) {
                $credentials[] = $slug;
            }
        }

        if ($credentials !== []) {
            $data['credentials'] = $credentials;
        }

        // Patient types, by slug
        $this->patientTypeIds ??= ($this->patientTypes)();
        $patientTypes = [];

        foreach (self::resolve($meta, 'physician_patient_types', $terms('patient_type'), $unreadable) as $term) {
            $id = $this->patientTypeIds[$term['slug']] ?? null;

            if ($id === null) {
                $unreadable[] = "physician_patient_types: patient type '{$term['slug']}' ({$term['name']}) has no patient_types entry";
            } else {
                $patientTypes[] = $id;
            }
        }

        if ($patientTypes !== []) {
            $data['patient_types'] = array_values(array_unique($patientTypes));
        }

        // The service line, which holds one organization
        $serviceLines = $this->serviceLines->map($meta['physician_service_line'] ?? '', $terms('service_line'), 'physician_service_line');
        $unreadable = [...$unreadable, ...$serviceLines['unreadable']];
        $organizations = $serviceLines['data']['service_line'] ?? [];

        if (\is_array($organizations) && $organizations !== []) {
            $data['service_line'] = $organizations[0];

            if (\count($organizations) > 1) {
                $unreadable[] = "physician_service_line: kept '{$organizations[0]}', and left out '".implode("', '", \array_slice($organizations, 1))."', because service_line holds one organization";
            }
        }

        // The clinical specialization, by the taxonomy code its title term stores
        $specializations = $this->specializations($meta, 'physician_title', $terms, $termMeta, $unreadable);

        if ($specializations !== []) {
            $data['clinical_specializations'] = $specializations;
        }

        // Memberships, hospital affiliations and Google Business Profile categories, matched to existing terms
        foreach (self::MATCHED as $key => $taxonomy) {
            $resolved = self::resolve($meta, $key, $terms($taxonomy), $unreadable);

            // A missing category is reported with the collection a curator lists in the
            // seeded term's `collections` (wordpress-importer#49)
            $details = [];

            if ($taxonomy === 'gmb_cat_provider') {
                foreach ($resolved as $term) {
                    $details["{$taxonomy}:{$term['slug']}"] = "seed it with {$collection} in its collections";
                }
            }

            $matched = $this->matched->map(array_map(
                static fn (array $term): array => ['taxonomy' => $taxonomy, 'slug' => $term['slug'], 'name' => $term['name']],
                $resolved
            ), $details);
            $unreadable = [...$unreadable, ...$matched['unreadable']];
            $data = [...$data, ...$matched['data']];
        }

        // Google Business Profile allows ten categories, the first the primary
        $categories = $data['google_business_profile_clinical_category'] ?? [];

        if (\is_array($categories) && \count($categories) > self::MAX_CATEGORIES) {
            $data['google_business_profile_clinical_category'] = \array_slice($categories, 0, self::MAX_CATEGORIES);
            $unreadable[] = 'physician_gmb_cat: kept the first '.self::MAX_CATEGORIES." categories, and left out '".implode("', '", \array_slice($categories, self::MAX_CATEGORIES))."'";
        }

        return ['data' => $data, 'unreadable' => $unreadable, 'notes' => $notes];
    }

    /**
     * Resolve a field of `clinical_title` term ids to `clinical_specializations` entries.
     * A term with a NUCC taxonomy code matches the entry carrying that code, and only
     * that; a term with none matches by slug, then by title (#92). No entry is created:
     * a term nothing matches, or more than one entry could be, is reported. Shared with
     * the areas of expertise, whose `schema_nucc_multiple` holds the same terms.
     *
     * @param  array<string, string>  $meta  The post's postmeta, one value per key
     * @param  string  $key  The meta key holding the term ids
     * @param  Closure(string): array<array-key, array{slug: string, name: string}>  $terms  The export's terms in one taxonomy, by term id
     * @param  (Closure(string, string): array<array-key, string>)|null  $termMeta  One meta value of the export's terms in a taxonomy, by term id; none when null
     * @param  list<string>  $unreadable  Each value left out, added to
     * @return list<string> The entry ids, in stored order, once each
     */
    public function specializations(array $meta, string $key, Closure $terms, ?Closure $termMeta, array &$unreadable): array
    {
        $titles = self::resolve($meta, $key, $terms('clinical_title'), $unreadable);

        if ($titles === []) {
            return [];
        }

        $termCodes = $termMeta instanceof Closure ? $termMeta('clinical_title', 'clinical_specialization_code') : [];
        $this->specializationIndex ??= self::indexSpecializations(($this->specializations)());
        $index = $this->specializationIndex;
        $specializations = [];

        foreach ($titles as $term) {
            $code = trim($termCodes[$term['id']] ?? '');
            $label = "{$key}: clinical title '{$term['slug']}' ({$term['name']})";

            // A coded term matches by its code alone; an uncoded one by slug, then by title
            if ($code !== '') {
                $ids = $index['codes'][$code] ?? [];
                $missing = "{$label} has the taxonomy code {$code}, which no clinical_specializations entry carries";
                $shared = "{$label} has the taxonomy code {$code}, which %d clinical_specializations entries carry (%s); none is linked";
            } else {
                $ids = $index['slugs'][$term['slug']] ?? $index['titles'][LocationTermMatcher::normalize($term['name'])] ?? [];
                $missing = "{$label} has no taxonomy code, and no clinical_specializations entry has its slug or title";
                $shared = "{$label} has no taxonomy code, and %d clinical_specializations entries have its slug or title (%s); none is linked";
            }

            if ($ids === []) {
                $unreadable[] = $missing;
            } elseif (\count($ids) > 1) {
                $unreadable[] = \sprintf($shared, \count($ids), implode(', ', $ids));
            } else {
                $specializations[] = $ids[0];
            }
        }

        return array_values(array_unique($specializations));
    }

    /**
     * Index the `clinical_specializations` entries by code, by slug and by normalized title.
     *
     * @param  list<array{id: string, code: string, slug: string, title: string}>  $entries  The entries
     * @return array{codes: array<string, list<string>>, slugs: array<string, list<string>>, titles: array<string, list<string>>} The entry ids under each key
     */
    private static function indexSpecializations(array $entries): array
    {
        $index = ['codes' => [], 'slugs' => [], 'titles' => []];

        foreach ($entries as $entry) {
            // An entry with no code is reached only through its slug or title
            if ($entry['code'] !== '') {
                $index['codes'][$entry['code']][] = $entry['id'];
            }

            // A blank slug or title is never a match
            if ($entry['slug'] !== '') {
                $index['slugs'][$entry['slug']][] = $entry['id'];
            }

            $title = LocationTermMatcher::normalize($entry['title']);

            if ($title !== '') {
                $index['titles'][$title][] = $entry['id'];
            }
        }

        return $index;
    }

    /**
     * The origin `clinical_specializations` entries, each with its id, code, slug and title.
     *
     * @return list<array{id: string, code: string, slug: string, title: string}> The entries
     */
    public static function specializationEntries(): array
    {
        $query = EntryQueryHelper::query();
        $query->where('collection', 'clinical_specializations');

        $found = $query->get();
        $entries = [];

        // An entry query answers with a collection of entries; the checks only narrow the types
        // @pest-mutate-ignore: InstanceOfToTrue
        $all = $found instanceof Collection ? $found->all() : [];

        // A localized copy shares its origin's values, so only origins are read
        foreach ($all as $entry) {
            // @pest-mutate-ignore: InstanceOfToTrue
            if (! $entry instanceof Entry || $entry->hasOrigin() === true) {
                continue;
            }

            $id = $entry->id();
            $code = $entry->get('code');
            $slug = $entry->slug();
            $title = $entry->get('title');

            if (\is_string($id)) {
                $entries[] = [
                    'id' => $id,
                    'code' => \is_string($code) ? trim($code) : '',
                    'slug' => \is_string($slug) ? $slug : '',
                    'title' => \is_string($title) ? $title : '',
                ];
            }
        }

        return $entries;
    }

    /**
     * The origin entries of a collection, as one of their values to id.
     *
     * @param  string  $collection  The collection handle
     * @param  Closure(Entry): mixed  $key  Reads the value an entry is listed under
     * @return array<string, string> The ids, by that value
     */
    public static function entryIds(string $collection, Closure $key): array
    {
        $query = EntryQueryHelper::query();
        $query->where('collection', $collection);

        $found = $query->get();
        $ids = [];

        // An entry query answers with a collection of entries; the checks only narrow the types
        // @pest-mutate-ignore: InstanceOfToTrue
        $entries = $found instanceof Collection ? $found->all() : [];

        // A localized copy shares its origin's values, so only origins are read
        foreach ($entries as $entry) {
            // @pest-mutate-ignore: InstanceOfToTrue
            if (! $entry instanceof Entry || $entry->hasOrigin() === true) {
                continue;
            }

            $id = $entry->id();
            $value = $key($entry);

            if (\is_string($id) && \is_string($value) && $value !== '') {
                $ids[$value] = $id;
            }
        }

        return $ids;
    }

    /**
     * Resolve a stored list of term ids, in order.
     *
     * @param  array<string, string>  $meta  The provider's postmeta
     * @param  string  $key  The meta key
     * @param  array<array-key, array{slug: string, name: string}>  $terms  The export's terms in the field's taxonomy, by term id
     * @param  list<string>  $unreadable  Each value left out, added to
     * @return list<array{id: string, slug: string, name: string}> The terms, with their ids, in stored order
     */
    public static function resolve(array $meta, string $key, array $terms, array &$unreadable): array
    {
        $value = trim($meta[$key] ?? '');

        if ($value === '') {
            return [];
        }

        // A serialized list of term ids, or one bare id; anything else is not handed to
        // `unserialize()`, which raises a notice on it
        $ids = match (true) {
            ctype_digit($value) => [$value],
            preg_match('/^a:\d+:\{.*\}$/sD', $value) === 1 => @unserialize($value, ['allowed_classes' => false]),
            // Any value that is not an array is reported the same way
            // @pest-mutate-ignore: FalseToTrue
            default => false,
        };

        if (! \is_array($ids)) {
            $unreadable[] = "{$key}: '{$value}' is not a list of term ids";

            return [];
        }

        $resolved = [];

        foreach ($ids as $id) {
            if (! \is_int($id) && (! \is_string($id) || ! ctype_digit($id))) {
                $unreadable[] = "{$key}: ".var_export($id, true).' is not a term id';

                continue;
            }

            // An integer and a digit string address the same key
            // @pest-mutate-ignore: RemoveStringCast
            $term = $terms[(string) $id] ?? null;

            if ($term === null) {
                $unreadable[] = "{$key}: term {$id} is not in the export";

                continue;
            }

            $resolved[] = ['id' => (string) $id, 'slug' => $term['slug'], 'name' => $term['name']];
        }

        return $resolved;
    }
}
