<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

use Closure;
use Illuminate\Support\Str;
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
 *   the title of a `credentials` term, or the `specialty` of a training row when it is the
 *   title of a term in one of the set's specialty taxonomies. Otherwise it is kept as
 *   `notes`, and the rows left without the degree or specialty the set requires are
 *   counted in one note.
 * - A residency sets `chief_resident`, true for a chief residency.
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
     * Reads a Statamic taxonomy's terms as slug to title.
     *
     * @var Closure(string): ?array<array-key, string>
     */
    private readonly Closure $termsFor;

    /**
     * Makes each row's id.
     *
     * @var Closure(): string
     */
    private readonly Closure $rowId;

    /**
     * Each taxonomy's terms, once read, as lowercased title and slug to slug.
     *
     * @var array<string, array<string, string>>
     */
    private array $lookups = [];

    /**
     * Create the mapper.
     *
     * @param  (Closure(string): ?array<array-key, string>)|null  $termsFor  Reads a taxonomy's terms as slug to title; reads Statamic when null
     * @param  (Closure(): string)|null  $rowId  Makes each row's id; a random 8-character id when null
     */
    public function __construct(
        ?Closure $termsFor = null,
        ?Closure $rowId = null
    ) {
        $this->termsFor = $termsFor ?? LocationTermMatcher::hostTerms(...);
        $this->rowId = $rowId ?? static fn (): string => Str::random(8);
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
        // A missing count reads as no rows, as a blank or non-numeric one does
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $count = trim($meta['physician_education'] ?? '');
        // A string of digits compares and counts as the number it spells
        // A count below zero runs no rows, as zero does
        // @pest-mutate-ignore: RemoveIntegerCast, DecrementInteger
        $rowCount = ctype_digit($count) ? (int) $count : 0;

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

            if ($set === 'post_secondary') {
                $degree = $description === '' ? null : $this->match('credentials', null, $description);
                $matched = $degree !== null;

                if ($degree !== null) {
                    $row['activity'] = $degree;
                } else {
                    $withoutDegree++;
                }
            } elseif ($set === 'secondary') {
                $withoutDegree++;
            } elseif (isset(self::SPECIALTIES[$set])) {
                foreach (self::SPECIALTIES[$set] as $taxonomy) {
                    $specialty = $description === '' ? null : $this->match($taxonomy, null, $description);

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
                $row['chief_resident'] = $type['slug'] === 'chief-residency';
            }

            if (! $matched && $description !== '') {
                $row['notes'] = $description;
            }

            $data[$field][] = $row;
        }

        // A resident's medical school, unless an education row already names it
        $residentSchoolId = trim($meta[ProviderResidentMapper::PREFIX.'school'] ?? '');

        // A missing flag reads as not a resident, as any value but "1" does
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $resident = trim($meta['physician_resident'] ?? '');

        if ($resident === '1' && $residentSchoolId !== '') {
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
            }

            $this->lookups[$taxonomy] = $lookup;
        }

        $bySlug = $slug === null ? null : ($this->lookups[$taxonomy]['slug:'.$slug] ?? null);

        return $bySlug ?? ($title === null ? null : ($this->lookups[$taxonomy]['title:'.mb_strtolower($title)] ?? null));
    }
}
