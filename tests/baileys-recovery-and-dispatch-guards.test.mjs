import test from 'node:test';
import assert from 'node:assert/strict';
import { registerWorkerHttpRoutes } from '../worker/http-routes.mjs';
import { createBaileysHelpers, createMemoryCache } from '../worker/baileys-helpers.mjs';
import { createOutboundQueue } from '../worker/outbound-queue.mjs';
import { BOT_SUPERIOR_PRIORITY } from '../worker/queue-priority.mjs';

test('Phase 2.1 & 6: Direct send route enqueues at BOT_SUPERIOR_PRIORITY, triggers queue, and enforces suppression (403)', async () => {
  const routes = new Map();
  const fakeApp = {
    post(path, handler) { routes.set(`POST:${path}`, handler); },
    get(path, handler) { routes.set(`GET:${path}`, handler); },
  };
  let suppressed = false;
  const queries = [];
  let queueTriggered = false;

  registerWorkerHttpRoutes(fakeApp, {
    db: {
      async execute(sql, params = []) {
        queries.push({ sql: sql.replace(/\s+/g, ' ').trim(), params });
        if (sql.includes('INSERT INTO message_queue')) return [{ insertId: 401 }];
        return [{ affectedRows: 1 }];
      }
    },
    logger: { info() {}, warn() {}, error() {} },
    sessionDir: '.',
    sessions: new Map(),
    getSession: () => ({ userId: '3', state: 'connected', sock: { onWhatsApp: async () => [{ exists: true }] } }),
    updateSessionRecord: async () => {},
    startSession: async () => ({}),
    destroySocket: () => {},
    resolveJidToPhone: async (_u, r) => r,
    normalizeRecipient: (v) => ({ jid: `${v}@s.whatsapp.net`, normalizedTo: v, isGroup: false, isLid: false }),
    isRecipientSuppressedInDb: async () => suppressed,
    verifyRecipientLookup: async () => ({ exists: true, jid: '15550001111@s.whatsapp.net' }),
    wakeQueuePoller: () => {},
    processQueueOnce: async () => { queueTriggered = true; },
    safeErrorMessage: (e) => e.message,
  });

  const handler = routes.get('POST:/sessions/:userId/send');
  assert.ok(handler);

  // Suppressed recipient -> HTTP 403
  suppressed = true;
  let status403 = null;
  let body403 = null;
  await handler(
    { params: { userId: '3' }, body: { to: '15550001111', message: 'Hi' } },
    { status(c) { status403 = c; return { json(b) { body403 = b; } }; } }
  );
  assert.equal(status403, 403);
  assert.equal(body403.ok, false);

  // Active recipient -> HTTP 202 + queued at BOT_SUPERIOR_PRIORITY
  suppressed = false;
  let status202 = null;
  let body202 = null;
  await handler(
    { params: { userId: '3' }, body: { to: '15550001111', message: 'Hi' } },
    { status(c) { status202 = c; return { json(b) { body202 = b; } }; } }
  );
  assert.equal(status202, 202);
  assert.equal(body202.queueId, 401);
  const qIns = queries.find((q) => q.sql.startsWith('INSERT INTO message_queue'));
  assert.equal(qIns.params[qIns.params.length - 1], BOT_SUPERIOR_PRIORITY);
  await new Promise((r) => setImmediate(r));
  assert.equal(queueTriggered, true);
});

