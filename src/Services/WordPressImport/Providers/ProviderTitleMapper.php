<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

use Closure;
use Illuminate\Support\Str;
use Statamic\Contracts\Entries\Entry;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationServiceLineMatcher;

/**
 * Maps a Find-a-Doc provider's faculty, academic leadership and clinical leadership
 * titles onto the `person` blueprint's `job_title` replicator (wordpress-importer#8).
 *
 * Each WordPress title is a term whose name the `TITLES` crosswalk turns into a
 * structured `role_title` value: the configuration and the parts of the title. A title
 * the crosswalk does not hold has no structured equivalent, so its row is left out and
 * reported.
 *
 * - `physician_academic_appointment` rows become `faculty_role_title` sets.
 * - `physician_academic_admin_title` rows become `academic_leadership_role` sets, except a
 *   deanship, which `role_title` stores as an `institutional_leadership` title and so becomes an
 *   `institutional_leadership_role` set (#1076).
 * - `physician_clinical_admin_title` rows become `clinical_leadership_role` sets.
 * - An academic admin title the crosswalk does not hold that names an endowed or named chair
 *   (`CHAIR_PATTERN`) is a recognition rather than a job title, so it is returned in `chairs`
 *   for `ProviderRepeaterMapper` to write as an award (#1088).
 *
 * The academic department is the `organizations` entry with the WordPress term's slug that
 * holds one of the roles the row's set accepts: for an academic leadership row an academic
 * unit, a college or a campus (`ACADEMIC_LEADERSHIP_UNIT_ROLES`, #1102), and for a faculty
 * row a college, an academic department or division, or a campus (`FACULTY_UNIT_ROLES`,
 * #1103). The clinical service line is matched the way the
 * provider's own service line is. Neither is created, and one that does not match is
 * reported. A deanship's department is kept only where it names an institutional
 * department, the one kind of entry that set's `department` field holds. A department the `organizations` collection folded into another entry is
 * matched to that entry through `FOLDED_DEPARTMENTS` (#1070). The free-text `academic_title` subfield is superseded by the term and is not
 * read.
 *
 * A faculty row missing its title or its department keeps the part it has (#868), because a
 * fellow's clinical provider profile needs a Faculty Role row with both. The title is
 * required on the blueprint, so a row without one is noted for an editor to check, on a
 * published provider only: an unpublished provider's row is imported the same way and not
 * noted (#1089).
 */
final class ProviderTitleMapper
{
    /**
     * The `organization_role` values of an academic unit.
     *
     * @var list<string>
     */
    public const array ACADEMIC_UNIT_ROLES = [
        'department_academic',
        'division_academic',
        'program_academic',
        'program_academic_degree',
        'program_academic_fellowship',
        'program_academic_residency',
    ];

    /**
     * The `organization_role` values an `academic_leadership_role` set's `department` may
     * hold: the academic units, a college and a campus, in the order the people package
     * lists them (aether-people#415, #1102).
     *
     * @var list<string>
     */
    public const array ACADEMIC_LEADERSHIP_UNIT_ROLES = ['college', ...self::ACADEMIC_UNIT_ROLES, 'campus'];

    /**
     * The `organization_role` values a `faculty_role_title` set's `department` may hold, in
     * the order the people package lists them (aether-people#416, #1103). A program is not
     * among them.
     *
     * @var list<string>
     */
    public const array FACULTY_UNIT_ROLES = ['college', 'department_academic', 'division_academic', 'campus'];

    /**
     * The `role_title` title options, in their stored order.
     *
     * @var list<string>
     */
    public const array TITLE_OPTIONS = ['interim', 'co_prefix', 'regional', 'senior', 'executive', 'visiting', 'distinguished', 'adjunct', 'emeritus', 'emerita'];

