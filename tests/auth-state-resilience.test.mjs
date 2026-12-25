import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, existsSync, readFileSync, writeFileSync, rmSync } from 'node:fs';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import {
  encryptCredential,
  decryptCredentialStrict,
  CredentialDecryptError
} from '../worker/crypto-helper.mjs';
import {
  restoreSessionFromDb,
  backupSessionToDb,
  clearAuthState,
  validateLocalAuthDir,
  syncKeyFileToDb,
  deleteKeyFileFromDb,
  clearSessionFromDb,
  wrapAuthStateWithDbSync
} from '../worker/auth-state-sync.mjs';

const serverSource = [
  'server.mjs', 'http-routes.mjs'
].map((f) => readFileSync(new URL(`../worker/${f}`, import.meta.url), 'utf8')).join('\n');
const sessionHelpersSource = readFileSync(new URL('../worker/session-helpers.mjs', import.meta.url), 'utf8');
const schemaSql = readFileSync(new URL('../schema.sql', import.meta.url), 'utf8');
const prodSchemaSql = readFileSync(new URL('../prod/schema_production.sql', import.meta.url), 'utf8');

function makeMockDb({ driver = 'database_encrypted', rows = [], failWrites = false } = {}) {
  let storedRows = [...rows];
  return {
    get rows() {
      return storedRows;
    },
    async execute(sql, params = []) {
      const q = sql.trim();
      if (q.startsWith('SELECT storage_driver FROM whatsapp_sessions')) {
        return [[{ storage_driver: driver }]];
      }
      if (q.startsWith('SELECT COUNT(*) as cnt FROM whatsapp_auth_keys')) {
        return [[{ cnt: storedRows.length }]];
      }
      if (q.startsWith('SELECT key_id, value FROM whatsapp_auth_keys')) {
        return [storedRows];
      }
      if (q.startsWith('DELETE FROM whatsapp_auth_keys')) {
        const prev = storedRows.length;
        storedRows = [];
        return [{ affectedRows: prev }];
      }
      if (q.startsWith('INSERT INTO whatsapp_auth_keys')) {
        if (failWrites) {
          throw new Error('Simulated DB write failure');
        }
        const [userId, keyId, value] = params;
        const idx = storedRows.findIndex((r) => r.key_id === keyId);
        if (idx >= 0) storedRows[idx] = { user_id: userId, key_id: keyId, value };
        else storedRows.push({ user_id: userId, key_id: keyId, value });
        return [{ affectedRows: 1 }];
      }
      return [[]];
    }
  };
}

test('Issue #42: decryptCredentialStrict throws CredentialDecryptError on key mismatch', () => {
  const prevKey = process.env.APP_KEY;
  process.env.APP_KEY = 'key-one-32-chars-minimum-secret-a';
  const encrypted = encryptCredential(JSON.stringify({ registered: true, me: { id: '123@s.whatsapp.net' } }));

  process.env.APP_KEY = 'key-two-different-secret-value-b';
  try {
    assert.throws(
      () => decryptCredentialStrict(encrypted),
      (err) => err instanceof CredentialDecryptError
    );
  } finally {
    if (prevKey === undefined) delete process.env.APP_KEY;
    else process.env.APP_KEY = prevKey;
  }
});

test('Issue #42: restoreSessionFromDb restores valid DB keys atomically on empty disk', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'wa-restore-ok-'));
  const authDir = join(dir, 'user_1');
  const prevKey = process.env.APP_KEY;
  process.env.APP_KEY = 'test-restore-key-32-bytes-secret!';

  try {
    const credsJson = JSON.stringify({ registered: true, me: { id: '919999999999@s.whatsapp.net' } });
    const preKeyJson = JSON.stringify({ private: 'abc', public: 'def' });
    const db = makeMockDb({
      rows: [
        { key_id: 'creds.json', value: encryptCredential(credsJson) },
        { key_id: 'pre-key-1.json', value: encryptCredential(preKeyJson) }
      ]
    });

    const result = await restoreSessionFromDb(1, authDir, db, null);
    assert.equal(result.ok, true);
    assert.equal(result.source, 'db');
    assert.equal(result.registered, true);
    assert.equal(existsSync(join(authDir, 'creds.json')), true);
    assert.equal(existsSync(join(authDir, 'pre-key-1.json')), true);
  } finally {
    if (prevKey === undefined) delete process.env.APP_KEY;
    else process.env.APP_KEY = prevKey;
    rmSync(dir, { recursive: true, force: true });
  }
});

