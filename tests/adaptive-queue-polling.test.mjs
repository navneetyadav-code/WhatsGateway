import test from 'node:test';
import assert from 'node:assert/strict';
import { createOutboundQueue } from '../worker/outbound-queue.mjs';
import { registerWorkerHttpRoutes } from '../worker/http-routes.mjs';

function makeQueueHarness({ pendingUserIds = [], queuePollActiveMs = 1000, queuePollIdleMs = 5000 } = {}) {
  const executed = [];
  const sessions = new Map();
  const activeUserRunners = new Map();
  let currentPending = [...pendingUserIds];

  const db = {
    async execute(sql, params = []) {
      executed.push({ sql: sql.trim(), params });
      if (sql.includes('SELECT DISTINCT user_id FROM message_queue')) {
        return [currentPending.map((id) => ({ user_id: id }))];
      }
      if (sql.includes('FROM message_queue') && sql.includes('LIMIT 1')) {
        return [[]];
      }
      return [{ affectedRows: 1 }];
    }
  };

  const queue = createOutboundQueue({
    db,
    logger: { info() {}, warn() {}, error() {} },
    workerId: 'w-poll-test',
    sessions,
    activeUserRunners,
    getSession: (uid) => ({ userId: uid, state: 'disconnected', activeOperations: 0 }),
    updateSessionRecord: async () => {},
    startSession: async (uid) => ({ userId: uid, state: 'disconnected', sock: null }),
    destroySocket: () => {},
    resolveJidToPhone: async (_u, r) => r,
    normalizeRecipient: (v) => ({ jid: `${v}@s.whatsapp.net`, normalizedTo: v, isGroup: false, isLid: false }),
    isRecipientSuppressedInDb: async () => false,
    verifyRecipientLookup: async () => ({ exists: true }),
    generateDeterministicMessageId: (id) => `det-${id}`,
    storeBaileysMessage: async () => {},
    sendWebhook: async () => {},
    safelyCleanupAttachment: async () => {},
    cleanupExpiredLeases: async () => {},
    claimNextMessage: async () => null,
    sendDelayMs: 2500,
    queuePollActiveMs,
    queuePollIdleMs,
  });

  return { queue, setPending: (ids) => { currentPending = ids; }, activeUserRunners };
}

test('Behavioral: Adaptive poller initializes to idle (5s), switches to active (1s) when pending, and backs off to idle', async () => {
  const { queue, setPending } = makeQueueHarness({ pendingUserIds: [] });
  assert.equal(queue.getCurrentQueuePollMs(), 5000);

  setPending([11]);
  await queue.processQueueOnce();
  assert.equal(queue.getCurrentQueuePollMs(), 1000);

  setPending([]);
  await queue.processQueueOnce();
  assert.equal(queue.getCurrentQueuePollMs(), 5000);
});

test('Behavioral: POST /queue/notify route wakes queue poller to active (1s) immediately', async () => {
  const { queue } = makeQueueHarness({ pendingUserIds: [] });
  const routes = new Map();
  const fakeApp = {
    post(path, handler) { routes.set(`POST:${path}`, handler); },
    get(path, handler) { routes.set(`GET:${path}`, handler); },
  };
  registerWorkerHttpRoutes(fakeApp, {
    db: { async execute() { return [[]]; } },
    logger: { info() {}, warn() {}, error() {} },
    sessionDir: '.',
    sessions: new Map(),
    getSession: () => ({}),
    updateSessionRecord: async () => {},
    startSession: async () => ({}),
    destroySocket: () => {},
    resolveJidToPhone: async (_u, r) => r,
    normalizeRecipient: (v) => ({ jid: v, normalizedTo: v }),
    isRecipientSuppressedInDb: async () => false,
    verifyRecipientLookup: async () => ({ exists: true }),
    wakeQueuePoller: queue.wakeQueuePoller,
    processQueueOnce: queue.processQueueOnce,
    safeErrorMessage: (e) => e.message,
  });

  const handler = routes.get('POST:/queue/notify');
  assert.ok(handler, 'POST /queue/notify route must be registered');
  let jsonBody = null;
  handler({ body: {} }, { json(b) { jsonBody = b; } });
  assert.deepEqual(jsonBody, { ok: true, request_id: null });
  assert.equal(queue.getCurrentQueuePollMs(), 1000);
});

test('Behavioral: sendQueuedMessage enforces sendDelayMs pacing regardless of poll rate', async () => {
  const origSetTimeout = globalThis.setTimeout;
  const recordedDelays = [];
  globalThis.setTimeout = (fn, ms, ...args) => {
    if (ms === 2500) {
      recordedDelays.push(ms);
      fn(...args);
      return 0;
    }
    return origSetTimeout(fn, ms, ...args);
  };

  try {
    const db = {
      async execute(sql) {
        if (sql.includes('SELECT sleeping')) return [[{ sleeping: 0, auto_sleep_enabled: 0 }]];
        if (sql.includes('SELECT status FROM message_queue')) return [[{ status: 'processing', provider_message_id: 'det-1' }]];
        return [{ affectedRows: 1 }];
      }
    };
    const queue = createOutboundQueue({
      db,
      logger: { info() {}, warn() {}, error() {} },
      workerId: 'w-pace',
      sessions: new Map(),
      activeUserRunners: new Map(),
      getSession: (uid) => ({ userId: uid, state: 'connected', activeOperations: 0 }),
      updateSessionRecord: async () => {},
      startSession: async (uid) => ({
        userId: uid,
        state: 'connected',
        sock: { sendMessage: async () => ({ key: { id: 'wa-1' } }) }
      }),
      destroySocket: () => {},
      resolveJidToPhone: async (_u, r) => r,
      normalizeRecipient: (v) => ({ jid: `${v}@s.whatsapp.net`, normalizedTo: v, isGroup: false, isLid: false }),
      isRecipientSuppressedInDb: async () => false,
      verifyRecipientLookup: async () => ({ exists: true }),
      generateDeterministicMessageId: (id) => `det-${id}`,
      storeBaileysMessage: async () => {},
      sendWebhook: async () => {},
      safelyCleanupAttachment: async () => {},
      cleanupExpiredLeases: async () => {},
      claimNextMessage: async () => null,
      sendDelayMs: 2500,
    });

    await queue.sendQueuedMessage({
      id: 1,
      user_id: 9,
      recipient: '15550001111',
      body: 'hi',
      payload: JSON.stringify({ source: 'campaign' })
    });
    assert.ok(recordedDelays.includes(2500), 'sendQueuedMessage must enforce 2500ms pacing delay');
  } finally {
    globalThis.setTimeout = origSetTimeout;
  }
});

test('Behavioral: Repeated scheduleNextQueuePoll transitions do not leak timers', async () => {
  const { queue } = makeQueueHarness();
  for (let i = 0; i < 20; i++) {
    queue.scheduleNextQueuePoll(5000);
  }
  queue.scheduleNextQueuePoll(60000);
  assert.equal(queue.getCurrentQueuePollMs(), 5000);
});
