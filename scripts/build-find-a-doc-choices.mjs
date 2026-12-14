#!/usr/bin/env node
/**
 * build-find-a-doc-choices.mjs: write the declared choices of the Find-a-Doc choice fields into
 * `tests/Fixtures/migration-api/posts-policy.json` (#776), from the plugin's ACF JSON.
 *
 * For each post type the policy names, the script reads every field group whose location rule is
 * `post_type == <type>`, and turns each field into the meta key WordPress stores it under: a group
 * prefixes its sub-fields with its own name, a repeater adds `_0_` for its first row, and a clone
 * adds its own name only where it prefixes field names (`prefix_name`). Each select, radio,
 * checkbox and button group field is recorded with its declared choices, and whether it holds
 * several (a checkbox, or a select that allows more than one), which WordPress stores serialized.
 *
 * It also checks the policy's hand-written repeaters against the same tree: a repeater or
 * sub-field that no field group declares fails the run, so a typo in the policy cannot leave a
 * fixture carrying a row the importer never reads.
 *
 * Usage:
 *   node scripts/build-find-a-doc-choices.mjs <acf-json-dir> [--policy tests/Fixtures/migration-api/posts-policy.json]
 *
 * <acf-json-dir> is the plugin's `assets/json/acf-json` directory. Name the plugin revision it was
 * read at in the policy's `source`, which the script leaves as it finds it.
 */
import { readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

const CHOICE_TYPES = new Set(['select', 'radio', 'checkbox', 'button_group']);
const MAX_DEPTH = 12;

/** Every field group in the directory, by group key, skipping a file that is not JSON. */
function loadGroups(dir) {
    const groups = new Map();
    for (const file of readdirSync(dir).sort()) {
        if (!file.endsWith('.json')) continue;
        let group;
        try {
            group = JSON.parse(readFileSync(join(dir, file), 'utf8'));
        } catch {
            continue;
        }
        if (group && typeof group.key === 'string') groups.set(group.key, group);
    }

    return groups;
}

/** Every field in every group, by field key, so a clone can resolve the fields it names. */
function indexFields(groups) {
    const fields = new Map();
    const visit = (list) => {
        for (const field of list ?? []) {
            if (typeof field.key === 'string') fields.set(field.key, field);
            visit(field.sub_fields);
            for (const layout of field.layouts ?? []) visit(layout.sub_fields);
        }
    };
    for (const group of groups.values()) visit(group.fields);

    return fields;
}

/** Whether a group's location rules include `post_type == <type>`. */
function targets(group, type) {
    // A group reached only through clones stores its location as an empty string
    const rules = Array.isArray(group.location) ? group.location : [];

    return rules.some((set) => Array.isArray(set) && set.some((rule) => rule.param === 'post_type' && rule.operator === '==' && rule.value === type));
}

/**
 * Walk fields into meta keys: `choices` collects choice fields, `repeaters` maps each repeater's
 * first-row prefix to the sub-field names below it.
 */
function walk(list, prefix, context, depth) {
    if (depth > MAX_DEPTH) return;
    for (const field of list ?? []) {
        const { type } = field;
        if (type === 'clone') {
            // A clone names fields or whole groups; it adds its own name only when it prefixes them
            const childPrefix = field.prefix_name ? `${prefix}${field.name}_` : prefix;
            const cloned = [];
            for (const key of field.clone ?? []) {
                if (context.groups.has(key)) cloned.push(...(context.groups.get(key).fields ?? []));
                else if (context.fields.has(key)) cloned.push(context.fields.get(key));
            }
            walk(cloned, childPrefix, context, depth + 1);
            continue;
        }
        if (typeof field.name !== 'string' || field.name === '') continue;
        const key = `${prefix}${field.name}`;
        if (type === 'group') {
            walk(field.sub_fields, `${key}_`, context, depth + 1);
        } else if (type === 'repeater') {
            const subs = context.repeaters.get(key) ?? new Set();
            context.repeaters.set(key, subs);
            const before = new Set(context.leaves);
            walk(field.sub_fields, `${key}_0_`, context, depth + 1);
            for (const leaf of context.leaves) {
                if (!before.has(leaf) && leaf.startsWith(`${key}_0_`)) subs.add(leaf.slice(`${key}_0_`.length));
            }
        } else if (CHOICE_TYPES.has(type)) {
            const choices = Object.keys(field.choices ?? {});
            if (choices.length > 0) {
                context.choices.set(key, { choices, multiple: type === 'checkbox' || (type === 'select' && Boolean(field.multiple)) });
            }
        }
        context.leaves.add(key);
    }
}

function main(argv) {
    let dir = null;
    let policyPath = 'tests/Fixtures/migration-api/posts-policy.json';
    for (let i = 0; i < argv.length; i++) {
        if (argv[i] === '--policy') policyPath = argv[++i];
        else dir = argv[i];
    }
    if (dir === null) {
        process.stderr.write('Usage: node scripts/build-find-a-doc-choices.mjs <acf-json-dir> [--policy <file>]\n');
        return 2;
    }

    const groups = loadGroups(dir);
    if (groups.size === 0) {
        process.stderr.write(`No field groups in ${dir}: is this the plugin's acf-json directory?\n`);
        return 1;
    }
    const fields = indexFields(groups);
    const policy = JSON.parse(readFileSync(policyPath, 'utf8'));
    let failed = false;

    for (const [type, entry] of Object.entries(policy.types)) {
        const context = { groups, fields, choices: new Map(), repeaters: new Map(), leaves: new Set() };
        const matched = [...groups.values()].filter((group) => targets(group, type));
        if (matched.length === 0) {
            process.stderr.write(`${type}: no field group targets this post type\n`);
            failed = true;
            continue;
        }
        for (const group of matched) walk(group.fields, '', context, 0);

        // Each hand-written repeater, and each sub-field it lists, must be one a group declares
        for (const [repeater, subs] of Object.entries(entry.repeaters ?? {})) {
            const declared = context.repeaters.get(repeater);
            if (declared === undefined) {
                process.stderr.write(`${type}: repeater ${repeater} is not declared by any field group\n`);
                failed = true;
                continue;
            }
            for (const sub of subs) {
                if (!declared.has(sub)) {
                    process.stderr.write(`${type}: ${repeater} declares no sub-field ${sub}\n`);
                    failed = true;
                }
            }
        }

        entry.choices = Object.fromEntries([...context.choices].sort((a, b) => (a[0] < b[0] ? -1 : 1)));
        process.stdout.write(`${type}: ${matched.length} field group(s), ${context.choices.size} choice field(s), ${Object.keys(entry.repeaters ?? {}).length} repeater(s) checked\n`);
    }

    if (failed) return 1;
    writeFileSync(policyPath, `${JSON.stringify(policy, null, 4)}\n`);

    return 0;
}

process.exitCode = main(process.argv.slice(2));
