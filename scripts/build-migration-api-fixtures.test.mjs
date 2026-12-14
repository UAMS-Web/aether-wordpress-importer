// Unit tests for build-migration-api-fixtures.mjs. Run: node --test scripts/build-migration-api-fixtures.test.mjs
//
// Each test builds a small fake capture in a temporary directory and runs the script as a child
// process, so the script is exercised exactly as it is run against the real capture.
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const SCRIPT = fileURLToPath(new URL('./build-migration-api-fixtures.mjs', import.meta.url));

/** A post record whose every captured value carries the marker `CAPTURED`. */
function capturedPost(id, extraMeta = {}) {
    return {
        id,
        type: 'post',
        slug: `CAPTURED-slug-${id}`,
        title: `CAPTURED title ${id}`,
        author: { id: 7, login: 'CAPTURED-login', display_name: 'CAPTURED Name' },
        content: '<p>CAPTURED body</p>',
        terms: { category: [{ term_id: 3, slug: 'CAPTURED-cat', name: 'CAPTURED Cat', parent: 0, description: 'CAPTURED' }] },
        meta: { common_key: ['CAPTURED value'], ...extraMeta },
        acf: { keys: {}, names: {}, defaulted: { keys: [], names: [] }, name_collisions: [] },
        attachment: null,
        identifiers: null,
    };
}

/** Write a fake capture and return its root; `layout` maps relative paths to file contents. */
function fakeCapture(layout) {
    const root = mkdtempSync(join(tmpdir(), 'api-fixtures-'));
    for (const [path, content] of Object.entries(layout)) {
        const full = join(root, path);
        mkdirSync(join(full, '..'), { recursive: true });
        writeFileSync(full, typeof content === 'string' ? content : JSON.stringify(content));
    }

    return root;
}

function run(args) {
    return spawnSync(process.execPath, [SCRIPT, ...args], { encoding: 'utf8' });
}

