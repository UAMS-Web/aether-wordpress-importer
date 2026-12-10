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
     * Create the mapper.
     *
     * @param  LocationTermMatcher  $credentials  Matches degrees to `credentials` terms
     * @param  LocationServiceLineMatcher  $serviceLines  Matches service lines to `organizations` entries
     * @param  (Closure(): array<string, string>)|null  $patientTypes  Lists the `patient_types` entries as slug to id; reads Statamic when null
     */
    public function __construct(
        private readonly LocationTermMatcher $credentials = new LocationTermMatcher(null, ['degree' => ['field' => 'credentials', 'taxonomy' => 'credentials', 'single' => false]]),
        private readonly LocationServiceLineMatcher $serviceLines = new LocationServiceLineMatcher,
        ?Closure $patientTypes = null
    ) {
        $this->patientTypes = $patientTypes ?? static function (): array {
            $query = EntryQueryHelper::query();
            $query->where('collection', 'patient_types');

            $found = $query->get();
            $ids = [];

            // A localized copy shares its origin's slug, so only origins are read
            foreach ($found instanceof Collection ? $found->all() : [] as $entry) {
                if (! $entry instanceof Entry || $entry->hasOrigin() === true) {
                    continue;
                }

                $id = $entry->id();
                $slug = $entry->slug();

                if (\is_string($id) && \is_string($slug)) {
                    $ids[$slug] = $id;
                }
            }

            return $ids;
        };
    }

    /**
     * Map a provider's term fields.
     *
     * @param  array<string, string>  $meta  The provider's postmeta, one value per key
     * @param  Closure(string): array<array-key, array{slug: string, name: string}>  $terms  The export's terms in one taxonomy, by term id
     * @return array{data: array<string, string|list<string>>, unreadable: list<string>, notes: list<string>} The term fields, each value left out, and each value to check
     */
    public function map(array $meta, Closure $terms): array
    {
        $data = [];
        $unreadable = [];
        $notes = [];

        // Languages, as BCP 47 codes
        $codes = [];

        foreach ($this->resolve($meta, 'physician_languages', $terms('language'), $unreadable) as $term) {
            $code = LocationLanguageMapper::CODES[$term['slug']] ?? null;

            if ($code === null) {
                $unreadable[] = "physician_languages: language '{$term['slug']}' ({$term['name']}) has no BCP 47 code";
            } elseif (! \in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        if ($codes !== []) {
            $data['language'] = $codes;
        }

        // Credentials, in the provider's order, with the Ph.D. split decided
        $degrees = $this->resolve($meta, 'physician_degree', $terms('degree'), $unreadable);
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

        foreach ($this->resolve($meta, 'physician_patient_types', $terms('patient_type'), $unreadable) as $term) {
            $id = $this->patientTypeIds[$term['slug']] ?? null;

            if ($id === null) {
                $unreadable[] = "physician_patient_types: patient type '{$term['slug']}' ({$term['name']}) has no patient_types entry";
            } elseif (! \in_array($id, $patientTypes, true)) {
                $patientTypes[] = $id;
            }
        }

        if ($patientTypes !== []) {
            $data['patient_types'] = $patientTypes;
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

        return ['data' => $data, 'unreadable' => $unreadable, 'notes' => $notes];
    }

    /**
     * Resolve a stored list of term ids, in order.
     *
     * @param  array<string, string>  $meta  The provider's postmeta
     * @param  string  $key  The meta key
     * @param  array<array-key, array{slug: string, name: string}>  $terms  The export's terms in the field's taxonomy, by term id
     * @param  list<string>  $unreadable  Each value left out, added to
     * @return list<array{slug: string, name: string}> The terms, in stored order
     */
    private function resolve(array $meta, string $key, array $terms, array &$unreadable): array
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

            $term = $terms[(string) $id] ?? null;

            if ($term === null) {
                $unreadable[] = "{$key}: term {$id} is not in the export";

                continue;
            }

            $resolved[] = $term;
        }

        return $resolved;
    }
}
