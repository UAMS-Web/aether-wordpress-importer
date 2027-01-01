<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderFieldMapper;

/**
 * A provider's postmeta as uamshealth.com stores it, with the given values replaced.
 *
 * @param  array<string, string>  $overrides  The values to replace
 * @return array<string, string> The postmeta
 */
function providerMeta(array $overrides = []): array
{
    return [
        'physician_first_name' => 'Leonard',
        'physician_middle_name' => 'H.',
        'physician_last_name' => 'McCoy',
        'physician_pedigree' => 'Jr.',
        'physician_gender' => 'male',
        'physician_eligible_appointments' => '1',
        'physician_primary_care' => '0',
        'physician_accepting_patients' => '1',
        'physician_referral_required' => '0',
        'physician_second_opinion' => '1',
        'physician_hidden' => '0',
        'physician_resident' => '0',
        'physician_npi' => '1234567890',
        'physician_pid' => '98765',
        'physician_workday_universal_id' => '111',
        'physician_workday_employee_id' => '222',
        'physician_workday_contingent_worker_id' => '',
        'physician_podcast_name' => 'Dr. Bones',
        'physician_short_clinical_bio' => 'Short bio.',
        'physician_youtube_link' => 'https://www.youtube.com/watch?v=abc',
        'physician_clinical_bio' => '<p>Bio.</p>',
        'physician_clinical_focus' => '<p>Focus.</p>',
        ...$overrides,
    ];
}

it('maps a provider who takes appointments, turning on every switch that gates them', function (): void {
    $mapped = (new ProviderFieldMapper)->map(providerMeta());

    expect($mapped['data'])->toBe([
        'person_name' => [
            'first_name' => ['text' => 'Leonard', 'phonetic_text' => ''],
            'no_middle_name' => false,
            'middle_name' => ['text' => 'H', 'phonetic_text' => ''],
            'no_nickname' => true,
            'nickname' => ['text' => '', 'phonetic_text' => ''],
            'last_name' => ['text' => 'McCoy', 'phonetic_text' => ''],
            'no_generational_suffix' => false,
            'generational_suffix' => 'Jr.',
        ],
        'gender' => 'Male',
        'appointments_query' => true,
        'clinical_role_query' => true,
        'direct_patient_care_query' => true,
        'appointments_individual_query' => true,
        'primary_care_query' => false,
        'accepting_patients_query' => true,
        'referral_required' => false,
        'second_opinions_query' => true,
        'hidden_from_provider_list_query' => false,
        'clinical_profile_disable_query' => false,
        'resident_query' => false,
        'treatment_team_query' => false,
        'npi_query' => true,
        'npi' => '1234567890',
        'epic_ser_id_query' => true,
        'epic_ser_id' => '98765',
        'uams_worker_query' => true,
        'uams_workday_id' => ['workday_universal_id' => '111', 'workday_employee_id' => '222'],
        'uams_worker_subtype' => 'employee',
        'podcast_guest_name_uams_health_talk' => 'Dr. Bones',
        'bio_clinical_short' => 'Short bio.',
        'clinical_video_url' => 'https://www.youtube.com/watch?v=abc',
    ])
        ->and($mapped['richText'])->toBe(['bio_clinical' => '<p>Bio.</p>', 'clinical_focus' => '<p>Focus.</p>'])
        ->and($mapped['unreadable'])->toBe([])
        ->and($mapped['notes'])->toBe([]);
});

it('reads the request not to have a clinical profile, off when nothing is stored', function (?string $stored, bool $expected): void {
    $data = (new ProviderFieldMapper)->map(providerMeta($stored === null ? [] : ['physician_profile_disable' => $stored]))['data'];

    expect($data['clinical_profile_disable_query'])->toBe($expected);
})->with([
    'on' => ['1', true],
    'off' => ['0', false],
    'empty' => ['', false],
    'absent' => [null, false],
]);

it('reports a profile request it cannot read, and writes nothing for it', function (): void {
    $mapped = (new ProviderFieldMapper)->map(providerMeta(['physician_profile_disable' => 'yes']));

    expect($mapped['unreadable'])->toBe(["physician_profile_disable: 'yes' is not 0 or 1"])
        ->and($mapped['data'])->not->toHaveKey('clinical_profile_disable_query');
});

