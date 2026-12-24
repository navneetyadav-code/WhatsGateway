import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, mkdirSync, writeFileSync, rmSync } from 'node:fs';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { decryptCredentialStrict } from '../worker/crypto-helper.mjs';
import { backupSessionToDb, wrapAuthStateWithDbSync } from '../worker/auth-state-sync.mjs';

process.env.APP_KEY = 'test-auth-batching-key-32-chars!!';

// Fake db implementing the real SQL semantics the batched code relies on:
// whatsapp_auth_keys unique key (user_id, key_id) with ON DUPLICATE KEY
// upsert (single- and multi-row, applied in row order), user-scoped single
// and IN-list deletes, and the whatsapp_sessions storage_driver lookup.
// Every query is recorded for count/shape assertions. Mock data only.
function createBatchingMockDb({
  driver = 'database_encrypted',
  driverError = false,
  seed = [],
  failMultiRowInsert = false,
  failInDelete = false,
  failSingleKeyIds = new Set(),
} = {}) {
  const state = {
    rows: new Map(seed.map((r) => [`${r.user_id}:${r.key_id}`, r.value])),
    queries: [],
  };
  return {
    state,
    queriesMatching(substr) {
      return state.queries.filter((entry) => entry.sql.includes(substr));
    },
    async execute(sql, params = []) {
      const q = String(sql).replace(/\s+/g, ' ').trim();
      state.queries.push({ sql: q, params: [...params] });

      if (q.startsWith('SELECT storage_driver FROM whatsapp_sessions')) {
        if (driverError) throw new Error('Simulated driver lookup failure');
        return [[{ storage_driver: driver }]];
      }
      if (q.startsWith('INSERT INTO whatsapp_auth_keys')) {
        if (failMultiRowInsert && params.length > 3) {
          throw new Error('Simulated multi-row insert failure');
        }
        // (user_id, key_id, value) triples; last write wins per unique key.
        for (let i = 0; i + 2 < params.length; i += 3) {
          if (params.length === 3 && failSingleKeyIds.has(params[i + 1])) {
            throw new Error('Simulated single-row insert failure');
          }
          state.rows.set(`${params[i]}:${params[i + 1]}`, params[i + 2]);
        }
        return [{ affectedRows: params.length / 3 }];
      }
      if (q.startsWith('DELETE FROM whatsapp_auth_keys')) {
        if (q.includes('key_id IN (')) {
          if (failInDelete) throw new Error('Simulated IN-list delete failure');
          let affected = 0;
          for (const keyId of params.slice(1)) {
            if (state.rows.delete(`${params[0]}:${keyId}`)) affected++;
          }
          return [{ affectedRows: affected }];
        }
        if (q.includes('AND key_id = ?')) {
          return [{ affectedRows: state.rows.delete(`${params[0]}:${params[1]}`) ? 1 : 0 }];
        }
        let affected = 0;
        for (const key of [...state.rows.keys()]) {
          if (key.startsWith(`${params[0]}:`)) { state.rows.delete(key); affected++; }
        }
        return [{ affectedRows: affected }];
      }
      throw new Error(`Unhandled mock SQL: ${q}`);
    },
  };
}

function wrapKeys(uid, db) {
  const state = { creds: {}, keys: { set: async () => {} } };
  wrapAuthStateWithDbSync(uid, '/tmp', state, async () => {}, db, null);
  return state;
}

function setData(count, value = (i) => ({ v: i })) {
  const data = { 'pre-key': {} };
  for (let i = 0; i < count; i++) data['pre-key'][String(i)] = value(i);
  return data;
}

test('auth batching: empty keys.set batch issues no queries', async () => {
  const db = createBatchingMockDb();
  const state = wrapKeys(101, db);
  await state.keys.set({});
  await state.keys.set({ 'pre-key': {} });
  assert.equal(db.state.queries.length, 0);
});

