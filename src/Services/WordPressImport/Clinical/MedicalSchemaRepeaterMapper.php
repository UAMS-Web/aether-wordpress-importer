<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical;

use Closure;
use Illuminate\Support\Str;

/**
 * Maps the Find-a-Doc schema group's drug, medical device and medical code repeaters to
 * `uamsweb_schema` replicator rows (wordpress-importer#4).
 *
 * ACF stores a repeater as a row count under its own key and each value under
 * `<repeater>_<row>_<field>`. A clone with `prefix_name` on inside a row is stored under
 * the row's prefix, then the clone's name, an underscore and the cloned field's name, as
 * ACF 6.4.2's `prepare_field_for_db()` builds it; so a device's codes are a repeater whose
 * count sits under `schema_medicaldevice_<row>_schema_medicaldevice_code_schema_medicalcode`.
 *
 * - `schema_medicalcode` rows become `medical_code` rows: the coding system, translated to
 *   the field's option, the code, its name and its URL.
 * - `schema_medicaldevice` rows become `medical_device` rows: the name, the alternate names
 *   and the device's own codes.
 * - `schema_drug` rows become `drug` rows: the proprietary and generic names, the
 *   prescription status (WordPress's `none` is the field's "Neither", false) and the RxCUI.
 *
 * A row with no value is not written. A medical code row the field cannot hold, one whose
 * coding system is not an option or that lacks its system, code or name, is left out whole
 * and reported (wordpress-importer#773). Elsewhere a value the field would refuse is
 * reported and left out of its row, and a row missing a value the field requires is
 * written and noted.
 */
final class MedicalSchemaRepeaterMapper
{
    /**
     * The `medical_code` field's coding system option for each WordPress choice.
     *
     * @var array<string, string>
     */
    public const array CODING_SYSTEMS = [
        'DiseasesDB' => 'DiseasesDB',
        'ICD-10-CM' => 'ICD-10-CM-code',
        'ICD-10-PCS' => 'ICD-10-PCS-code',
        'ICD-11' => 'ICD-11-code',
        'ICHI' => 'ICHI-procedure-code',
        'ICPC-3' => 'ICPC-3-ID',
        'MeSH' => 'MeSH-descriptor-ID',
        'SNOMED-CT' => 'SNOMED-CT-ID',
        'RxNorm' => 'RxNorm-ID',
    ];

    /**
     * The `drug_prescription_status` value for each WordPress choice.
     *
     * @var array<string, string|false>
     */
    public const array PRESCRIPTION_STATUSES = [
        'OTC' => 'OTC',
        'PrescriptionOnly' => 'PrescriptionOnly',
        'none' => false,
    ];

    /**
     * Makes each row's id.
     *
     * @var Closure(): string
     */
    private readonly Closure $rowId;

    /**
     * Create the mapper.
     *
     * @param  ?Closure  $rowId  Makes each row's id; a random 8-character id when null
     */
    public function __construct(
        ?Closure $rowId = null
    ) {
        $this->rowId = $rowId ?? static fn (): string => Str::random(8);
    }

    /**
     * Map a medical code repeater.
     *
     * @param  array<string, string>  $meta  The post's postmeta, one value per key
     * @param  string  $repeater  The repeater's meta key, which holds its row count
     * @return array{rows: list<array<string, mixed>>, unreadable: list<string>} The rows, and each row or value left out
     */
    public function codes(
        array $meta,
        string $repeater
    ): array {
        $rows = [];
        $unreadable = [];

        foreach (self::indexes($meta, $repeater, $unreadable) as $index) {
            $prefix = "{$repeater}_{$index}_schema_medicalcode";
            $values = [
                'codingsystem' => self::text($meta, "{$prefix}_codingsystem"),
                'codevalue' => self::text($meta, "{$prefix}_codevalue"),
                'name' => self::text($meta, "{$prefix}_name"),
                'url' => self::text($meta, "{$prefix}_url"),
            ];

            // A row with no value adds nothing
            if (self::filled($values) === []) {
                continue;
            }

            // A missing value the field requires leaves the whole row out
            $missing = array_keys(array_filter(
                ['codingsystem' => $values['codingsystem'], 'codevalue' => $values['codevalue'], 'name' => $values['name']],
                static fn (string $value): bool => $value === ''
            ));

            if ($missing !== []) {
                $unreadable[] = "{$repeater}_{$index}: not imported without ".implode(', ', $missing).', which the field requires';

                continue;
            }

            // So does a coding system the field does not offer
            $option = self::CODING_SYSTEMS[$values['codingsystem']] ?? null;

            if ($option === null) {
                $unreadable[] = "{$prefix}_codingsystem: '{$values['codingsystem']}' is not one of ".implode(', ', array_keys(self::CODING_SYSTEMS)).', so the row is not imported';

                continue;
            }

            $values['codingsystem'] = $option;
            $rows[] = $this->row(self::filled($values));
        }

        return ['rows' => $rows, 'unreadable' => $unreadable];
    }

