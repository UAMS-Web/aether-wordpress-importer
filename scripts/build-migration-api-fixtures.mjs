#!/usr/bin/env node
/**
 * build-migration-api-fixtures.mjs: build the synthetic migration API fixtures under
 * `tests/Fixtures/migration-api/` from the SHAPE of a private capture (#70).
 *
 * The capture is the migration API's responses from every live site, kept outside every code
 * repository. This script reads it for names and JSON types only. Every value it writes is
 * invented from the member's name and type, so no captured value reaches a fixture; the only
 * captured text that does is member names (field, meta and ACF keys, taxonomy names), which are
 * plugin and theme vocabulary rather than content.
 *
 * For each post type under `posts/` and each taxonomy under `terms/`, on any site of any network,
 * the records are merged into one template: every top-level member the API serves, and, below the
 * top level, the members that at least half of the parent objects carry, at most 40 per object, most
 * frequent first. Map-like members whose keys vary record by record (meta keys, ACF fields, image
 * sizes) are thinned that way, so a fixture shows the common shape rather than every key any site
 * ever used. Each fixture holds two records built from the template.
 *
 * A directory whose name ends in `-fallback` is a re-read the capture took one record at a time,
 * not a type, and is skipped.
 *
 * Usage:
 *   node scripts/build-migration-api-fixtures.mjs <capture-root>... [--out tests/Fixtures/migration-api]
 *
 * Pass every capture folder (for the 2026-11 capture, the 2026-11-21 and 2026-11-22 folders).
 */