    /**
     * Each WordPress title, by lowercased name, as the parts of its structured title.
     *
     * A scope's joiner is `for` unless the title gives another (#1075).
     *
     * @var array<string, array<string, array{options?: list<string>, scope_qualifier?: string, hierarchical_modifier?: string, object?: string, positional_qualifier?: string, role: string, scope_joiner?: 'for'|'of'|'in', scope_name?: string}>>
     */
    public const array TITLES = [
        'faculty' => [
            'professor' => ['role' => 'professor'],
            'associate professor' => ['hierarchical_modifier' => 'associate', 'role' => 'professor'],
            'assistant professor' => ['hierarchical_modifier' => 'assistant', 'role' => 'professor'],
            'assistant clinical professor' => ['hierarchical_modifier' => 'assistant', 'scope_qualifier' => 'clinical', 'role' => 'professor'],
            'assistant research professor' => ['hierarchical_modifier' => 'assistant', 'scope_qualifier' => 'research', 'role' => 'professor'],
            'instructor' => ['role' => 'instructor'],
            'clinical instructor' => ['scope_qualifier' => 'clinical', 'role' => 'instructor'],
            'adjunct instructor' => ['options' => ['adjunct'], 'role' => 'instructor'],
        ],
        'academic_leadership' => [
            'department chair' => ['object' => 'department', 'role' => 'chair'],
            'department vice chair' => ['object' => 'department', 'positional_qualifier' => 'vice', 'role' => 'chair'],
            'department vice chair for education' => ['object' => 'department', 'positional_qualifier' => 'vice', 'role' => 'chair', 'scope_name' => 'education'],
            'department vice chair for faculty development' => ['object' => 'department', 'positional_qualifier' => 'vice', 'role' => 'chair', 'scope_name' => 'faculty development'],
            'director' => ['role' => 'director'],
            'division director' => ['object' => 'division', 'role' => 'director'],
            'fellowship program director' => ['object' => 'fellowship_program', 'role' => 'director'],
            'residency program director' => ['object' => 'residency_program', 'role' => 'director'],
            'medical student clerkship director' => ['object' => 'medical_student_clerkship', 'role' => 'director'],
            'medical student clerkship co-director' => ['options' => ['co_prefix'], 'object' => 'medical_student_clerkship', 'role' => 'director'],
            'associate training director' => ['hierarchical_modifier' => 'associate', 'object' => 'training', 'role' => 'director'],
            // Six more titles in use on providers (#1075)
            'section chief' => ['object' => 'section', 'role' => 'chief'],
            'division chief' => ['object' => 'division', 'role' => 'chief'],
            'department vice chair for residency affairs' => ['object' => 'department', 'positional_qualifier' => 'vice', 'role' => 'chair', 'scope_name' => 'residency affairs'],
            'department vice chair for professional development' => ['object' => 'department', 'positional_qualifier' => 'vice', 'role' => 'chair', 'scope_name' => 'professional development'],
            'fellowship program associate director' => ['hierarchical_modifier' => 'associate', 'object' => 'fellowship_program', 'role' => 'director'],
            'director of clinical education' => ['role' => 'director', 'scope_joiner' => 'of', 'scope_name' => 'clinical education'],
        ],
        // Deanships, which `role_title` offers only to `institutional_leadership` (aether-people#292)
        'institutional_leadership' => [
            'dean' => ['role' => 'dean'],
            'assistant dean' => ['hierarchical_modifier' => 'assistant', 'role' => 'dean'],
            'associate dean' => ['hierarchical_modifier' => 'associate', 'role' => 'dean'],
            'executive associate dean for clinical affairs' => ['options' => ['executive'], 'hierarchical_modifier' => 'associate', 'role' => 'dean', 'scope_name' => 'clinical affairs'],
            'executive associate dean for research' => ['options' => ['executive'], 'hierarchical_modifier' => 'associate', 'role' => 'dean', 'scope_name' => 'research'],
        ],
        'clinical_leadership' => [
            'service line director' => ['object' => 'service_line', 'role' => 'director'],
        ],
    ];

    /**
     * Each WordPress repeater: the title subfield, its taxonomy, the configuration and the set.
     *
     * @var array<string, array{string, string, string, string}>
     */
    private const array REPEATERS = [
        'physician_academic_appointment' => ['academic_title_tax', 'academic_title', 'faculty', 'faculty_role_title'],
        'physician_academic_admin_title' => ['academic_admin_title_tax', 'academic_admin_title', 'academic_leadership', 'academic_leadership_role'],
        'physician_clinical_admin_title' => ['clinical_admin_title_tax', 'clinical_admin_title', 'clinical_leadership', 'clinical_leadership_role'],
    ];

    /**
     * A configuration a repeater's titles may also map to when its own crosswalk does not
     * hold the title: the configuration and its set (#1076).
     *
     * @var array<string, array{string, string}>
     */
    private const array ALTERNATE_CONFIGURATIONS = [
        'physician_academic_admin_title' => ['institutional_leadership', 'institutional_leadership_role'],
    ];

    /**
     * The `organization_role` of an institutional department, the one entry an
     * `institutional_leadership_role` set's `department` field holds.
     */
    public const string INSTITUTIONAL_UNIT_ROLE = 'department_institutional';

