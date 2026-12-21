<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRepeaterMapper;

/**
 * A repeater mapper whose row ids count up from `r1`.
 *
 * @return ProviderRepeaterMapper The mapper
 */
function providerRepeaterMapper(): ProviderRepeaterMapper
{
    $next = 0;

    return new ProviderRepeaterMapper(static function () use (&$next): string {
        $next++;

        return "r{$next}";
    });
}

it('maps awards, alternate names, reference pages and the Google Business Profile values, in row order', function (): void {
    expect(providerRepeaterMapper()->map([
        'physician_awards' => '2',
        'physician_awards_0_title' => ' Arkansas PA of the Year ',
        'physician_awards_0_year' => '2026',
        'physician_awards_0_information' => '',
        'physician_awards_1_title' => 'Outstanding Graduate',
        'physician_awards_1_year' => 'October 2019',
        'physician_awards_1_information' => 'Department of Psychiatry',
        'schema_alternatename' => '2',
        'schema_alternatename_0_schema_alternatename_text' => 'Len McCoy',
        'schema_alternatename_1_schema_alternatename_text' => ' ',
        'schema_sameas' => '1',
        'schema_sameas_0_schema_sameas_url' => 'https://scholar.google.com/citations?user=x&amp;hl=en',
        'physician_schema_gmb_query' => '1',
        'physician_gmb_exclude' => '0',
        'schema_google_cid_multiple' => '2',
        'schema_google_cid_multiple_0_schema_google_cid_text' => '13606464671309364842',
        'schema_google_cid_multiple_1_schema_google_cid_text' => '12345678901234',
    ]))->toBe([
        'data' => [
            'awards' => [
                ['id' => 'r1', 'type' => 'award', 'enabled' => true, 'title' => 'Arkansas PA of the Year', 'award_date' => '2026'],
                ['id' => 'r2', 'type' => 'award', 'enabled' => true, 'title' => 'Outstanding Graduate', 'award_date' => '2019-10', 'notes' => 'Department of Psychiatry'],
            ],
            'alternate_name' => [
                ['id' => 'r3', 'type' => 'free_text', 'enabled' => true, 'text' => 'Len McCoy'],
            ],
            'same_as' => [
                ['id' => 'r4', 'type' => 'new_set', 'enabled' => true, 'url' => 'https://scholar.google.com/citations?user=x&hl=en'],
            ],
            'google_business_profile_clinical_query' => true,
            'google_business_profile_clinical_exclude_query' => false,
            'google_business_profile_clinical_cid' => [
                ['id' => 'r5', 'type' => 'new_set', 'enabled' => true, 'text' => '13606464671309364842'],
                ['id' => 'r6', 'type' => 'new_set', 'enabled' => true, 'text' => '12345678901234'],
            ],
        ],
        'unreadable' => [],
        'notes' => [],
    ]);
});

it('dates an award by the last year of a range, and leaves one with no readable year undated, noting each', function (): void {
    $mapped = providerRepeaterMapper()->map([
        'physician_awards' => '4',
        'physician_awards_0_title' => 'Trainee of the Year',
        'physician_awards_0_year' => '2024-2025',
        'physician_awards_1_title' => 'Teaching Award',
        'physician_awards_1_year' => '',
        'physician_awards_2_title' => 'Service Award',
        'physician_awards_2_year' => 'Multiple years',
        'physician_awards_3_title' => 'Smarch Award',
        'physician_awards_3_year' => 'Smarch 2020',
    ]);

    expect($mapped['data']['awards'] ?? null)->toBe([
        ['id' => 'r1', 'type' => 'award', 'enabled' => true, 'title' => 'Trainee of the Year', 'award_date' => '2025'],
        ['id' => 'r2', 'type' => 'award', 'enabled' => true, 'title' => 'Teaching Award'],
        ['id' => 'r3', 'type' => 'award', 'enabled' => true, 'title' => 'Service Award'],
        ['id' => 'r4', 'type' => 'award', 'enabled' => true, 'title' => 'Smarch Award'],
    ])
        ->and($mapped['notes'])->toBe([
            "physician_awards: 'Trainee of the Year' has the years '2024-2025', imported as 2025",
            "physician_awards: 'Teaching Award' has no year, and is imported undated",
            "physician_awards: 'Service Award' has the year 'Multiple years', which is not a date, and is imported undated",
            "physician_awards: 'Smarch Award' has the year 'Smarch 2020', which is not a date, and is imported undated",
        ])
        ->and($mapped['unreadable'])->toBe([]);
});

it('reports a value a field would refuse, and skips an empty row', function (): void {
    expect(providerRepeaterMapper()->map([
        'physician_awards' => '2',
        'physician_awards_0_title' => '',
        'physician_awards_0_year' => '2020',
        'physician_awards_1_title' => '',
        'physician_gmb_exclude' => 'yes',
        'schema_google_cid_multiple' => '2',
        'schema_google_cid_multiple_0_schema_google_cid_text' => '1234567890123',
        'schema_google_cid_multiple_1_schema_google_cid_text' => '123456789012345678901',
        'schema_sameas' => 'x',
    ]))->toBe([
        'data' => [],
        'unreadable' => [
            'physician_awards: row 0 has no title',
            "schema_sameas: row count 'x' is not digits",
            "physician_gmb_exclude: 'yes' is not 0 or 1",
            "schema_google_cid_multiple: '1234567890123' is not 14 to 20 digits",
            "schema_google_cid_multiple: '123456789012345678901' is not 14 to 20 digits",
        ],
        'notes' => [],
    ]);
});

