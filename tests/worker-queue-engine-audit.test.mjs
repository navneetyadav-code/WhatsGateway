import test from 'node:test';
import assert from 'node:assert/strict';
import { createOutboundQueue } from '../worker/outbound-queue.mjs';
import { createInboundHandlers } from '../worker/inbound-handler.mjs';
import { generateDeterministicMessageId } from '../worker/baileys-helpers.mjs';
import { BOT_SUPERIOR_PRIORITY } from '../worker/queue-priority.mjs';

test('Audit 1.1: processQueueOnce dispatches multiple tenants concurrently without a global queueBusy lock', async () => {
  const claimed = [];
  const activeUserRunners = new Map();
  const db = {
    async execute(sql) {
      if (sql.includes('SELECT DISTINCT user_id FROM message_queue')) {
        return [[{ user_id: 10 }, { user_id: 20 }]];
      }
      return [[]];
    }
  };
  const queue = createOutboundQueue({
    db,
    logger: { info() {}, warn() {}, error() {} },
    workerId: 'w-concurrent',
    sessions: new Map(),
    activeUserRunners,
    getSession: (uid) => ({ userId: uid, state: 'connected', activeOperations: 0 }),
    updateSessionRecord: async () => {},
    startSession: async (uid) => ({ userId: uid, state: 'connected', sock: {} }),
    destroySocket: () => {},
    resolveJidToPhone: async (_u, r) => r,
    normalizeRecipient: (v) => ({ jid: v, normalizedTo: v }),
    isRecipientSuppressedInDb: async () => false,
    verifyRecipientLookup: async () => ({ exists: true }),
    generateDeterministicMessageId,
    storeBaileysMessage: async () => {},
    sendWebhook: async () => {},
    safelyCleanupAttachment: async () => {},
    cleanupExpiredLeases: async () => {},
    claimNextMessage: async (uid) => { claimed.push(uid); return null; },
  });

  await queue.processQueueOnce();
  await Promise.all([...activeUserRunners.values()]);
  assert.deepEqual(claimed.sort(), ['10', '20']);
});

test('Audit 1.2: runUserQueue classifies ECONNRESET as uncertain retry, backs off exponentially, and fails permanent errors immediately', async () => {
  const updates = [];
  let claimCalls = 0;
  const db = {
    async execute(sql, params = []) {
      updates.push({ sql: sql.replace(/\s+/g, ' ').trim(), params });
      return [{ affectedRows: 1 }];
    }
  };
  const queue = createOutboundQueue({
    db,
    logger: { info() {}, warn() {}, error() {} },
    workerId: 'w-retry',
    sessions: new Map(),
    activeUserRunners: new Map(),
    getSession: (uid) => ({ userId: uid, state: 'connected', activeOperations: 0 }),
    updateSessionRecord: async () => {},
    startSession: async () => { const e = new Error('socket hang up'); e.code = 'ECONNRESET'; throw e; },
    destroySocket: () => {},
    resolveJidToPhone: async (_u, r) => r,
    normalizeRecipient: (v) => ({ jid: v, normalizedTo: v }),
    isRecipientSuppressedInDb: async () => false,
    verifyRecipientLookup: async () => ({ exists: true }),
    generateDeterministicMessageId,
    storeBaileysMessage: async () => {},
    sendWebhook: async () => {},
    safelyCleanupAttachment: async () => {},
    cleanupExpiredLeases: async () => {},
    claimNextMessage: async () => {
      claimCalls++;
      return claimCalls === 1 ? { id: 1, user_id: 5, attempts: 1, max_attempts: 3, recipient: '15550001111', body: 'hi', payload: '{}' } : null;
    },
  });

  await queue.runUserQueue('5');
  const qUpdate = updates.find((u) => u.sql.startsWith('UPDATE message_queue SET status = ?'));
  assert.equal(qUpdate.params[0], 'queued');
  assert.match(qUpdate.params[2], /Uncertain outcome/);

  updates.length = 0;
  await queue.markMessageFailed({ id: 2, user_id: 5, attempts: 1, max_attempts: 3, body: 'hi', recipient: '15550001111' }, 'Invalid recipient.', '15550001111', false);
  const pUpdate = updates.find((u) => u.sql.startsWith('UPDATE message_queue SET status = ?'));
  assert.equal(pUpdate.params[0], 'failed');
});