it('marks an absent middle name and suffix, and reads a stored 0 as no identifier', function (): void {
    $data = (new ProviderFieldMapper)->map(providerMeta([
        'physician_middle_name' => '',
        'physician_pedigree' => '',
        'physician_npi' => '0',
        'physician_pid' => '',
        'physician_eligible_appointments' => '0',
    ]))['data'];

    expect($data['person_name'])->toMatchArray(['no_middle_name' => true, 'no_generational_suffix' => true])
        ->and($data['person_name'])->toHaveKey('generational_suffix')
        ->and(is_array($data['person_name']) ? $data['person_name']['generational_suffix'] : 'not a name')->toBeNull()
        ->and($data)->toMatchArray(['npi_query' => false, 'epic_ser_id_query' => false, 'appointments_query' => false])
        ->and($data)->not->toHaveKeys(['npi', 'epic_ser_id', 'clinical_role_query', 'direct_patient_care_query', 'appointments_individual_query']);
});

it('reports each value its field would refuse, and writes none of them', function (): void {
    $mapped = (new ProviderFieldMapper)->map(providerMeta([
        'physician_pedigree' => 'IX',
        'physician_gender' => 'unknown',
        'physician_second_opinion' => 'yes',
        'physician_npi' => '12345',
        'physician_pid' => 'A1',
        'physician_workday_employee_id' => '',
        'physician_youtube_link' => 'not a url',
    ]));

    expect($mapped['unreadable'])->toBe([
        "physician_pedigree: 'IX' is not a generational suffix the name field offers",
        "physician_gender: 'unknown' is not female, male or other",
        "physician_second_opinion: 'yes' is not 0 or 1",
        "physician_npi: '12345' is not a 10-digit NPI",
        "physician_pid: 'A1' is not an Epic SER id of digits",
        "physician_youtube_link: 'not a url' is not a URL",
    ])
        ->and($mapped['data'])->not->toHaveKeys(['gender', 'second_opinions_query', 'npi', 'epic_ser_id', 'clinical_video_url', 'uams_worker_subtype'])
        ->and($mapped['data'])->toHaveKey('person_name.generational_suffix', null)
        ->and($mapped['data']['uams_workday_id'])->toBe(['workday_universal_id' => '111']);
});

it('makes a resident a UAMS worker, and a contingent worker of one with only that id', function (): void {
    $data = (new ProviderFieldMapper)->map(providerMeta([
        'physician_resident' => '1',
        'physician_workday_universal_id' => '',
        'physician_workday_employee_id' => '',
        'physician_workday_contingent_worker_id' => '333',
    ]))['data'];

    expect($data)->toMatchArray([
        'resident_query' => true,
        'uams_worker_query' => true,
        'uams_workday_id' => ['workday_contingent_worker_id' => '333'],
        'uams_worker_subtype' => 'contingent_worker',
    ]);
});

it('leaves the worker fields alone for a provider with no Workday ids', function (): void {
    $data = (new ProviderFieldMapper)->map(providerMeta([
        'physician_workday_universal_id' => '0',
        'physician_workday_employee_id' => '',
    ]))['data'];

    expect($data)->not->toHaveKeys(['uams_worker_query', 'uams_workday_id', 'uams_worker_subtype']);
});

it('maps the academic and research bios, the research interests and the TRI profile link', function (): void {
    $mapped = (new ProviderFieldMapper)->map(providerMeta([
        'physician_academic_bio' => '<p>Academic.</p>',
        'physician_research_bio' => '<p>Research.</p>',
        'physician_academic_short_bio' => 'Short academic.',
        'physician_research_interests' => 'Cardiology; imaging',
        'physician_research_profiles_link' => 'https://uams-triprofiles.uams.edu/profiles/display/12345',
    ]));

    expect($mapped['data'])->toMatchArray([
        'bio_academic_short' => 'Short academic.',
        'research_interests_free_text' => 'Cardiology; imaging',
        'research_profile_url' => 'https://uams-triprofiles.uams.edu/profiles/display/12345',
    ])->and($mapped['richText'])->toBe([
        'bio_clinical' => '<p>Bio.</p>',
        'clinical_focus' => '<p>Focus.</p>',
        'bio_academic' => '<p>Academic.</p>',
        'bio_research' => '<p>Research.</p>',
    ])->and($mapped['unreadable'])->toBe([]);
});