describe('build-migration-api-fixtures', () => {
    it('writes no captured value into a fixture, only member names', () => {
        const capture = fakeCapture({
            'net/site-1/posts/post/page-0001.json': [capturedPost(1), capturedPost(2)],
            'net/site-1/terms/category/page-0001.json': [
                { id: 3, taxonomy: 'category', name: 'CAPTURED Cat', slug: 'CAPTURED-cat', meta: {}, acf: {} },
            ],
        });
        const out = mkdtempSync(join(tmpdir(), 'api-fixtures-out-'));
        try {
            const result = run([capture, '--out', out]);
            assert.equal(result.status, 0, result.stderr);

            const post = readFileSync(join(out, 'posts', 'post.json'), 'utf8');
            const term = readFileSync(join(out, 'terms', 'category.json'), 'utf8');
            // The control: the capture carries the marker, so its absence below means something
            assert.match(JSON.stringify(capturedPost(1)), /CAPTURED/);
            assert.doesNotMatch(post, /CAPTURED/);
            assert.doesNotMatch(term, /CAPTURED/);
            // Member names do come through, which is the shape the fixture exists to carry
            assert.match(post, /"common_key"/);
            assert.equal(JSON.parse(post).length, 2);
        } finally {
            rmSync(capture, { recursive: true, force: true });
            rmSync(out, { recursive: true, force: true });
        }
    });

    it('keeps a nested member only when at least half the parents carry it', () => {
        const capture = fakeCapture({
            'net/site-1/posts/post/page-0001.json': [
                capturedPost(1, { half_key: ['x'], rare_key: ['x'] }),
                capturedPost(2, { half_key: ['x'] }),
                capturedPost(3),
                capturedPost(4),
            ],
            'net/site-1/terms/category/page-0001.json': [{ id: 3, taxonomy: 'category' }],
        });
        const out = mkdtempSync(join(tmpdir(), 'api-fixtures-out-'));
        try {
            const result = run([capture, '--out', out]);
            assert.equal(result.status, 0, result.stderr);
            const meta = JSON.parse(readFileSync(join(out, 'posts', 'post.json'), 'utf8'))[0].meta;
            assert.deepEqual(Object.keys(meta).sort(), ['common_key', 'half_key']);
        } finally {
            rmSync(capture, { recursive: true, force: true });
            rmSync(out, { recursive: true, force: true });
        }
    });

    it('skips fallback re-reads, and reports a page that is not JSON', () => {
        const capture = fakeCapture({
            'net/site-1/posts/post/page-0001.json': [capturedPost(1)],
            'net/site-1/posts/post/page-0002.json': '<!DOCTYPE html><p>error</p>',
            'net/site-1/posts/post-fallback/page-0001.json': [capturedPost(9)],
            'net/site-1/terms/category/page-0001.json': [{ id: 3, taxonomy: 'category' }],
        });
        const out = mkdtempSync(join(tmpdir(), 'api-fixtures-out-'));
        try {
            const result = run([capture, '--out', out]);
            assert.equal(result.status, 0, result.stderr);
            assert.deepEqual(readdirSync(join(out, 'posts')), ['post.json']);
            assert.match(result.stdout, /posts\/post: 1 records from 1 sites, 1 page\(s\) not JSON and skipped/);
        } finally {
            rmSync(capture, { recursive: true, force: true });
            rmSync(out, { recursive: true, force: true });
        }
    });

    it('builds form fixtures from mapped field types alone, with no captured value', () => {
        const field = (type) => ({ id: 4, type, label: `CAPTURED ${type} label`, formId: 9, choices: [{ text: 'CAPTURED choice', value: 'CAPTURED' }] });
        const capture = fakeCapture({
            'net/site-1/posts/post/page-0001.json': [capturedPost(1)],
            'net/site-1/terms/category/page-0001.json': [{ id: 3, taxonomy: 'category' }],
            'net/site-1/forms__gravity/page-0001.json': [
                { id: 9, title: 'CAPTURED form', fields: [field('text'), field('CAPTURED_unmapped'), field('text')] },
            ],
            'net/site-1/forms__formidable/page-0001.json': {
                code: 'uamswp_migration_api_forms_plugin_not_active', message: 'CAPTURED message', data: { status: 404 },
            },
            'net/site-1/forms__gravity__feeds/page-0001.json': [
                { id: 5, form_id: 9, addon_slug: 'gravityformsuserregistration', meta: { feedName: 'CAPTURED feed' } },
                { id: 6, form_id: 9, addon_slug: 'CAPTURED-addon', meta: { secret: 'CAPTURED' } },
            ],
        });
        const out = mkdtempSync(join(tmpdir(), 'api-fixtures-out-'));
        writeFileSync(join(out, 'forms-policy.json'), JSON.stringify({
            fieldTypes: { gravity: ['text', 'email'], formidable: ['text'], ninja: ['textbox'] },
            feedAddons: ['gravityformsuserregistration'],
            errorCodes: ['uamswp_migration_api_forms_plugin_not_active'],
        }));
        try {
            const result = run([capture, '--out', out]);
            assert.equal(result.status, 0, result.stderr);
            assert.deepEqual(readdirSync(join(out, 'forms')).sort(), ['gravity-feeds.json', 'gravity.json', 'plugin-not-active.json']);

            const written = ['gravity', 'gravity-feeds', 'plugin-not-active'].map((name) => readFileSync(join(out, 'forms', `${name}.json`), 'utf8'));
            for (const text of written) {
                assert.doesNotMatch(text, /CAPTURED/);
            }
            // One field per mapped type the capture holds: `email` is mapped and never captured
            const [form] = JSON.parse(written[0]);
            assert.deepEqual(form.fields.map((f) => f.type), ['text']);
            assert.equal(form.fields[0].formId, form.id);
            assert.deepEqual(JSON.parse(written[1]).map((f) => f.addon_slug), ['gravityformsuserregistration']);
            assert.equal(JSON.parse(written[2]).code, 'uamswp_migration_api_forms_plugin_not_active');
            assert.match(result.stdout, /forms\/gravity: 1 forms from 1 sites; 1 mapped field types, 1 mapped but never captured, 1 captured but not mapped/);
            assert.match(result.stdout, /forms\/formidable: no forms captured, no fixture/);
        } finally {
            rmSync(capture, { recursive: true, force: true });
            rmSync(out, { recursive: true, force: true });
        }
    });

    it('fills a policy type\'s repeater rows and choices, keeping only first rows and no captured value (#776)', () => {
        const location = (id) => ({
            ...capturedPost(id),
            type: 'location',
            meta: {
                rep: ['CAPTURED 2'],
                rep_0_sub: ['CAPTURED row'],
                rep_1_sub: ['CAPTURED later row'],
                pick: ['CAPTURED pick'],
                multi: ['CAPTURED multi'],
                // Digits in a field name do not make it a row
                hours_24_7: ['CAPTURED digits'],
                _rep: ['CAPTURED field key'],
            },
        });
        const capture = fakeCapture({
            // Only one of four location records carries `pick`, so share thinning alone would drop it
            'net/site-1/posts/location/page-0001.json': [location(1), { ...location(2), meta: {} }, { ...location(3), meta: {} }, { ...location(4), meta: {} }],
            'net/site-1/posts/post/page-0001.json': [capturedPost(5, { rare_key: ['CAPTURED'] }), capturedPost(6), capturedPost(7)],
            'net/site-1/terms/category/page-0001.json': [{ id: 3, taxonomy: 'category' }],
        });
        const out = mkdtempSync(join(tmpdir(), 'api-fixtures-out-'));
        writeFileSync(join(out, 'posts-policy.json'), JSON.stringify({
            types: {
                location: {
                    repeaters: { rep: ['sub'], unfilled: ['a', 'b'] },
                    choices: {
                        pick: { choices: ['first', 'second'], multiple: false },
                        multi: { choices: ['één'], multiple: true },
                        absent: { choices: ['x'], multiple: false },
                        // A row of a repeater the record does not hold is not added
                        gone_0_kind: { choices: ['y'], multiple: false },
                        gate: { choices: ['0', '1'], multiple: false },
                    },
                    values: { gate: '1', start_date: '20260101' },
                },
            },
        }));
        try {
            const result = run([capture, '--out', out]);
            assert.equal(result.status, 0, result.stderr);
            const text = readFileSync(join(out, 'posts', 'location.json'), 'utf8');
            const records = JSON.parse(text);
            assert.equal(records.length, 2);
            for (const { meta } of records) {
                assert.deepEqual(meta.rep, ['1']);
                assert.equal(meta.rep_0_sub.length, 1);
                assert.ok(!('rep_1_sub' in meta), 'a row past the first is left out');
                assert.deepEqual(meta.unfilled, ['1'], 'a repeater the capture never filled gets a count');
                assert.ok(meta.unfilled_0_a[0] !== '' && meta.unfilled_0_b[0] !== '');
                assert.deepEqual(meta.pick, ['first']);
                // A field holding several choices is a serialized array, its length in bytes
                assert.deepEqual(meta.multi, ['a:1:{i:0;s:5:"één";}']);
                assert.ok('hours_24_7' in meta);
                assert.deepEqual(meta.absent, ['x'], 'a choice field the capture never carried is added');
                assert.ok(!('gone_0_kind' in meta) && !('gone' in meta));
                assert.deepEqual(meta.gate, ['1'], 'a set value replaces the first choice');
                assert.deepEqual(meta.start_date, ['20260101']);
                assert.ok(!('_rep' in meta), 'a field-key reference outside the common shape stays out');
            }
            // The control: the capture carries the marker, so its absence means something
            assert.match(JSON.stringify(location(1)), /CAPTURED/);
            assert.doesNotMatch(text, /CAPTURED/);
            // A type the policy does not name keeps the common shape only
            const post = JSON.parse(readFileSync(join(out, 'posts', 'post.json'), 'utf8'))[0].meta;
            assert.ok(!('rare_key' in post));
        } finally {
            rmSync(capture, { recursive: true, force: true });
            rmSync(out, { recursive: true, force: true });
        }
    });

    it('refuses a policy value that is not one of the field\'s declared choices (#776)', () => {
        const capture = fakeCapture({
            'net/site-1/posts/location/page-0001.json': [{ ...capturedPost(1), type: 'location', meta: { gate: ['CAPTURED'] } }],
            'net/site-1/terms/category/page-0001.json': [{ id: 3, taxonomy: 'category' }],
        });
        const out = mkdtempSync(join(tmpdir(), 'api-fixtures-out-'));
        writeFileSync(join(out, 'posts-policy.json'), JSON.stringify({
            types: { location: { repeaters: {}, choices: { gate: { choices: ['0', '1'], multiple: false } }, values: { gate: 'on' } } },
        }));
        try {
            const result = run([capture, '--out', out]);
            assert.notEqual(result.status, 0);
            assert.match(result.stderr, /gate = 'on' is not one of its declared choices/);
        } finally {
            rmSync(capture, { recursive: true, force: true });
            rmSync(out, { recursive: true, force: true });
        }
    });

    it('refuses to run without a capture root, and fails on a directory that is not one', () => {
        assert.equal(run([]).status, 2);

        const empty = mkdtempSync(join(tmpdir(), 'api-fixtures-empty-'));
        const out = mkdtempSync(join(tmpdir(), 'api-fixtures-out-'));
        try {
            const result = run([empty, '--out', out]);
            assert.equal(result.status, 1);
            assert.match(result.stderr, /is this a capture root/);
        } finally {
            rmSync(empty, { recursive: true, force: true });
            rmSync(out, { recursive: true, force: true });
        }
    });
});
