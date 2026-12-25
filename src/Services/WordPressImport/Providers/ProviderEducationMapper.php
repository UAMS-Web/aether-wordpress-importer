<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

use Closure;
use Illuminate\Support\Str;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;
use Statamic\Taxonomies\LocalizedTerm;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationTermMatcher;

/**
 * Maps a Find-a-Doc provider's `physician_education` repeater onto the `person`
 * blueprint's `education` and `training` replicators (wordpress-importer#8).
 *
 * Each WordPress row holds an `educationtype` term, a `school` term and a free-text
 * description. The type alone picks the replicator and the set, by the `SETS` crosswalk
 * (the education and training crosswalk decided on wordpress-importer#8, 2026-12-12),
 * with one exception: an internship is the non-medical `internship` set when the provider
 * holds neither an M.D. nor a D.O. and either holds an LD or an LCSW or the description
 * names a dietetic internship. No other row depends on the provider's degree.
 *
 * - The school becomes `organization`, the existing `education_organizations` term with
 *   the school's slug or title; none is created, and a school with no term is reported.
 * - The description becomes the degree (`activity`) of a post-secondary row when it is
 *   the title of a `credentials` term, or failing that its spelled-out `full_name`
 *   (#1077) when no other term shares that name (#1143). Failing that, a post-secondary row's legacy `degree` subfield, which the
 *   current field group no longer declares, is its degree, matched the same way and
 *   otherwise kept as `degree_free_text`, and the description is kept in `notes` (#1116). It becomes the `specialty` of a training row when it is the title of a term
 *   in one of the set's specialty taxonomies, or failing that equals one once case,
 *   punctuation and a `Residency`, `Fellowship` or `Internship` word are ignored (#1077).
 *   A description `SPECIALTY_TITLES` names is matched as the title it gives for the row's
 *   set instead (#1108). Otherwise it is kept as `specialty_free_text` on a training row (#1092), as
 *   `degree_free_text` on a post-secondary row (#1098), and as `notes` on any other row,
 *   and the rows left without the degree or specialty the set requires are counted in
 *   one note.
 * - A training row's legacy `specialty` subfield, where it holds text, is matched in
 *   place of the description, and a description that differs from it, ignoring case,
 *   is kept in `notes` (#1115).
 * - A post-secondary row's `specialty` subfield, which the current field group no longer
 *   declares but production rows still carry, is its field of study (#1109): the
 *   `fields_of_study` terms `ProviderFieldOfStudyTable` gives it (#1111), or failing an
 *   entry the term whose title it equals, ignoring case, as `specialty`, and otherwise
 *   `field_of_study_free_text`, unchanged. A table slug with no term is reported, and a
 *   value none of whose slugs has a term is kept as free text.
 * - A residency sets `chief_query`, true for a chief residency.
 * - A resident's medical school (`physician_resident_school`) adds a post-secondary row
 *   for that school, with the degree a D.O. for a provider holding one and otherwise an
 *   M.D., unless an education row already names the school. A school with no term is
 *   reported, and no row is added for it.
 */
final class ProviderEducationMapper
{
    /**
     * Each WordPress education type: the replicator and the set.
     *
     * @var array<string, array{string, string}>
     */
    public const array SETS = [
        'undergraduate' => ['education', 'post_secondary'],
        'graduate-school' => ['education', 'post_secondary'],
        'medical-school' => ['education', 'post_secondary'],
        'diploma' => ['education', 'secondary'],
        'residency' => ['training', 'medical_residency'],
        'chief-residency' => ['training', 'medical_residency'],
        'fellowship' => ['training', 'medical_fellowship'],
        'postdoctoral-fellowship' => ['training', 'medical_postdoctoral_fellowship'],
        'internship' => ['training', 'medical_internship'],
        'externship' => ['training', 'medical_externship'],
    ];

    /**
     * The `credentials` terms that make a provider a physician, whose internships stay medical.
     *
     * @var list<string>
     */
    public const array PHYSICIAN_CREDENTIALS = ['md', 'do'];

