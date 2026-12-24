import test from 'node:test';
import assert from 'node:assert/strict';
import { createOutboundQueue } from '../worker/outbound-queue.mjs';
import { registerWorkerHttpRoutes } from '../worker/http-routes.mjs';

test('Auto-Sleep Behavioral: processQueueOnce verifies DB auto_sleep_enabled=0 before sleeping idle session', async () => {
  let destroyed = 0;
  let updatedRecord = 0;
  const session = {
    userId: '7',
    state: 'connected',
    sock: {},
    sleeping: false,
    autoSleepEnabled: true,
    autoSleepTimeoutSeconds: 15,
    lastActivityAt: Date.now() - 60000,
    activeOperations: 0,
  };
  const sessions = new Map([['7', session]]);

  let dbAutoSleepEnabled = 0;
  const db = {
    async execute(sql, params = []) {
      if (sql.includes("status IN ('queued', 'processing')")) return [[]];
      if (sql.includes('SELECT DISTINCT user_id FROM message_queue')) return [[]];
      if (sql.includes('auto_sleep_enabled, auto_sleep_timeout_seconds FROM whatsapp_sessions')) {
        // Batched IN-list settings read: one row per requested user id.
        return [params.map((id) => ({ user_id: id, auto_sleep_enabled: dbAutoSleepEnabled, auto_sleep_timeout_seconds: 15 }))];
      }
      if (sql.includes('FROM message_queue WHERE user_id = ?')) return [[]];
      return [{ affectedRows: 1 }];
    }
  };

  const queue = createOutboundQueue({
    db,
    logger: { info() {}, warn() {}, error() {} },
    workerId: 'w-sleep',
    sessions,
    activeUserRunners: new Map(),
    getSession: (uid) => sessions.get(uid),
    updateSessionRecord: async () => { updatedRecord++; },
    startSession: async () => session,
    destroySocket: () => { destroyed++; },
    resolveJidToPhone: async (_u, r) => r,
    normalizeRecipient: (v) => ({ jid: v, normalizedTo: v }),
    isRecipientSuppressedInDb: async () => false,
    verifyRecipientLookup: async () => ({ exists: true }),
    generateDeterministicMessageId: (id) => `det-${id}`,
    storeBaileysMessage: async () => {},
    sendWebhook: async () => {},
    safelyCleanupAttachment: async () => {},
    cleanupExpiredLeases: async () => {},
    claimNextMessage: async () => null,
  });

  // DB says disabled -> must NOT sleep
  await queue.processQueueOnce();
  assert.equal(session.sleeping, false);
  assert.equal(destroyed, 0);

  // DB says enabled -> must sleep after timeout
  dbAutoSleepEnabled = 1;
  session.autoSleepEnabled = true;
  await queue.processQueueOnce();
  assert.equal(session.sleeping, true);
  assert.equal(destroyed, 1);
  assert.equal(updatedRecord, 1);
});

test('Auto-Sleep Behavioral: POST /sessions/:userId/auto-sleep updates DB, clamps bounds, and wakes sleeping session when disabled', async () => {
  const routes = new Map();
  const fakeApp = {
    post(path, handler) { routes.set(`POST:${path}`, handler); },
    get(path, handler) { routes.set(`GET:${path}`, handler); },
  };
  const session = {
    userId: '7',
    state: 'idle',
    sleeping: true,
    wasSleeping: false,
    autoSleepEnabled: true,
    autoSleepTimeoutSeconds: 60,
    lastActivityAt: 0,
  };
  let startedUser = null;
  let dbParams = null;

  registerWorkerHttpRoutes(fakeApp, {
    db: {
      async execute(sql, params) {
        if (sql.includes('UPDATE whatsapp_sessions')) dbParams = params;
        return [{ affectedRows: 1 }];
      }
    },
    logger: { info() {}, warn() {}, error() {} },
    sessionDir: '.',
    sessions: new Map([['7', session]]),
    getSession: () => session,
    updateSessionRecord: async () => {},
    startSession: async (uid) => { startedUser = uid; return session; },
    destroySocket: () => {},
    resolveJidToPhone: async (_u, r) => r,
    normalizeRecipient: (v) => ({ jid: v, normalizedTo: v }),
    isRecipientSuppressedInDb: async () => false,
    verifyRecipientLookup: async () => ({ exists: true }),
    wakeQueuePoller: () => {},
    processQueueOnce: async () => {},
    safeErrorMessage: (e) => e.message,
  });

  const handler = routes.get('POST:/sessions/:userId/auto-sleep');
  assert.ok(handler);
  let resJson = null;
  await handler(
    { params: { userId: '7' }, body: { auto_sleep_enabled: false, auto_sleep_timeout_seconds: 5 } },
    { json(body) { resJson = body; } }
  );

  assert.equal(resJson.ok, true);
  assert.equal(resJson.auto_sleep_enabled, false);
  assert.equal(resJson.auto_sleep_timeout_seconds, 15, 'Timeout < 15s must clamp to 15s');
  assert.equal(session.sleeping, false);
  assert.equal(startedUser, '7');
  assert.deepEqual(dbParams, [0, 15, '7']);
});
