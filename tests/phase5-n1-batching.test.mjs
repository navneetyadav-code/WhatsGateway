import test from 'node:test';
import assert from 'node:assert/strict';
import { persistGroupsCache } from '../worker/http-routes.mjs';
import { loadRegisteredDbAuthUserIds } from '../worker/auth-state-sync.mjs';
import { createOutboundQueue } from '../worker/outbound-queue.mjs';

process.env.APP_KEY = process.env.APP_KEY || 'test-phase5-batching-key-32-chars!';

// ---------------------------------------------------------------------------
// Site 1: group sync upserts (worker/http-routes.mjs persistGroupsCache)
// ---------------------------------------------------------------------------

function makeGroup(i, overrides = {}) {
  return {
    id: `1203630000000${String(i).padStart(3, '0')}@g.us`,
    subject: `Group ${i}`,
    participants_count: i,
    is_admin: i % 2 === 0,
    announce: false,
    desc: `desc ${i}`,
    profile_picture: null,
    creation: '2023-11-14T22:13:20.000Z',
    ...overrides,
  };
}

// Fake db with real whatsapp_groups semantics: unique (user_id, group_jid)
// upsert applied in row order, user-scoped stale delete.
function makeGroupsDb({ failMultiRowInsert = false, failGroupIds = new Set(), seed = [] } = {}) {
  const rows = new Map(seed.map((r) => [`${r.user_id}:${r.group_jid}`, { ...r }]));
  const queries = [];
  return {
    rows,
    queries,
    async execute(sql, params = []) {
      const q = String(sql).replace(/\s+/g, ' ').trim();
      queries.push({ sql: q, params: [...params] });
      if (q.startsWith('SELECT group_jid FROM whatsapp_groups')) {
        const userId = params[0];
        return [[...rows.values()].filter((r) => String(r.user_id) === String(userId)).map((r) => ({ group_jid: r.group_jid }))];
      }
      if (q.startsWith('DELETE FROM whatsapp_groups')) {
        const userId = params[0];
        const stale = q.includes('group_jid IN') ? new Set(params.slice(1)) : null;
        for (const key of [...rows.keys()]) {
          const [uid, jid] = key.split(/:(.*)/s).filter(Boolean);
          if (String(uid) === String(userId) && (stale === null || stale.has(jid))) rows.delete(key);
        }
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith('INSERT INTO whatsapp_groups')) {
        const rowCount = params.length / 9;
        if (failMultiRowInsert && rowCount > 1) throw new Error('Simulated multi-row failure');
        for (let i = 0; i < params.length; i += 9) {
          const [user_id, group_jid, subject, participants_count, is_admin, announce, description, profile_picture, created_time] = params.slice(i, i + 9);
          if (rowCount === 1 && failGroupIds.has(group_jid)) throw new Error(`Simulated bad group ${group_jid}`);
          rows.set(`${user_id}:${group_jid}`, { user_id, group_jid, subject, participants_count, is_admin, announce, description, profile_picture, created_time });
        }
        return [{ affectedRows: rowCount }];
      }
      throw new Error(`Unhandled mock SQL: ${q}`);
    },
  };
}

test('phase5 site1: 100 groups persist in 1 delete + 2 chunked upserts, tenant-scoped', async () => {
  const db = makeGroupsDb({ seed: [
    { user_id: '7', group_jid: 'stale@g.us', subject: 'Stale' },
    { user_id: '8', group_jid: 'stale@g.us', subject: 'Other tenant stale' },
  ] });
  const groups = Array.from({ length: 100 }, (_, i) => makeGroup(i));
  await persistGroupsCache(db, '7', groups);
  assert.equal(db.queries.filter((q) => q.sql.startsWith('DELETE')).length, 1);
  assert.equal(db.queries.filter((q) => q.sql.startsWith('INSERT')).length, 2);
  assert.equal(db.rows.size, 101, '100 groups for user 7 + other tenant row untouched');
  assert.equal(db.rows.has('7:stale@g.us'), false, 'stale group deleted');
  assert.equal(db.rows.get('8:stale@g.us').subject, 'Other tenant stale');
  const g3 = db.rows.get(`7:${groups[3].id}`);
  assert.equal(g3.subject, 'Group 3');
  assert.equal(g3.participants_count, 3);
  assert.equal(g3.is_admin, 0);
  assert.equal(db.rows.get(`7:${groups[4].id}`).is_admin, 1);
  for (const q of db.queries) assert.ok(q.params.length <= 450, 'chunk params bounded');
});

test('phase5 site1: chunk boundaries 0/1/50/51 groups', async () => {
  for (const [count, expectedInserts] of [[0, 0], [1, 1], [50, 1], [51, 2]]) {
    const db = makeGroupsDb({ seed: [{ user_id: '7', group_jid: 'old@g.us', subject: 'Old' }] });
    await persistGroupsCache(db, '7', Array.from({ length: count }, (_, i) => makeGroup(i)));
    assert.equal(db.queries.filter((q) => q.sql.startsWith('INSERT')).length, expectedInserts, `${count} groups`);
    assert.equal(db.rows.size, count, `${count} groups stored, stale removed`);
  }
});

