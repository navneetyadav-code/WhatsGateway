import test from 'node:test';
import assert from 'node:assert/strict';
import { createOutboundQueue } from '../worker/outbound-queue.mjs';
import { createWebhookDispatcher } from '../worker/webhook-dispatcher.mjs';
import { releaseMessageToQueue } from '../worker/queue-sender.mjs';

function makeQueue(db, webhooks) {
  return createOutboundQueue({
    db,
    logger: { info() {}, warn() {}, error() {} },
    workerId: 'w-owner',
    sessions: new Map(),
    activeUserRunners: new Map(),
    getSession: (uid) => ({ userId: uid, state: 'connected', activeOperations: 0 }),
    updateSessionRecord: async () => {},
    startSession: async (uid) => ({ userId: uid, state: 'connected', sock: {} }),
    destroySocket: () => {},
    resolveJidToPhone: async (_u, r) => r,
    normalizeRecipient: (v) => ({ jid: `${v}@s.whatsapp.net`, normalizedTo: v, isGroup: false, isLid: false }),
    isRecipientSuppressedInDb: async () => false,
    verifyRecipientLookup: async () => ({ exists: true }),
    generateDeterministicMessageId: (id) => `det-${id}`,
    storeBaileysMessage: async () => {},
    sendWebhook: async (userId, payload) => { webhooks.push({ userId, payload }); },
    safelyCleanupAttachment: async () => {},
    cleanupExpiredLeases: async () => {},
    claimNextMessage: async () => null,
  });
}

test('stale message owner: sent/failed completions fenced out, no side effects', async () => {
  const executed = [];
  const webhooks = [];
  // Every fenced UPDATE affects 0 rows (another worker owns the claim).
  const db = { async execute(sql, params = []) { executed.push({ sql, params }); return [{ affectedRows: 0 }]; } };
  const queue = makeQueue(db, webhooks);

  const sent = await queue.markMessageSent(
    { id: 1, user_id: 5, body: 'hi', payload: null, locked_by: 'w-stale' },
    { key: { id: 'wa-1' } },
    '15550001111'
  );
  assert.equal(sent, false);
  assert.match(executed[0].sql, /status = 'processing' AND locked_by = \?/);
  assert.equal(executed[0].params.at(-1), 'w-stale');
  assert.ok(!executed.some((q) => q.sql.includes('INSERT INTO message_logs')), 'no message log from stale owner');
  assert.equal(webhooks.length, 0, 'no webhook from stale owner');

  const failed = await queue.markMessageFailed(
    { id: 2, user_id: 5, body: 'hi', recipient: '15550001111', attempts: 3, max_attempts: 3, payload: null, locked_by: 'w-stale' },
    'boom',
    '15550001111'
  );
  assert.equal(failed, false);
  assert.ok(!executed.some((q) => q.sql.includes('INSERT INTO message_logs')), 'no failure log from stale owner');
  assert.equal(webhooks.length, 0);
});

test('claim owner: completions land and side effects run once', async () => {
  const executed = [];
  const webhooks = [];
  const db = { async execute(sql, params = []) { executed.push({ sql, params }); return [{ affectedRows: 1 }]; } };
  const queue = makeQueue(db, webhooks);
  const sent = await queue.markMessageSent(
    { id: 3, user_id: 5, body: 'hi', payload: null, locked_by: 'w-owner' },
    { key: { id: 'wa-3' } },
    '15550001111'
  );
  assert.equal(sent, true);
  assert.equal(webhooks.length, 1);
  assert.ok(executed.some((q) => q.sql.includes('INSERT INTO message_logs')));
});

test('release without claim owner is a no-op (fenced fallback)', async () => {
  let calls = 0;
  const db = { async execute() { calls++; return [{ affectedRows: 1 }]; } };
  assert.equal(await releaseMessageToQueue({ db }, { id: 9 }), false);
  assert.equal(calls, 0, 'no unfenced UPDATE issued');
  assert.equal(await releaseMessageToQueue({ db }, { id: 9, locked_by: 'w1' }), true);
  assert.equal(calls, 1);
});

test('stale webhook owner: completion fenced out, no delivery record', async () => {
  const executed = [];
  const db = {
    async execute(sql, params = []) {
      executed.push({ sql: String(sql), params });
      if (String(sql).includes('FROM webhooks')) {
        return [[{ id: 7, user_id: 5, target_url: 'https://example.com/hook', secret: null, secret_alt: null, enabled: 1, format: 'gateway' }]];
      }
      return [{ affectedRows: 0 }]; // fenced out
    },
  };
  const dispatcher = createWebhookDispatcher({
    db,
    logger: { info() {}, warn() {}, error() {} },
    workerId: 'w-owner',
    fetchImpl: async () => ({ ok: true, status: 200, statusText: 'OK' }),
  });
  const fenced = await dispatcher.deliverWebhookJob({
    id: 11, user_id: 5, event_id: 'evt_11', event: 'message.sent',
    payload: JSON.stringify({ event: 'message.sent', message_id: 1 }),
    attempts: 0, max_attempts: 5, locked_by: 'w-stale',
  });
  assert.equal(fenced, false);
  const update = executed.find((q) => q.sql.includes('UPDATE webhook_queue'));
  assert.match(update.sql, /status = 'processing' AND locked_by = \?/);
  assert.equal(update.params.at(-1), 'w-stale');
  assert.ok(!executed.some((q) => q.sql.includes('INSERT INTO webhook_deliveries')), 'no delivery record from stale owner');
});
