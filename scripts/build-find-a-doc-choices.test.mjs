// Unit tests for build-find-a-doc-choices.mjs. Run: node --test scripts/build-find-a-doc-choices.test.mjs
//
// Each test writes a small set of ACF field groups and a policy to a temporary directory and runs the
// script as a child process, as it is run against the plugin's acf-json directory.
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const SCRIPT = fileURLToPath(new URL('./build-find-a-doc-choices.mjs', import.meta.url));

const postType = (type) => [[{ param: 'post_type', operator: '==', value: type }]];

/** A cloned group with no location of its own, as the plugin's schema group is. */
const SCHEMA_GROUP = {
    key: 'group_schema',
    location: '',
    fields: [
        { key: 'field_code', name: 'code', type: 'repeater', sub_fields: [
            { key: 'field_code_system', name: 'code_system', type: 'select', choices: { ICD: 'ICD-10', SNOMED: 'SNOMED' } },
            { key: 'field_code_value', name: 'code_value', type: 'text' },
        ] },
        { key: 'field_specialty', name: 'specialty', type: 'checkbox', choices: { Cardiology: 'Cardiology' } },
    ],
};

const LOCATION_GROUP = {
    key: 'group_location',
    location: postType('location'),
    fields: [
        { key: 'field_kind', name: 'kind', type: 'radio', choices: { clinic: 'Clinic', hospital: 'Hospital' } },
        { key: 'field_floors', name: 'floors', type: 'select', multiple: 1, choices: { 1: 'First', 2: 'Second' } },
        { key: 'field_note', name: 'note', type: 'button_group', choices: {} },
        { key: 'field_hours', name: 'hours', type: 'group', sub_fields: [
            { key: 'field_hours_rows', name: 'rows', type: 'repeater', sub_fields: [
                { key: 'field_day', name: 'day', type: 'select', choices: { Monday: 'Monday' } },
                { key: 'field_times', name: 'times', type: 'repeater', sub_fields: [{ key: 'field_open', name: 'open', type: 'text' }] },
            ] },
        ] },
        // A clone that does not prefix names stores the cloned field under its own name
        { key: 'field_clone_code', name: 'location_code', type: 'clone', prefix_name: 0, clone: ['field_code'] },
        // One that does prefixes them with its own name
        { key: 'field_clone_schema', name: 'extra', type: 'clone', prefix_name: 1, clone: ['group_schema'] },
    ],
};

/** Write the field groups and a policy to a temporary directory; return the paths. */
function setup(groups, policyTypes) {
    const dir = mkdtempSync(join(tmpdir(), 'find-a-doc-choices-'));
    groups.forEach((group, index) => writeFileSync(join(dir, `group-${index}.json`), JSON.stringify(group)));
    writeFileSync(join(dir, 'broken.json'), '{ not json');
    const policy = join(dir, 'policy.out');
    writeFileSync(policy, JSON.stringify({ source: { revision: 'kept' }, types: policyTypes }));

    return { dir, policy };
}

function run(args) {
    return spawnSync(process.execPath, [SCRIPT, ...args], { encoding: 'utf8' });
}

describe('build-find-a-doc-choices', () => {
    it('writes each choice field under the meta key WordPress stores it at', () => {
        const { dir, policy } = setup([SCHEMA_GROUP, LOCATION_GROUP], {
            location: { repeaters: { hours_rows: ['day', 'times'], hours_rows_0_times: ['open'], code: ['code_system'] } },
        });
        try {
            const result = run([dir, '--policy', policy]);
            assert.equal(result.status, 0, result.stderr);
            const written = JSON.parse(readFileSync(policy, 'utf8'));
            assert.deepEqual(written.source, { revision: 'kept' }, 'the source is left as found');
            assert.deepEqual(written.types.location.repeaters.code, ['code_system'], 'the repeaters are left as found');
            assert.deepEqual(written.types.location.choices, {
                code_0_code_system: { choices: ['ICD', 'SNOMED'], multiple: false },
                extra_code_0_code_system: { choices: ['ICD', 'SNOMED'], multiple: false },
                extra_specialty: { choices: ['Cardiology'], multiple: true },
                floors: { choices: ['1', '2'], multiple: true },
                hours_rows_0_day: { choices: ['Monday'], multiple: false },
                kind: { choices: ['clinic', 'hospital'], multiple: false },
            });
            assert.match(result.stdout, /location: 1 field group\(s\), 6 choice field\(s\), 3 repeater\(s\) checked/);
        } finally {
            rmSync(dir, { recursive: true, force: true });
        }
    });

    it('fails, writing nothing, on a repeater or sub-field no group declares', () => {
        const { dir, policy } = setup([SCHEMA_GROUP, LOCATION_GROUP], {
            location: { repeaters: { hours_rows: ['day', 'dya'], missing_rows: ['x'] } },
        });
        const before = readFileSync(policy, 'utf8');
        try {
            const result = run([dir, '--policy', policy]);
            assert.equal(result.status, 1);
            assert.match(result.stderr, /location: hours_rows declares no sub-field dya/);
            assert.match(result.stderr, /location: repeater missing_rows is not declared by any field group/);
            assert.equal(readFileSync(policy, 'utf8'), before);
        } finally {
            rmSync(dir, { recursive: true, force: true });
        }
    });

    it('fails on a post type no group targets, and on a directory with no groups', () => {
        const { dir, policy } = setup([SCHEMA_GROUP, LOCATION_GROUP], { provider: { repeaters: {} } });
        const empty = mkdtempSync(join(tmpdir(), 'find-a-doc-choices-empty-'));
        try {
            const result = run([dir, '--policy', policy]);
            assert.equal(result.status, 1);
            assert.match(result.stderr, /provider: no field group targets this post type/);

            const none = run([empty, '--policy', policy]);
            assert.equal(none.status, 1);
            assert.match(none.stderr, /No field groups in/);

            assert.equal(run([]).status, 2);
        } finally {
            rmSync(dir, { recursive: true, force: true });
            rmSync(empty, { recursive: true, force: true });
        }
    });
});
