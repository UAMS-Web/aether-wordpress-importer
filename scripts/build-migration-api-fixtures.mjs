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
 * A post type named in `<out>/posts-policy.json` (the six Find-a-Doc types, #776) keeps every meta
 * key the capture carried rather than the common ones, except keys with a leading underscore (ACF
 * field-key references, `_wp_page_template`) and rows past the first of a repeater. It then gets a
 * filled first row and a row count of 1 for every repeater the policy lists, and every choice field
 * the policy declares holds the first of its choices, serialized when the field holds several. The
 * policy's `values` then set what the first choice cannot: a switch that gates a repeater the
 * importer reads, and an invented date the importer can parse. The policy's repeaters are written by hand from what the importer reads;
 * its choices are generated from the plugin's ACF JSON by `scripts/build-find-a-doc-choices.mjs`.
 *
 * A directory whose name ends in `-fallback` is a re-read the capture took one record at a time,
 * not a type, and is skipped.
 *
 * Usage:
 *   node scripts/build-migration-api-fixtures.mjs <capture-root>... [--out tests/Fixtures/migration-api]
 *
 * Pass every capture folder (for the 2026-11 capture, the 2026-11-21 and 2026-11-22 folders).
 */
import { existsSync, mkdirSync, readdirSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs';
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
    const { kind, name, n, fieldType } = context;
    const slug = `example-${name}-${n}`.replace(/_/g, '-');
    const k = key.toLowerCase();
    // A form field's type, and Gravity's `inputType`, are the vocabulary the importer maps from
    if (fieldType !== undefined && (k === 'type' || k === 'inputtype')) return fieldType;
    if (kind === 'forms' && k === 'addon_slug') return name;
    if (k === 'type') return kind === 'posts' ? name : 'example';
    if (k === 'taxonomy') return name;
    if (k === 'slug' || k === 'nicename' || k === 'parent_slug') return k === 'parent_slug' ? '' : slug;
    if (k === 'status') return 'publish';
    if (k === 'ping_status' || k === 'comment_status') return 'closed';
    if (k === 'post_password') return '';
    // A timestamp member (`date`, `date_gmt`, `date_created`), not a format or type setting
    if (k === 'date' || k.startsWith('date_')) return `2026-01-${String(n).padStart(2, '0')} 12:00:00`;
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

/** The form routes, by the directory name the capture stores each under. */
const FORM_ROUTES = { gravity: 'forms__gravity', formidable: 'forms__formidable', ninja: 'forms__ninja' };
const FEED_ROUTE = 'forms__gravity__feeds';

/** Every site directory holding the given route directory, across every capture root. */
function routeDirs(roots, route) {
    const dirs = [];
    const visit = (dir, depth) => {
        for (const entry of readdirSync(dir)) {
            const path = join(dir, entry);
            if (!statSync(path).isDirectory()) continue;
            if (entry === route) dirs.push(path);
            else if (depth < 3 && !entry.startsWith('forms__') && entry !== 'posts' && entry !== 'terms') visit(path, depth + 1);
        }
    };
    for (const root of roots) visit(root, 0);

    return dirs;
}

/** Every page body under the given route directories, counting the pages that are not JSON. */
function pages(dirs) {
    const bodies = [];
    let unreadable = 0;
    for (const dir of dirs) {
        for (const file of readdirSync(dir)) {
            if (!file.endsWith('.json')) continue;
            try {
                bodies.push(JSON.parse(readFileSync(join(dir, file), 'utf8')));
            } catch {
                unreadable++;
            }
        }
    }

    return { bodies, unreadable };
}

/** Build one form route's fixture: one form, holding one field per mapped type the capture holds. */
function buildForm(plugin, bodies, fieldTypes) {
    const formShape = node();
    const fieldShapes = new Map();
    const errorShape = node();
    let forms = 0;
    const unmapped = new Set();
    for (const body of bodies) {
        if (!Array.isArray(body)) {
            merge(errorShape, body, 0);
            continue;
        }
        for (const form of body) {
            forms++;
            const { fields = [], ...rest } = form;
            merge(formShape, rest, 0);
            for (const field of Array.isArray(fields) ? fields : []) {
                const type = field?.type;
                if (!fieldTypes.includes(type)) {
                    unmapped.add(type);
                    continue;
                }
                if (!fieldShapes.has(type)) fieldShapes.set(type, node());
                merge(fieldShapes.get(type), field, 0);
            }
        }
    }
    if (forms === 0) {
        return { forms, errorShape };
    }

    // Top-level form members the forms commonly carry: Gravity adds one per add-on, site by site
    const context = { kind: 'forms', name: plugin, n: 1 };
    const form = invent({ ...formShape, members: new Map(keptMembers(formShape, false)) }, '', context, true);
    form.fields = fieldTypes
        .filter((type) => fieldShapes.has(type))
        .map((type, index) => {
            const field = invent(fieldShapes.get(type), '', { kind: 'forms', name: `${plugin}-${type}`, n: index + 1, fieldType: type }, false);
            if (typeof field.id === 'number') field.id = index + 1;
            // Formidable names the form reference `form_id`, Gravity `formId`
            if ('form_id' in field) field.form_id = form.id;
            if ('formId' in field) field.formId = form.id;
            return field;
        });
    for (const action of Array.isArray(form.actions) ? form.actions : []) {
        if (action && typeof action === 'object' && 'form_id' in action) action.form_id = form.id;
    }
    const absent = fieldTypes.filter((type) => !fieldShapes.has(type));

    return { forms, form, absent, unmapped: unmapped.size, errorShape };
}

/** Build the fixtures under `forms/` from the form routes, as the policy's vocabulary allows. */
function buildForms(roots, out, policy) {
    rmSync(join(out, 'forms'), { recursive: true, force: true });
    mkdirSync(join(out, 'forms'), { recursive: true });
    const write = (name, value) => writeFileSync(join(out, 'forms', `${name}.json`), `${JSON.stringify(value, null, 4)}\n`);
    let errorShape = null;
    for (const [plugin, route] of Object.entries(FORM_ROUTES)) {
        const dirs = routeDirs(roots, route);
        const { bodies, unreadable } = pages(dirs);
        const built = buildForm(plugin, bodies, policy.fieldTypes[plugin] ?? []);
        if (built.errorShape.seen > 0 && errorShape === null) errorShape = built.errorShape;
        if (built.forms === 0) {
            process.stdout.write(`forms/${plugin}: no forms captured, no fixture\n`);
            continue;
        }
        write(plugin, [built.form]);
        const skipped = unreadable ? `, ${unreadable} page(s) not JSON and skipped` : '';
        process.stdout.write(
            `forms/${plugin}: ${built.forms} forms from ${dirs.length} sites; ${built.form.fields.length} mapped field types,`
                + ` ${built.absent.length} mapped but never captured, ${built.unmapped} captured but not mapped${skipped}\n`,
        );
    }

    // The error a route answers with where its plugin is inactive; its code is the API's own constant
    if (errorShape !== null) {
        const error = invent(errorShape, '', { kind: 'forms', name: 'error', n: 1 }, true);
        error.code = policy.errorCodes[0];
        error.message = 'Example message: the form plugin is not active on this site.';
        if (error.data && typeof error.data === 'object') error.data.status = 404;
        write('plugin-not-active', error);
    }

    // One feed per add-on the importer reads, built from that add-on's captured feeds alone
    const feedShapes = new Map();
    for (const body of pages(routeDirs(roots, FEED_ROUTE)).bodies) {
        for (const feed of Array.isArray(body) ? body : []) {
            if (!policy.feedAddons.includes(feed?.addon_slug)) continue;
            if (!feedShapes.has(feed.addon_slug)) feedShapes.set(feed.addon_slug, { shape: node(), count: 0 });
            const entry = feedShapes.get(feed.addon_slug);
            merge(entry.shape, feed, 0);
            entry.count++;
        }
    }
    const feeds = policy.feedAddons
        .filter((addon) => feedShapes.has(addon))
        .map((addon, index) => {
            const feed = invent(feedShapes.get(addon).shape, '', { kind: 'forms', name: addon, n: index + 1 }, true);
            if (typeof feed.id === 'number') feed.id = index + 1;
            if (typeof feed.form_id === 'number') feed.form_id = 1001;
            return feed;
        });
    write('gravity-feeds', feeds);
    process.stdout.write(`forms/gravity-feeds: ${feeds.length} add-on feed(s), from ${[...feedShapes.values()].map((e) => e.count).join('+') || 0} captured\n`);
}

/** A meta value WordPress stores for a field that holds several choices: a serialized array. */
const serializeChoices = (values) => `a:${values.length}:{${values.map((v, i) => `i:${i};s:${Buffer.byteLength(v)}:"${v}";`).join('')}}`;

/**
 * Whether a meta key is a repeater row past the first: some `_<n>_` in it, with n above 0, follows a
 * prefix that is itself a repeater (a key whose first row the capture also holds). Digits alone do
 * not decide it, since a field name such as `location_modified_hours_24_7` carries them too.
 */
function isLaterRow(key, keys) {
    for (const match of key.matchAll(/_(\d+)_/g)) {
        const prefix = key.slice(0, match.index);
        if (Number(match[1]) > 0 && keys.has(prefix) && [...keys].some((k) => k.startsWith(`${prefix}_0_`))) return true;
    }

    return false;
}

/**
 * The meta of a record of a type the posts policy names (#776): every key the capture carries for
 * the type except keys with a leading underscore and rows past the first, one filled row for each
 * repeater the importer reads, `1` for each repeater's row count, a declared choice for each choice
 * field, and the policy's `values` last. Every value is invented except the choices, from the
 * plugin's ACF JSON, and the policy's `values`, written by hand; none comes from the capture.
 */
function policyMeta(metaShape, invented, entry, context) {
    const captured = new Set([...(metaShape?.members.keys() ?? [])]);
    const meta = { ...invented };
    for (const key of captured) {
        if (key.startsWith('_') || key in meta || isLaterRow(key, captured)) continue;
        meta[key] = invent(metaShape.members.get(key), key, context);
    }
    for (const [repeater, subs] of Object.entries(entry.repeaters ?? {})) {
        // A repeater no record ever filled has no count key in the capture
        meta[repeater] = ['1'];
        for (const sub of subs) {
            const key = `${repeater}_0_${sub}`;
            if (!(key in meta)) meta[key] = [inventString(key, context)];
        }
    }
    // A key whose first row the meta holds is a row count, and the one row is filled
    const keys = Object.keys(meta);
    for (const key of keys) {
        if (keys.some((k) => k.startsWith(`${key}_0_`))) meta[key] = ['1'];
    }
    for (const [key, { choices, multiple }] of Object.entries(entry.choices ?? {})) {
        // A choice field the capture never carried is still one the importer reads, unless it is a
        // row of a repeater the record does not hold
        const row = key.match(/^(.*?)_0_/);
        if (choices.length === 0 || (row !== null && !(row[1] in meta))) continue;
        meta[key] = [multiple ? serializeChoices([choices[0]]) : choices[0]];
    }
    // A value the first choice cannot give, such as a switch that gates a repeater, or a date the
    // importer must be able to read
    for (const [key, value] of Object.entries(entry.values ?? {})) {
        const field = entry.choices?.[key];
        if (field !== undefined && !field.choices.includes(value)) {
            throw new Error(`posts-policy.json: ${key} = '${value}' is not one of its declared choices`);
        }
        meta[key] = [field?.multiple ? serializeChoices([value]) : value];
    }

    return Object.fromEntries(Object.entries(meta).sort((a, b) => (a[0] < b[0] ? -1 : 1)));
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

    // The Find-a-Doc types whose fixtures carry repeater rows and declared choices (#776)
    const postsPolicyPath = join(out, 'posts-policy.json');
    const postsPolicy = existsSync(postsPolicyPath) ? JSON.parse(readFileSync(postsPolicyPath, 'utf8')) : { types: {} };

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
            const entry = kind === 'posts' ? postsPolicy.types[name] : undefined;
            for (let n = 1; n <= RECORDS_PER_FIXTURE; n++) {
                const context = { kind, name, n };
                const record = invent(shape, '', context, true);
                if (entry !== undefined && record.meta && typeof record.meta === 'object' && !Array.isArray(record.meta)) {
                    record.meta = policyMeta(shape.members.get('meta'), record.meta, entry, context);
                }
                fixture.push(record);
            }
            writeFileSync(join(out, kind, `${name}.json`), `${JSON.stringify(fixture, null, 4)}\n`);
            const skipped = unreadable ? `, ${unreadable} page(s) not JSON and skipped` : '';
            process.stdout.write(`${kind}/${name}: ${records} records from ${dirs.length} sites${skipped}\n`);
        }
    }

    // The field types come from the importer's mappings through the policy, never from the capture
    const policyPath = join(out, 'forms-policy.json');
    if (existsSync(policyPath)) {
        buildForms(roots, out, JSON.parse(readFileSync(policyPath, 'utf8')));
    } else {
        process.stdout.write(`forms: no ${policyPath}, so no form fixtures were built\n`);
    }

    return 0;
}

process.exitCode = main(process.argv.slice(2));
