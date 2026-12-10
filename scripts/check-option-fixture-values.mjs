#!/usr/bin/env node
/**
 * check-option-fixture-values.mjs: fail when a committed options fixture holds a value the
 * private capture holds for the same kind of option (#70).
 *
 * The capture's hashes arrive in the environment variable MIGRATION_API_OPTION_VALUE_HASHES, one
 * per line, from a GitHub Actions secret built by `build-option-capture-hashes.mjs`. Every leaf
 * of every `options` value in `tests/Fixtures/migration-api/options/*.json` is hashed the same
 * way and looked up, and so is every leaf of the `acf` view: each options page's `keys` and
 * `names` values (#694). A leaf the policy file lists as vocabulary (a theme slug, a plugin entry
 * file) is plugin or theme vocabulary the code depends on, and is skipped by name.
 *
 * `--fixtures <dir>` reads another directory, for the script's own tests.
 *
 * Exit status:
 *   0  every hashable leaf was checked and none matched
 *   1  a leaf matched; each is named by file and path, never printed
 *   2  usage or input error
 *   3  NOT RUN: the hashes are absent, which is not a pass (Dependabot and fork pull requests
 *      cannot read the secret)
 *
 * Which option NAMES may appear is the other half of the check, `MigrationApiOptionsFixtureTest`,
 * which needs no secret.
 */
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';

import { MIN_LEAF_LENGTH, hashLeaf, leaves, readPolicy } from './migration-api-option-values.mjs';

const DEFAULT_FIXTURE_DIR = 'tests/Fixtures/migration-api/options';
const HEX = /^[0-9a-f]{16}$/;
const ACF_VIEWS = ['keys', 'names'];

/**
 * Every value a fixture carries, each with the path a finding names: the `options` values, then
 * each `acf` options page's `keys` and `names` values. An empty `acf` view arrives as a list.
 */
function values(body) {
    const out = Object.entries(body.options ?? {}).map(([name, value]) => [`options.${name}`, value]);
    const acf = body.acf !== null && typeof body.acf === 'object' && !Array.isArray(body.acf) ? body.acf : {};
    for (const [page, views] of Object.entries(acf)) {
        for (const view of ACF_VIEWS) {
            const fields = views?.[view];
            if (fields === null || typeof fields !== 'object') continue;
            for (const [field, value] of Object.entries(fields)) out.push([`acf.${page}.${view}.${field}`, value]);
        }
    }

    return out;
}

function main(argv) {
    const at = argv.indexOf('--fixtures');
    const FIXTURE_DIR = at === -1 ? DEFAULT_FIXTURE_DIR : argv[at + 1];
    if (!FIXTURE_DIR) {
        process.stderr.write('Usage: node scripts/check-option-fixture-values.mjs [--fixtures <dir>]\n');
        return 2;
    }
    const raw = process.env.MIGRATION_API_OPTION_VALUE_HASHES ?? '';
    const lines = raw.split(/\r?\n/).map((line) => line.trim()).filter((line) => line !== '');
    if (lines.length === 0) {
        process.stdout.write('NOT RUN: MIGRATION_API_OPTION_VALUE_HASHES is absent, so no value was compared. This is not a pass.\n');
        return 3;
    }
    const malformed = lines.filter((line) => !HEX.test(line)).length;
    if (malformed > 0) {
        process.stderr.write(`${malformed} of ${lines.length} hash lines are not 16 hex digits; the secret is not this script's input.\n`);
        return 2;
    }
    const hashes = new Set(lines);
    const policy = readPolicy();

    const files = readdirSync(FIXTURE_DIR).filter((file) => file.endsWith('.json')).sort();
    // Print the denominator before the scan, so a crash cannot read as a clean result
    process.stdout.write(`${hashes.size} capture hashes, ${files.length} options fixtures\n`);
    if (files.length === 0) {
        process.stderr.write(`No fixtures under ${FIXTURE_DIR}.\n`);
        return 2;
    }

    let checked = 0;
    let vocabulary = 0;
    const matches = [];
    for (const file of files) {
        const body = JSON.parse(readFileSync(join(FIXTURE_DIR, file), 'utf8'));
        for (const [path, value] of values(body)) {
            leaves(value).forEach((leaf, index) => {
                if (leaf.length < MIN_LEAF_LENGTH) return;
                if (policy.vocabulary.has(leaf)) {
                    vocabulary++;
                    return;
                }
                checked++;
                if (hashes.has(hashLeaf(leaf))) matches.push(`${file}: ${path}, leaf ${index}`);
            });
        }
    }

    process.stdout.write(`${checked} leaves checked, ${vocabulary} skipped as vocabulary\n`);
    if (checked === 0) {
        process.stderr.write('No leaf was long enough to check; the fixtures or the policy are not what this check expects.\n');
        return 2;
    }
    if (matches.length > 0) {
        process.stdout.write(`FAIL: ${matches.length} committed value(s) match the capture. Replace each with an invented value:\n`);
        for (const match of matches) process.stdout.write(`  ${match}\n`);
        return 1;
    }
    process.stdout.write('PASS: no committed options value matches the capture\n');

    return 0;
}

process.exitCode = main(process.argv.slice(2));
