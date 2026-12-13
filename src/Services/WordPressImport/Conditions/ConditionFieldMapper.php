<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Conditions;

use Closure;
use Illuminate\Support\Str;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\FindADocSchemaTypeComposer;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HtmlTagStripper;

/**
 * Maps a WordPress Find-a-Doc condition's values onto the `clinical_condition` blueprint (wordpress-importer#3).
 *
 * The field map is the one recorded on #3 from the blueprint normalization
 * (`UAMS-Web/uams-statamic-archive#804`). The condition field group clones its schema
 * fields from `group_uamswp_schema.json` with `prefix_name` off, so WordPress stores
 * them under the schema group's own keys (`schema_*`); only the infectious agent class
 * is cloned with `prefix_name` on, under its long key.
 *
 * - `condition_alternate` rows become `alternate_name` rows (`text`).
 * - `condition_short_desc` becomes `excerpt`, or the post excerpt when it is blank.
 * - `schema_sameas`, `schema_additionalType` and `schema_medicalcode` rows become
 *   `same_as` (`url`), `schema_additional_type` (`uri`) and `schema_code` rows, each
 *   coding system crosswalked to the Statamic option.
 * - `schema_medicalcondition_subtype` becomes the chained `schema_type` under
 *   `MedicalCondition`.
 * - `schema_infectiousagent` becomes `schema_infectious_agent`, and the class becomes
 *   `schema_infectious_agent_class`.
 * - `condition_searchable` `0` or `1` becomes `searchable` false or true. The #3 map
 *   listed it as dropped before the blueprint gained a `searchable` field; both ask
 *   whether the condition helps return its related items in search.
 *
 * The post body has no field on the blueprint, so a body with text is reported rather
 * than imported. A value the field does not accept is left out and reported; a value
 * imported as written but worth an editor's check is noted. An empty value or row is
 * not written.
 */
final class ConditionFieldMapper
{
    /**
     * The `schema_type` field's starting type.
     */
    public const string ROOT_TYPE = 'MedicalCondition';

    /**
     * The key the fixed starting type is passed to the composer under; a space keeps it
     * from naming any WordPress meta key.
     */
    private const string ROOT_KEY = 'schema_type root';

    /**
     * The subtypes `schema_medicalcondition_subtype` offers.
     *
     * @var list<string>
     */
    public const array SUBTYPES = ['InfectiousDisease', 'MedicalSignOrSymptom'];

    /**
     * The members `schema_infectious_agent_class` offers.
     *
     * @var list<string>
     */
    public const array AGENT_CLASSES = ['Bacteria', 'Fungus', 'MulticellularParasite', 'Prion', 'Protozoa', 'Virus'];

    /**
     * The infectious agent class's key, cloned with `prefix_name` on.
     */
    public const string AGENT_CLASS_KEY = 'condition_schema_infectiousagentclass_schema_infectiousagentclass';

    /**
     * Each WordPress coding system, by the Statamic `codingsystem` option it becomes.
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
     * The longest excerpt the `excerpt` field accepts.
     */
    public const int EXCERPT_LIMIT = 160;

    /**
     * Each one-value repeater: its WordPress row field, the Statamic field and the row's handle.
     *
     * @var array<string, array{string, string, string}>
     */
    private const array REPEATERS = [
        'condition_alternate' => ['text', 'alternate_name', 'text'],
        'schema_sameas' => ['schema_sameas_url', 'same_as', 'url'],
        'schema_additionalType' => ['schema_additionalType_uri', 'schema_additional_type', 'uri'],
    ];

    /**
     * Makes each row's id.
     */
    private readonly Closure $rowId;

    /**
     * Create the mapper.
     *
     * @param  ?Closure  $rowId  Makes each row's id; a random 8-character id when null
     * @param  FindADocSchemaTypeComposer  $schemaType  Composes the chained `schema_type` value
     */
    public function __construct(
        ?Closure $rowId = null,
        private readonly FindADocSchemaTypeComposer $schemaType = new FindADocSchemaTypeComposer
    ) {
        $this->rowId = $rowId ?? static fn (): string => Str::random(8);
    }