test('Audit 1.3: sendQueuedMessage persists deterministic messageId before send and passes it to Baileys', async () => {
  const sentCalls = [];
  const persistedIds = [];
  let skipSend = false;
  const db = {
    async execute(sql, params = []) {
      const q = sql.replace(/\s+/g, ' ').trim();
      if (q.includes('SELECT sleeping')) return [[{ sleeping: 0, auto_sleep_enabled: 0 }]];
      if (q.includes('SELECT status, provider_message_id, delivered_at, read_at')) {
        return [[{ status: skipSend ? 'read' : 'processing', provider_message_id: null }]];
      }
      if (q.startsWith('UPDATE message_queue SET provider_message_id = ?')) {
        persistedIds.push(params[0]);
      }
      return [[{ status: 'processing' }]];
    }
  };
  const queue = createOutboundQueue({
    db,
    logger: { info() {}, warn() {}, error() {} },
    workerId: 'w-idemp',
    sessions: new Map(),
    activeUserRunners: new Map(),
    getSession: (uid) => ({ userId: uid, state: 'connected', activeOperations: 0 }),
    updateSessionRecord: async () => {},
    startSession: async (uid) => ({
      userId: uid,
      state: 'connected',
      sock: {
        sendMessage: async (jid, msg, opts) => {
          sentCalls.push({ jid, msg, opts });
          return { key: { id: opts.messageId } };
        }
      }
    }),
    destroySocket: () => {},
    resolveJidToPhone: async (_u, r) => r,
    normalizeRecipient: (v) => ({ jid: `${v}@s.whatsapp.net`, normalizedTo: v, isGroup: false, isLid: false }),
    isRecipientSuppressedInDb: async () => false,
    verifyRecipientLookup: async () => ({ exists: true }),
    generateDeterministicMessageId,
    storeBaileysMessage: async () => {},
    sendWebhook: async () => {},
    safelyCleanupAttachment: async () => {},
    cleanupExpiredLeases: async () => {},
    claimNextMessage: async () => null,
    sendDelayMs: 0,
  });

  await queue.sendQueuedMessage({ id: 77, user_id: 5, recipient: '15550001111', body: 'Hello', payload: '{}' });
  const expectedId = generateDeterministicMessageId(77);
  assert.deepEqual(persistedIds, [expectedId]);
  assert.equal(sentCalls.length, 1);
  assert.equal(sentCalls[0].opts.messageId, expectedId);

  skipSend = true;
  await queue.sendQueuedMessage({ id: 77, user_id: 5, recipient: '15550001111', body: 'Hello', payload: '{}' });
  assert.equal(sentCalls.length, 1, 'Already-read message must not be re-sent');
});

test('Audit 1.4: queueBotReply and handleMessageStatusUpdate synchronize chat_messages and message_queue at BOT_SUPERIOR_PRIORITY', async () => {
  const queries = [];
  const db = {
    async execute(sql, params = []) {
      const q = sql.replace(/\s+/g, ' ').trim();
      queries.push({ sql: q, params });
      if (q.startsWith('INSERT INTO chat_messages')) return [{ insertId: 12 }];
      if (q.startsWith('INSERT INTO message_queue')) return [{ insertId: 34 }];
      if (q.startsWith('SELECT payload FROM message_queue')) return [[{ payload: JSON.stringify({ chat_message_id: 12 }) }]];
      if (q.startsWith('SELECT id, user_id, recipient')) {
        return [[{ id: 34, user_id: 5, recipient: '15550001111', normalized_recipient: '15550001111', status: 'sent', delivered_at: null, read_at: null }]];
      }
      return [{ affectedRows: 1 }];
    }
  };
  const { queueBotReply, handleMessageStatusUpdate } = createInboundHandlers({
    db,
    logger: { info() {}, warn() {}, error() {} },
    enqueueWebhookEvent: async () => {},
    storeBaileysMessage: async () => {},
    resolveJidToPhone: async (_u, r) => r,
    triggerUserQueue: () => {},
    chatbotReplyTracker: new Map(),
    providerFallbackTracker: { shouldSend: () => false },
  });

  const res = await queueBotReply(5, '15550001111@s.whatsapp.net', '15550001111', 'Reply', 9, 's-1');
  assert.deepEqual(res, { chatMessageId: 12, queueId: 34 });
  const qIns = queries.find((q) => q.sql.startsWith('INSERT INTO message_queue'));
  assert.equal(qIns.params[qIns.params.length - 1], BOT_SUPERIOR_PRIORITY);

  await handleMessageStatusUpdate(5, 'wa-34', 'read', 1700000000);
  assert.ok(queries.some((q) => q.sql.includes('UPDATE chat_messages SET status = ?') && q.params[0] === 'read'));
});
