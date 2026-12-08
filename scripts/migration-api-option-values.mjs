/**
 * migration-api-option-values.mjs: the one definition of an options value, shared by the script
 * that builds the capture's hashes and the check that compares committed fixtures against them
 * (#70). Both sides must split and hash a value identically, or a leaked value hashes to a line
 * the secret does not hold and the check passes over it.
 *
 * A value is split into leaves: every string and number inside it, at any depth, and inside any
 * string that is itself JSON (MinervaKB stores its settings as one JSON string). Leaves shorter
 * than MIN_LEAF_LENGTH are not hashed, on either side: a flag, a count or `true` would match some
 * site's capture by coincidence on every run, and hashing them would only teach a reader to
 * ignore the check.
 */
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';

export const MIN_LEAF_LENGTH = 8;
export const HASH_HEX_LENGTH = 16;
export const POLICY_PATH = 'tests/Fixtures/migration-api/options-policy.json';

/** Every leaf of a value, as strings, including the leaves of any JSON-encoded string. */
export function leaves(value, depth = 0) {
    if (depth > 16 || value === null || value === undefined) {
        return [];
    }
    if (typeof value === 'string') {
        const out = [value];
        const trimmed = value.trim();
        if (trimmed.startsWith('{') || trimmed.startsWith('[')) {
            try {
                out.push(...leaves(JSON.parse(value), depth + 1));
            } catch {
                // A string that only looks like JSON is a leaf and nothing more
            }
        }

        return out;
    }
    if (typeof value === 'number') {
        return [String(value)];
    }
    if (typeof value === 'object') {
        return Object.values(value).flatMap((member) => leaves(member, depth + 1));
    }

    return [];
}

/** The leaves long enough to hash. */
export const hashableLeaves = (value) => leaves(value).filter((leaf) => leaf.length >= MIN_LEAF_LENGTH);

/** The hash a leaf is compared by: the first HASH_HEX_LENGTH hex digits of its SHA-256. */
export const hashLeaf = (leaf) => createHash('sha256').update(leaf, 'utf8').digest('hex').slice(0, HASH_HEX_LENGTH);

/** The committed policy: which option names the code reads, and the vocabulary allowed through. */
export function readPolicy(path = POLICY_PATH) {
    const policy = JSON.parse(readFileSync(path, 'utf8'));

    return {
        readOptions: new Set(policy.readOptions),
        themeModsFor: new Set(policy.themeModsFor),
        vocabulary: new Map(Object.entries(policy.vocabulary)),
    };
}

/** Whether the code reads an option of this name, under the policy. */
export function isReadOption(name, policy) {
    if (policy.readOptions.has(name)) {
        return true;
    }

    return name.startsWith('theme_mods_') && policy.themeModsFor.has(name.slice('theme_mods_'.length));
}
