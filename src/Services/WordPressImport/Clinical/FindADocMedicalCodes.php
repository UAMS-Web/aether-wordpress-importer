<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical;

use Closure;

/**
 * Reads a Find-a-Doc post's `schema_medicalcode` rows into rows of the shared
 * `uamsweb_schema.medical_code` replicator (wordpress-importer#3, wordpress-importer#6).
 *
 * The field groups clone the repeater from `group_uamswp_schema.json` with `prefix_name`
 * off, so each row's values are stored under
 * `schema_medicalcode_{index}_schema_medicalcode_{codingsystem|codevalue|name|url}`.
 * Each coding system is crosswalked to the Statamic option; a custom system, which
 * WordPress allows, is kept as written and noted.
 */
final class FindADocMedicalCodes
{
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
     * Create the reader.
     *
     * @param  Closure(): string  $rowId  Makes each row's id
     */
    public function __construct(
        private readonly Closure $rowId
    ) {}

    /**
     * Read the medical code rows.
     *
     * @param  array<string, string>  $meta  The post's postmeta, one value per key
     * @param  list<string>  $notes  Collects a description of each value to check
     * @return list<array<string, mixed>> The replicator rows
     */
    public function rows(
        array $meta,
        array &$notes
    ): array {
        $rows = [];

        foreach (RepeaterRows::indexes($meta, 'schema_medicalcode') as $row) {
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

            $rows[] = [
                'id' => ($this->rowId)(),
                'type' => 'new_set',
                'enabled' => true,
                ...($system !== '' ? ['codingsystem' => self::CODING_SYSTEMS[$system] ?? $system] : []),
                ...$values,
            ];
        }

        return $rows;
    }
}
