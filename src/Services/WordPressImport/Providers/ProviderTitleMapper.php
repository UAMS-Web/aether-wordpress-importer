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
 * - `physician_academic_admin_title` rows become `academic_leadership_role` sets, a deanship
 *   included: `role_title` offers `dean` to `academic_leadership` (aether-people#420), so a
 *   deanship keeps its college or campus like any other leadership title (#1106).
 * - `physician_clinical_admin_title` rows become `clinical_leadership_role` sets.
 * - An academic admin title the crosswalk does not hold that names an endowed or named chair
 *   (`CHAIR_PATTERN`) is a recognition rather than a job title, so it is returned in `chairs`
 *   for `ProviderRepeaterMapper` to write as an award (#1088).
 *
 * The academic department is the `organizations` entry with the WordPress term's slug that
 * holds one of the roles the row's set accepts: for an academic leadership row the roles the
 * title's object takes (`leadershipUnitRoles()`, #1107), and for a faculty
 * row a college, an academic department or division, or a campus (`FACULTY_UNIT_ROLES`,
 * #1103). The clinical service line is matched the way the
 * provider's own service line is. Neither is created, and one that does not match is
 * reported. A department the `organizations` collection folded into another entry is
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
     * The one `organization_role` a Leadership Role row's unit must have, by the title's
     * `object` (#1107): a copy of the people package's
     * `AcademicLeadershipUnitRoles::ROLE_BY_OBJECT` (aether-people#412, #415), which the
     * package's save-time rule reads. The importer does not require the people package, so
     * the host-app test `ProviderTitleUnitRolesParityTest` compares the two.
     *
     * @var array<string, string>
     */
    public const array LEADERSHIP_UNIT_ROLE_BY_OBJECT = [
        'division' => 'division_academic',
        'section' => 'division_academic',
        'fellowship_program' => 'program_academic_fellowship',
        'residency_program' => 'program_academic_residency',
    ];

    /**
     * The `organization_role` values a Leadership Role row's unit may have when the title has
     * no object, or one `LEADERSHIP_UNIT_ROLE_BY_OBJECT` does not list (#1107): a copy of the
     * people package's `AcademicLeadershipUnitRoles::FALLBACK_ROLES`, in its order. A division
     * is not among them.
     *
     * @var list<string>
     */
    public const array LEADERSHIP_FALLBACK_UNIT_ROLES = ['department_academic', 'college', 'campus', 'program_academic', 'program_academic_degree'];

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
            // Deanships, which `role_title` offers to `academic_leadership` since aether-people#420 (#1106)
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
     * The entries holding each list of roles a row's department may hold, once read, by the
     * list joined with commas (#1102, #1103, #1107).
     *
     * @var array<string, array<string, string>>
     */
    private array $unitIds = [];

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
     */
    public function __construct(
        private readonly LocationServiceLineMatcher $serviceLines = new LocationServiceLineMatcher,
        ?Closure $academicUnits = null,
        ?Closure $rowId = null
    ) {
        $this->academicUnits = $academicUnits ?? self::academicUnitIds(...);
        $this->rowId = $rowId ?? static fn (): string => Str::random(8);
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
     * The `organization_role` values a Leadership Role row's unit may have for a title's
     * object, as the people package's `AcademicLeadershipUnitRoles::rolesForObject()`
     * gives them (#1107).
     *
     * @param  ?string  $object  The title's `object` handle, or null when it has none
     * @return list<string> The roles
     */
    public static function leadershipUnitRoles(?string $object): array
    {
        $role = $object === null ? null : self::LEADERSHIP_UNIT_ROLE_BY_OBJECT[$object] ?? null;

        return $role === null ? self::LEADERSHIP_FALLBACK_UNIT_ROLES : [$role];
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
                        $department = $this->department($meta["{$repeater}_{$index}_department"] ?? '', $terms, $repeater, $unreadable, self::FACULTY_UNIT_ROLES);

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

                // An endowed or named chair is a recognition, written as an award (#1088)
                if ($parts === null && $configuration === 'academic_leadership' && preg_match(self::CHAIR_PATTERN, $name) === 1) {
                    $chairs[] = trim($name);

                    continue;
                }

                if ($parts === null) {
                    $unreadable[] = "{$repeater}: title '{$name}' has no structured {$configuration} title";

                    continue;
                }

                $row = ['id' => ($this->rowId)(), 'type' => $set, 'enabled' => true, 'title' => self::title($configuration, $parts)];

                // The unit the title is held in
                if ($configuration === 'clinical_leadership') {
                    $matched = $this->serviceLines->map($meta["{$repeater}_{$index}_physician_clinical_admin_area"] ?? '', $terms('service_line'), "{$repeater}_{$index}_physician_clinical_admin_area");
                    $unreadable = [...$unreadable, ...$matched['unreadable']];
                    $serviceLine = $matched['data']['service_line'] ?? [];

                    if (\is_array($serviceLine) && $serviceLine !== []) {
                        $row['service_line'] = $serviceLine[0];
                    }
                } else {
                    // A faculty row takes its own units, and a leadership row those its title's object takes (#1102, #1103, #1107)
                    $department = $configuration === 'academic_leadership'
                        ? $this->department($meta["{$repeater}_{$index}_department"] ?? '', $terms, $repeater, $unreadable, self::leadershipUnitRoles($parts['object'] ?? null), $name)
                        : $this->department($meta["{$repeater}_{$index}_department"] ?? '', $terms, $repeater, $unreadable, self::FACULTY_UNIT_ROLES);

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
     * @param  list<string>  $roles  The roles the row's unit may have (#1102, #1103, #1107)
     * @param  ?string  $leadershipTitle  For a leadership row, the title's name, so a unit its object refuses is reported as one (#1107); null for a faculty row
     * @return ?string The entry id, or null when none matches
     */
    private function department(string $termId, Closure $terms, string $repeater, array &$unreadable, array $roles, ?string $leadershipTitle = null): ?string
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

        $id = self::academicUnitId($this->unitIds($roles), $term['slug']);

        if ($id !== null) {
            return $id;
        }

        $name = html_entity_decode($term['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // A leadership unit the row could hold under another title is refused by this title's object (#1107)
        if ($leadershipTitle !== null && self::academicUnitId($this->unitIds(self::ACADEMIC_LEADERSHIP_UNIT_ROLES), $term['slug']) !== null) {
            $unreadable[] = "{$repeater}: department '{$term['slug']}' ({$name}) is not a unit the title '{$leadershipTitle}' takes, which is one of: ".implode(', ', $roles);

            return null;
        }

        $unreadable[] = "{$repeater}: department '{$term['slug']}' ({$name}) has no academic-unit organizations entry";

        return null;
    }

    /**
     * The entries holding one of the given roles, read once, the first time a row needs them.
     *
     * @param  list<string>  $roles  The `organization_role` values
     * @return array<string, string> The entry ids, by slug
     */
    private function unitIds(array $roles): array
    {
        return $this->unitIds[implode(',', $roles)] ??= ($this->academicUnits)($roles);
    }
}