    /**
     * WordPress department slugs whose `organizations` entry was folded into another
     * entry, mapped to that entry's slug (#1070).
     *
     * @var array<string, string>
     */
    public const array FOLDED_DEPARTMENTS = [
        'orthopaedic-surgery' => 'orthopaedic-surgery-and-rehabilitation',
        'physical-medicine-and-rehabilitation' => 'orthopaedic-surgery-and-rehabilitation',
    ];

    /**
     * An endowed or named chair in an academic admin title: `Endowed`, `Distinguished` or
     * `Named` before `Chair`. A plain `Chair` or `Department Chair` does not match, and a
     * crosswalk title is mapped before this is read (#1088).
     */
    public const string CHAIR_PATTERN = '/\b(?:endowed|distinguished|named)\s+chair\b/iu';

    /**
     * Lists the `organizations` entries holding one of the given roles as slug to id.
     *
     * @var Closure(list<string>): array<string, string>
     */
    private readonly Closure $academicUnits;

    /**
     * The entries a faculty row's department may hold, once read (#1103).
     *
     * @var ?array<string, string>
     */
    private ?array $facultyUnitIds = null;

    /**
     * The entries an academic leadership row's department may hold, once read (#1102).
     *
     * @var ?array<string, string>
     */
    private ?array $leadershipUnitIds = null;

    /**
     * Lists the institutional-department `organizations` entries as slug to id.
     *
     * @var Closure(): array<string, string>
     */
    private readonly Closure $institutionalUnits;

    /**
     * The institutional-department entries, once read.
     *
     * @var ?array<string, string>
     */
    private ?array $institutionalUnitIds = null;

    /**
     * Makes each row's id.
     *
     * @var Closure(): string
     */
    private readonly Closure $rowId;

    /**
     * Create the mapper.
     *
     * @param  LocationServiceLineMatcher  $serviceLines  Matches service lines to `organizations` entries
     * @param  (Closure(list<string>): array<string, string>)|null  $academicUnits  Lists the `organizations` entries holding one of the given roles as slug to id; reads Statamic when null
     * @param  (Closure(): string)|null  $rowId  Makes each row's id; a random 8-character id when null
     * @param  (Closure(): array<string, string>)|null  $institutionalUnits  Lists the institutional-department `organizations` entries as slug to id; reads Statamic when null
     */
    public function __construct(
        private readonly LocationServiceLineMatcher $serviceLines = new LocationServiceLineMatcher,
        ?Closure $academicUnits = null,
        ?Closure $rowId = null,
        ?Closure $institutionalUnits = null
    ) {
        $this->academicUnits = $academicUnits ?? self::academicUnitIds(...);
        $this->rowId = $rowId ?? static fn (): string => Str::random(8);
        $this->institutionalUnits = $institutionalUnits ?? self::institutionalUnitIds(...);
    }

    /**
     * The institutional-department `organizations` entries: those whose role is
     * `INSTITUTIONAL_UNIT_ROLE`, the entries an `institutional_leadership_role` set's
     * `department` field may hold.
     *
     * @return array<string, string> The entry ids, by slug
     */
    public static function institutionalUnitIds(): array
    {
        return ProviderTermMapper::entryIds(
            'organizations',
            static fn (Entry $entry): mixed => $entry->get('organization_role') === self::INSTITUTIONAL_UNIT_ROLE ? $entry->slug() : null
        );
    }

    /**
     * The `organizations` entries whose role is one of the given roles: by default
     * `ACADEMIC_UNIT_ROLES`, the entries a resident `department` field may hold.
     *
     * @param  list<string>  $roles  The `organization_role` values to list
     * @return array<string, string> The entry ids, by slug
     */
    public static function academicUnitIds(array $roles = self::ACADEMIC_UNIT_ROLES): array
    {
        return ProviderTermMapper::entryIds(
            'organizations',
            static fn (Entry $entry): mixed => \in_array($entry->get('organization_role'), $roles, true) ? $entry->slug() : null
        );
    }

    /**
     * Find the academic unit for a WordPress department slug: the entry with that slug,
     * else the entry `FOLDED_DEPARTMENTS` names for it.
     *
     * @param  array<string, string>  $academicUnitIds  The academic-unit entry ids, by slug
     * @param  string  $slug  The WordPress department's slug
     * @return ?string The entry id, or null when none matches
     */
    public static function academicUnitId(array $academicUnitIds, string $slug): ?string
    {
        // A department whose own entry still exists keeps it
        if (isset($academicUnitIds[$slug])) {
            return $academicUnitIds[$slug];
        }

        $folded = self::FOLDED_DEPARTMENTS[$slug] ?? null;

        return $folded === null ? null : $academicUnitIds[$folded] ?? null;
    }