test('Phase 3 & 4: Baileys message store, bounded memory cache, and recipient lookup caching + transient resilience', async () => {
  const cache = createMemoryCache(2, 60_000);
  cache.set('a', 1);
  cache.set('b', 2);
  cache.set('c', 3); // evicts oldest ('a')
  assert.equal(cache.get('a'), undefined);
  assert.equal(cache.get('c'), 3);

  const dbRows = [];
  const helpers = createBaileysHelpers({
    db: {
      async execute(sql, params = []) {
        if (sql.includes('INSERT INTO baileys_message_store')) {
          dbRows.push(params);
        }
        return [[]];
      }
    },
    logger: { warn() {} },
    sessionDir: '.',
    defaultCountryCode: '1',
  });

  await helpers.storeBaileysMessage(1, '15550001111@s.whatsapp.net', 'm1', true, null, { conversation: 'Saved' });
  const got = await helpers.getBaileysMessage({ id: 'm1', remoteJid: '15550001111@s.whatsapp.net' });
  assert.deepEqual(got, { conversation: 'Saved' });
  assert.equal(dbRows.length, 1);

  // Recipient lookup caches hit & treats upstream error as transientError: true
  let rpcCalls = 0;
  const sockOk = { onWhatsApp: async () => { rpcCalls++; return [{ exists: true, jid: '15550001111@s.whatsapp.net' }]; } };
  const r1 = await helpers.verifyRecipientLookup(sockOk, '15550001111@s.whatsapp.net', '15550001111');
  const r2 = await helpers.verifyRecipientLookup(sockOk, '15550001111@s.whatsapp.net', '15550001111');
  assert.equal(r1.exists, true);
  assert.equal(r2.exists, true);
  assert.equal(rpcCalls, 1, 'Second lookup must hit cache');

  const sockErr = { onWhatsApp: async () => { throw new Error('network'); } };
  const rErr = await helpers.verifyRecipientLookup(sockErr, '15550009999@s.whatsapp.net', '15550009999');
  assert.equal(rErr.transientError, true);
  assert.equal(rErr.exists, true);
});

test('Phase 2.2: Dispatch boundary aborts cancelled jobs and paused/cancelled campaigns', async () => {
  let sendCalled = false;
  let mode = 'cancelled_msg';
  const updates = [];
  const db = {
    async execute(sql, params = []) {
      updates.push({ sql: sql.replace(/\s+/g, ' ').trim(), params });
      if (sql.includes('SELECT sleeping')) return [[{ sleeping: 0, auto_sleep_enabled: 0 }]];
      if (sql.includes('SELECT status FROM message_queue')) {
        return [[{ status: mode === 'cancelled_msg' ? 'cancelled' : 'processing' }]];
      }
      if (sql.includes('SELECT status FROM campaigns')) {
        return [[{ status: mode === 'cancelled_camp' ? 'cancelled' : 'paused' }]];
      }
      return [{ affectedRows: 1 }];
    }
  };
  const queue = createOutboundQueue({
    db,
    logger: { info() {}, warn() {}, error() {} },
    workerId: 'w-guard',
    sessions: new Map(),
    activeUserRunners: new Map(),
    getSession: (uid) => ({ userId: uid, state: 'connected', activeOperations: 0 }),
    updateSessionRecord: async () => {},
    startSession: async (uid) => ({ userId: uid, state: 'connected', sock: { sendMessage: async () => { sendCalled = true; } } }),
    destroySocket: () => {},
    resolveJidToPhone: async (_u, r) => r,
    normalizeRecipient: (v) => ({ jid: v, normalizedTo: v, isGroup: false, isLid: false }),
    isRecipientSuppressedInDb: async () => false,
    verifyRecipientLookup: async () => ({ exists: true }),
    generateDeterministicMessageId: (id) => `det-${id}`,
    storeBaileysMessage: async () => {},
    sendWebhook: async () => {},
    safelyCleanupAttachment: async () => {},
    cleanupExpiredLeases: async () => {},
    claimNextMessage: async () => null,
    sendDelayMs: 0,
  });

  await queue.sendQueuedMessage({ id: 1, user_id: 1, recipient: '15550001111', body: 'x', payload: '{}' });
  assert.equal(sendCalled, false);

  mode = 'cancelled_camp';
  await queue.sendQueuedMessage({ id: 2, user_id: 1, recipient: '15550001111', body: 'x', payload: JSON.stringify({ campaign_id: 9 }) });
  assert.equal(sendCalled, false);
  assert.ok(updates.some((u) => u.sql.includes('SET status = "cancelled"')));

  mode = 'paused_camp';
  await queue.sendQueuedMessage({ id: 3, user_id: 1, recipient: '15550001111', body: 'x', payload: JSON.stringify({ campaign_id: 9 }) });
  assert.equal(sendCalled, false);
  assert.ok(updates.some((u) => u.sql.includes('SET status = "queued"')));
});
