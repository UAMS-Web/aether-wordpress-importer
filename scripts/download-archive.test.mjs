// Pins what the archive Composer installs holds (#831).
//
// check-download-archive.mjs, which the CI chain runs, fails on names it knows do not belong.
// This names what does belong, so anything else put back by .gitattributes fails as well.

import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { describe, it } from 'node:test'
import { fileURLToPath } from 'node:url'
import { archiveFiles, offendingPaths } from './check-download-archive.mjs'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..')

describe('the archive Composer installs', () => {
    const archive = archiveFiles(ROOT)

    it('can be read', () => {
        assert.equal(archive.error, undefined)
        assert.ok(archive.files.length > 100, `${archive.files.length} file(s)`)
    })

    it('holds the runtime code, the manifest, the README and the license, and nothing else', () => {
        const topLevel = [...new Set(archive.files.map((path) => path.split('/')[0]))].sort()

        assert.deepEqual(topLevel, ['LICENSE', 'README.md', 'composer.json', 'data', 'src'])
    })

    it('holds every folder the manifest autoloads at runtime', () => {
        const { autoload } = JSON.parse(readFileSync(join(ROOT, 'composer.json'), 'utf8'))
        const folders = Object.values(autoload['psr-4'])

        assert.ok(folders.length > 0)

        for (const folder of folders) {
            assert.ok(archive.files.some((path) => path.startsWith(folder)), folder)
        }
    })

    it('would be refused with tests or tooling in it', () => {
        assert.deepEqual(offendingPaths(['src/A.php', 'tests/A.php', 'composer.lock']), ['tests/A.php', 'composer.lock'])
    })
})
