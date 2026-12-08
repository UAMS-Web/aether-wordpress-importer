#!/usr/bin/env node
/**
 * build-option-capture-hashes.mjs: print the hashes of every captured value of an option the
 * importer reads, one per line, for the GitHub Actions secret the options fixture check compares
 * against (#70).
 *
 * The capture is private and never committed, and neither is this output: a hash of a short or
 * guessable value can be reversed, so it is only safe while it is secret. Pipe it straight into
 * the secret rather than into a file in a repository:
 *
 *   node scripts/build-option-capture-hashes.mjs <capture-root>... | gh secret set MIGRATION_API_OPTION_VALUE_HASHES
 *
 * Only the options the importer reads are hashed (the names in
 * `tests/Fixtures/migration-api/options-policy.json`). The fixtures can hold no other option,
 * because the name half of the check refuses one, and the capture's values for every option
 * together run to about 90,000, too many for a 48 KB secret. So a value copied from an option
 * the importer does not read into one it does is not caught; the check covers the values those
 * options actually held.
 *
 * Counts go to stderr, so stdout is the secret and nothing else.
 */
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';

import { hashLeaf, hashableLeaves, isReadOption, readPolicy } from './migration-api-option-values.mjs';

function main(roots) {
    if (roots.length === 0) {
        process.stderr.write('Usage: node scripts/build-option-capture-hashes.mjs <capture-root>...\n');
        return 2;
    }

    const policy = readPolicy();
    const hashes = new Set();
    let pages = 0;
    let unreadable = 0;
    let rows = 0;
    const visit = (dir, depth) => {
        for (const entry of readdirSync(dir)) {
            const path = join(dir, entry);
            if (!statSync(path).isDirectory()) continue;
            if (entry !== 'options') {
                if (depth < 4) visit(path, depth + 1);
                continue;
            }
            for (const file of readdirSync(path)) {
                if (!file.endsWith('.json')) continue;
                let body;
                try {
                    body = JSON.parse(readFileSync(join(path, file), 'utf8'));
                } catch {
                    unreadable++;
                    continue;
                }
                pages++;
                for (const [name, value] of Object.entries(body.options ?? {})) {
                    if (!isReadOption(name, policy)) continue;
                    rows++;
                    for (const leaf of hashableLeaves(value)) hashes.add(hashLeaf(leaf));
                }
            }
        }
    };
    for (const root of roots) visit(root, 0);

    // A run that read nothing must not print an empty secret that reads as a clean capture
    if (pages === 0 || hashes.size === 0) {
        process.stderr.write(`Read ${pages} options pages and ${hashes.size} values: is this a capture root?\n`);
        return 1;
    }

    process.stdout.write([...hashes].sort().join('\n') + '\n');
    process.stderr.write(`${pages} options pages (${unreadable} not JSON), ${rows} read option rows, ${hashes.size} distinct value hashes\n`);

    return 0;
}

process.exitCode = main(process.argv.slice(2));
