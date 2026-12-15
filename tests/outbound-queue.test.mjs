import test from 'node:test';
import assert from 'node:assert/strict';
import { createOutboundQueue } from '../worker/outbound-queue.mjs';

test('createOutboundQueue marks sent messages, triggers webhook, and adjusts polling cadence', async () => {
  const executed = [];
  const webhooks = [];
  const db = {
    async execute(sql, params = []) {
      executed.push({ sql: sql.trim(), params });
      if (sql.includes('SELECT DISTINCT user_id FROM message_queue')) {
        return [[]];
      }
      return [{ affectedRows: 1 }];
    }
  };
  const logger = { info() {}, warn() {}, error() {} };
  const sessions = new Map();
  const activeUserRunners = new Map();

  const queue = createOutboundQueue({
    db,
    logger,
    workerId: 'w-test',
    sessions,
    activeUserRunners,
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
    queuePollActiveMs: 1000,
    queuePollIdleMs: 5000,
  });

  await queue.markMessageSent(
    { id: 101, user_id: 5, body: 'Hello world', payload: null },
    { key: { id: 'wa-101' } },
    '919999999999'
  );

  assert.equal(webhooks.length, 1);
  assert.equal(webhooks[0].payload.event, 'message.sent');
  assert.equal(webhooks[0].payload.provider_message_id, 'wa-101');
  assert.ok(executed.some(q => q.sql.includes("INSERT INTO message_logs")));

  await queue.processQueueOnce();
  assert.equal(queue.getCurrentQueuePollMs(), 5000);
});
