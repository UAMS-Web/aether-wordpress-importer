<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical;

use Closure;
use Illuminate\Support\Str;

/**
 * Maps a Find-a-Doc treatment's plain and schema values to `clinical_service` fields
 * (wordpress-importer#4).
 *
 * The schema fields are ACF clones, so each is stored under the cloned field's own name
 * (`schema_*`), except the two clones with `prefix_name` on, which carry the clone's
 * name in front. Per the #4 field mapping:
 *
 * - `treatment_procedure_alternate` rows become `alternate_name` rows (`text`).
 * - `treatment_procedure_short_desc` becomes `excerpt`, as written; a value longer than
 *   the field's 160 characters is noted for an editor, not cut.
 * - The subtype radios, from `schema_medicalentity_subtype_availableservice` down, become
 *   one chained `schema_type` value.
 * - `schema_medicalspecialty_multiple` (prefixed) and `schema_medicinesystem` become
 *   `schema_relevant_specialty` and `schema_medicine_system` member lists. Neither field
 *   offers "None", so a WordPress "None" leaves the field out and is noted.
 * - The `schema_additionalType`, `schema_sameas` and `schema_tissuesample` repeaters
 *   become `new_set` rows in `additional_type` (`uri`), `same_as` (`url`) and
 *   `schema_tissue_sample` (`text`).
 * - The `schema_medicalimagingtechnique` and `schema_medicalproceduretype` radios become
 *   `schema_imaging_technique` and `schema_procedure_type`; WordPress's `0` is the
 *   fields' "None", stored as false.
 * - `treatment_procedure_searchable` `0` or `1` becomes `searchable` false or true
 *   (#61). The #4 map listed it as dropped before the blueprint gained a `searchable`
 *   field; both ask whether the treatment helps return its related items in search.
 *   With no answer `map()` sets nothing, and the creator writes the field empty.
 *
 * - The `schema_medicalcode`, `schema_medicaldevice` and `schema_drug` repeaters become
 *   `schema_code`, `schema_uses_device` and `schema_drug` rows, through a
 *   `MedicalSchemaRepeaterMapper`. A drug row also sets `schema_drug_query`, which the
 *   drug field is shown behind: a value in a hidden field is dropped the next time an
 *   editor saves the entry. A device or drug row on a type that hides its field is noted
 *   for the same reason.
 *
 * The post body is not read here: `PageContentImporter` converts it.
 */
final class TreatmentFieldMapper
{
    /**
     * The meta key of the root subtype radio.
     */
    public const string ROOT_TYPE = 'schema_medicalentity_subtype_availableservice';

    /**
     * The subtype radio offered for each type on the path.
     *
     * @var array<string, string>
     */
    public const array TYPE_STEPS = [
        'MedicalTest' => 'schema_medicaltest_subtype',
        'MedicalProcedure' => 'schema_medicalprocedure_subtype',
        'TherapeuticProcedure' => 'schema_therapeuticprocedure_subtype',
        'MedicalTherapy' => 'schema_medicaltherapy_subtype',
    ];

    /**
     * The longest excerpt the field takes.
     */
    public const int EXCERPT_LIMIT = 160;

    /**
     * The member lists: each meta key, as its entry field.
     *
     * @var array<string, string>
     */
    private const array MEMBER_LISTS = [
        'treatment_procedure_schema_relevantspecialty_schema_medicalspecialty_multiple' => 'schema_relevant_specialty',
        'schema_medicinesystem' => 'schema_medicine_system',
    ];

    /**
     * The text repeaters: each count key, as its row value key, entry field and row field.
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    private const array REPEATERS = [
        'schema_additionalType' => ['schema_additionalType_uri', 'additional_type', 'uri'],
        'schema_sameas' => ['schema_sameas_url', 'same_as', 'url'],
        'schema_tissuesample' => ['schema_tissuesample_text', 'schema_tissue_sample', 'text'],
    ];

    /**
     * The enumeration radios: each meta key, as its entry field and the members it offers.
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    private const array RADIOS = [
        'schema_medicalimagingtechnique' => ['schema_imaging_technique', ['CT', 'MRI', 'PET', 'Ultrasound', 'XRay']],
        'schema_medicalproceduretype' => ['schema_procedure_type', ['NoninvasiveProcedure', 'PercutaneousProcedure']],
    ];

    /**
     * The types that show `schema_uses_device`, as the blueprint's condition lists them.
     *
     * @var list<string>
     */
    public const array DEVICE_TYPES = ['BloodTest', 'ImagingTest', 'MedicalTestPanel', 'PathologyTest'];