import { mkdirSync, readdirSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

const KEEP_SHARE = 0.5;
const MAX_KEYS = 40;
const MAX_DEPTH = 6;
const RECORDS_PER_FIXTURE = 2;

const typeOf = (value) => (value === null ? 'null' : Array.isArray(value) ? 'array' : typeof value);

/**
 * A merged shape node: how often it was seen, its JSON types, its members (objects) and its
 * element shape (arrays).
 */
function node() {
    return { seen: 0, types: new Map(), members: new Map(), element: null };
}

function merge(shape, value, depth) {
    shape.seen++;
    const type = typeOf(value);
    shape.types.set(type, (shape.types.get(type) ?? 0) + 1);
    if (depth >= MAX_DEPTH) {
        return;
    }
    if (type === 'object') {
        for (const [key, member] of Object.entries(value)) {
            if (!shape.members.has(key)) {
                shape.members.set(key, node());
            }
            merge(shape.members.get(key), member, depth + 1);
        }
    } else if (type === 'array') {
        for (const element of value.slice(0, 3)) {
            shape.element ??= node();
            merge(shape.element, element, depth + 1);
        }
    }
}

/** The most frequent JSON type, preferring a structured one over null when they tie. */
function dominantType(shape) {
    const order = ['object', 'array', 'string', 'number', 'boolean', 'null'];
    return [...shape.types].sort((a, b) => b[1] - a[1] || order.indexOf(a[0]) - order.indexOf(b[0]))[0][0];
}

/** The members to keep: all of them at the top level, the common ones below it. */
function keptMembers(shape, topLevel) {
    const objectCount = shape.types.get('object') ?? 0;
    const members = [...shape.members].filter(([, member]) => topLevel || member.seen >= objectCount * KEEP_SHARE);
    if (topLevel) {
        return members;
    }

    return members.sort((a, b) => b[1].seen - a[1].seen).slice(0, MAX_KEYS).sort((a, b) => (a[0] < b[0] ? -1 : 1));
}

const titleCase = (text) => text.replace(/[-_]+/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());

/** An invented string for a member, from its name. */
function inventString(key, context) {
    const { kind, name, n } = context;
    const slug = `example-${name}-${n}`.replace(/_/g, '-');
    const k = key.toLowerCase();
    if (k === 'type') return kind === 'posts' ? name : 'example';
    if (k === 'taxonomy') return name;
    if (k === 'slug' || k === 'nicename' || k === 'parent_slug') return k === 'parent_slug' ? '' : slug;
    if (k === 'status') return 'publish';
    if (k === 'ping_status' || k === 'comment_status') return 'closed';
    if (k === 'post_password') return '';
    if (k.startsWith('date')) return `2026-01-0${n} 12:00:00`;
    if (k === 'link' || k === 'guid' || k === 'url' || k.endsWith('_url')) return `https://example.test/${slug}/`;
    if (k === 'mime_type' || k === 'mime-type') return 'image/jpeg';
    if (k === 'file') return `2026/01/${slug}.jpg`;
    if (k === 'email' || k.endsWith('_email')) return `${slug}@example.test`;
    if (k === 'login') return `example-author-${n}`;
    if (k === 'content') return `<p>Example ${titleCase(name)} content ${n}.</p>`;
    if (k === 'excerpt' || k === 'description') return '';
    if (k === 'title' || k === 'name' || k === 'display_name') return `Example ${titleCase(name)} ${n}`;

    return `example ${key} ${n}`;
}

/** An invented value of the dominant type, recursing into kept members and array elements. */
function invent(shape, key, context, topLevel = false) {
    const type = dominantType(shape);
    const { n } = context;
    switch (type) {
        case 'null':
            return null;
        case 'boolean':
            return false;
        case 'number':
            if (key === 'id' || key === 'term_id' || key === 'term_taxonomy_id') return 1000 + n;
            if (key === 'parent' || key === 'menu_order' || key === 'count') return 0;
            return n;
        case 'string':
            return inventString(key, context);
        case 'array':
            if (!shape.element) {
                return [];
            }
            return [invent(shape.element, key, context)];
        case 'object': {
            const out = {};
            for (const [member, child] of keptMembers(shape, topLevel)) {
                out[member] = invent(child, member, context);
            }
            return out;
        }
        default:
            throw new Error(`unexpected type ${type} for ${key}`);
    }
}

/** Every directory of records for each name under `posts/` or `terms/`, across every site. */
function collect(roots, kind) {
    const byName = new Map();
    const visit = (dir, depth) => {
        for (const entry of readdirSync(dir)) {
            const path = join(dir, entry);
            if (!statSync(path).isDirectory()) continue;
            if (entry === kind) {
                for (const name of readdirSync(path)) {
                    const recordDir = join(path, name);
                    if (name.endsWith('-fallback') || !statSync(recordDir).isDirectory()) continue;
                    if (!byName.has(name)) byName.set(name, []);
                    byName.get(name).push(recordDir);
                }
            } else if (depth < 4) {
                visit(path, depth + 1);
            }
        }
    };
    for (const root of roots) visit(root, 0);

    return byName;
}

function main(argv) {
    const roots = [];
    let out = 'tests/Fixtures/migration-api';
    for (let i = 0; i < argv.length; i++) {
        if (argv[i] === '--out') out = argv[++i];
        else roots.push(argv[i]);
    }
    if (roots.length === 0) {
        process.stderr.write('Usage: node scripts/build-migration-api-fixtures.mjs <capture-root>... [--out <dir>]\n');
        return 2;
    }

    for (const kind of ['posts', 'terms']) {
        const byName = collect(roots, kind);
        if (byName.size === 0) {
            process.stderr.write(`No ${kind}/ directories under ${roots.join(', ')}: is this a capture root?\n`);
            return 1;
        }
        rmSync(join(out, kind), { recursive: true, force: true });
        mkdirSync(join(out, kind), { recursive: true });
        for (const [name, dirs] of [...byName].sort()) {
            const shape = node();
            let records = 0;
            let unreadable = 0;
            for (const dir of dirs) {
                for (const file of readdirSync(dir)) {
                    if (!file.endsWith('.json')) continue;
                    // A page the server answered with an error page rather than JSON holds no
                    // records; it is counted and reported, not merged.
                    let body;
                    try {
                        body = JSON.parse(readFileSync(join(dir, file), 'utf8'));
                    } catch {
                        unreadable++;
                        continue;
                    }
                    for (const record of Array.isArray(body) ? body : []) {
                        merge(shape, record, 0);
                        records++;
                    }
                }
            }
            if (records === 0) {
                process.stdout.write(`${kind}/${name}: no records captured, no fixture\n`);
                continue;
            }
            const fixture = [];
            for (let n = 1; n <= RECORDS_PER_FIXTURE; n++) {
                fixture.push(invent(shape, '', { kind, name, n }, true));
            }
            writeFileSync(join(out, kind, `${name}.json`), `${JSON.stringify(fixture, null, 4)}\n`);
            const skipped = unreadable ? `, ${unreadable} page(s) not JSON and skipped` : '';
            process.stdout.write(`${kind}/${name}: ${records} records from ${dirs.length} sites${skipped}\n`);
        }
    }

    return 0;
}

process.exitCode = main(process.argv.slice(2));