    /**
     * The `credentials` terms that make a non-physician's internship the non-medical set.
     *
     * @var list<string>
     */
    public const array NON_MEDICAL_INTERNSHIP_CREDENTIALS = ['ld', 'lcsw'];

    /**
     * A description naming a dietetic internship, including the published misspelling
     * "Intership".
     */
    public const string DIETETIC_INTERNSHIP = '/\bdietetic\s+intern?ship\b/i';

    /**
     * The taxonomies each set's `specialty` field takes, in the order they are searched.
     *
     * @var array<string, list<string>>
     */
    public const array SPECIALTIES = [
        'medical_fellowship' => ['specialties_acgme', 'specialties_aoa', 'specialties_non_accredited'],
        'medical_residency' => ['specialties_acgme', 'specialties_aoa', 'specialties_non_accredited'],
        'medical_internship' => ['specialties_acgme', 'specialties_aoa', 'specialties_non_accredited'],
        'medical_externship' => ['specialties_non_accredited'],
        'medical_postdoctoral_fellowship' => ['research_specialties_acgme', 'research_specialties_non_accredited'],
    ];

    /**
     * Descriptions decided to name a specialty whose title they do not match: each, by its
     * lowercased text, as the title to match for each set it is decided for (#1108,
     * uams-operations#272). A set not listed keeps the description as free text.
     *
     * @var array<string, array<string, string>>
     */
    public const array SPECIALTY_TITLES = [
        'adult cardiothoracic' => [
            'medical_fellowship' => 'Adult Cardiothoracic Anesthesiology',
            'medical_residency' => 'Adult Cardiothoracic Anesthesiology',
            'medical_internship' => 'Adult Cardiothoracic Anesthesiology',
        ],
        'thoracic surgery' => [
            'medical_fellowship' => 'Thoracic Surgery (Independent)',
            'medical_residency' => 'Thoracic Surgery (Integrated)',
        ],
    ];

    /**
     * The program words a training description may add to a specialty's title.
     */
    public const string PROGRAM_WORDS = '/\b(?:residency|fellowship|internship)\b/u';

    /**
     * Reads a Statamic taxonomy's terms as slug to title.
     *
     * @var Closure(string): ?array<array-key, string>
     */
    private readonly Closure $termsFor;

    /**
     * Reads the `credentials` terms' spelled-out names as slug to `full_name`.
     *
     * @var Closure(): ?array<array-key, string>
     */
    private readonly Closure $credentialNames;

    /**
     * Makes each row's id.
     *
     * @var Closure(): string
     */
    private readonly Closure $rowId;

    /**
     * The `credentials` terms' spelled-out names, once read, as lowercased name to slug.
     *
     * @var ?array<string, string>
     */
    private ?array $credentialsByName = null;

    /**
     * Each taxonomy's terms, once read, as lowercased title and slug to slug.
     *
     * @var array<string, array<string, string>>
     */
    private array $lookups = [];

    /**
     * A field of study decided to be a focus area of another (#1120): the terms it sets
     * and the note it leaves, by its lowercased text. `UAMS-Web/uams-operations#285`
     * decided `Bachelor of Human Health Biology`, which is held as this text in the
     * legacy `specialty` subfield rather than as a description.
     *
     * @var array<string, array{fields: list<string>, notes: string}>
     */
    private const array FIELD_OF_STUDY_FOCUS_AREAS = [
        'human health biology' => ['fields' => ['biology'], 'notes' => 'Human Health Biology Focus Area'],
    ];

    /**
     * Create the mapper.
     *
     * @param  (Closure(string): ?array<array-key, string>)|null  $termsFor  Reads a taxonomy's terms as slug to title; reads Statamic when null
     * @param  (Closure(): string)|null  $rowId  Makes each row's id; a random 8-character id when null
     * @param  (Closure(): ?array<array-key, string>)|null  $credentialNames  Reads the `credentials` terms' spelled-out names as slug to `full_name`; reads Statamic when null
     */
    public function __construct(
        ?Closure $termsFor = null,
        ?Closure $rowId = null,
        ?Closure $credentialNames = null
    ) {
        $this->termsFor = $termsFor ?? LocationTermMatcher::hostTerms(...);
        $this->rowId = $rowId ?? static fn (): string => Str::random(8);
        $this->credentialNames = $credentialNames ?? self::hostCredentialNames(...);
    }