    /**
     * The type that shows `schema_drug`, with `schema_drug_query` on.
     */
    public const string DRUG_TYPE = 'TherapeuticProcedure';

    /**
     * The entry fields `map()` can write (#1198).
     *
     * An overwriting import keeps every stored field it does not write (#1176), so the
     * creator writes each of these on every import, `null` where `map()` produced no
     * value, and a field WordPress emptied is cleared rather than kept.
     *
     * @var list<string>
     */
    public const array OWNED_FIELDS = [
        'alternate_name',
        'excerpt',
        'searchable',
        'schema_type',
        'schema_relevant_specialty',
        'schema_medicine_system',
        'additional_type',
        'same_as',
        'schema_tissue_sample',
        'schema_imaging_technique',
        'schema_procedure_type',
        'schema_code',
        'schema_uses_device',
        'schema_drug',
        'schema_drug_query',
    ];

    /**
     * Makes each row's id.
     *
     * @var Closure(): string
     */
    private readonly Closure $rowId;

    /**
     * Maps the drug, device and medical code repeaters.
     */
    private readonly MedicalSchemaRepeaterMapper $repeaters;

    /**
     * Create the mapper.
     *
     * @param  FindADocSchemaTypeComposer  $composer  Composes the schema type values
     * @param  ?Closure  $rowId  Makes each row's id; a random 8-character id when null
     */
    public function __construct(
        private readonly FindADocSchemaTypeComposer $composer = new FindADocSchemaTypeComposer,
        ?Closure $rowId = null
    ) {
        $this->rowId = $rowId ?? static fn (): string => Str::random(8);
        $this->repeaters = new MedicalSchemaRepeaterMapper($this->rowId);
    }

