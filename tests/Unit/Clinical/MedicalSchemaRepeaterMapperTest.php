<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\MedicalSchemaRepeaterMapper;

/**
 * Pins how the Find-a-Doc schema group's drug, medical device and medical code repeaters
 * reach `uamsweb_schema` replicator rows (wordpress-importer#4).
 *
 * The nested keys follow ACF 6.4.2: a row's value sits under `<repeater>_<row>_<field>`,
 * and a clone with `prefix_name` on inside a row puts the clone's name in front of the
 * cloned field's.
 */

/**
 * A mapper whose row ids count up from `row1`.
 *
 * @return MedicalSchemaRepeaterMapper The mapper
 */
function medicalRepeaters(): MedicalSchemaRepeaterMapper
{
    $next = 0;

    return new MedicalSchemaRepeaterMapper(static function () use (&$next): string {
        $next++;

        return "row{$next}";
    });
}

describe('medical codes', function (): void {
    it('translates each coding system to the field\'s option', function (string $wordpress, string $statamic): void {
        $result = medicalRepeaters()->codes([
            'schema_medicalcode' => '1',
            'schema_medicalcode_0_schema_medicalcode_codingsystem' => $wordpress,
            'schema_medicalcode_0_schema_medicalcode_codevalue' => 'X1',
            'schema_medicalcode_0_schema_medicalcode_name' => 'A name',
        ], 'schema_medicalcode');

        expect($result['rows'])->toBe([['id' => 'row1', 'type' => 'new_set', 'enabled' => true, 'codingsystem' => $statamic, 'codevalue' => 'X1', 'name' => 'A name']]);
    })->with([
        ['DiseasesDB', 'DiseasesDB'],
        ['ICD-10-CM', 'ICD-10-CM-code'],
        ['ICD-10-PCS', 'ICD-10-PCS-code'],
        ['ICD-11', 'ICD-11-code'],
        ['ICHI', 'ICHI-procedure-code'],
        ['ICPC-3', 'ICPC-3-ID'],
        ['MeSH', 'MeSH-descriptor-ID'],
        ['SNOMED-CT', 'SNOMED-CT-ID'],
        ['RxNorm', 'RxNorm-ID'],
    ]);

    it('keeps a code of 0 and the URL, writes a complete row with no URL, and skips a row with no value', function (): void {
        $result = medicalRepeaters()->codes([
            'schema_medicalcode' => '3',
            'schema_medicalcode_0_schema_medicalcode_codingsystem' => ' ',
            'schema_medicalcode_1_schema_medicalcode_codingsystem' => 'ICD-11',
            'schema_medicalcode_1_schema_medicalcode_codevalue' => '0',
            'schema_medicalcode_1_schema_medicalcode_name' => 'Zero',
            'schema_medicalcode_1_schema_medicalcode_url' => ' https://icd.who.int/ ',
            'schema_medicalcode_2_schema_medicalcode_codingsystem' => 'MeSH',
            'schema_medicalcode_2_schema_medicalcode_codevalue' => 'D1',
            'schema_medicalcode_2_schema_medicalcode_name' => 'No URL',
        ], 'schema_medicalcode');

        expect($result)->toBe([
            'rows' => [
                ['id' => 'row1', 'type' => 'new_set', 'enabled' => true, 'codingsystem' => 'ICD-11-code', 'codevalue' => '0', 'name' => 'Zero', 'url' => 'https://icd.who.int/'],
                ['id' => 'row2', 'type' => 'new_set', 'enabled' => true, 'codingsystem' => 'MeSH-descriptor-ID', 'codevalue' => 'D1', 'name' => 'No URL'],
            ],
            'unreadable' => [],
        ]);
    });

    it('leaves out and reports a row missing its coding system, code value or name', function (string $system, string $code, string $name, string $missing): void {
        expect(medicalRepeaters()->codes([
            'schema_medicalcode' => '1',
            'schema_medicalcode_0_schema_medicalcode_codingsystem' => $system,
            'schema_medicalcode_0_schema_medicalcode_codevalue' => $code,
            'schema_medicalcode_0_schema_medicalcode_name' => $name,
            'schema_medicalcode_0_schema_medicalcode_url' => 'https://example.test/',
        ], 'schema_medicalcode'))->toBe([
            'rows' => [],
            'unreadable' => ["schema_medicalcode_0: not imported without {$missing}, which the field requires"],
        ]);
    })->with([
        'no coding system' => [' ', 'X1', 'A name', 'codingsystem'],
        'no code value' => ['MeSH', '', 'A name', 'codevalue'],
        'no name' => ['MeSH', 'X1', ' ', 'name'],
        'only a URL' => ['', '', '', 'codingsystem, codevalue, name'],
    ]);

    it('leaves out and reports a complete row whose coding system the field does not offer', function (): void {
        expect(medicalRepeaters()->codes([
            'schema_medicalcode' => '1',
            'schema_medicalcode_0_schema_medicalcode_codingsystem' => 'ICPC-2',
            'schema_medicalcode_0_schema_medicalcode_codevalue' => 'X1',
            'schema_medicalcode_0_schema_medicalcode_name' => 'A name',
        ], 'schema_medicalcode'))->toBe([
            'rows' => [],
            'unreadable' => ["schema_medicalcode_0_schema_medicalcode_codingsystem: 'ICPC-2' is not one of DiseasesDB, ICD-10-CM, ICD-10-PCS, ICD-11, ICHI, ICPC-3, MeSH, SNOMED-CT, RxNorm, so the row is not imported"],
        ]);
    });

    it('reads the rows from 0 up to a count with spaces round it, and none from digits then letters', function (string $count, array $names): void {
        $meta = ['schema_medicalcode' => $count];

        foreach (['-1' => 'before the first row', '0' => 'first', '1' => 'past the count'] as $row => $name) {
            $meta["schema_medicalcode_{$row}_schema_medicalcode_codingsystem"] = 'MeSH';
            $meta["schema_medicalcode_{$row}_schema_medicalcode_codevalue"] = 'D1';
            $meta["schema_medicalcode_{$row}_schema_medicalcode_name"] = $name;
        }

        expect(array_column(medicalRepeaters()->codes($meta, 'schema_medicalcode')['rows'], 'name'))->toBe($names);
    })->with([
        'one row, spaced' => [' 1 ', ['first']],
        'digits then letters' => ['1x', []],
    ]);

    it('gives each row a random 8-character id by default', function (): void {
        $rows = new MedicalSchemaRepeaterMapper()->codes([
            'schema_medicalcode' => '1',
            'schema_medicalcode_0_schema_medicalcode_codingsystem' => 'MeSH',
            'schema_medicalcode_0_schema_medicalcode_codevalue' => 'D1',
            'schema_medicalcode_0_schema_medicalcode_name' => 'A name',
        ], 'schema_medicalcode')['rows'];

        expect(\is_string($rows[0]['id'] ?? null) ? \strlen($rows[0]['id']) : null)->toBe(8);
    });

    it('reads no rows from a count that is not digits', function (string $count): void {
        expect(medicalRepeaters()->codes([
            'schema_medicalcode' => $count,
            'schema_medicalcode_-1_schema_medicalcode_codingsystem' => 'MeSH',
            'schema_medicalcode_-1_schema_medicalcode_codevalue' => 'D1',
            'schema_medicalcode_-1_schema_medicalcode_name' => 'Unread',
            'schema_medicalcode_0_schema_medicalcode_codingsystem' => 'MeSH',
            'schema_medicalcode_0_schema_medicalcode_codevalue' => 'D1',
            'schema_medicalcode_0_schema_medicalcode_name' => 'Unread',
        ], 'schema_medicalcode')['rows'])->toBe([]);
    })->with(['', 'x', '-1', '0']);
});