    /**
     * Read the host's `credentials` terms' spelled-out names.
     *
     * @return ?array<string, string> The `full_name` of each term that has one, by slug, or null when the taxonomy does not exist
     */
    public static function hostCredentialNames(): ?array
    {
        // `whereTaxonomy()` throws for a missing taxonomy; report it instead
        if (Taxonomy::find('credentials') === null) {
            return null;
        }

        $names = [];

        foreach (Term::whereTaxonomy('credentials') as $term) {
            // The query yields localized terms, which carry the data
            // @pest-mutate-ignore: InstanceOfToTrue
            if (! $term instanceof LocalizedTerm) {
                // @pest-mutate-ignore: ContinueToBreak
                continue;
            }

            $slug = $term->slug();
            $name = $term->get('full_name');

            if (\is_string($slug) && \is_string($name) && trim($name) !== '') {
                $names[$slug] = $name;
            }
        }

        return $names;
    }

    /**
     * Map a provider's education and training.
     *
     * @param  array<string, string>  $meta  The provider's postmeta, one value per key
     * @param  Closure(string): array<array-key, array{slug: string, name: string}>  $terms  The export's terms in one taxonomy, by term id
     * @param  list<string>  $credentials  The provider's `credentials` term slugs
     * @return array{data: array<string, list<array<string, mixed>>>, unreadable: list<string>, notes: list<string>} The replicators, each value left out, and each value to check
     */
    public function map(array $meta, Closure $terms, array $credentials): array
    {
        // Credentials are term slugs, all strings, so a loose comparison finds the same ones
        // @pest-mutate-ignore: TrueToFalse
        $osteopathic = \in_array('do', $credentials, true);
        $physician = array_intersect($credentials, self::PHYSICIAN_CREDENTIALS) !== [];
        $licensed = array_intersect($credentials, self::NON_MEDICAL_INTERNSHIP_CREDENTIALS) !== [];
        $data = [];
        $unreadable = [];
        $notes = [];
        $withoutDegree = 0;
        $withoutSpecialty = 0;
        // A blank or absent count reads as no rows; one that is not digits is reported too
        $rowCount = ProviderRepeaterRows::count($meta, 'physician_education', $unreadable);

        for (
            $index = 0;
            $index < $rowCount;
            // Counting the index down never reaches the count, so that mutant runs until it
            // times out rather than surviving
            // @pest-mutate-ignore: PostIncrementToPostDecrement
            $index++
        ) {
            $typeId = trim($meta["physician_education_{$index}_education_type"] ?? '');
            $schoolId = trim($meta["physician_education_{$index}_school"] ?? '');
            $description = trim($meta["physician_education_{$index}_description"] ?? '');

            // The type picks the replicator and the set
            $type = $terms('educationtype')[$typeId] ?? null;

            if ($type === null) {
                if ($typeId !== '' || $schoolId !== '' || $description !== '') {
                    $unreadable[] = "physician_education: row {$index} has the type '{$typeId}', which is not in the export";
                }

                continue;
            }

            if (! isset(self::SETS[$type['slug']])) {
                $unreadable[] = "physician_education: row {$index} has the type '{$type['slug']}' ({$type['name']}), which has no education or training set";

                continue;
            }

            [$field, $set] = self::SETS[$type['slug']];

            // A non-physician's internship is non-medical when a credential or the description says so
            if ($set === 'medical_internship' && ! $physician && ($licensed || preg_match(self::DIETETIC_INTERNSHIP, $description) === 1)) {
                $set = 'internship';
            }

            $row = ['id' => ($this->rowId)(), 'type' => $set, 'enabled' => true];

            // The school, an existing education organization
            $school = $terms('school')[$schoolId] ?? null;
            $organization = $school === null ? null : $this->match('education_organizations', $school['slug'], $school['name']);

            if ($organization !== null) {
                $row['organization'] = $field === 'education' ? $organization : [$organization];
            } elseif ($school !== null) {
                $unreadable[] = "physician_education: school '{$school['slug']}' ({$school['name']}) has no education_organizations term";
            } elseif ($schoolId !== '') {
                $unreadable[] = "physician_education: school {$schoolId} is not in the export";
            }

            // The description, as the degree or the specialty where it names one
            $matched = false;
            $descriptionAsNote = false;

            if ($set === 'post_secondary') {
                // A description in the accepted table maps as decided, else by a term's title or name (#1120)
                $entry = ProviderDegreeDescriptionTable::entries()[mb_strtolower($description)] ?? null;
                $descriptionTerms = [];

                if ($entry !== null) {
                    [$degree, $descriptionTerms, $matched] = $this->mapDegreeDescription('degree', $description, $entry, $row, $unreadable);
                } else {
                    $degree = $description === '' ? null : ($this->match('credentials', null, $description) ?? $this->matchCredentialName($description));
                    $matched = $degree !== null;
                }

                // Failing that, the legacy `degree` subfield, through the table first, and the description is then a note (#1116, #1120)
                $legacyDegree = trim($meta["physician_education_{$index}_degree"] ?? '');

                if ($degree === null && $legacyDegree !== '') {
                    $legacyEntry = ProviderDegreeDescriptionTable::entries()[mb_strtolower($legacyDegree)] ?? null;
                    $descriptionAsNote = true;

                    if ($legacyEntry !== null) {
                        [$degree, $legacyTerms, $legacyMapped] = $this->mapDegreeDescription('degree', $legacyDegree, $legacyEntry, $row, $unreadable);
                        $descriptionTerms = [...$descriptionTerms, ...$legacyTerms];
                    } else {
                        $degree = $this->match('credentials', null, $legacyDegree) ?? $this->matchCredentialName($legacyDegree);
                        $legacyMapped = $degree !== null;
                    }

                    if (! $legacyMapped) {
                        $row = self::withText($row, 'degree_free_text', $legacyDegree);
                    }
                }

                // The field of study: the degree table's mapping (#1120), else the field-of-study table's terms, else the term it is the title of, else free text (#1109, #1111)
                $fieldOfStudy = trim($meta["physician_education_{$index}_specialty"] ?? '');
                $fieldOfStudyEntry = ProviderDegreeDescriptionTable::entries()[mb_strtolower($fieldOfStudy)] ?? null;

                if ($fieldOfStudyEntry !== null) {
                    [$fieldOfStudyDegree, $fieldOfStudyTerms, $fieldOfStudyMapped] = $this->mapDegreeDescription('field of study', $fieldOfStudy, $fieldOfStudyEntry, $row, $unreadable);

                    // A degree it names fills a row that has none, and is reported where the row's differs
                    if ($degree === null) {
                        $degree = $fieldOfStudyDegree;
                    } elseif ($fieldOfStudyDegree !== null && $fieldOfStudyDegree !== $degree) {
                        $unreadable[] = "physician_education: field of study '{$fieldOfStudy}' names the credentials term '{$fieldOfStudyDegree}', and the row's degree is '{$degree}'";
                    }
                } else {
                    [$fieldOfStudyTerms, $row] = $this->mapFieldOfStudy($fieldOfStudy, $row, $unreadable);
                    $fieldOfStudyMapped = $fieldOfStudyTerms !== [];
                }

                if ($degree !== null) {
                    $row['activity'] = $degree;
                } else {
                    $withoutDegree++;
                }

                // The description's terms come first, and a field of study with none is kept as text
                $specialties = array_values(array_unique([...$descriptionTerms, ...$fieldOfStudyTerms]));

                if ($specialties !== []) {
                    $row['specialty'] = $specialties;
                }

                if (! $fieldOfStudyMapped) {
                    $row = self::withText($row, 'field_of_study_free_text', $fieldOfStudy);
                }
            } elseif ($set === 'secondary') {
                $withoutDegree++;
            } elseif (isset(self::SPECIALTIES[$set])) {
                // The legacy `specialty` subfield, where it holds text, is the specialty, and a description that differs is a note (#1115)
                $legacySpecialty = trim($meta["physician_education_{$index}_specialty"] ?? '');

                if ($legacySpecialty !== '') {
                    if (mb_strtolower($description) !== mb_strtolower($legacySpecialty)) {
                        $row = self::withText($row, 'notes', $description);
                    }

                    $description = $legacySpecialty;
                }

                // A description decided to name another title is matched as that title (#1108)
                $title = self::SPECIALTY_TITLES[mb_strtolower($description)][$set] ?? $description;

                foreach (self::SPECIALTIES[$set] as $taxonomy) {
                    $specialty = $description === '' ? null : $this->match($taxonomy, null, $title);

                    if ($specialty !== null) {
                        $row['specialty'] = ["{$taxonomy}::{$specialty}"];
                        $matched = true;

                        break;
                    }
                }

                // Failing an exact title, the title the description names up to case, punctuation and a program word
                foreach ($matched ? [] : self::SPECIALTIES[$set] as $taxonomy) {
                    $specialty = $this->matchNormalized($taxonomy, $description);

                    if ($specialty !== null) {
                        $row['specialty'] = ["{$taxonomy}::{$specialty}"];
                        $matched = true;

                        break;
                    }
                }

                if (! $matched) {
                    $withoutSpecialty++;
                }
            }

            if ($set === 'medical_residency') {
                $row['chief_query'] = $type['slug'] === 'chief-residency';
            }

            // An unmatched specialty or degree description has its own field; any other is a note
            if (! $matched) {
                $row = self::withText($row, isset(self::SPECIALTIES[$set]) ? 'specialty_free_text' : ($set === 'post_secondary' && ! $descriptionAsNote ? 'degree_free_text' : 'notes'), $description);
            }

            $data[$field][] = $row;
        }

        // A resident's medical school, unless an education row already names it
        $residentSchoolId = trim($meta[ProviderResidentMapper::PREFIX.'school'] ?? '');

        if ($residentSchoolId !== '' && ProviderTraineeTypeMapper::isResident($meta)) {
            $school = $terms('school')[$residentSchoolId] ?? null;
            $organization = $school === null ? null : $this->match('education_organizations', $school['slug'], $school['name']);
            // Slugs are strings, which no loose comparison confuses with each other
            // @pest-mutate-ignore: TrueToFalse
            $listed = \in_array($organization, array_column($data['education'] ?? [], 'organization'), true);

            if ($organization === null) {
                $unreadable[] = $school === null
                    ? "physician_resident_school: school {$residentSchoolId} is not in the export"
                    : "physician_resident_school: school '{$school['slug']}' ({$school['name']}) has no education_organizations term";
            } elseif (! $listed) {
                $row = ['id' => ($this->rowId)(), 'type' => 'post_secondary', 'enabled' => true, 'organization' => $organization];
                $degree = $this->match('credentials', $osteopathic ? 'do' : 'md', null);

                if ($degree !== null) {
                    $row['activity'] = $degree;
                } else {
                    $withoutDegree++;
                }

                $data['education'][] = $row;
            }
        }

        if ($withoutDegree > 0) {
            $notes[] = "physician_education: {$withoutDegree} education ".($withoutDegree === 1 ? 'row' : 'rows').' imported without the degree the set requires';
        }

        if ($withoutSpecialty > 0) {
            $notes[] = "physician_education: {$withoutSpecialty} training ".($withoutSpecialty === 1 ? 'row' : 'rows').' imported without the specialty the set requires';
        }

        return ['data' => $data, 'unreadable' => $unreadable, 'notes' => $notes];
    }