    /**
     * Map a medical device repeater.
     *
     * @param  array<string, string>  $meta  The post's postmeta, one value per key
     * @param  string  $repeater  The repeater's meta key, which holds its row count
     * @return array{rows: list<array<string, mixed>>, unreadable: list<string>, notes: list<string>} The rows, each value left out, and each value to check
     */
    public function devices(
        array $meta,
        string $repeater
    ): array {
        $rows = [];
        $unreadable = [];
        $notes = [];

        foreach (self::indexes($meta, $repeater, $unreadable) as $index) {
            $prefix = "{$repeater}_{$index}_schema_medicaldevice";
            $name = self::text($meta, "{$prefix}_name");
            $alternates = $this->texts($meta, "{$prefix}_alternatename_schema_alternatename", 'schema_alternatename_text', $unreadable);
            $codes = $this->codes($meta, "{$prefix}_code_schema_medicalcode");
            $unreadable = [...$unreadable, ...$codes['unreadable']];
            $values = self::filled(['name' => $name, 'alternate_name' => $alternates, 'medical_code' => $codes['rows']]);

            // A row with no value adds nothing
            if ($values === []) {
                continue;
            }

            $notes = [...$notes, ...self::missing("{$repeater}_{$index}", $values, ['name'])];
            $rows[] = $this->row($values);
        }

        return ['rows' => $rows, 'unreadable' => $unreadable, 'notes' => $notes];
    }

    /**
     * Map a drug repeater.
     *
     * @param  array<string, string>  $meta  The post's postmeta, one value per key
     * @param  string  $repeater  The repeater's meta key, which holds its row count
     * @return array{rows: list<array<string, mixed>>, unreadable: list<string>, notes: list<string>} The rows, each value left out, and each value to check
     */
    public function drugs(
        array $meta,
        string $repeater
    ): array {
        $rows = [];
        $unreadable = [];
        $notes = [];

        foreach (self::indexes($meta, $repeater, $unreadable) as $index) {
            $prefix = "{$repeater}_{$index}_schema_drug";
            $values = [
                'proprietaryname' => $this->texts($meta, "{$prefix}_proprietaryname", 'schema_drug_proprietaryname_text', $unreadable),
                'nonproprietaryname' => $this->texts($meta, "{$prefix}_nonproprietaryname", 'schema_drug_nonproprietaryname_text', $unreadable),
            ];

            // ---
            // The group holds the status twice: a clone of the shared status field, and a
            // select of the same name. The clone is read first; a select that disagrees with
            // it is noted
            // ---
            $cloned = self::text($meta, "{$prefix}_prescriptionstatus_schema_drugprescriptionstatus");
            $selected = self::text($meta, "{$prefix}_prescriptionstatus");
            $status = $cloned !== '' ? $cloned : $selected;

            if ($cloned !== '' && $selected !== '' && $cloned !== $selected) {
                $notes[] = "{$prefix}_prescriptionstatus: the select says '{$selected}' and the cloned field '{$cloned}'; the cloned field's is imported";
            }

            if ($status !== '' && ! \array_key_exists($status, self::PRESCRIPTION_STATUSES)) {
                $unreadable[] = "{$prefix}_prescriptionstatus: '{$status}' is not one of ".implode(', ', array_keys(self::PRESCRIPTION_STATUSES));
            } elseif ($status !== '') {
                $values['drug_prescription_status'] = self::PRESCRIPTION_STATUSES[$status];
            }

            // The field takes only digits
            $rxcui = self::text($meta, "{$prefix}_rxcui");

            if (ctype_digit($rxcui)) {
                $values['rxcui'] = $rxcui;
            } elseif ($rxcui !== '') {
                $unreadable[] = "{$prefix}_rxcui: '{$rxcui}' is not digits";
            }

            // A row with no value adds nothing; false is "Neither", a value
            $values = self::filled($values);

            if ($values === []) {
                continue;
            }

            $notes = [...$notes, ...self::missing("{$repeater}_{$index}", $values, ['proprietaryname', 'nonproprietaryname', 'rxcui'])];
            $rows[] = $this->row($values);
        }

        return ['rows' => $rows, 'unreadable' => $unreadable, 'notes' => $notes];
    }