test('Issue #42: restoreSessionFromDb aborts on decrypt mismatch without writing ciphertext or deleting DB', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'wa-restore-err-'));
  const authDir = join(dir, 'user_2');
  const prevKey = process.env.APP_KEY;
  process.env.APP_KEY = 'original-key-32-chars-secret-val!';
  const encrypted = encryptCredential(JSON.stringify({ registered: true, me: { id: '111@s.whatsapp.net' } }));

  process.env.APP_KEY = 'rotated-wrong-key-32-chars-value!';
  try {
    const db = makeMockDb({
      rows: [{ key_id: 'creds.json', value: encrypted }]
    });

    const result = await restoreSessionFromDb(2, authDir, db, null);
    assert.equal(result.ok, false);
    assert.equal(result.reason, 'decrypt_error');
    assert.equal(existsSync(join(authDir, 'creds.json')), false);
    assert.equal(db.rows.length, 1, 'DB rows must remain untouched on decrypt failure');
  } finally {
    if (prevKey === undefined) delete process.env.APP_KEY;
    else process.env.APP_KEY = prevKey;
    rmSync(dir, { recursive: true, force: true });
  }
});

test('Issue #42: corrupt local creds.json does not block DB restore', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'wa-restore-corrupt-'));
  const authDir = join(dir, 'user_3');
  const prevKey = process.env.APP_KEY;
  process.env.APP_KEY = 'test-corrupt-local-key-32-chars!!';

  try {
    const validCreds = JSON.stringify({ registered: true, me: { id: '222@s.whatsapp.net' } });
    const preKey = JSON.stringify({ private: 'k1', public: 'k2' });
    const db = makeMockDb({
      rows: [
        { key_id: 'creds.json', value: encryptCredential(validCreds) },
        { key_id: 'pre-key-1.json', value: encryptCredential(preKey) }
      ]
    });

    // Write corrupt local creds.json
    rmSync(authDir, { recursive: true, force: true });
    const fs = await import('node:fs');
    fs.mkdirSync(authDir, { recursive: true });
    writeFileSync(join(authDir, 'creds.json'), '{broken-json', 'utf8');

    const localBefore = await validateLocalAuthDir(authDir);
    assert.equal(localBefore.valid, false);

    const result = await restoreSessionFromDb(3, authDir, db, null);
    assert.equal(result.ok, true);
    assert.equal(result.source, 'db');
    assert.equal(JSON.parse(readFileSync(join(authDir, 'creds.json'), 'utf8')).registered, true);
  } finally {
    if (prevKey === undefined) delete process.env.APP_KEY;
    else process.env.APP_KEY = prevKey;
    rmSync(dir, { recursive: true, force: true });
  }
});

test('Issue #42: backupSessionToDb accurately counts synced files and returns 0 on DB write failure', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'wa-backup-count-'));
  const authDir = join(dir, 'user_4');
  const fs = await import('node:fs');
  fs.mkdirSync(authDir, { recursive: true });
  writeFileSync(join(authDir, 'creds.json'), JSON.stringify({ registered: true }), 'utf8');

  try {
    const failingDb = makeMockDb({ failWrites: true });
    const syncedOnFail = await backupSessionToDb(4, authDir, failingDb, null);
    assert.equal(syncedOnFail, 0);

    const okDb = makeMockDb({ failWrites: false });
    const syncedOnOk = await backupSessionToDb(4, authDir, okDb, null);
    assert.equal(syncedOnOk, 1);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});

test('Issue #42: clearAuthState only clears DB when clearDb is explicitly true', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'wa-clear-auth-'));
  const authDir = join(dir, 'user_5');
  const fs = await import('node:fs');
  fs.mkdirSync(authDir, { recursive: true });
  writeFileSync(join(authDir, 'creds.json'), '{}', 'utf8');

  try {
    const db = makeMockDb({ rows: [{ key_id: 'creds.json', value: 'enc:v1:abc' }] });
    await clearAuthState(5, authDir, db, null, { clearDb: false, reason: 'local_only' });
    assert.equal(existsSync(authDir), false);
    assert.equal(db.rows.length, 1, 'DB must NOT be cleared when clearDb is false');

    await clearAuthState(5, authDir, db, null, { clearDb: true, reason: 'logged_out' });
    assert.equal(db.rows.length, 0, 'DB must be cleared when clearDb is true');
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});