    /**
     * Find an existing term by slug or by title, ignoring case.
     *
     * @param  string  $taxonomy  The Statamic taxonomy
     * @param  ?string  $slug  The slug to try first; none when null
     * @param  ?string  $title  The title to try; none when null
     * @return ?string The term's slug, or null when none matches
     */
    private function match(string $taxonomy, ?string $slug, ?string $title): ?string
    {
        if (! isset($this->lookups[$taxonomy])) {
            $lookup = [];

            foreach (($this->termsFor)($taxonomy) ?? [] as $termSlug => $termTitle) {
                $lookup['title:'.mb_strtolower(trim($termTitle))] ??= (string) $termSlug;
                $lookup['slug:'.$termSlug] = (string) $termSlug;
                $lookup['normalized:'.self::normalize($termTitle)] ??= (string) $termSlug;
            }

            $this->lookups[$taxonomy] = $lookup;
        }

        $bySlug = $slug === null ? null : ($this->lookups[$taxonomy]['slug:'.$slug] ?? null);

        return $bySlug ?? ($title === null ? null : ($this->lookups[$taxonomy]['title:'.mb_strtolower($title)] ?? null));
    }

    /**
     * Map a value through its entry in the accepted degree table.
     *
     * The value is a row's description, or its legacy `degree` or `specialty`
     * subfield. A term the entry names that the host does not have is reported, and
     * the others are still set. The entry's free text and note are added to the row.
     * The value counts as mapped only when the entry's degree, if it names one,
     * exists, and something was set from it; otherwise the caller keeps it as text.
     *
     * @param  string  $source  What the value is, for the report: `degree` or `field of study`
     * @param  string  $value  The value
     * @param  array{degree: ?string, fields: list<string>, free: ?string, notes: ?string}  $entry  The value's entry in `ProviderDegreeDescriptionTable`
     * @param  array<string, mixed>  $row  The row, which the entry's free text and note are added to
     * @param  list<string>  $unreadable  The values left out so far, which a missing term is added to
     * @return array{0: ?string, 1: list<string>, 2: bool} The degree's slug, the fields of study's slugs, and whether the value was mapped
     */
    private function mapDegreeDescription(string $source, string $value, array $entry, array &$row, array &$unreadable): array
    {
        // The degree, when the entry names one
        $degree = $entry['degree'] === null ? null : $this->match('credentials', $entry['degree'], null);

        if ($entry['degree'] !== null && $degree === null) {
            $unreadable[] = "physician_education: {$source} '{$value}' maps to the credentials term '{$entry['degree']}', which does not exist";
        }

        // Each field of study it names
        $fields = [];

        foreach ($entry['fields'] as $slug) {
            $field = $this->match('fields_of_study', $slug, null);

            if ($field !== null) {
                $fields[] = $field;
            } else {
                $unreadable[] = "physician_education: {$source} '{$value}' maps to the fields_of_study term '{$slug}', which does not exist";
            }
        }

        // The text it decides
        $row = self::withText($row, 'field_of_study_free_text', $entry['free'] ?? '');
        $row = self::withText($row, 'notes', $entry['notes'] ?? '');

        // Mapped when no named degree is missing and something was set
        $mapped = ($entry['degree'] === null || $degree !== null) && ($degree !== null || $fields !== [] || isset($entry['free']) || isset($entry['notes']));

        return [$degree, $fields, $mapped];
    }