    /**
     * Map a provider's titles.
     *
     * @param  array<string, string>  $meta  The provider's postmeta, one value per key
     * @param  Closure(string): array<array-key, array{slug: string, name: string}>  $terms  The export's terms in one taxonomy, by term id
     * @param  bool  $published  Whether the provider's entry is imported as published, which a faculty row without a title is noted only for (#1089)
     * @return array{data: array<string, list<array<string, mixed>>>, unreadable: list<string>, notes: list<string>, chairs: list<string>} The replicator, each value left out, each value to check, and each endowed or named chair title
     */
    public function map(array $meta, Closure $terms, bool $published = true): array
    {
        $rows = [];
        $unreadable = [];
        $notes = [];
        $chairs = [];

        foreach (self::REPEATERS as $repeater => [$titleKey, $taxonomy, $configuration, $set]) {
            // A blank or absent count reads as no rows; one that is not digits is reported too
            $rowCount = ProviderRepeaterRows::count($meta, $repeater, $unreadable);

            for (
                $index = 0;
                $index < $rowCount;
                // Counting the index down never reaches the count, so that mutant runs until it
                // times out rather than surviving
                // @pest-mutate-ignore: PostIncrementToPostDecrement
                $index++
            ) {
                $titleId = trim($meta["{$repeater}_{$index}_{$titleKey}"] ?? '');

                // The title, through the crosswalk
                $title = $terms($taxonomy)[$titleId] ?? null;

                if ($title === null) {
                    if ($titleId !== '') {
                        $unreadable[] = "{$repeater}: row {$index} has the title {$titleId}, which is not in the export";
                    } elseif ($configuration === 'faculty') {
                        // A faculty row with no title keeps its department (#868)
                        $department = $this->department($meta["{$repeater}_{$index}_department"] ?? '', $terms, $repeater, $unreadable);

                        if ($department !== null) {
                            $rows[] = ['id' => ($this->rowId)(), 'type' => $set, 'enabled' => true, 'department' => $department];

                            // Only a published provider's row is reported (#1089)
                            if ($published) {
                                $notes[] = "{$repeater}: row {$index} has a department and no title";
                            }
                        }
                    }

                    continue;
                }

                $name = html_entity_decode($title['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $key = mb_strtolower(trim($name));
                $parts = self::TITLES[$configuration][$key] ?? null;
                [$rowConfiguration, $rowSet] = [$configuration, $set];

                // A title the repeater's own crosswalk does not hold may belong to another configuration (#1076)
                if ($parts === null && isset(self::ALTERNATE_CONFIGURATIONS[$repeater])) {
                    [$rowConfiguration, $rowSet] = self::ALTERNATE_CONFIGURATIONS[$repeater];
                    $parts = self::TITLES[$rowConfiguration][$key] ?? null;
                }

                // An endowed or named chair is a recognition, written as an award (#1088)
                if ($parts === null && $configuration === 'academic_leadership' && preg_match(self::CHAIR_PATTERN, $name) === 1) {
                    $chairs[] = trim($name);

                    continue;
                }

                if ($parts === null) {
                    $unreadable[] = "{$repeater}: title '{$name}' has no structured {$configuration} title";

                    continue;
                }

                $row = ['id' => ($this->rowId)(), 'type' => $rowSet, 'enabled' => true, 'title' => self::title($rowConfiguration, $parts)];

                // The unit the title is held in
                if ($configuration === 'clinical_leadership') {
                    $matched = $this->serviceLines->map($meta["{$repeater}_{$index}_physician_clinical_admin_area"] ?? '', $terms('service_line'), "{$repeater}_{$index}_physician_clinical_admin_area");
                    $unreadable = [...$unreadable, ...$matched['unreadable']];
                    $serviceLine = $matched['data']['service_line'] ?? [];

                    if (\is_array($serviceLine) && $serviceLine !== []) {
                        $row['service_line'] = $serviceLine[0];
                    }
                } elseif ($rowConfiguration === 'institutional_leadership') {
                    $department = $this->institutionalDepartment($meta["{$repeater}_{$index}_department"] ?? '', $terms, $repeater, $unreadable);

                    if ($department !== null) {
                        $row['department'] = $department;
                    }
                } else {
                    // An academic leadership row and a faculty row each take their own units (#1102, #1103)
                    $department = $this->department($meta["{$repeater}_{$index}_department"] ?? '', $terms, $repeater, $unreadable, $rowConfiguration === 'academic_leadership');

                    if ($department !== null) {
                        $row['department'] = $department;
                    }
                }

                $rows[] = $row;
            }
        }

        return ['data' => $rows === [] ? [] : ['job_title' => $rows], 'unreadable' => $unreadable, 'notes' => $notes, 'chairs' => $chairs];
    }

    /**
     * Build a structured `role_title` value.
     *
     * @param  string  $configuration  The `role_title` configuration
     * @param  array{options?: list<string>, scope_qualifier?: string, hierarchical_modifier?: string, object?: string, positional_qualifier?: string, role: string, scope_joiner?: 'for'|'of'|'in', scope_name?: string}  $parts  The title's parts
     * @return array<string, mixed> The value
     */
    private static function title(string $configuration, array $parts): array
    {
        $options = $parts['options'] ?? [];

        return [
            'configuration' => $configuration,
            'mode' => 'structured',
            // Options are strings, which no loose comparison confuses with these
            // @pest-mutate-ignore: TrueToFalse
            'title_options' => array_combine(self::TITLE_OPTIONS, array_map(static fn (string $option): bool => \in_array($option, $options, true), self::TITLE_OPTIONS)),
            'scope_qualifier' => $parts['scope_qualifier'] ?? null,
            'hierarchical_modifier' => $parts['hierarchical_modifier'] ?? null,
            'object' => $parts['object'] ?? null,
            'positional_qualifier' => $parts['positional_qualifier'] ?? null,
            'role' => $parts['role'],
            'scope' => ['scope_joiner' => $parts['scope_joiner'] ?? 'for', 'scope_article' => null, 'scope_name' => $parts['scope_name'] ?? ''],
        ];
    }

    /**
     * Find the academic unit with a WordPress department's slug.
     *
     * @param  string  $termId  The stored term id
     * @param  Closure(string): array<array-key, array{slug: string, name: string}>  $terms  The export's terms in one taxonomy, by term id
     * @param  string  $repeater  The repeater, for a report
     * @param  list<string>  $unreadable  Each value left out, added to
     * @param  bool  $leadership  Whether the row is an academic leadership row (#1102); otherwise it is a faculty row (#1103)
     * @return ?string The entry id, or null when none matches
     */
    private function department(string $termId, Closure $terms, string $repeater, array &$unreadable, bool $leadership = false): ?string
    {
        $termId = trim($termId);

        if ($termId === '') {
            return null;
        }

        $term = $terms('academic_department')[$termId] ?? null;

        if ($term === null) {
            $unreadable[] = "{$repeater}: department {$termId} is not in the export";

            return null;
        }

        // Each list of units is read once, the first time a row needs it
        if ($leadership) {
            $this->leadershipUnitIds ??= ($this->academicUnits)(self::ACADEMIC_LEADERSHIP_UNIT_ROLES);
            $unitIds = $this->leadershipUnitIds;
        } else {
            $this->facultyUnitIds ??= ($this->academicUnits)(self::FACULTY_UNIT_ROLES);
            $unitIds = $this->facultyUnitIds;
        }

        $id = self::academicUnitId($unitIds, $term['slug']);

        if ($id === null) {
            $unreadable[] = "{$repeater}: department '{$term['slug']}' (".html_entity_decode($term['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8').') has no academic-unit organizations entry';
        }

        return $id;
    }

    /**
     * Find the institutional department with a WordPress department's slug (#1076).
     *
     * A deanship's set holds only an institutional department, so an academic department,
     * a college or anything else the export names is left out and reported.
     *
     * @param  string  $termId  The stored term id
     * @param  Closure(string): array<array-key, array{slug: string, name: string}>  $terms  The export's terms in one taxonomy, by term id
     * @param  string  $repeater  The repeater, for a report
     * @param  list<string>  $unreadable  Each value left out, added to
     * @return ?string The entry id, or null when none matches
     */
    private function institutionalDepartment(string $termId, Closure $terms, string $repeater, array &$unreadable): ?string
    {
        $termId = trim($termId);

        if ($termId === '') {
            return null;
        }

        $term = $terms('academic_department')[$termId] ?? null;

        if ($term === null) {
            $unreadable[] = "{$repeater}: department {$termId} is not in the export";

            return null;
        }

        $this->institutionalUnitIds ??= ($this->institutionalUnits)();
        $id = $this->institutionalUnitIds[$term['slug']] ?? null;

        if ($id === null) {
            $unreadable[] = "{$repeater}: department '{$term['slug']}' (".html_entity_decode($term['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8').') has no institutional-department organizations entry, which is the only kind a deanship row holds';
        }

        return $id;
    }
}