    /**
     * Map a condition's values.
     *
     * @param  array<string, string>  $meta  The condition's postmeta, one value per key
     * @param  string  $excerpt  The post excerpt
     * @param  string  $body  The post body
     * @return array{data: array<string, mixed>, unreadable: list<string>, notes: list<string>} The entry data, a description of each value left out, and of each value to check
     */
    public function map(
        array $meta,
        string $excerpt = '',
        string $body = ''
    ): array {
        $data = [];
        $unreadable = [];
        $notes = [];

        // The one-value repeaters, one row per non-empty value
        foreach (self::REPEATERS as $repeater => [$field, $handle, $key]) {
            $rows = [];

            foreach ($this->rowIndexes($meta, $repeater, $unreadable) as $row) {
                $value = trim($meta["{$repeater}_{$row}_{$field}"] ?? '');

                if ($value !== '') {
                    $rows[] = $this->row([$key => $value]);
                }
            }

            if ($rows !== []) {
                $data[$handle] = $rows;
            }
        }

        // The medical codes, each coding system crosswalked to its option
        $codes = $this->medicalCodes($meta, $notes, $unreadable);

        if ($codes !== []) {
            $data['schema_code'] = $codes;
        }

        // The short description, or the post excerpt when it is blank
        $description = trim($meta['condition_short_desc'] ?? '');
        $description = $description !== '' ? $description : HtmlTagStripper::strip($excerpt);

        if ($description !== '') {
            $data['excerpt'] = $description;

            if (mb_strlen($description) > self::EXCERPT_LIMIT) {
                $notes[] = 'excerpt: longer than '.self::EXCERPT_LIMIT.' characters ('.mb_strlen($description).')';
            }
        }

        // The MedicalCondition subtype, one of the field's subtypes
        $subtype = trim($meta['schema_medicalcondition_subtype'] ?? '');

        // The subtypes are letters only, so a loose comparison finds the same ones
        // @pest-mutate-ignore: TrueToFalse
        if ($subtype !== '' && $subtype !== '0' && ! \in_array($subtype, self::SUBTYPES, true)) {
            $unreadable[] = "schema_medicalcondition_subtype: '{$subtype}' is not one of ".implode(', ', self::SUBTYPES);
            $subtype = '';
        }

        // The starting type is fixed, so the path always has a value
        $chained = $this->schemaType->chained(
            [self::ROOT_KEY => self::ROOT_TYPE, 'schema_medicalcondition_subtype' => $subtype],
            self::ROOT_KEY,
            [self::ROOT_TYPE => 'schema_medicalcondition_subtype']
        );
        $data['schema_type'] = $chained['value'];

        // The subtype is checked against the field's options above, so the composer has
        // nothing left to report today; its reports are still added so that a later change
        // to that check cannot drop one silently
        // @pest-mutate-ignore: ForeachEmptyIterable
        foreach ($chained['unreadable'] as $report) {
            $unreadable[] = $report;
        }

        // The infectious agent, as written
        $agent = trim($meta['schema_infectiousagent'] ?? '');

        if ($agent !== '') {
            $data['schema_infectious_agent'] = $agent;
        }

        // The infectious agent class, one of the field's members; 0 records none
        $class = trim($meta[self::AGENT_CLASS_KEY] ?? '');

        // The members are letters only, so a loose comparison finds the same ones
        // @pest-mutate-ignore: TrueToFalse
        if (\in_array($class, self::AGENT_CLASSES, true)) {
            $data['schema_infectious_agent_class'] = $class;
        } elseif ($class !== '' && $class !== '0') {
            $unreadable[] = self::AGENT_CLASS_KEY.": '{$class}' is not one of ".implode(', ', self::AGENT_CLASSES);
        }

        // The search switch: WordPress keeps 0 for no and 1 for yes
        $searchable = trim($meta['condition_searchable'] ?? '');

        if ($searchable === '0' || $searchable === '1') {
            $data['searchable'] = $searchable === '1';
        } elseif ($searchable !== '') {
            $unreadable[] = "condition_searchable: '{$searchable}' is not 0 or 1";
        }

        // The blueprint has no body field, so a body with text is reported
        if (HtmlTagStripper::strip($body) !== '') {
            $unreadable[] = 'post body: the clinical_condition blueprint has no body field';
        }

        return ['data' => $data, 'unreadable' => $unreadable, 'notes' => $notes];
    }

    /**
     * Read the medical code rows.
     *
     * @param  array<string, string>  $meta  The condition's postmeta, one value per key
     * @param  list<string>  $notes  Collects a description of each value to check
     * @param  list<string>  $unreadable  Collects a description of each value left out
     * @return list<array<string, mixed>> The `schema_code` rows
     */
    private function medicalCodes(
        array $meta,
        array &$notes,
        array &$unreadable
    ): array {
        $rows = [];

        foreach ($this->rowIndexes($meta, 'schema_medicalcode', $unreadable) as $row) {
            $prefix = "schema_medicalcode_{$row}_schema_medicalcode_";
            $system = trim($meta["{$prefix}codingsystem"] ?? '');
            $values = array_filter([
                'codevalue' => trim($meta["{$prefix}codevalue"] ?? ''),
                'name' => trim($meta["{$prefix}name"] ?? ''),
                'url' => trim($meta["{$prefix}url"] ?? ''),
            ], static fn (string $value): bool => $value !== '');

            // A row with nothing in it is not written
            if ($system === '' && $values === []) {
                continue;
            }

            // WordPress allows a custom coding system, which is kept as written
            if ($system !== '' && ! \array_key_exists($system, self::CODING_SYSTEMS)) {
                $notes[] = "schema_medicalcode row {$row}: coding system '{$system}' is not one of the field's options";
            }

            $rows[] = $this->row([
                ...($system !== '' ? ['codingsystem' => self::CODING_SYSTEMS[$system] ?? $system] : []),
                ...$values,
            ]);
        }

        return $rows;
    }

    /**
     * The row indexes a WordPress repeater stores, from its row count.
     *
     * @param  array<string, string>  $meta  The condition's postmeta, one value per key
     * @param  string  $repeater  The repeater's key
     * @param  list<string>  $unreadable  Collects a description of each value left out
     * @return list<int> The indexes, from 0; none when the count is not digits
     */
    private function rowIndexes(
        array $meta,
        string $repeater,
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

        // A hand-written loop bound could only be mutated into an endless loop
        return $total > 0 ? range(0, $total - 1) : [];
    }

    /**
     * Build a replicator row.
     *
     * @param  array<string, string>  $values  The row's values
     * @return array<string, mixed> The row
     */
    private function row(
        array $values
    ): array {
        return ['id' => ($this->rowId)(), 'type' => 'new_set', 'enabled' => true, ...$values];
    }
}