test('phase5 site1: duplicate group jid keeps last occurrence (input order)', async () => {
  const db = makeGroupsDb();
  await persistGroupsCache(db, '7', [makeGroup(1, { subject: 'First' }), makeGroup(2), makeGroup(1, { subject: 'Last' })]);
  assert.equal(db.rows.size, 2);
  assert.equal(db.rows.get(`7:${makeGroup(1).id}`).subject, 'Last');
});

test('phase5 site1: chunk failure falls back per-row, stops at first bad row like the old loop', async () => {
  const groups = Array.from({ length: 10 }, (_, i) => makeGroup(i));
  const db = makeGroupsDb({ failMultiRowInsert: true, failGroupIds: new Set([groups[4].id]) });
  await assert.rejects(() => persistGroupsCache(db, '7', groups), /Simulated bad group/);
  assert.equal(db.rows.size, 4, 'rows before the failure persist, failing row and later rows do not');
  assert.ok(db.rows.has(`7:${groups[3].id}`));
  assert.ok(!db.rows.has(`7:${groups[5].id}`));
});

test('phase5 site1: chunk failure with all rows individually fine persists everything', async () => {
  const db = makeGroupsDb({ failMultiRowInsert: true });
  await persistGroupsCache(db, '7', Array.from({ length: 60 }, (_, i) => makeGroup(i)));
  assert.equal(db.rows.size, 60);
});

// ---------------------------------------------------------------------------
// Site 2: startup registered-auth lookup (worker/auth-state-sync.mjs)
// ---------------------------------------------------------------------------

test('phase5 site2: 50 users resolve in one IN query, duplicates and empty handled', async () => {
  const queries = [];
  const withCreds = new Set([1, 3, 5, 50]);
  const db = {
    async execute(sql, params = []) {
      queries.push({ sql, params: [...params] });
      assert.match(sql, /key_id = 'creds\.json'/);
      return [params.filter((id) => withCreds.has(Number(id))).map((id) => ({ user_id: Number(id) }))];
    },
  };
  const result = await loadRegisteredDbAuthUserIds([...Array.from({ length: 50 }, (_, i) => String(i + 1)), '1', '3'], db);
  assert.deepEqual([...result].sort(), ['1', '3', '5', '50']);
  assert.equal(queries.length, 1);
  assert.equal(queries[0].params.length, 50, 'ids deduped before binding');

  const empty = await loadRegisteredDbAuthUserIds([], db);
  assert.equal(empty.size, 0);
  assert.equal(queries.length, 1, 'empty input issues no query');
});

test('phase5 site2: chunk boundary at 500 and failed chunk fails closed per chunk', async () => {
  let call = 0;
  const db = {
    async execute(sql, params = []) {
      call++;
      if (call === 1) throw new Error('Simulated chunk failure');
      return [params.map((id) => ({ user_id: Number(id) }))];
    },
  };
  const ids = Array.from({ length: 501 }, (_, i) => String(i + 1));
  const result = await loadRegisteredDbAuthUserIds(ids, db);
  assert.equal(call, 2, '501 ids => 2 chunk queries');
  assert.deepEqual([...result], ['501'], 'failed first chunk resolves to no-auth, second chunk still resolves');
});

// ---------------------------------------------------------------------------
// Sites 3+4: outbound idle sleep checks (worker/outbound-queue.mjs)
// ---------------------------------------------------------------------------