test('Issue #42: worker/server.mjs and worker/session-helpers.mjs enforce fail-closed lease, loggedOut-only DB clear, QR guard, and auth-gated startup', () => {
  assert.match(sessionHelpersSource, /failing closed to prevent split-brain session[\s\S]*?return false;/);
  assert.match(serverSource, /const shouldClearDb = isLoggedOut;/);
  assert.match(serverSource, /if \(isQrExpired\)[\s\S]*?validateLocalAuthDir\(authDir\)[\s\S]*?if \(!local\.registered\)/);
  assert.match(serverSource, /startSession\(req\.params\.userId,\s*\{\s*restart,\s*resetAuth:\s*false\s*\},\s*false\)/);
  assert.match(serverSource, /const registeredAuthUserIds = await loadRegisteredDbAuthUserIds\(rows\.map\(\(row\) => row\.user_id\),\s*db\);/);
  assert.match(serverSource, /const hasDbAuth = registeredAuthUserIds\.has\(uid\);/);
  assert.match(serverSource, /'whatsapp_auth_keys'/);
});

test('Issue #42: schema.sql and prod/schema_production.sql include whatsapp_auth_keys and session lease/driver columns', () => {
  for (const [name, sql] of [['schema.sql', schemaSql], ['prod/schema_production.sql', prodSchemaSql]]) {
    assert.match(sql, /CREATE TABLE IF NOT EXISTS `whatsapp_auth_keys`/, `${name} must define whatsapp_auth_keys`);
    assert.match(sql, /`storage_driver` enum\('database_encrypted','persistent_disk'\)/, `${name} must define storage_driver`);
    assert.match(sql, /`lease_expires_at` (timestamp|datetime)/, `${name} must define lease_expires_at (datetime in migrated schema, timestamp in legacy prod)`);
  }
});

import { execFileSync } from 'node:child_process';

test('Residual Gap 1: valid creds.json with missing signal-key files triggers DB restore', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'wa-missing-keys-'));
  const authDir = join(dir, 'user_6');
  const prevKey = process.env.APP_KEY;
  process.env.APP_KEY = 'test-signal-keys-32-chars-secret!';

  try {
    const validCreds = JSON.stringify({ registered: true, me: { id: '333@s.whatsapp.net' } });
    const preKey = JSON.stringify({ private: 'p', public: 'q' });
    const db = makeMockDb({
      rows: [
        { key_id: 'creds.json', value: encryptCredential(validCreds) },
        { key_id: 'pre-key-1.json', value: encryptCredential(preKey) }
      ]
    });

    const fs = await import('node:fs');
    fs.mkdirSync(authDir, { recursive: true });
    writeFileSync(join(authDir, 'creds.json'), validCreds, 'utf8');

    const localBefore = await validateLocalAuthDir(authDir);
    assert.equal(localBefore.valid, false);
    assert.equal(localBefore.reason, 'missing_signal_keys');

    const result = await restoreSessionFromDb(6, authDir, db, null);
    assert.equal(result.ok, true);
    assert.equal(result.source, 'db');
    assert.equal(existsSync(join(authDir, 'pre-key-1.json')), true);
  } finally {
    if (prevKey === undefined) delete process.env.APP_KEY;
    else process.env.APP_KEY = prevKey;
    rmSync(dir, { recursive: true, force: true });
  }
});

test('Residual Gap 1b: valid creds.json with corrupt signal-key file triggers DB restore', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'wa-corrupt-keys-'));
  const authDir = join(dir, 'user_7');
  const prevKey = process.env.APP_KEY;
  process.env.APP_KEY = 'test-corrupt-keys-32-chars-secret';

  try {
    const validCreds = JSON.stringify({ registered: true, me: { id: '444@s.whatsapp.net' } });
    const preKey = JSON.stringify({ private: 'p2', public: 'q2' });
    const db = makeMockDb({
      rows: [
        { key_id: 'creds.json', value: encryptCredential(validCreds) },
        { key_id: 'pre-key-1.json', value: encryptCredential(preKey) }
      ]
    });

    const fs = await import('node:fs');
    fs.mkdirSync(authDir, { recursive: true });
    writeFileSync(join(authDir, 'creds.json'), validCreds, 'utf8');
    writeFileSync(join(authDir, 'pre-key-1.json'), '{not-valid-json', 'utf8');

    const result = await restoreSessionFromDb(7, authDir, db, null);
    assert.equal(result.ok, true);
    assert.equal(result.source, 'db');
    assert.equal(JSON.parse(readFileSync(join(authDir, 'pre-key-1.json'), 'utf8')).private, 'p2');
  } finally {
    if (prevKey === undefined) delete process.env.APP_KEY;
    else process.env.APP_KEY = prevKey;
    rmSync(dir, { recursive: true, force: true });
  }
});

