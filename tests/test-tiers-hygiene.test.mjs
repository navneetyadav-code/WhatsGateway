import test from 'node:test';
import assert from 'node:assert/strict';
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

// Tier hygiene meta-test. Contract (tests/tiers.json):
//   tests/*.test.mjs / tests/*.test.php  -> offline-safe, CI auto-discovered
//   tiers.json "db"                      -> real-MySQL integration, CI db job
//   tiers.json "gated"                   -> self-gating drill, excluded offline
//   tiers.json "manual"                  -> destructive/live, never CI
// Anything else in tests/ or scripts/test_* is unclassified and fails here,
// so a new test can never silently fall out of CI again (71 orphans, 2026-12).
const root = fileURLToPath(new URL('..', import.meta.url));
const tiers = JSON.parse(readFileSync(join(root, 'tests/tiers.json'), 'utf8'));
const exceptions = new Set([...tiers.db, ...tiers.gated, ...tiers.manual]);

function listFiles(dir, prefix) {
  if (!existsSync(join(root, dir))) return [];
  return readdirSync(join(root, dir), { withFileTypes: true })
    .filter((e) => e.isFile())
    .map((e) => `${prefix}${e.name}`);
}

test('every test file is classified: offline *.test.* or a tiers.json exception', () => {
  const unclassified = [];
  for (const rel of listFiles('tests', 'tests/')) {
    if (rel === 'tests/tiers.json') continue;
    if (/\.test\.(mjs|php)$/.test(rel) && !exceptions.has(rel)) continue; // offline
    if (exceptions.has(rel)) continue;
    unclassified.push(rel);
  }
  for (const rel of listFiles('tests/manual', 'tests/manual/')) {
    if (!tiers.manual.includes(rel)) unclassified.push(rel);
  }
  for (const rel of listFiles('scripts', 'scripts/')) {
    if (/^scripts\/(test_|wipe_test)/.test(rel) && !tiers.manual.includes(rel)) {
      unclassified.push(rel);
    }
  }
  assert.deepEqual(unclassified, [], `unclassified test files (classify in tests/tiers.json): ${unclassified.join(', ')}`);
});

test('tiers.json has no stale entries and deleted files stay deleted', () => {
  for (const rel of exceptions) {
    assert.ok(existsSync(join(root, rel)), `tiers.json entry missing on disk: ${rel}`);
  }
  for (const rel of tiers.deleted || []) {
    assert.ok(!existsSync(join(root, rel)), `deleted manual test resurrected: ${rel}`);
  }
});

test('offline-tier files never open MySQL, autoload .env, or call Database::pdo unguarded', () => {
  const offenders = [];
  for (const rel of listFiles('tests', 'tests/')) {
    if (!/\.test\.(mjs|php)$/.test(rel) || exceptions.has(rel)) continue;
    const src = readFileSync(join(root, rel), 'utf8');
    if (/createPool\s*\(|createConnection\s*\(/.test(src)) offenders.push(`${rel}: mysql pool/connection`);
    if (/['"]\.env['"]|\/\.env['"]/.test(src)) offenders.push(`${rel}: .env autoload reference`);
    if (rel.endsWith('.php') && src.includes('Database::pdo')) offenders.push(`${rel}: unguarded Database::pdo`);
  }
  assert.deepEqual(offenders, [], `offline tier violations: ${offenders.join('; ')}`);
});

test('db-tier files carry the _test database guard; manual files carry the manual guard', () => {
  for (const rel of tiers.db) {
    const src = readFileSync(join(root, rel), 'utf8');
    assert.ok(src.includes('WG_DB_TEST_OVERRIDE') && src.includes('_test'), `${rel} missing DB test guard`);
  }
  for (const rel of tiers.manual) {
    const src = readFileSync(join(root, rel), 'utf8');
    assert.ok(src.includes('assertManualDbTest'), `${rel} missing manual-db-guard`);
    assert.ok(!/['"]\.env['"]|\/\.env['"]/.test(src), `${rel} still references .env`);
  }
});

test('CI discovers tests instead of listing them by hand', () => {
  const ci = readFileSync(join(root, '.github/workflows/ci.yml'), 'utf8');
  assert.ok(ci.includes('node --test tests/*.test.mjs'), 'ci.yml must auto-discover node tests');
  assert.ok(ci.includes('php scripts/run-php-tests.php'), 'ci.yml must use the PHP test runner');
  assert.ok(!/node --test \\\n\s+tests\//.test(ci), 'ci.yml still hand-lists node tests');
});