function makeSleepHarness({ sessionCount = 20, dbSettings = null, activeUserIds = new Set(), failBatchedSettings = false, failBatchedActive = false, failPerSessionActiveFor = null } = {}) {
  const sessions = new Map();
  for (let i = 1; i <= sessionCount; i++) {
    sessions.set(String(i), {
      userId: String(i), state: 'connected', sock: {}, sleeping: false, phone: '91',
      autoSleepEnabled: true, autoSleepTimeoutSeconds: 15,
      lastActivityAt: Date.now() - 60000, activeOperations: 0,
    });
  }
  const queries = [];
  const db = {
    async execute(sql, params = []) {
      const q = String(sql).replace(/\s+/g, ' ');
      queries.push({ sql: q, params: [...params] });
      if (q.includes("status IN ('queued', 'processing')")) {
        if (q.includes('user_id IN (')) {
          if (failBatchedActive) throw new Error('Simulated batched active failure');
          return [params.filter((id) => activeUserIds.has(String(id))).map((id) => ({ user_id: Number(id) }))];
        }
        if (failPerSessionActiveFor === String(params[0])) throw new Error('Simulated per-session active failure');
        return [activeUserIds.has(String(params[0])) ? [{ id: 1 }] : []];
      }
      if (q.includes('SELECT DISTINCT user_id FROM message_queue')) return [[]];
      if (q.includes('FROM whatsapp_sessions')) {
        if (q.includes('user_id IN (')) {
          if (failBatchedSettings) throw new Error('Simulated batched settings failure');
          return [params.map((id) => ({ user_id: Number(id), ...(dbSettings?.(String(id)) ?? { auto_sleep_enabled: 1, auto_sleep_timeout_seconds: 15 }) }))];
        }
        const s = dbSettings?.(String(params[0])) ?? { auto_sleep_enabled: 1, auto_sleep_timeout_seconds: 15 };
        return [[s]];
      }
      return [{ affectedRows: 1 }];
    },
  };
  let destroyed = 0;
  let updated = 0;
  const queue = createOutboundQueue({
    db, logger: { info() {}, warn() {}, error() {} }, workerId: 'test', sessions,
    activeUserRunners: new Map(), getSession: (uid) => sessions.get(uid),
    updateSessionRecord: async () => { updated++; }, startSession: async () => null,
    destroySocket: () => { destroyed++; }, resolveJidToPhone: async (_u, r) => r,
    normalizeRecipient: (v) => ({ jid: v, normalizedTo: v }), isRecipientSuppressedInDb: async () => false,
    verifyRecipientLookup: async () => ({ exists: true }), generateDeterministicMessageId: (id) => `d-${id}`,
    storeBaileysMessage: async () => {}, sendWebhook: async () => {}, safelyCleanupAttachment: async () => {},
    cleanupExpiredLeases: async () => {}, claimNextMessage: async () => null,
  });
  return { sessions, queries, queue, counts: () => ({ destroyed, updated }) };
}

test('phase5 sites3+4: 20 idle sessions checked with 1 settings + 1 active-queue query, all sleep', async () => {
  const h = makeSleepHarness();
  await h.queue.processQueueOnce();
  assert.equal(h.queries.filter((q) => q.sql.includes('FROM whatsapp_sessions')).length, 1);
  assert.equal(h.queries.filter((q) => q.sql.includes("status IN ('queued', 'processing')")).length, 1);
  assert.deepEqual(h.counts(), { destroyed: 20, updated: 20 });
  assert.ok([...h.sessions.values()].every((s) => s.sleeping));
});

test('phase5 sites3+4: DB-disabled and queued sessions do not sleep; active check only for enabled', async () => {
  const h = makeSleepHarness({
    dbSettings: (id) => ({ auto_sleep_enabled: id === '1' ? 0 : 1, auto_sleep_timeout_seconds: 15 }),
    activeUserIds: new Set(['2']),
  });
  const before = h.sessions.get('2').lastActivityAt;
  await h.queue.processQueueOnce();
  assert.equal(h.sessions.get('1').sleeping, false, 'DB-disabled session stays awake');
  assert.equal(h.sessions.get('1').autoSleepEnabled, false, 'in-memory setting refreshed from DB');
  assert.equal(h.sessions.get('2').sleeping, false, 'queued session stays awake');
  assert.ok(h.sessions.get('2').lastActivityAt > before, 'queued session activity refreshed');
  assert.equal(h.counts().destroyed, 18);
  const activeQuery = h.queries.find((q) => q.sql.includes("status IN ('queued', 'processing')"));
  assert.ok(!activeQuery.params.map(String).includes('1'), 'disabled session excluded from active-queue check');
});

test('phase5 sites3+4: non-candidates issue no sleep-check queries', async () => {
  const h = makeSleepHarness({ sessionCount: 3 });
  h.sessions.get('1').lastActivityAt = Date.now(); // not idle-expired
  h.sessions.get('2').autoSleepEnabled = false;
  h.sessions.get('3').activeOperations = 1;
  await h.queue.processQueueOnce();
  assert.equal(h.queries.filter((q) => q.sql.includes('FROM whatsapp_sessions')).length, 0);
  assert.equal(h.queries.filter((q) => q.sql.includes("status IN ('queued', 'processing')")).length, 0);
  assert.equal(h.counts().destroyed, 0);
});

test('phase5 sites3+4: batched settings failure falls back to per-session reads', async () => {
  const h = makeSleepHarness({
    sessionCount: 3,
    failBatchedSettings: true,
    dbSettings: (id) => ({ auto_sleep_enabled: id === '2' ? 0 : 1, auto_sleep_timeout_seconds: 15 }),
  });
  await h.queue.processQueueOnce();
  assert.equal(h.sessions.get('2').sleeping, false);
  assert.equal(h.counts().destroyed, 2);
});

test('phase5 sites3+4: batched active failure falls back per-session and failure propagates after earlier sleeps', async () => {
  const h = makeSleepHarness({ sessionCount: 3, failBatchedActive: true, failPerSessionActiveFor: '2' });
  await assert.rejects(() => h.queue.processQueueOnce(), /per-session active failure/);
  assert.equal(h.sessions.get('1').sleeping, true, 'session before the failure already slept, as in the old loop');
  assert.equal(h.sessions.get('3').sleeping, false, 'later sessions not processed after propagation');
});