describe('medical devices', function (): void {
    it('reads a device\'s alternate names and its own codes from the prefixed clone keys', function (): void {
        $result = medicalRepeaters()->devices([
            'schema_medicaldevice' => '1',
            'schema_medicaldevice_0_schema_medicaldevice_name' => ' MRI scanner ',
            'schema_medicaldevice_0_schema_medicaldevice_alternatename_schema_alternatename' => '2',
            'schema_medicaldevice_0_schema_medicaldevice_alternatename_schema_alternatename_0_schema_alternatename_text' => 'Magnet',
            'schema_medicaldevice_0_schema_medicaldevice_alternatename_schema_alternatename_1_schema_alternatename_text' => '',
            'schema_medicaldevice_0_schema_medicaldevice_code_schema_medicalcode' => '1',
            'schema_medicaldevice_0_schema_medicaldevice_code_schema_medicalcode_0_schema_medicalcode_codingsystem' => 'SNOMED-CT',
            'schema_medicaldevice_0_schema_medicaldevice_code_schema_medicalcode_0_schema_medicalcode_codevalue' => '113091000',
            'schema_medicaldevice_0_schema_medicaldevice_code_schema_medicalcode_0_schema_medicalcode_name' => 'MRI',
        ], 'schema_medicaldevice');

        expect($result)->toBe([
            'rows' => [[
                'id' => 'row3',
                'type' => 'new_set',
                'enabled' => true,
                'name' => 'MRI scanner',
                'alternate_name' => [['id' => 'row1', 'type' => 'new_set', 'enabled' => true, 'text' => 'Magnet']],
                'medical_code' => [['id' => 'row2', 'type' => 'new_set', 'enabled' => true, 'codingsystem' => 'SNOMED-CT-ID', 'codevalue' => '113091000', 'name' => 'MRI']],
            ]],
            'unreadable' => [],
            'notes' => [],
        ]);
    });

    it('passes on its codes\' reports, notes a device without a name, and skips an empty one', function (): void {
        $result = medicalRepeaters()->devices([
            'schema_medicaldevice' => '2',
            'schema_medicaldevice_0_schema_medicaldevice_name' => '',
            'schema_medicaldevice_1_schema_medicaldevice_code_schema_medicalcode' => '2',
            'schema_medicaldevice_1_schema_medicaldevice_code_schema_medicalcode_0_schema_medicalcode_codingsystem' => 'Other',
            'schema_medicaldevice_1_schema_medicaldevice_code_schema_medicalcode_0_schema_medicalcode_codevalue' => 'C1',
            'schema_medicaldevice_1_schema_medicaldevice_code_schema_medicalcode_0_schema_medicalcode_name' => 'Code',
            'schema_medicaldevice_1_schema_medicaldevice_code_schema_medicalcode_1_schema_medicalcode_codingsystem' => 'MeSH',
            'schema_medicaldevice_1_schema_medicaldevice_code_schema_medicalcode_1_schema_medicalcode_codevalue' => 'D2',
            'schema_medicaldevice_1_schema_medicaldevice_code_schema_medicalcode_1_schema_medicalcode_name' => 'Kept',
        ], 'schema_medicaldevice');

        expect($result)->toBe([
            'rows' => [['id' => 'row2', 'type' => 'new_set', 'enabled' => true, 'medical_code' => [['id' => 'row1', 'type' => 'new_set', 'enabled' => true, 'codingsystem' => 'MeSH-descriptor-ID', 'codevalue' => 'D2', 'name' => 'Kept']]]],
            'unreadable' => ["schema_medicaldevice_1_schema_medicaldevice_code_schema_medicalcode_0_schema_medicalcode_codingsystem: 'Other' is not one of DiseasesDB, ICD-10-CM, ICD-10-PCS, ICD-11, ICHI, ICPC-3, MeSH, SNOMED-CT, RxNorm, so the row is not imported"],
            'notes' => ['schema_medicaldevice_1: imported without name, which the field requires'],
        ]);
    });
});