it('reports a research profile link the host TRI rule refuses', function (string $link): void {
    $mapped = (new ProviderFieldMapper)->map(providerMeta(['physician_research_profiles_link' => $link]));

    expect($mapped['unreadable'])->toBe(["physician_research_profiles_link: '{$link}' is not a TRI research profile URL"])
        ->and($mapped['data'])->not->toHaveKey('research_profile_url');
})->with([
    'http' => 'http://uams-triprofiles.uams.edu/profiles/display/12345',
    'another host' => 'https://example.com/profiles/display/12345',
    'no id' => 'https://uams-triprofiles.uams.edu/profiles/display/',
    'a trailing path' => 'https://uams-triprofiles.uams.edu/profiles/display/12345/network',
]);

it('notes a clinical focus over the limit, counting text rather than markup', function (): void {
    $under = '<p><em>'.str_repeat('a', ProviderFieldMapper::CLINICAL_FOCUS_LIMIT).'</em></p>';
    $over = '<p>'.str_repeat('a', ProviderFieldMapper::CLINICAL_FOCUS_LIMIT).'&amp;</p>';

    expect((new ProviderFieldMapper)->map(providerMeta(['physician_clinical_focus' => $under]))['notes'])->toBe([])
        ->and((new ProviderFieldMapper)->map(providerMeta(['physician_clinical_focus' => $over]))['notes'])
        ->toBe(['clinical focus is 345 characters, over the 344-character limit']);
});

it('writes no name for a provider with no name parts', function (): void {
    $data = (new ProviderFieldMapper)->map(['physician_gender' => 'female'])['data'];

    expect($data)->toBe(['gender' => 'Female', 'clinical_profile_disable_query' => false, 'treatment_team_query' => false, 'npi_query' => false, 'epic_ser_id_query' => false]);
});

it('stores a name part that holds only initials without periods', function (string $part, string $stored): void {
    foreach (['first', 'middle', 'last'] as $which) {
        $mapped = (new ProviderFieldMapper)->map(providerMeta(["physician_{$which}_name" => $part]));

        expect(data_get($mapped['data'], "person_name.{$which}_name.text"))->toBe($stored)
            ->and($mapped['unreadable'])->toBe([]);
    }

    // The pattern of the host's `App\Rules\Name`, which the host-app test runs itself
    expect($stored)->toMatch('/^((?:[a-zA-Z\x{00C0}-\x{017F}]\.\s?){0,2}[a-zA-Z\x{00C0}-\x{017F}]+(?:[\s\-\'][a-zA-Z\x{00C0}-\x{017F}]+)*)$/uD');
})->with([
    'one initial' => ['L.', 'L'],
    'lower case' => ['l.', 'l'],
    'an accented initial' => ['É.', 'É'],
    'without a period' => ['L', 'L'],
    'two with a space' => ['A. B.', 'A B'],
    'two without a space' => ['J.R.', 'J R'],
    'the last one without a period' => ['J.R', 'J R'],
    'only the last one with a period' => ['A B.', 'A B'],
    'three, more than the rule takes with periods' => ['A. B.  C.', 'A B C'],
]);

it('leaves a name part that holds more than initials as it is', function (string $part): void {
    $mapped = (new ProviderFieldMapper)->map(providerMeta(['physician_middle_name' => $part]));

    expect(data_get($mapped['data'], 'person_name.middle_name.text'))->toBe($part);
})->with([
    'opens with initials' => 'J.R. Smith',
    'opens with one initial' => 'J. Smith',
    'ends with an initial' => 'Smith J.',
    'a name' => 'Ann',
    'an abbreviation' => 'St.',
    'a letter the rule refuses' => 'Ж.',
]);

