// Unit tests for check-option-fixture-values.mjs and migration-api-option-values.mjs.
// Run: node --test scripts/check-option-fixture-values.test.mjs
//
// The check runs as a child process against a temporary fixture directory, with hashes computed
// here, so each outcome is produced by the script exactly as CI runs it.
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

import { hashLeaf, hashableLeaves, leaves } from './migration-api-option-values.mjs';

const ROOT = fileURLToPath(new URL('..', import.meta.url));
const SCRIPT = join(ROOT, 'scripts', 'check-option-fixture-values.mjs');
const LEAKED = 'leaked-value@example.invalid';

/** A fixture directory holding one options payload, with an empty or given `acf` view; returns its path. */
function fixtures(options, acf = []) {
    const dir = mkdtempSync(join(tmpdir(), 'option-values-'));
    writeFileSync(join(dir, 'site.json'), JSON.stringify({ options, acf, plugins: [] }));

    return dir;
}

function check(dir, hashes) {
    const env = { ...process.env };
    delete env.MIGRATION_API_OPTION_VALUE_HASHES;
    if (hashes !== undefined) env.MIGRATION_API_OPTION_VALUE_HASHES = hashes.join('\n');

    return spawnSync(process.execPath, [SCRIPT, '--fixtures', dir], { cwd: ROOT, encoding: 'utf8', env });
}

describe('leaves', () => {
    it('reaches strings and numbers at any depth, and inside a JSON-encoded string', () => {
        const value = { a: 'outer value', b: [12345678], c: JSON.stringify({ d: 'inner value' }) };
        assert.deepEqual(leaves(value).sort(), ['12345678', JSON.stringify({ d: 'inner value' }), 'inner value', 'outer value'].sort());
    });

    it('hashes only leaves of at least eight characters', () => {
        assert.deepEqual(hashableLeaves({ flag: 'true', count: 6, label: 'long enough' }), ['long enough']);
    });
});

describe('check-option-fixture-values', () => {
    it('reports NOT RUN, never a pass, when the hashes are absent', () => {
        const dir = fixtures({ stylesheet: LEAKED });
        try {
            const result = check(dir, undefined);
            assert.equal(result.status, 3);
            assert.match(result.stdout, /NOT RUN/);
            assert.doesNotMatch(result.stdout, /PASS/);
        } finally {
            rmSync(dir, { recursive: true, force: true });
        }
    });

    it('fails on a value the capture holds, naming where without printing it', () => {
        const dir = fixtures({ 'uamswp-minerva-kb-options': JSON.stringify({ search_title: LEAKED }) });
        try {
            const result = check(dir, [hashLeaf(LEAKED)]);
            assert.equal(result.status, 1, result.stderr);
            assert.match(result.stdout, /site\.json: options\.uamswp-minerva-kb-options, leaf 1/);
            assert.doesNotMatch(result.stdout + result.stderr, /leaked-value/);
        } finally {
            rmSync(dir, { recursive: true, force: true });
        }
    });

    it('passes when no value matches, and says how many it checked', () => {
        const dir = fixtures({ stylesheet: 'invented-theme-slug' });
        try {
            const result = check(dir, [hashLeaf(LEAKED)]);
            assert.equal(result.status, 0, result.stderr);
            assert.match(result.stdout, /1 leaves checked/);
            assert.match(result.stdout, /PASS/);
        } finally {
            rmSync(dir, { recursive: true, force: true });
        }
    });

    it('skips a value the policy lists as vocabulary even when the capture holds it', () => {
        const dir = fixtures({ stylesheet: 'uams-2020', 'theme_mods_uams-2020': { label: 'invented label' } });
        try {
            const result = check(dir, [hashLeaf('uams-2020')]);
            assert.equal(result.status, 0, result.stderr);
            assert.match(result.stdout, /1 skipped as vocabulary/);
        } finally {
            rmSync(dir, { recursive: true, force: true });
        }
    });

    it('fails on a value the capture holds in the acf view, naming the acf path without printing it', () => {
        const acf = {
            'uamswp-fad-remove-ontology': {
                keys: { field_remove_ontology_criteria: { label: 'invented label' } },
                names: { remove_ontology_criteria: [JSON.stringify({ note: LEAKED })] },
                name_collisions: [],
            },
        };
        const dir = fixtures({ stylesheet: 'invented-theme-slug' }, acf);
        try {
            const result = check(dir, [hashLeaf(LEAKED)]);
            assert.equal(result.status, 1, result.stderr);
            assert.match(result.stdout, /site\.json: acf\.uamswp-fad-remove-ontology\.names\.remove_ontology_criteria, leaf 1/);
            assert.doesNotMatch(result.stdout, /acf\.uamswp-fad-remove-ontology\.keys/);
            assert.doesNotMatch(result.stdout + result.stderr, /leaked-value/);
        } finally {
            rmSync(dir, { recursive: true, force: true });
        }
    });

    it('passes a clean acf view, counting its leaves among those checked', () => {
        const acf = {
            'uamswp-fad-remove-ontology': {
                keys: { field_remove_ontology_criteria: 'invented criteria' },
                names: { remove_ontology_criteria: 'invented criteria' },
                name_collisions: [],
            },
        };
        const dir = fixtures({ stylesheet: 'invented-theme-slug' }, acf);
        try {
            const result = check(dir, [hashLeaf(LEAKED)]);
            assert.equal(result.status, 0, result.stderr);
            assert.match(result.stdout, /3 leaves checked/);
            assert.match(result.stdout, /PASS/);
        } finally {
            rmSync(dir, { recursive: true, force: true });
        }
    });

    it('refuses hashes that are not the secret this script expects', () => {
        const dir = fixtures({ stylesheet: 'invented-theme-slug' });
        try {
            assert.equal(check(dir, ['not-a-hash']).status, 2);
        } finally {
            rmSync(dir, { recursive: true, force: true });
        }
    });
});