describe('every row\'s notes', function (): void {
    it('keeps the note for each device without a name, not only the last one\'s', function (): void {
        expect(medicalRepeaters()->devices([
            'schema_medicaldevice' => '2',
            'schema_medicaldevice_0_schema_medicaldevice_alternatename_schema_alternatename' => '1',
            'schema_medicaldevice_0_schema_medicaldevice_alternatename_schema_alternatename_0_schema_alternatename_text' => 'One',
            'schema_medicaldevice_1_schema_medicaldevice_alternatename_schema_alternatename' => '1',
            'schema_medicaldevice_1_schema_medicaldevice_alternatename_schema_alternatename_0_schema_alternatename_text' => 'Two',
        ], 'schema_medicaldevice')['notes'])->toBe([
            'schema_medicaldevice_0: imported without name, which the field requires',
            'schema_medicaldevice_1: imported without name, which the field requires',
        ]);
    });
});

describe('every row\'s reports', function (): void {
    it('keeps each row\'s reports, not only the last row\'s', function (string $method, string $repeater, array $meta, array $unreadable, array $notes): void {
        // The dataset's meta, as the string pairs postmeta is
        $postmeta = [];

        foreach ($meta as $key => $value) {
            if (\is_string($key) && \is_string($value)) {
                $postmeta[$key] = $value;
            }
        }

        $mapper = medicalRepeaters();
        $result = match ($method) {
            'codes' => $mapper->codes($postmeta, $repeater),
            'devices' => $mapper->devices($postmeta, $repeater),
            default => $mapper->drugs($postmeta, $repeater),
        };

        expect($result['unreadable'])->toBe($unreadable)
            ->and($result['notes'] ?? [])->toBe($notes);
    })->with([
        'codes' => ['codes', 'schema_medicalcode', [
            'schema_medicalcode' => '2',
            'schema_medicalcode_0_schema_medicalcode_codingsystem' => 'A',
            'schema_medicalcode_1_schema_medicalcode_codingsystem' => 'B',
        ], [
            'schema_medicalcode_0: not imported without codevalue, name, which the field requires',
            'schema_medicalcode_1: not imported without codevalue, name, which the field requires',
        ], []],
        'devices' => ['devices', 'schema_medicaldevice', [
            'schema_medicaldevice' => '2',
            'schema_medicaldevice_0_schema_medicaldevice_name' => 'One',
            'schema_medicaldevice_0_schema_medicaldevice_code_schema_medicalcode' => '1',
            'schema_medicaldevice_0_schema_medicaldevice_code_schema_medicalcode_0_schema_medicalcode_codingsystem' => 'A',
            'schema_medicaldevice_0_schema_medicaldevice_code_schema_medicalcode_0_schema_medicalcode_codevalue' => '1',
            'schema_medicaldevice_0_schema_medicaldevice_code_schema_medicalcode_0_schema_medicalcode_name' => 'One',
            'schema_medicaldevice_1_schema_medicaldevice_name' => 'Two',
            'schema_medicaldevice_1_schema_medicaldevice_code_schema_medicalcode' => '1',
            'schema_medicaldevice_1_schema_medicaldevice_code_schema_medicalcode_0_schema_medicalcode_codingsystem' => 'MeSH',
            'schema_medicaldevice_1_schema_medicaldevice_code_schema_medicalcode_0_schema_medicalcode_codevalue' => '2',
        ], [
            "schema_medicaldevice_0_schema_medicaldevice_code_schema_medicalcode_0_schema_medicalcode_codingsystem: 'A' is not one of DiseasesDB, ICD-10-CM, ICD-10-PCS, ICD-11, ICHI, ICPC-3, MeSH, SNOMED-CT, RxNorm, so the row is not imported",
            'schema_medicaldevice_1_schema_medicaldevice_code_schema_medicalcode_0: not imported without name, which the field requires',
        ], []],
        'drugs' => ['drugs', 'schema_drug', [
            'schema_drug' => '2',
            'schema_drug_0_schema_drug_rxcui' => 'A',
            'schema_drug_0_schema_drug_prescriptionstatus' => 'X',
            'schema_drug_1_schema_drug_rxcui' => 'B',
            'schema_drug_1_schema_drug_prescriptionstatus_schema_drugprescriptionstatus' => 'OTC',
            'schema_drug_1_schema_drug_prescriptionstatus' => 'none',
        ], [
            "schema_drug_0_schema_drug_prescriptionstatus: 'X' is not one of OTC, PrescriptionOnly, none",
            "schema_drug_0_schema_drug_rxcui: 'A' is not digits",
            "schema_drug_1_schema_drug_rxcui: 'B' is not digits",
        ], [
            "schema_drug_1_schema_drug_prescriptionstatus: the select says 'none' and the cloned field 'OTC'; the cloned field's is imported",
            'schema_drug_1: imported without proprietaryname, which the field requires',
            'schema_drug_1: imported without nonproprietaryname, which the field requires',
            'schema_drug_1: imported without rxcui, which the field requires',
        ]],
    ]);
});