it('moves a quoted nickname out of the middle name', function (string $held, string $middle, ?string $nickname): void {
    $mapped = (new ProviderFieldMapper)->map(providerMeta(['physician_middle_name' => $held]));

    expect(data_get($mapped['data'], 'person_name.middle_name.text'))->toBe($middle)
        ->and(data_get($mapped['data'], 'person_name.no_middle_name'))->toBe($middle === '')
        ->and($mapped['nickname'])->toBe($nickname)
        ->and($mapped['notes'])->toBe([]);

    // The pattern of the host's `App\Rules\Name`, which the host-app test runs itself
    expect($middle === '' ? 'none' : $middle)->toMatch('/^((?:[a-zA-Z\x{00C0}-\x{017F}]\.\s?){0,2}[a-zA-Z\x{00C0}-\x{017F}]+(?:[\s\-\'][a-zA-Z\x{00C0}-\x{017F}]+)*)$/uD');
})->with([
    'an initial and a nickname' => ['B. "Sam"', 'B', 'Sam'],
    'two spaces between them' => ['B.  "Sam"', 'B', 'Sam'],
    'curly marks' => ['B. “Sam”', 'B', 'Sam'],
    'spaces inside the marks' => ['B. " Sam "', 'B', 'Sam'],
    'a name and a nickname' => ['Beth "Sam"', 'Beth', 'Sam'],
    'only a nickname' => ['"Sam"', '', 'Sam'],
    'a nickname of two words' => ['B. "Mary-Jo Ann"', 'B', 'Mary-Jo Ann'],
    'an apostrophe and an accent' => ['B. "D\'Élan"', 'B', "D'Élan"],
    'a nickname of initials' => ['B. "C.J."', 'B', 'C.J.'],
    'a nickname of initials with a space' => ['B. "C. J."', 'B', 'C. J.'],
    'a nickname of one letter' => ['B. "C"', 'B', 'C'],
    'no nickname' => ['Beth', 'Beth', null],
    'no middle name' => ['', '', null],
]);

it('leaves a middle name whose quotation marks hold no readable nickname as it is, and names it', function (string $held): void {
    $mapped = (new ProviderFieldMapper)->map(providerMeta(['physician_middle_name' => $held]));

    expect(data_get($mapped['data'], 'person_name.middle_name.text'))->toBe($held)
        ->and($mapped['nickname'])->toBeNull()
        ->and($mapped['notes'])->toBe(["physician_middle_name: '{$held}' holds a quotation mark and no nickname that can be read, and is imported as it is"]);
})->with([
    'one unpaired mark' => 'B. "Sam',
    'one unpaired curly mark' => 'B. Sam”',
    'nothing in the marks' => 'B. ""',
    'a name after the nickname' => 'B. "Sam" Beth',
    'two nicknames' => '"Sam" "Al"',
    'a character the name rule refuses' => 'B. "Sam1"',
    'one initial with a period' => 'B. "C."',
    'three initials with periods' => 'B. "C.J.K."',
]);

it('keeps every generational suffix the name field offers', function (string $suffix): void {
    $mapped = (new ProviderFieldMapper)->map(providerMeta(['physician_pedigree' => $suffix]));

    expect(data_get($mapped['data'], 'person_name.generational_suffix'))->toBe($suffix)
        ->and($mapped['unreadable'])->toBe([]);
})->with(['Jr.', 'Sr.', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'X']);

it('reads each gender in any casing, and an unset gender as absent', function (string $stored, ?string $gender): void {
    $mapped = (new ProviderFieldMapper)->map(providerMeta(['physician_gender' => $stored]));

    expect($mapped['data']['gender'] ?? null)->toBe($gender)
        ->and($mapped['unreadable'])->toBe([]);
})->with([
    'female' => ['female', 'Female'],
    'male in capitals' => ['MALE', 'Male'],
    'other, padded' => [' Other ', 'Other'],
    'unset' => ['', null],
]);

it('marks a resident as a UAMS worker', function (): void {
    $mapped = (new ProviderFieldMapper)->map(providerMeta([
        'physician_resident' => '1',
        'physician_workday_universal_id' => '',
        'physician_workday_employee_id' => '',
    ]));

    expect($mapped['data']['resident_query'])->toBeTrue()
        ->and($mapped['data']['uams_worker_query'] ?? null)->toBeTrue();
});

