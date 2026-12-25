// Guard for manual/destructive DB scripts and quarantined manual tests.
//
// These files historically auto-loaded the repo .env, defaulted to the
// production-shaped `whatsapp_api` database and user_id=1, and inserted /
// deleted rows. They must never run by accident (CI discovery, a stray
// `node tests/...`, a copied command). Requirements, all of them:
//   1. WG_MANUAL_DB_TEST=1 explicitly set by the operator.
//   2. Config comes only from .env.test (repo root) or the process env.
//      The real .env is never read.
//   3. DB_NAME is set and ends with `_test`.
//   4. DB_HOST is localhost / 127.0.0.1 / ::1 (or CI=true), unless the
//      operator also sets WG_MANUAL_DB_OVERRIDE=1 with full knowledge
//      that the target is a disposable test database.
import { existsSync, readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

export function loadEnvTest() {
  const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
  const envTestPath = resolve(root, '.env.test');
  if (!existsSync(envTestPath)) return;
  for (const line of readFileSync(envTestPath, 'utf8').split(/\r?\n/)) {
    const trimmed = line.trim();
    if (!trimmed || trimmed.startsWith('#') || !trimmed.includes('=')) continue;
    const [key, ...rest] = trimmed.split('=');
    const name = key.trim();
    if (!(name in process.env)) {
      process.env[name] = rest.join('=').trim().replace(/^['"]|['"]$/g, '');
    }
  }
}

export function assertManualDbTest(scriptName = 'manual script') {
  loadEnvTest();
  const problems = [];
  if (process.env.WG_MANUAL_DB_TEST !== '1') {
    problems.push('WG_MANUAL_DB_TEST=1 is not set');
  }
  const dbName = process.env.DB_NAME || '';
  if (!dbName.endsWith('_test')) {
    problems.push(`DB_NAME must be set and end with _test (got "${dbName || '(unset)'}")`);
  }
  const dbHost = process.env.DB_HOST || '127.0.0.1';
  const localHost = ['localhost', '127.0.0.1', '::1'].includes(dbHost);
  if (!localHost && process.env.CI !== 'true' && process.env.WG_MANUAL_DB_OVERRIDE !== '1') {
    problems.push(`DB_HOST "${dbHost}" is not localhost (set WG_MANUAL_DB_OVERRIDE=1 only for a disposable test DB)`);
  }
  if (problems.length > 0) {
    console.error(
      `Refusing to run ${scriptName}: manual/destructive DB test guard failed:\n` +
      problems.map((p) => `  - ${p}`).join('\n') +
      '\nCopy .env.test.example to .env.test, point it at a disposable *_test database, ' +
      'then run with WG_MANUAL_DB_TEST=1.'
    );
    process.exit(2);
  }
  return {
    host: dbHost,
    port: Number(process.env.DB_PORT || 3306),
    user: process.env.DB_USER || 'root',
    password: process.env.DB_PASSWORD || '',
    database: dbName,
  };
}