describe('drugs', function (): void {
    /**
     * The two status fields a drug row may carry, and what is imported from them.
     *
     * @param  string  $cloned  The cloned status field's value, or '' when absent
     * @param  string  $selected  The select's value, or '' when absent
     * @param  string|false  $expected  The status imported, or 'absent'
     * @param  list<string>  $notes  The notes expected
     */
    it('reads the prescription status from the cloned field, or the select without it', function (string $cloned, string $selected, string|false $expected, array $notes): void {
        $status = array_filter([
            'schema_drug_0_schema_drug_prescriptionstatus_schema_drugprescriptionstatus' => $cloned,
            'schema_drug_0_schema_drug_prescriptionstatus' => $selected,
        ], static fn (string $value): bool => $value !== '');

        $result = medicalRepeaters()->drugs([
            'schema_drug' => '1',
            'schema_drug_0_schema_drug_rxcui' => '83367',
            'schema_drug_0_schema_drug_proprietaryname' => '1',
            'schema_drug_0_schema_drug_proprietaryname_0_schema_drug_proprietaryname_text' => 'Lipitor',
            'schema_drug_0_schema_drug_nonproprietaryname' => '1',
            'schema_drug_0_schema_drug_nonproprietaryname_0_schema_drug_nonproprietaryname_text' => 'atorvastatin',
            ...$status,
        ], 'schema_drug');

        expect($result['rows'][0]['drug_prescription_status'] ?? 'absent')->toBe($expected)
            ->and($result['notes'])->toBe($notes)
            ->and($result['unreadable'])->toBe([]);
    })->with([
        'the cloned field' => ['OTC', '', 'OTC', []],
        'the select alone' => ['', 'PrescriptionOnly', 'PrescriptionOnly', []],
        'none, as Neither' => ['none', '', false, []],
        'both agreeing' => ['OTC', 'OTC', 'OTC', []],
        'both disagreeing' => ['OTC', 'PrescriptionOnly', 'OTC', ["schema_drug_0_schema_drug_prescriptionstatus: the select says 'PrescriptionOnly' and the cloned field 'OTC'; the cloned field's is imported"]],
        'neither' => ['', '', 'absent', []],
    ]);

    it('keeps a status of Neither alone as a row', function (): void {
        $result = medicalRepeaters()->drugs([
            'schema_drug' => '1',
            'schema_drug_0_schema_drug_prescriptionstatus' => 'none',
        ], 'schema_drug');

        expect($result['rows'])->toBe([['id' => 'row1', 'type' => 'new_set', 'enabled' => true, 'drug_prescription_status' => false]]);
    });

    it('reports a status or RxCUI the field would refuse, and notes what the row lacks', function (): void {
        $result = medicalRepeaters()->drugs([
            'schema_drug' => '2',
            'schema_drug_0_schema_drug_prescriptionstatus' => 'Restricted',
            'schema_drug_0_schema_drug_rxcui' => 'RX-1',
            'schema_drug_1_schema_drug_rxcui' => ' ',
        ], 'schema_drug');

        expect($result)->toBe([
            'rows' => [],
            'unreadable' => [
                "schema_drug_0_schema_drug_prescriptionstatus: 'Restricted' is not one of OTC, PrescriptionOnly, none",
                "schema_drug_0_schema_drug_rxcui: 'RX-1' is not digits",
            ],
            'notes' => [],
        ]);
    });

    it('writes a drug with only its names, noting the missing RxCUI', function (): void {
        $result = medicalRepeaters()->drugs([
            'schema_drug' => '1',
            'schema_drug_0_schema_drug_nonproprietaryname' => '1',
            'schema_drug_0_schema_drug_nonproprietaryname_0_schema_drug_nonproprietaryname_text' => 'gadobutrol',
        ], 'schema_drug');

        expect($result)->toBe([
            'rows' => [['id' => 'row2', 'type' => 'new_set', 'enabled' => true, 'nonproprietaryname' => [['id' => 'row1', 'type' => 'new_set', 'enabled' => true, 'text' => 'gadobutrol']]]],
            'unreadable' => [],
            'notes' => [
                'schema_drug_0: imported without proprietaryname, which the field requires',
                'schema_drug_0: imported without rxcui, which the field requires',
            ],
        ]);
    });
});

