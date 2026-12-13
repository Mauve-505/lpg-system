/**
 * Portable test launcher.
 *
 * `node --test "tests/*.test.mjs"` relies on the shell expanding the glob
 * (missing on Windows cmd) and on Node's glob support (added after Node 20).
 * This script discovers the test files itself and passes them explicitly, so
 * `npm test` works on Node 20+ on every platform.
 */
import { readdirSync } from 'node:fs'
import { spawnSync } from 'node:child_process'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = dirname(dirname(fileURLToPath(import.meta.url)))
const testsDir = join(root, 'tests')
const files = readdirSync(testsDir)
  .filter(name => name.endsWith('.test.mjs'))
  .sort()
  .map(name => join(testsDir, name))

if (files.length === 0) {
  console.error('No *.test.mjs files found in ' + testsDir)
  process.exit(1)
}

console.log(`Running ${files.length} test file(s):`)
files.forEach(file => console.log('  ' + file.slice(root.length + 1)))

const result = spawnSync(process.execPath, ['--test', ...files], { stdio: 'inherit', cwd: root })
process.exit(result.status ?? 1)
