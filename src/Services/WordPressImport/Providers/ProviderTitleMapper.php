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
 * - `physician_academic_admin_title` rows become `academic_leadership_role` sets.
 * - `physician_clinical_admin_title` rows become `clinical_leadership_role` sets.
 *
 * The academic department is the `organizations` entry holding an academic-unit role with
 * the WordPress term's slug, and the clinical service line is matched the way the
 * provider's own service line is. Neither is created, and one that does not match is
 * reported. A department the `organizations` collection folded into another entry is
 * matched to that entry through `FOLDED_DEPARTMENTS` (#1070). The free-text `academic_title` subfield is superseded by the term and is not
 * read.
 *
 * A faculty row missing its title or its department keeps the part it has (#868), because a
 * fellow's clinical provider profile needs a Faculty Role row with both. The title is
 * required on the blueprint, so a row without one is noted for an editor to check.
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
     * Lists the academic-unit `organizations` entries as slug to id.
     *
     * @var Closure(): array<string, string>
     */
    private readonly Closure $academicUnits;

    /**
     * The academic-unit entries, once read.
     *
     * @var ?array<string, string>
     */
    private ?array $academicUnitIds = null;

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
     * @param  (Closure(): array<string, string>)|null  $academicUnits  Lists the academic-unit `organizations` entries as slug to id; reads Statamic when null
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
     * The academic-unit `organizations` entries: those whose role is one of
     * `ACADEMIC_UNIT_ROLES`, the entries a `department` field may hold.
     *
     * @return array<string, string> The entry ids, by slug
     */
    public static function academicUnitIds(): array
    {
        return ProviderTermMapper::entryIds(
            'organizations',
            static fn (Entry $entry): mixed => \in_array($entry->get('organization_role'), self::ACADEMIC_UNIT_ROLES, true) ? $entry->slug() : null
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
     * @return array{data: array<string, list<array<string, mixed>>>, unreadable: list<string>, notes: list<string>} The replicator, each value left out, and each value to check
     */
    public function map(array $meta, Closure $terms): array
    {
        $rows = [];
        $unreadable = [];
        $notes = [];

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
                            $notes[] = "{$repeater}: row {$index} has a department and no title";
                        }
                    }

                    continue;
                }

                $name = html_entity_decode($title['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $parts = self::TITLES[$configuration][mb_strtolower(trim($name))] ?? null;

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
                    $department = $this->department($meta["{$repeater}_{$index}_department"] ?? '', $terms, $repeater, $unreadable);

                    if ($department !== null) {
                        $row['department'] = $department;
                    }
                }

                $rows[] = $row;
            }
        }

        return ['data' => $rows === [] ? [] : ['job_title' => $rows], 'unreadable' => $unreadable, 'notes' => $notes];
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
     * @return ?string The entry id, or null when none matches
     */
    private function department(string $termId, Closure $terms, string $repeater, array &$unreadable): ?string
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

        $this->academicUnitIds ??= ($this->academicUnits)();
        $id = self::academicUnitId($this->academicUnitIds, $term['slug']);

        if ($id === null) {
            $unreadable[] = "{$repeater}: department '{$term['slug']}' (".html_entity_decode($term['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8').') has no academic-unit organizations entry';
        }

        return $id;
    }
}