describe('a row count that is not digits', function (): void {
    it('is reported for a code, device or drug repeater, and a blank one is not', function (string $method, string $count, array $unreadable): void {
        $meta = ['repeater' => $count, 'repeater_0_x' => 'Unread'];
        $result = match ($method) {
            'codes' => medicalRepeaters()->codes($meta, 'repeater'),
            'devices' => medicalRepeaters()->devices($meta, 'repeater'),
            default => medicalRepeaters()->drugs($meta, 'repeater'),
        };

        expect($result['rows'])->toBe([])
            ->and($result['unreadable'])->toBe($unreadable);
    })->with([
        'codes' => ['codes', 'x', ["repeater: row count 'x' is not digits"]],
        'devices' => ['devices', '1x', ["repeater: row count '1x' is not digits"]],
        'drugs' => ['drugs', '-1', ["repeater: row count '-1' is not digits"]],
        'a blank count' => ['codes', '  ', []],
    ]);

    it('is reported for the repeaters inside a device row', function (): void {
        $prefix = 'schema_medicaldevice_0_schema_medicaldevice';
        $result = medicalRepeaters()->devices([
            'schema_medicaldevice' => '1',
            "{$prefix}_name" => 'MRI scanner',
            "{$prefix}_alternatename_schema_alternatename" => 'two',
            "{$prefix}_alternatename_schema_alternatename_0_schema_alternatename_text" => 'Unread',
            "{$prefix}_code_schema_medicalcode" => 'three',
        ], 'schema_medicaldevice');

        expect($result['unreadable'])->toBe([
            "{$prefix}_alternatename_schema_alternatename: row count 'two' is not digits",
            "{$prefix}_code_schema_medicalcode: row count 'three' is not digits",
        ])
            ->and(array_column($result['rows'], 'name'))->toBe(['MRI scanner']);
    });

    it('is reported for the name lists inside a drug row', function (): void {
        $prefix = 'schema_drug_0_schema_drug';
        $result = medicalRepeaters()->drugs([
            'schema_drug' => '1',
            "{$prefix}_rxcui" => '123',
            "{$prefix}_proprietaryname" => 'one',
            "{$prefix}_nonproprietaryname" => 'two',
        ], 'schema_drug');

        expect($result['unreadable'])->toBe([
            "{$prefix}_proprietaryname: row count 'one' is not digits",
            "{$prefix}_nonproprietaryname: row count 'two' is not digits",
        ])
            ->and(array_column($result['rows'], 'rxcui'))->toBe(['123']);
    });
});