    /**
     * Read a repeater's non-empty text values as `new_set` rows holding `text`.
     *
     * @param  array<string, string>  $meta  The post's postmeta, one value per key
     * @param  string  $repeater  The repeater's meta key, which holds its row count
     * @param  string  $field  The row field's name
     * @param  list<string>  $unreadable  Collects a description of each value left out
     * @return list<array<string, mixed>> The rows
     */
    private function texts(
        array $meta,
        string $repeater,
        string $field,
        array &$unreadable
    ): array {
        $rows = [];

        foreach (self::indexes($meta, $repeater, $unreadable) as $index) {
            $value = self::text($meta, "{$repeater}_{$index}_{$field}");

            if ($value !== '') {
                $rows[] = $this->row(['text' => $value]);
            }
        }

        return $rows;
    }

    /**
     * Wrap a row's values as a `new_set` row.
     *
     * @param  array<string, mixed>  $values  The row's values
     * @return array<string, mixed> The row
     */
    private function row(
        array $values
    ): array {
        return ['id' => ($this->rowId)(), 'type' => 'new_set', 'enabled' => true, ...$values];
    }

    /**
     * Read a repeater's row indexes from its count.
     *
     * @param  array<string, string>  $meta  The post's postmeta, one value per key
     * @param  string  $repeater  The repeater's meta key, which holds its row count
     * @param  list<string>  $unreadable  Collects a description of each value left out
     * @return list<int> The indexes, from 0; none for a count that is not digits
     */
    private static function indexes(
        array $meta,
        string $repeater,
        array &$unreadable
    ): array {
        // An absent count reads as blank, and any other default would be letters, which
        // read no rows just the same
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $count = trim($meta[$repeater] ?? '');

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

        // A hand-written loop bound could only be mutated into an endless loop
        return $total > 0 ? range(0, $total - 1) : [];
    }

    /**
     * Read one trimmed text value.
     *
     * @param  array<string, string>  $meta  The post's postmeta, one value per key
     * @param  string  $key  The meta key
     * @return string The value, or an empty string when it is absent
     */
    private static function text(
        array $meta,
        string $key
    ): string {
        return trim($meta[$key] ?? '');
    }

    /**
     * Drop a row's empty values: blank text and empty lists. False, a value, is kept.
     *
     * @param  array<string, mixed>  $values  The row's values
     * @return array<string, mixed> The values that are set
     */
    private static function filled(
        array $values
    ): array {
        return array_filter($values, static fn (mixed $value): bool => ! \in_array($value, ['', []], true));
    }

    /**
     * Describe each required value a row lacks.
     *
     * @param  string  $row  The row's meta key prefix, naming it in the note
     * @param  array<string, mixed>  $values  The row's values
     * @param  list<string>  $required  The values the field requires
     * @return list<string> One note per missing value
     */
    private static function missing(
        string $row,
        array $values,
        array $required
    ): array {
        $notes = [];

        foreach ($required as $handle) {
            // Every required value is text, which a missing one leaves blank or absent
            if (($values[$handle] ?? '') === '') {
                $notes[] = "{$row}: imported without {$handle}, which the field requires";
            }
        }

        return $notes;
    }
}