it('reads a resident from the stored trainee type radio before the old toggle (#874)', function (string $resident, string $stored, bool $isResident): void {
    $mapped = (new ProviderFieldMapper)->map(providerMeta([
        'physician_resident' => $resident,
        'physician_trainee_type' => $stored,
        'physician_workday_universal_id' => '',
        'physician_workday_employee_id' => '',
    ]));

    expect($mapped['data']['resident_query'])->toBe($isResident)
        ->and($mapped['data']['uams_worker_query'] ?? null)->toBe($isResident ? true : null)
        ->and($mapped['unreadable'])->toBe([]);
})->with([
    'a stored resident with no toggle' => ['', 'resident', true],
    'a stored resident with the toggle off' => ['0', 'resident', true],
    'a stored fellow with the toggle on' => ['1', 'fellow', false],
    'a stored none with an unreadable toggle' => ['x', 'none', false],
    'the toggle on with no radio' => ['1', '', true],
]);

it('reads unset switches, video and suffix as absent rather than unreadable', function (): void {
    $mapped = (new ProviderFieldMapper)->map(providerMeta([
        'physician_pedigree' => '',
        'physician_youtube_link' => '',
        'physician_primary_care' => '',
    ]));

    expect($mapped['unreadable'])->toBe([])
        ->and($mapped['data'])->not->toHaveKeys(['clinical_video_url', 'primary_care_query'])
        ->and(data_get($mapped['data'], 'person_name.no_generational_suffix'))->toBeTrue()
        ->and($mapped['data'])->toHaveKey('person_name.generational_suffix', null);
});

it('builds a name from any one name part', function (string $key): void {
    $mapped = (new ProviderFieldMapper)->map([$key => 'Jr.']);

    expect($mapped['data'])->toHaveKey('person_name');
})->with(['physician_first_name', 'physician_middle_name', 'physician_last_name', 'physician_pedigree']);

it('writes each Workday id verbatim, as a string, whatever its shape (#78)', function (): void {
    $mapped = (new ProviderFieldMapper)->map(providerMeta([
        'physician_workday_universal_id' => ' 0a1B2c3D4e5F60718293a4b5c6d7e8f9 ',
        'physician_workday_employee_id' => '000123',
        'physician_workday_contingent_worker_id' => 'E-2',
        'physician_workday_student_id' => '0042',
    ]));

    expect($mapped['data']['uams_workday_id'])->toBe([
        'workday_universal_id' => '0a1B2c3D4e5F60718293a4b5c6d7e8f9',
        'workday_employee_id' => '000123',
        'workday_contingent_worker_id' => 'E-2',
        'workday_student_id' => '0042',
    ])
        ->and($mapped['unreadable'])->toBe([]);
});

it('makes a provider with only a student id a UAMS worker with no subtype', function (): void {
    $data = (new ProviderFieldMapper)->map(providerMeta([
        'physician_workday_universal_id' => '',
        'physician_workday_employee_id' => '',
        'physician_workday_student_id' => '777',
    ]))['data'];

    expect($data)->toMatchArray(['uams_worker_query' => true, 'uams_workday_id' => ['workday_student_id' => '777']])
        ->and($data)->not->toHaveKey('uams_worker_subtype');
});

it('counts the clinical focus as decoded, trimmed text', function (string $focus, bool $over): void {
    $mapped = (new ProviderFieldMapper)->map(providerMeta(['physician_clinical_focus' => $focus]));

    expect($mapped['notes'] !== [])->toBe($over);
})->with([
    'an apostrophe entity counts once' => ['<p>'.str_repeat('&apos;', 344).'</p>', false],
    'one over the limit' => [str_repeat('a', 345), true],
    'surrounding spaces do not count' => ['<p> '.str_repeat('a', 344).' </p>', false],
]);

it('counts a clinical focus that is not valid UTF-8 as empty', function (): void {
    expect((new ProviderFieldMapper)->map(providerMeta(['physician_clinical_focus' => "\xff"]))['notes'])->toBe([]);
});

it('maps a treatment team member to the team member switches (#872)', function (string $appointments, string $toggle, string $traineeType): void {
    $data = (new ProviderFieldMapper)->map(providerMeta([
        'physician_treatment_team' => '1',
        'physician_eligible_appointments' => $appointments,
        'physician_resident' => $toggle,
        'physician_trainee_type' => $traineeType,
    ]))['data'];

    expect($data)->toMatchArray([
        'treatment_team_query' => true,
        'clinical_role_query' => true,
        'direct_patient_care_query' => true,
        'appointments_query' => true,
        'appointments_individual_query' => false,
    ]);
})->with([
    'no individual appointments' => '0',
    'an empty appointments value' => '',
])->with([
    'the toggle off' => ['0', ''],
    'no resident value' => ['', ''],
    'a stored none beside the toggle on' => ['1', 'none'],
    'a stored fellow' => ['0', 'fellow'],
]);

