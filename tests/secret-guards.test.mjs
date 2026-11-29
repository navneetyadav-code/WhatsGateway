/**
 * Regression tests for F-SEC-01 / F-SEC-03 — published secret defaults.
 *
 * Belongs at: tests/secret-guards.test.mjs
 * Run:        node --test tests/secret-guards.test.mjs
 *             (from the repo root; set WG_REPO to run it from elsewhere)
 *
 * What it proves:
 *  - .env.example and docker-compose.yml contain no published placeholder
 *    secret values (they must be empty / fail-closed instead).
 *  - The real worker crypto module (worker/crypto-helper.mjs) refuses every
 *    published placeholder as key material in production, requires a
 *    >=32-char APP_KEY in production, and uses a per-process ephemeral key
 *    (never a published constant) when no key material is configured.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';

const DENIED = [
  'change-this-worker-token-before-production',
  'generate-a-strong-secret-token-here',
  'generate-a-strong-secret-token-32-chars-long',
  'generate-a-strong-32-char-encryption-key-for-credentials-at-rest',
  'default-whats-gateway-secure-key-32b',
];

function repoRoot() {
  const candidates = [
    process.env.WG_REPO,
    new URL('../', import.meta.url).pathname,
    '/home/hatch/workspace/work/wg-task02/',
  ];
  for (const c of candidates) {
    if (!c) continue;
    try {
      if (existsSync(join(c, 'src/lib/Crypto.php'))) return c;
    } catch { /* try next */ }
  }
  throw new Error('repo root not found; set WG_REPO to the repo checkout');
}

const root = repoRoot();
const helperUrl = `file://${join(root, 'worker/crypto-helper.mjs')}`;

// Runs `code` in a fresh node process with the given env, importing the real
// worker crypto module. Returns stdout; throws if the process exits non-zero.
function runWithEnv(env, code) {
  return execFileSync('node', ['--input-type=module', '-e', code], {
    encoding: 'utf8',
    env: { ...process.env, ...env, CRYPTO_HELPER_URL: helperUrl },
    timeout: 15000,
  });
}

const ENCRYPT_ROUNDTRIP = `
  const m = await import(process.env.CRYPTO_HELPER_URL);
  const c = m.encryptCredential('secret-marker-123');
  console.log(m.decryptCredential(c) === 'secret-marker-123' ? 'ROUNDTRIP_OK' : 'ROUNDTRIP_FAIL');
`;

test('F-SEC-01: .env.example contains no published placeholder secret', () => {
  const example = readFileSync(join(root, '.env.example'), 'utf8');
  for (const value of DENIED) {
    assert.ok(!example.includes(value), `.env.example still contains published value: ${value}`);
  }
  assert.match(example, /^APP_KEY=$/m, 'APP_KEY in .env.example must be empty');
  assert.match(example, /^WORKER_TOKEN=$/m, 'WORKER_TOKEN in .env.example must be empty');
});

test('F-SEC-01: docker-compose.yml has no published WORKER_TOKEN default', () => {
  const compose = readFileSync(join(root, 'docker-compose.yml'), 'utf8');
  for (const value of DENIED) {
    assert.ok(!compose.includes(value), `docker-compose.yml still contains published value: ${value}`);
  }
  assert.match(compose, /\$\{WORKER_TOKEN:\?/, 'compose must fail closed when WORKER_TOKEN is unset (${WORKER_TOKEN:?…})');
});

test('F-SEC-01: production refuses every published placeholder as key material', () => {
  for (const value of DENIED) {
    for (const key of ['APP_KEY', 'WORKER_TOKEN', 'SYSTEM_API_SECRET']) {
      assert.throws(
        () => runWithEnv({ APP_ENV: 'production', [key]: value }, ENCRYPT_ROUNDTRIP),
        /production/,
        `production should throw with ${key}=${value}`,
      );
    }
  }
});

test('F-SEC-01: production requires APP_KEY >= 32 chars', () => {
  assert.throws(
    () => runWithEnv({ APP_ENV: 'production', APP_KEY: 'short-key' }, ENCRYPT_ROUNDTRIP),
    /at least 32/,
  );
});

test('F-SEC-01: production with a real random key encrypts and decrypts', () => {
  const out = runWithEnv(
    { APP_ENV: 'production', APP_KEY: 'a'.repeat(64) },
    ENCRYPT_ROUNDTRIP,
  );
  assert.match(out, /ROUNDTRIP_OK/);
});

test('F-SEC-03: no key material in local env uses an ephemeral key, not a constant', () => {
  // Same-process roundtrip must work (ephemeral key is cached per process).
  const out = runWithEnv({ APP_ENV: 'local' }, ENCRYPT_ROUNDTRIP);
  assert.match(out, /ROUNDTRIP_OK/);

  // Cross-process: ciphertext from process A must NOT decrypt in process B.
  // If the key were a published constant, it would.
  const encryptCode = `
    const m = await import(process.env.CRYPTO_HELPER_URL);
    console.log(m.encryptCredential('secret-marker-123'));
  `;
  const ciphertext = runWithEnv({ APP_ENV: 'local' }, encryptCode).trim();
  const decryptCode = `
    const m = await import(process.env.CRYPTO_HELPER_URL);
    const out = m.decryptCredential(${JSON.stringify(ciphertext)});
    console.log(out === 'secret-marker-123' ? 'DECRYPTED' : 'NOT_DECRYPTED');
  `;
  const result = runWithEnv({ APP_ENV: 'local' }, decryptCode).trim();
  assert.equal(result, 'NOT_DECRYPTED', 'ciphertext must not decrypt in a fresh process (key must be ephemeral)');
});

test('F-SEC-01: Crypto.php and server.mjs guards deny the published values', () => {
  const cryptoPhp = readFileSync(join(root, 'src/lib/Crypto.php'), 'utf8');
  const serverMjs = readFileSync(join(root, 'worker/server.mjs'), 'utf8');
  const supportPhp = readFileSync(join(root, 'src/lib/Support.php'), 'utf8');
  for (const value of DENIED) {
    assert.ok(cryptoPhp.includes(value), `Crypto.php denylist missing ${value}`);
    assert.ok(serverMjs.includes(value), `worker/server.mjs denylist missing ${value}`);
    assert.ok(supportPhp.includes(value), `media_signing_secret() denylist missing ${value}`);
  }
  assert.ok(!cryptoPhp.includes("raw = $workerToken !== '' ? $workerToken : 'default-whats-gateway-secure-key-32b'"),
    'Crypto.php must not fall back to the published constant key');
});