it('dates an award by the first and last month names, and reads padded values', function (): void {
    $mapped = providerRepeaterMapper()->map([
        'physician_awards' => '2',
        'physician_awards_0_title' => ' First ',
        'physician_awards_0_year' => ' January 2020 ',
        'physician_awards_0_information' => ' Notes ',
        'physician_awards_1_title' => 'Second',
        'physician_awards_1_year' => 'December 2021',
        'physician_gmb_exclude' => ' 1 ',
    ]);

    expect($mapped['data']['awards'] ?? null)->toBe([
        ['id' => 'r1', 'type' => 'award', 'enabled' => true, 'title' => 'First', 'award_date' => '2020-01', 'notes' => 'Notes'],
        ['id' => 'r2', 'type' => 'award', 'enabled' => true, 'title' => 'Second', 'award_date' => '2021-12'],
    ])
        ->and($mapped['data']['google_business_profile_clinical_exclude_query'] ?? null)->toBeTrue()
        ->and($mapped['unreadable'])->toBe([]);
});

it('keeps reading awards after a row with no title', function (): void {
    $mapped = providerRepeaterMapper()->map([
        'physician_awards' => '2',
        'physician_awards_0_year' => '2020',
        'physician_awards_1_title' => 'Second',
        'physician_awards_1_year' => '2021',
    ]);

    expect(data_get($mapped['data'], 'awards.*.title'))->toBe(['Second'])
        ->and($mapped['unreadable'])->toBe(['physician_awards: row 0 has no title']);
});

it('skips a one-field repeater row that was never saved', function (): void {
    expect(providerRepeaterMapper()->map([
        'schema_alternatename' => '2',
        'schema_alternatename_1_schema_alternatename_text' => 'Bones',
    ])['data']['alternate_name'] ?? null)->toBe([['id' => 'r1', 'type' => 'free_text', 'enabled' => true, 'text' => 'Bones']]);
});

it('decodes an apostrophe entity in a reference page', function (): void {
    expect(providerRepeaterMapper()->map([
        'schema_sameas' => '1',
        'schema_sameas_0_schema_sameas_url' => 'https://example.org/o&apos;brien',
    ])['data'])->toHaveKey('same_as.0.url', "https://example.org/o'brien");
});

it('gives each award a random 8-character id by default', function (): void {
    $awards = (new ProviderRepeaterMapper)->map(['physician_awards' => '1', 'physician_awards_0_title' => 'First'])['data']['awards'] ?? [];

    expect(data_get($awards, '0.id'))->toMatch('/^[A-Za-z0-9]{8}$/');
});

it('reads no award rows for a count that is not digits, and reports it (#780)', function (): void {
    expect(providerRepeaterMapper()->map([
        'physician_awards' => 'two',
        'physician_awards_0_title' => 'First',
    ]))->toBe([
        'data' => [],
        'unreadable' => ["physician_awards: row count 'two' is not digits"],
        'notes' => [],
    ]);
});

it('reads no alternate names or Google Business Profile ids for a count that is not digits, and reports each (#780)', function (): void {
    expect(providerRepeaterMapper()->map([
        'schema_alternatename' => '1.0',
        'schema_alternatename_0_schema_alternatename_text' => 'Bones',
        'schema_google_cid_multiple' => '-1',
        'schema_google_cid_multiple_0_schema_google_cid_text' => '12345678901234',
    ]))->toBe([
        'data' => [],
        'unreadable' => [
            "schema_alternatename: row count '1.0' is not digits",
            "schema_google_cid_multiple: row count '-1' is not digits",
        ],
        'notes' => [],
    ]);
});

it('writes each endowed or named chair as an undated award after the awards, once, and notes it (#1088)', function (): void {
    $mapped = providerRepeaterMapper()->map([
        'physician_awards' => '1',
        'physician_awards_0_title' => 'Harry P. Ward Chancellor\'s Distinguished Chair of Medicine',
        'physician_awards_0_year' => '2020',
    ], [
        "harry p. ward chancellor's distinguished chair of medicine",
        'Jane Doe Endowed Chair',
        'JANE DOE ENDOWED CHAIR',
    ]);

    expect($mapped['data']['awards'] ?? null)->toBe([
        ['id' => 'r1', 'type' => 'award', 'enabled' => true, 'title' => "Harry P. Ward Chancellor's Distinguished Chair of Medicine", 'award_date' => '2020'],
        ['id' => 'r2', 'type' => 'award', 'enabled' => true, 'title' => 'Jane Doe Endowed Chair'],
    ])
        ->and($mapped['notes'])->toBe(["physician_academic_admin_title: 'Jane Doe Endowed Chair' is an endowed or named chair, and is imported as an undated award"])
        ->and($mapped['unreadable'])->toBe([]);
});

it('writes a chair as the only award when the provider lists none (#1088)', function (): void {
    expect(providerRepeaterMapper()->map([], ['Jane Doe Endowed Chair'])['data'])->toBe([
        'awards' => [['id' => 'r1', 'type' => 'award', 'enabled' => true, 'title' => 'Jane Doe Endowed Chair']],
    ]);
});