    /**
     * Map a treatment's values.
     *
     * @param  array<string, string>  $meta  The treatment's postmeta, one value per key
     * @return array{data: array<string, mixed>, unreadable: list<string>, notes: list<string>} The fields, a description of each value left out, and each value to check
     */
    public function map(
        array $meta
    ): array {
        $data = [];
        $unreadable = [];
        $notes = [];

        // The alternate names, one row per non-empty value
        $alternates = $this->rows($meta, 'treatment_procedure_alternate', 'text', 'text', $unreadable);

        if ($alternates !== []) {
            $data['alternate_name'] = $alternates;
        }

        // The excerpt, as written
        $excerpt = trim($meta['treatment_procedure_short_desc'] ?? '');

        if ($excerpt !== '') {
            $data['excerpt'] = $excerpt;
            $length = mb_strlen($excerpt);

            if ($length > self::EXCERPT_LIMIT) {
                $notes[] = "treatment_procedure_short_desc: {$length} characters, over the excerpt's ".self::EXCERPT_LIMIT;
            }
        }

        // The search switch: WordPress keeps 0 for no and 1 for yes
        $searchable = trim($meta['treatment_procedure_searchable'] ?? '');

        if ($searchable === '0' || $searchable === '1') {
            $data['searchable'] = $searchable === '1';
        } elseif ($searchable !== '') {
            $unreadable[] = "treatment_procedure_searchable: '{$searchable}' is not 0 or 1";
        }

        // The chained schema type
        $type = $this->composer->chained($meta, self::ROOT_TYPE, self::TYPE_STEPS);
        $unreadable = [...$unreadable, ...$type['unreadable']];

        if ($type['value'] !== null) {
            $data['schema_type'] = $type['value'];
        }

        // The member lists; neither field offers "None"
        foreach (self::MEMBER_LISTS as $key => $handle) {
            $members = $this->composer->members($meta, $key);
            $unreadable = [...$unreadable, ...$members['unreadable']];

            if ($members['value'] === null) {
                $notes[] = "{$key}: WordPress says None, which {$handle} does not offer; left empty";
            } elseif ($members['value'] !== []) {
                $data[$handle] = $members['value'];
            }
        }

        // The text repeaters
        foreach (self::REPEATERS as $repeater => [$field, $handle, $key]) {
            $rows = $this->rows($meta, $repeater, $field, $key, $unreadable);

            if ($rows !== []) {
                $data[$handle] = $rows;
            }
        }

        // The enumeration radios; `0` is the field's "None"
        foreach (self::RADIOS as $key => [$handle, $members]) {
            $value = trim($meta[$key] ?? '');

            if ($value === '') {
                continue;
            }

            if ($value === FindADocSchemaTypeComposer::NONE) {
                $data[$handle] = false;
            } elseif (
                // Every member is a word, so a loose comparison finds the same ones
                // @pest-mutate-ignore: TrueToFalse
                \in_array($value, $members, true)
            ) {
                $data[$handle] = $value;
            } else {
                $unreadable[] = "{$key}: '{$value}' is not one of ".implode(', ', $members);
            }
        }

        // The medical codes, devices and drugs
        $selections = $type['value']['selections'] ?? [];
        $codes = $this->repeaters->codes($meta, 'schema_medicalcode');
        $devices = $this->repeaters->devices($meta, 'schema_medicaldevice');
        $drugs = $this->repeaters->drugs($meta, 'schema_drug');
        $unreadable = [...$unreadable, ...$codes['unreadable'], ...$devices['unreadable'], ...$drugs['unreadable']];
        $notes = [...$notes, ...$devices['notes'], ...$drugs['notes']];

        if ($codes['rows'] !== []) {
            $data['schema_code'] = $codes['rows'];
        }

        if ($devices['rows'] !== []) {
            $data['schema_uses_device'] = $devices['rows'];

            if (array_intersect($selections, self::DEVICE_TYPES) === []) {
                $notes[] = 'schema_medicaldevice: imported, but schema_uses_device shows only for '.implode(', ', self::DEVICE_TYPES).", and an editor's save drops a hidden field";
            }
        }

        // The drug field shows only with the query on, so turning it on keeps the rows
        if ($drugs['rows'] !== []) {
            $data['schema_drug'] = $drugs['rows'];
            $data['schema_drug_query'] = true;

            if (
                // The type is a word, so a loose comparison finds the same selection
                // @pest-mutate-ignore: TrueToFalse
                ! \in_array(self::DRUG_TYPE, $selections, true)
            ) {
                $notes[] = 'schema_drug: imported, but schema_drug shows only for '.self::DRUG_TYPE.", and an editor's save drops a hidden field";
            }
        }

        return ['data' => $data, 'unreadable' => $unreadable, 'notes' => $notes];
    }

    /**
     * Read a repeater's non-empty text values as `new_set` rows.
     *
     * @param  array<string, string>  $meta  The treatment's postmeta, one value per key
     * @param  string  $repeater  The repeater's meta key, which holds its row count
     * @param  string  $field  The row field's name
     * @param  string  $key  The row's value key in Statamic
     * @param  list<string>  $unreadable  Collects a description of each value left out
     * @return list<array<string, mixed>> The rows
     */
    private function rows(
        array $meta,
        string $repeater,
        string $field,
        string $key,
        array &$unreadable
    ): array {
        $count = $meta[$repeater] ?? '0';

        // A blank count reads no rows; any other count that is not digits is reported, as its rows go unread
        if (! ctype_digit($count)) {
            if ($count !== '') {
                $unreadable[] = "{$repeater}: row count '{$count}' is not digits";
            }

            return [];
        }

        // A string of digits compares as the number it holds
        // @pest-mutate-ignore: RemoveIntegerCast
        $total = (int) $count;

        // The rows by index, from 0; a hand-written loop bound could only be mutated into an endless loop
        $indexes = $total > 0 ? range(0, $total - 1) : [];
        $rows = [];

        foreach ($indexes as $row) {
            $value = trim($meta["{$repeater}_{$row}_{$field}"] ?? '');

            if ($value !== '') {
                $rows[] = ['id' => ($this->rowId)(), 'type' => 'new_set', 'enabled' => true, $key => $value];
            }
        }

        return $rows;
    }
}