test('Residual Gap 2: PHP Crypto::decryptStrict throws RuntimeException on key mismatch', () => {
  const phpCode = `
    require 'src/lib/Crypto.php';
    putenv('APP_KEY=php-key-one-32-chars-minimum-123');
    $enc = Crypto::encrypt('super-secret-api-key');
    putenv('APP_KEY=php-key-two-different-secret-456');
    try {
      Crypto::decryptStrict($enc);
      echo 'NO_THROW';
      exit(1);
    } catch (RuntimeException $e) {
      echo 'THREW_STRICT';
    }
  `;
  const out = execFileSync('php', ['-r', phpCode], { encoding: 'utf8' });
  assert.equal(out.trim(), 'THREW_STRICT');
});

test('auth write race: concurrent sync/delete/clear land in invocation order, no rollback/resurrection', async () => {
  const prevKey = process.env.APP_KEY;
  process.env.APP_KEY = 'test-race-key-32-bytes-secret!!';
  try {
    // Mock DB whose FIRST write is parked until released: without
    // serialization the later writes land first and the parked (older)
    // write then overwrites/resurrects them.
    const rows = new Map();
    let releaseFirst; let firstParked = false;
    const gate = new Promise((r) => { releaseFirst = r; });
    const db = {
      async execute(sql, params = []) {
        const q = sql.trim();
        if (q.startsWith('SELECT storage_driver')) return [[{ storage_driver: 'database_encrypted' }]];
        if (!firstParked && (q.startsWith('INSERT') || q.startsWith('DELETE'))) {
          firstParked = true;
          await gate;
        }
        if (q.startsWith('INSERT INTO whatsapp_auth_keys')) {
          rows.set(params[1], params[2]);
          return [{ affectedRows: 1 }];
        }
        if (q.startsWith('DELETE FROM whatsapp_auth_keys WHERE user_id = ? AND key_id')) {
          rows.delete(params[1]);
          return [{ affectedRows: 1 }];
        }
        if (q.startsWith('DELETE FROM whatsapp_auth_keys')) {
          rows.clear();
          return [{ affectedRows: 1 }];
        }
        return [[]];
      }
    };
    const uid = 4242;
    // OLD sync parked; NEW sync + delete of another key + clear race behind it.
    const p1 = syncKeyFileToDb(uid, 'creds.json', JSON.stringify({ v: 'OLD' }), db, null);
    const p2 = syncKeyFileToDb(uid, 'creds.json', JSON.stringify({ v: 'NEW' }), db, null);
    const p3 = syncKeyFileToDb(uid, 'pre-key-1.json', JSON.stringify({ v: 1 }), db, null);
    const p4 = deleteKeyFileFromDb(uid, 'pre-key-1.json', db, null);
    await new Promise((r) => setTimeout(r, 30));
    releaseFirst();
    await Promise.all([p1, p2, p3, p4]);
    assert.equal(JSON.parse(decryptCredentialStrict(rows.get('creds.json'))).v, 'NEW', 'newer creds must win');
    assert.equal(rows.has('pre-key-1.json'), false, 'deleted key must not be resurrected');

    // keys.set snapshot order: v1 then v2 fired back-to-back, v2 must win.
    const state = { creds: { v: 1 }, keys: { set: async () => {} } };
    const { saveCreds } = wrapAuthStateWithDbSync(uid, '/tmp', state, async () => {}, db, null);
    const s1 = saveCreds();
    state.creds = { v: 2 };
    const s2 = saveCreds();
    await Promise.all([s1, s2]);
    assert.equal(JSON.parse(decryptCredentialStrict(rows.get('creds.json'))).v, 2);

    // Clear queued after a sync must not be undone by that sync.
    const c1 = syncKeyFileToDb(uid, 'creds.json', JSON.stringify({ v: 3 }), db, null);
    const c2 = clearSessionFromDb(uid, db, null);
    await Promise.all([c1, c2]);
    assert.equal(rows.size, 0, 'clear must be final');
  } finally {
    if (prevKey === undefined) delete process.env.APP_KEY;
    else process.env.APP_KEY = prevKey;
  }
});