    /**
     * Map a legacy field of study that the degree table does not list.
     *
     * A decided focus area first, then the field-of-study table's terms, then the
     * term the value is the title of. A table term the host does not have is
     * reported, and the others are still set.
     *
     * @param  string  $fieldOfStudy  The legacy `specialty` subfield
     * @param  array<string, mixed>  $row  The row, which a focus area's note is added to
     * @param  list<string>  $unreadable  The values left out so far, which a missing term is added to
     * @return array{0: list<string>, 1: array<string, mixed>} The fields of study's slugs, and the row
     */
    private function mapFieldOfStudy(string $fieldOfStudy, array $row, array &$unreadable): array
    {
        $focusArea = self::FIELD_OF_STUDY_FOCUS_AREAS[mb_strtolower($fieldOfStudy)] ?? null;
        $tableSlugs = $focusArea['fields'] ?? ProviderFieldOfStudyTable::terms()[mb_strtolower($fieldOfStudy)] ?? null;
        $row = self::withText($row, 'notes', $focusArea['notes'] ?? '');

        // A title match when no table lists it
        if ($tableSlugs === null) {
            $term = $this->match('fields_of_study', null, $fieldOfStudy);

            return [$term === null ? [] : [$term], $row];
        }

        $terms = [];

        foreach ($tableSlugs as $tableSlug) {
            $term = $this->match('fields_of_study', $tableSlug, null);

            if ($term !== null) {
                $terms[] = $term;
            } else {
                $unreadable[] = "physician_education: field of study '{$fieldOfStudy}' maps to the fields_of_study term '{$tableSlug}', which does not exist";
            }
        }

        return [$terms, $row];
    }