test('auth batching: mixed set/delete resolves driver once and batches both writes', async () => {
  const seed = [];
  for (let i = 0; i < 20; i++) seed.push({ user_id: 102, key_id: `session-del${i}.json`, value: 'old' });
  seed.push({ user_id: 999, key_id: 'session-del0.json', value: 'other-tenant' });
  seed.push({ user_id: 999, key_id: 'pre-key-0.json', value: 'other-tenant' });
  const db = createBatchingMockDb({ seed });
  const state = wrapKeys(102, db);

  const data = setData(80);
  data.session = {};
  for (let i = 0; i < 20; i++) data.session[`del${i}`] = null;
  await state.keys.set(data);

  assert.equal(db.queriesMatching('SELECT storage_driver').length, 1, 'driver resolved once per batch');
  assert.equal(db.queriesMatching('INSERT INTO whatsapp_auth_keys').length, 1);
  const deletes = db.queriesMatching('DELETE FROM whatsapp_auth_keys');
  assert.equal(deletes.length, 1);
  assert.match(deletes[0].sql, /WHERE user_id = \? AND key_id IN \(/);
  assert.equal(deletes[0].params[0], 102);
  assert.equal(deletes[0].params.length, 21);

  const mine = [...db.state.rows.keys()].filter((k) => k.startsWith('102:'));
  assert.equal(mine.length, 80);
  assert.equal(JSON.parse(decryptCredentialStrict(db.state.rows.get('102:pre-key-42.json'))).v, 42);
  // Tenant isolation: the other user's identically named keys are untouched,
  // and every written row carries this user_id.
  assert.equal(db.state.rows.get('999:session-del0.json'), 'other-tenant');
  assert.equal(db.state.rows.get('999:pre-key-0.json'), 'other-tenant');
  const insert = db.queriesMatching('INSERT INTO whatsapp_auth_keys')[0];
  for (let i = 0; i < insert.params.length; i += 3) assert.equal(insert.params[i], 102);
});

test('auth batching: chunk boundaries at 100 rows for upserts and deletes', async () => {
  const db = createBatchingMockDb();
  const state = wrapKeys(103, db);
  await state.keys.set(setData(250));
  const inserts = db.queriesMatching('INSERT INTO whatsapp_auth_keys');
  assert.deepEqual(inserts.map((q) => q.params.length), [300, 300, 150]);
  assert.equal(db.queriesMatching('SELECT storage_driver').length, 1);
  assert.equal(db.state.rows.size, 250);

  const delData = { 'pre-key': {} };
  for (let i = 0; i < 250; i++) delData['pre-key'][String(i)] = null;
  await state.keys.set(delData);
  const deletes = db.queriesMatching('DELETE FROM whatsapp_auth_keys');
  assert.deepEqual(deletes.map((q) => q.params.length), [101, 101, 51]);
  assert.equal(db.state.rows.size, 0);
  // Delete-only batch: no driver lookup, as before.
  assert.equal(db.queriesMatching('SELECT storage_driver').length, 1);

  const db2 = createBatchingMockDb();
  const state2 = wrapKeys(104, db2);
  await state2.keys.set(setData(100));
  assert.equal(db2.queriesMatching('INSERT INTO whatsapp_auth_keys').length, 1, 'exactly one chunk at 100');
  await state2.keys.set(setData(101));
  assert.equal(db2.queriesMatching('INSERT INTO whatsapp_auth_keys').length, 3, '101 rows spill into a second chunk');
});

test('auth batching: duplicate keyIds in one batch keep last-write-wins', async () => {
  // 'pre-key' + '1' and 'pre' + 'key-1' both sanitise to 'pre-key-1.json'.
  const db = createBatchingMockDb();
  const state = wrapKeys(105, db);
  await state.keys.set({ 'pre-key': { 1: { v: 'first' } }, pre: { 'key-1': { v: 'second' } } });
  assert.equal(JSON.parse(decryptCredentialStrict(db.state.rows.get('105:pre-key-1.json'))).v, 'second');
  const insert = db.queriesMatching('INSERT INTO whatsapp_auth_keys')[0];
  assert.equal(insert.params.filter((p) => p === 'pre-key-1.json').length, 1, 'deduped to one row');

  // Set then delete of the same keyId ends deleted; delete then set ends set.
  await state.keys.set({ 'pre-key': { 1: { v: 'x' } }, pre: { 'key-1': null } });
  assert.equal(db.state.rows.has('105:pre-key-1.json'), false);
  await state.keys.set({ pre: { 'key-1': null }, 'pre-key': { 1: { v: 'back' } } });
  assert.equal(JSON.parse(decryptCredentialStrict(db.state.rows.get('105:pre-key-1.json'))).v, 'back');
});

test('auth batching: persistent_disk skips sets but deletes still run (old behaviour)', async () => {
  const db = createBatchingMockDb({
    driver: 'persistent_disk',
    seed: [{ user_id: 106, key_id: 'session-a.json', value: 'old' }],
  });
  const state = wrapKeys(106, db);
  await state.keys.set({ 'pre-key': { 1: { v: 1 } }, session: { a: null } });
  assert.equal(db.queriesMatching('INSERT INTO whatsapp_auth_keys').length, 0);
  assert.equal(db.state.rows.has('106:pre-key-1.json'), false);
  assert.equal(db.state.rows.has('106:session-a.json'), false);
});

test('auth batching: driver lookup failure skips sets, deletes still run, no throw', async () => {
  const db = createBatchingMockDb({
    driverError: true,
    seed: [{ user_id: 107, key_id: 'session-a.json', value: 'old' }],
  });
  const state = wrapKeys(107, db);
  await state.keys.set({ 'pre-key': { 1: { v: 1 } }, session: { a: null } });
  assert.equal(db.queriesMatching('SELECT storage_driver').length, 1);
  assert.equal(db.state.rows.has('107:pre-key-1.json'), false);
  assert.equal(db.state.rows.has('107:session-a.json'), false);
});

test('auth batching: failed upsert chunk falls back per key, only the bad key is lost', async () => {
  const db = createBatchingMockDb({
    failMultiRowInsert: true,
    failSingleKeyIds: new Set(['pre-key-3.json']),
  });
  const state = wrapKeys(108, db);
  await state.keys.set(setData(10));
  assert.equal(db.state.rows.size, 9);
  assert.equal(db.state.rows.has('108:pre-key-3.json'), false);
  assert.equal(db.queriesMatching('INSERT INTO whatsapp_auth_keys').length, 11, '1 chunk attempt + 10 single retries');
});

test('auth batching: failed IN-list delete falls back per key', async () => {
  const seed = [];
  for (let i = 0; i < 5; i++) seed.push({ user_id: 109, key_id: `session-${i}.json`, value: 'old' });
  const db = createBatchingMockDb({ seed, failInDelete: true });
  const state = wrapKeys(109, db);
  const data = { session: {} };
  for (let i = 0; i < 5; i++) data.session[String(i)] = null;
  await state.keys.set(data);
  assert.equal(db.state.rows.size, 0);
  assert.equal(db.queriesMatching('DELETE FROM whatsapp_auth_keys').length, 6, '1 IN attempt + 5 single retries');
});

test('auth batching: serialized Buffer values round-trip byte-identical', async () => {
  const db = createBatchingMockDb();
  const state = wrapKeys(110, db);
  await state.keys.set({ 'pre-key': { 1: { key: Buffer.from([1, 2, 3]) } } });
  assert.equal(
    decryptCredentialStrict(db.state.rows.get('110:pre-key-1.json')),
    '{"key":{"type":"Buffer","data":"AQID"}}'
  );
});

function makeAuthDir(uid, files) {
  const dir = mkdtempSync(join(tmpdir(), 'wa-auth-batch-'));
  const authDir = join(dir, `user_${uid}`);
  mkdirSync(authDir, { recursive: true });
  for (const [name, content] of Object.entries(files)) {
    writeFileSync(join(authDir, name), content, 'utf8');
  }
  return { dir, authDir };
}

test('auth batching: backup upserts in chunks, counts synced, skips empty files', async () => {
  const files = { 'creds.json': JSON.stringify({ registered: true }) };
  for (let i = 0; i < 249; i++) files[`session-${i}.json`] = JSON.stringify({ v: i });
  files['empty.json'] = '';
  const { dir, authDir } = makeAuthDir(111, files);
  try {
    const db = createBatchingMockDb();
    const synced = await backupSessionToDb(111, authDir, db, null);
    assert.equal(synced, 250);
    assert.equal(db.state.rows.size, 250);
    assert.equal(db.queriesMatching('SELECT storage_driver').length, 1);
    assert.equal(db.queriesMatching('INSERT INTO whatsapp_auth_keys').length, 3, '251 files in chunks of 100');
    assert.equal(decryptCredentialStrict(db.state.rows.get('111:session-42.json')), files['session-42.json']);
    assert.equal(db.state.rows.has('111:empty.json'), false);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});

test('auth batching: backup chunk failure falls back per file and count stays exact', async () => {
  const files = { 'creds.json': JSON.stringify({ registered: true }) };
  for (let i = 0; i < 4; i++) files[`session-${i}.json`] = JSON.stringify({ v: i });
  const { dir, authDir } = makeAuthDir(112, files);
  try {
    const db = createBatchingMockDb({
      failMultiRowInsert: true,
      failSingleKeyIds: new Set(['session-2.json']),
    });
    const synced = await backupSessionToDb(112, authDir, db, null);
    assert.equal(synced, 4);
    assert.equal(db.state.rows.size, 4);
    assert.equal(db.state.rows.has('112:session-2.json'), false);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});

test('auth batching: backup on persistent_disk writes nothing', async () => {
  const { dir, authDir } = makeAuthDir(113, { 'creds.json': JSON.stringify({ registered: true }) });
  try {
    const db = createBatchingMockDb({ driver: 'persistent_disk' });
    const synced = await backupSessionToDb(113, authDir, db, null);
    assert.equal(synced, 0);
    assert.equal(db.queriesMatching('INSERT INTO whatsapp_auth_keys').length, 0);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});
