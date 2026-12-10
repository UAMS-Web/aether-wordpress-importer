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
            "physician_gmb_exclude: 'yes' is not 0 or 1",
            "schema_google_cid_multiple: '1234567890123' is not 14 to 20 digits",
            "schema_google_cid_multiple: '123456789012345678901' is not 14 to 20 digits",
        ],
        'notes' => [],
    ]);
});