    /**
     * Add text to one of a row's text fields, after any it already holds.
     *
     * @param  array<string, mixed>  $row  The row
     * @param  string  $key  The field
     * @param  string  $text  The text; empty adds nothing
     * @return array<string, mixed> The row
     */
    private static function withText(array $row, string $key, string $text): array
    {
        if ($text === '') {
            return $row;
        }

        $current = $row[$key] ?? '';
        $row[$key] = \is_string($current) && $current !== '' && $current !== $text ? "{$current}; {$text}" : $text;

        return $row;
    }

    /**
     * Find a `credentials` term by its spelled-out `full_name`, ignoring case.
     *
     * A name two or more terms share, such as `Doctor of Philosophy` for `phd_clinical` and
     * `phd_nonclinical`, matches none of them: the text does not say which is meant, so the
     * row keeps it as free text rather than taking whichever term is listed first (#1143).
     *
     * @param  string  $description  The row's description
     * @return ?string The term's slug, or null when none matches
     */
    private function matchCredentialName(string $description): ?string
    {
        if ($this->credentialsByName === null) {
            $this->credentialsByName = [];
            $slugsByName = [];

            // Collect every term that holds each name, as values so a numeric slug stays a string
            foreach (($this->credentialNames)() ?? [] as $slug => $name) {
                $slugsByName[mb_strtolower(trim($name))][] = (string) $slug;
            }

            // Keep only the names exactly one term holds
            foreach ($slugsByName as $name => $slugs) {
                if (count($slugs) === 1) {
                    $this->credentialsByName[$name] = $slugs[0];
                }
            }
        }

        return $this->credentialsByName[mb_strtolower($description)] ?? null;
    }

    /**
     * Find a term whose title equals a description once both are normalized.
     *
     * @param  string  $taxonomy  The Statamic taxonomy
     * @param  string  $description  The row's description
     * @return ?string The term's slug, or null when none matches
     */
    private function matchNormalized(string $taxonomy, string $description): ?string
    {
        $key = self::normalize($description);

        // A description of only a program word names no specialty
        if ($key === '') {
            return null;
        }

        // The exact match that ran first has read the taxonomy
        return $this->lookups[$taxonomy]['normalized:'.$key] ?? null;
    }

    /**
     * Normalize a title: lowercased, a program word dropped, and each run of other
     * characters than letters and digits made one space.
     *
     * @param  string  $title  The title
     * @return string The normalized title
     */
    private static function normalize(string $title): string
    {
        $lower = mb_strtolower($title);
        // Only a failed match returns null, and `mb_strtolower()` leaves no invalid UTF-8 to
        // fail on, so the cast only narrows the type
        // @pest-mutate-ignore: RemoveStringCast
        $words = (string) preg_replace(self::PROGRAM_WORDS, ' ', $lower);

        // The same: this match cannot fail on what the one above returned
        // @pest-mutate-ignore: RemoveStringCast
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $words));
    }
}
