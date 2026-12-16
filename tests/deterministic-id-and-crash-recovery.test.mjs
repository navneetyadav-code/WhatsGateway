import test from 'node:test';
import assert from 'node:assert/strict';
import { createOutboundQueue } from '../worker/outbound-queue.mjs';
import { generateDeterministicMessageId } from '../worker/baileys-helpers.mjs';
import { cleanupExpiredLeases as cleanupExpiredLeasesWithDeps } from '../worker/queue-sender.mjs';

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