it('maps a provider who is not on a treatment team as before, with the switch off (#872)', function (string $team, string $appointments): void {
    $meta = providerMeta(['physician_eligible_appointments' => $appointments]);
    $without = (new ProviderFieldMapper)->map($meta)['data'];
    unset($without['treatment_team_query']);

    $meta['physician_treatment_team'] = $team;

    if ($team === 'absent') {
        unset($meta['physician_treatment_team']);
    }

    $mapped = (new ProviderFieldMapper)->map($meta);
    $data = $mapped['data'];

    expect($data['treatment_team_query'])->toBeFalse()
        ->and(array_diff_key($data, ['treatment_team_query' => true]))->toBe($without)
        ->and($mapped['unreadable'])->toBe([]);
})->with([
    'switch off' => '0',
    'switch empty' => '',
    'switch absent' => 'absent',
])->with([
    'taking appointments' => '1',
    'no individual appointments' => '0',
]);

it('ignores a stored treatment team switch on a provider who takes appointments or is a resident (#872)', function (string $appointments, string $toggle, string $traineeType): void {
    $base = providerMeta([
        'physician_eligible_appointments' => $appointments,
        'physician_resident' => $toggle,
        'physician_trainee_type' => $traineeType,
    ]);
    $without = (new ProviderFieldMapper)->map($base)['data'];
    $data = (new ProviderFieldMapper)->map([...$base, 'physician_treatment_team' => '1'])['data'];

    expect($data['treatment_team_query'])->toBeFalse()
        ->and($data)->toBe($without);
})->with([
    'taking individual appointments' => ['1', '0', ''],
    'a resident by the toggle' => ['0', '1', ''],
    'a resident by the trainee type' => ['0', '0', 'resident'],
]);

it('reports a treatment team switch it cannot read, and writes no team value (#872)', function (): void {
    $mapped = (new ProviderFieldMapper)->map(providerMeta([
        'physician_treatment_team' => 'yes',
        'physician_eligible_appointments' => '0',
    ]));

    expect($mapped['unreadable'])->toBe(["physician_treatment_team: 'yes' is not 0 or 1"])
        ->and($mapped['data'])->not->toHaveKeys(['treatment_team_query', 'clinical_role_query', 'direct_patient_care_query', 'appointments_individual_query'])
        ->and($mapped['data']['appointments_query'])->toBeFalse();
});

it('leaves the team value open beside an appointments value or resident toggle it cannot read (#872)', function (string $appointments, string $toggle, string $report): void {
    $mapped = (new ProviderFieldMapper)->map(providerMeta([
        'physician_treatment_team' => '1',
        'physician_eligible_appointments' => $appointments,
        'physician_resident' => $toggle,
    ]));

    expect($mapped['unreadable'])->toBe([$report])
        ->and($mapped['data'])->not->toHaveKeys(['treatment_team_query', 'clinical_role_query', 'direct_patient_care_query', 'appointments_individual_query']);
})->with([
    'appointments' => ['maybe', '0', "physician_eligible_appointments: 'maybe' is not 0 or 1"],
    'resident toggle' => ['0', 'maybe', "physician_resident: 'maybe' is not 0 or 1"],
]);

it('leaves the team value open beside a stored trainee type outside the keys, which the trainee type mapper reports (#872)', function (string $toggle): void {
    $mapped = (new ProviderFieldMapper)->map(providerMeta([
        'physician_treatment_team' => '1',
        'physician_eligible_appointments' => '0',
        'physician_resident' => $toggle,
        'physician_trainee_type' => 'attending',
    ]));

    expect($mapped['unreadable'])->toBe([])
        ->and($mapped['data'])->not->toHaveKeys(['treatment_team_query', 'clinical_role_query', 'direct_patient_care_query', 'appointments_individual_query']);
})->with(['the toggle off' => '0', 'no toggle' => '']);
