import test from 'node:test';
import assert from 'node:assert/strict';
import { createOutboundQueue } from '../worker/outbound-queue.mjs';
import { generateDeterministicMessageId } from '../worker/baileys-helpers.mjs';
import { cleanupExpiredLeases as cleanupExpiredLeasesWithDeps } from '../worker/queue-sender.mjs';
import { createInboundHandlers } from '../worker/inbound-handler.mjs';

test('Safeguard 1 & 2: generateDeterministicMessageId is deterministic and sendQueuedMessage persists it before sending', async () => {
  const idA = generateDeterministicMessageId(91);
  const idB = generateDeterministicMessageId(91);
  assert.equal(idA, idB);
  assert.ok(idA.startsWith('3EB0'));

  const queries = [];
  const sentOpts = [];
  const db = {
    async execute(sql, params = []) {
      const q = sql.replace(/\s+/g, ' ').trim();
      queries.push({ sql: q, params });
      if (q.includes('SELECT sleeping')) return [[{ sleeping: 0, auto_sleep_enabled: 0 }]];
      if (q.includes('SELECT status, provider_message_id, delivered_at, read_at')) {
        return [[{ status: 'processing', provider_message_id: null }]];
      }
      return [[{ status: 'processing' }]];
    }
  };
  const queue = createOutboundQueue({
    db,
    logger: { info() {}, warn() {}, error() {} },
    workerId: 'w-safeguard',
    sessions: new Map(),
    activeUserRunners: new Map(),
    getSession: (uid) => ({ userId: uid, state: 'connected', activeOperations: 0 }),
    updateSessionRecord: async () => {},
    startSession: async (uid) => ({
      userId: uid,
      state: 'connected',
      sock: { sendMessage: async (_j, _m, opts) => { sentOpts.push(opts); return { key: { id: opts.messageId } }; } }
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

  await queue.sendQueuedMessage({ id: 91, user_id: 1, recipient: '15550001111', body: 'hi', payload: '{}' });
  assert.deepEqual(sentOpts, [{ messageId: idA }]);
  assert.ok(queries.some((q) => q.sql.includes('UPDATE message_queue SET provider_message_id = ?') && q.params[0] === idA));
});

test('Safeguard 5: cleanupExpiredLeases marks in-flight jobs as uncertain with 15s reconciliation delay', async () => {
  const queries = [];
  const db = {
    async execute(sql) {
      queries.push(sql.replace(/\s+/g, ' ').trim());
      return [{ affectedRows: 1 }];
    }
  };
  await cleanupExpiredLeasesWithDeps({ db, logger: { warn() {} } });
  assert.ok(queries.some((q) => q.includes('Worker lease expired while in-flight; marked as uncertain for reconciliation.') && q.includes('INTERVAL 15 SECOND')));
});

test('Safeguard 6: Pre-flight check prevents redundant transmission of reconciled messages', async () => {
  for (const reconciledStatus of ['sent', 'delivered', 'read']) {
    let sendCalls = 0;
    const db = {
      async execute(sql) {
        const q = sql.replace(/\s+/g, ' ').trim();
        if (q.includes('SELECT sleeping')) return [[{ sleeping: 0, auto_sleep_enabled: 0 }]];
        if (q.includes('SELECT status, provider_message_id, delivered_at, read_at')) {
          return [[{ status: reconciledStatus, provider_message_id: '3EB0RECONCILED', delivered_at: null, read_at: null }]];
        }
        return [[{ status: reconciledStatus }]];
      }
    };
    const queue = createOutboundQueue({
      db,
      logger: { info() {}, warn() {}, error() {} },
      workerId: 'w-safeguard-6',
      sessions: new Map(),
      activeUserRunners: new Map(),
      getSession: (uid) => ({ userId: uid, state: 'connected', activeOperations: 0 }),
      updateSessionRecord: async () => {},
      startSession: async (uid) => ({
        userId: uid,
        state: 'connected',
        sock: { sendMessage: async () => { sendCalls++; return { key: { id: 'x' } }; } }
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

    await queue.sendQueuedMessage({ id: 92, user_id: 1, recipient: '15550001111', body: 'hi', payload: '{}' });
    assert.equal(sendCalls, 0, `Status ${reconciledStatus} must skip redundant sock.sendMessage`);
  }
});

test('Safeguard 3 & 4: Retry reuses existing provider_message_id without overwriting DB column', async () => {
  const queries = [];
  const sentOpts = [];
  const db = {
    async execute(sql, params = []) {
      const q = sql.replace(/\s+/g, ' ').trim();
      queries.push({ sql: q, params });
      if (q.includes('SELECT sleeping')) return [[{ sleeping: 0, auto_sleep_enabled: 0 }]];
      if (q.includes('SELECT status, provider_message_id, delivered_at, read_at')) {
        return [[{ status: 'processing', provider_message_id: '3EB0EXISTING99' }]];
      }
      return [[{ status: 'processing' }]];
    }
  };
  const queue = createOutboundQueue({
    db,
    logger: { info() {}, warn() {}, error() {} },
    workerId: 'w-safeguard-3',
    sessions: new Map(),
    activeUserRunners: new Map(),
    getSession: (uid) => ({ userId: uid, state: 'connected', activeOperations: 0 }),
    updateSessionRecord: async () => {},
    startSession: async (uid) => ({
      userId: uid,
      state: 'connected',
      sock: { sendMessage: async (_j, _m, opts) => { sentOpts.push(opts); return { key: { id: opts.messageId } }; } }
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

  await queue.sendQueuedMessage({ id: 93, user_id: 1, recipient: '15550001111', body: 'hi', payload: '{}', provider_message_id: '3EB0EXISTING99' });
  assert.deepEqual(sentOpts, [{ messageId: '3EB0EXISTING99' }]);
  assert.equal(queries.some((q) => q.sql.includes('UPDATE message_queue SET provider_message_id = ?')), false);
});

test('Safeguard 5b: cleanupExpiredLeases logs warning when expired jobs without provider_message_id are returned to retry queue', async () => {
  const warnings = [];
  const db = {
    async execute(sql) {
      if (sql.includes('provider_message_id IS NULL')) return [{ affectedRows: 2 }];
      return [{ affectedRows: 0 }];
    }
  };
  await cleanupExpiredLeasesWithDeps({ db, logger: { warn(obj, msg) { warnings.push({ obj, msg }); } } });
  assert.equal(warnings.length, 1);
  assert.equal(warnings[0].obj.count, 2);
});

test('Simulation: Crash after dispatch is safely reconciled without duplicate delivery', async () => {
  const deterministicId = generateDeterministicMessageId(1250);
  let networkSends = 0;
  let simulateCrashAfterSend = true;
  const row = {
    id: 1250,
    user_id: 1,
    recipient: '15550001111',
    normalized_recipient: '15550001111',
    body: 'Hello world',
    payload: '{}',
    status: 'processing',
    locked_by: 'w-crash',
    provider_message_id: null,
    error_message: null,
    delivered_at: null,
    read_at: null,
  };

  const db = {
    async execute(sql, params = []) {
      const q = sql.replace(/\s+/g, ' ').trim();
      if (q.includes('SELECT sleeping')) return [[{ sleeping: 0, auto_sleep_enabled: 0 }]];
      if (q.includes('SELECT status, provider_message_id, delivered_at, read_at FROM message_queue')) {
        return [[{ status: row.status, provider_message_id: row.provider_message_id, delivered_at: row.delivered_at, read_at: row.read_at }]];
      }
      if (q.startsWith('UPDATE message_queue SET provider_message_id = ?')) {
        if (!row.provider_message_id) row.provider_message_id = params[0];
        return [{ affectedRows: 1 }];
      }
      if (q.includes('provider_message_id IS NOT NULL') && q.includes('INTERVAL 15 SECOND')) {
        row.status = 'queued';
        row.locked_by = null;
        row.error_message = 'Worker lease expired while in-flight; marked as uncertain for reconciliation.';
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith('SELECT id, user_id, recipient, normalized_recipient, status, delivered_at, read_at FROM message_queue')) {
        if (params[0] === row.provider_message_id && params[1] === row.user_id) return [[row]];
        return [[]];
      }
      if (q.startsWith("UPDATE message_queue SET status = 'delivered'")) {
        row.status = 'delivered';
        row.delivered_at = '2026-12-16 00:00:00';
        return [{ affectedRows: 1 }];
      }
      return [{ affectedRows: 0 }];
    }
  };

  const queue = createOutboundQueue({
    db,
    logger: { info() {}, warn() {}, error() {} },
    workerId: 'w-crash',
    sessions: new Map(),
    activeUserRunners: new Map(),
    getSession: (uid) => ({ userId: uid, state: 'connected', activeOperations: 0 }),
    updateSessionRecord: async () => {},
    startSession: async (uid) => ({
      userId: uid,
      state: 'connected',
      sock: {
        sendMessage: async (_j, _m, opts) => {
          networkSends++;
          if (simulateCrashAfterSend) {
            throw new Error('SIMULATED_WORKER_CRASH');
          }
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

  // Step 1: Dispatch sends over the wire, then worker crashes before markMessageSent
  await assert.rejects(() => queue.sendQueuedMessage({ ...row }), /SIMULATED_WORKER_CRASH/);
  assert.equal(networkSends, 1);
  assert.equal(row.provider_message_id, deterministicId);
  assert.equal(row.status, 'processing');

  // Step 2: Reboot runs cleanupExpiredLeases -> marks uncertain with 15s window
  await cleanupExpiredLeasesWithDeps({ db, logger: { warn() {} } });
  assert.equal(row.status, 'queued');
  assert.ok(row.error_message.includes('uncertain for reconciliation'));

  // Step 3: Async receipt arrives via Baileys -> handleMessageStatusUpdate reconciles status to 'delivered'
  const { handleMessageStatusUpdate } = createInboundHandlers({
    db,
    logger: { info() {}, warn() {}, error() {} },
    enqueueWebhookEvent: async () => {},
    storeBaileysMessage: async () => {},
    resolveJidToPhone: async (_u, r) => r,
    triggerUserQueue: () => {},
    chatbotReplyTracker: new Map(),
    providerFallbackTracker: { shouldSend: () => false },
  });
  await handleMessageStatusUpdate(1, deterministicId, 'delivered', 1700000000);
  assert.equal(row.status, 'delivered');

  // Step 4: Reclaimed job enters sendQueuedMessage -> Safeguard 6 skips resend -> zero duplicate deliveries
  simulateCrashAfterSend = false;
  await queue.sendQueuedMessage({ ...row });
  assert.equal(networkSends, 1, 'Exactly one message was sent; zero duplicates occurred despite worker crash');
});
