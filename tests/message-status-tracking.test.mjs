import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { unwrapEphemeralContent } from '../worker/inbound-context.mjs';

import { createInboundHandlers, normalizeInboundMessage } from '../worker/inbound-handler.mjs';
import { createOutboundQueue } from '../worker/outbound-queue.mjs';

const initialMigrationSql = readFileSync(new URL('../migrations/001_initial_schema.sql', import.meta.url), 'utf8');
const canonicalSchemaSql = readFileSync(new URL('../schema.sql', import.meta.url), 'utf8');

test('Phase 2: Database schema supports delivered_at, read_at, provider index, and status enum', () => {
  assert.match(canonicalSchemaSql, /`delivered_at`\s+timestamp/, 'schema.sql must contain delivered_at column');
  assert.match(canonicalSchemaSql, /`read_at`\s+timestamp/, 'schema.sql must contain read_at column');
  assert.match(canonicalSchemaSql, /enum\('queued','processing','sent','delivered','read','failed','cancelled'\)/, 'schema.sql must include delivered and read status enum');
  assert.match(canonicalSchemaSql, /idx_message_queue_provider_msg/, 'schema.sql must index provider_message_id');

  assert.match(initialMigrationSql, /`delivered_at`\s+timestamp/, '001_initial_schema.sql must contain delivered_at column');
  assert.match(initialMigrationSql, /`read_at`\s+timestamp/, '001_initial_schema.sql must contain read_at column');
  assert.match(initialMigrationSql, /idx_message_queue_provider_msg/, '001_initial_schema.sql must index provider_message_id');
});

test('Phase 2 Behavioral: handleMessageStatusUpdate enforces tenant isolation, monotonic progression, and dispatches webhooks', async () => {
  let row = { id: 10, user_id: 7, recipient: '15550001111', normalized_recipient: '15550001111', status: 'sent', delivered_at: null, read_at: null };
  const webhooks = [];
  const db = {
    async execute(sql, params = []) {
      const q = sql.replace(/\s+/g, ' ').trim();
      if (q.startsWith('SELECT id, user_id, recipient')) {
        if (params[0] === 'wa-10' && params[1] === 7) return [[row]];
        return [[]];
      }
      if (q.startsWith("UPDATE message_queue SET status = 'delivered'")) {
        row = { ...row, status: 'delivered', delivered_at: '2026-12-16 00:00:00' };
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith("UPDATE message_queue SET status = 'read'")) {
        row = { ...row, status: 'read', read_at: '2026-12-16 00:01:00', delivered_at: row.delivered_at || '2026-12-16 00:01:00' };
        return [{ affectedRows: 1 }];
      }
      return [{ affectedRows: 1 }];
    }
  };

  const { handleMessageStatusUpdate } = createInboundHandlers({
    db,
    logger: { info() {}, warn() {}, error() {} },
    enqueueWebhookEvent: async (u, evt, payload) => webhooks.push({ u, evt, payload }),
    storeBaileysMessage: async () => {},
    resolveJidToPhone: async (_u, r) => r,
    triggerUserQueue: () => {},
    chatbotReplyTracker: new Map(),
    providerFallbackTracker: { shouldSend: () => false },
  });

  await handleMessageStatusUpdate(999, 'wa-10', 'delivered', 1700000000);
  assert.equal(row.status, 'sent');

  await handleMessageStatusUpdate(7, 'wa-10', 'delivered', 1700000000);
  assert.equal(row.status, 'delivered');
  assert.equal(webhooks.length, 1);
  assert.equal(webhooks[0].evt, 'message.delivered');

  await handleMessageStatusUpdate(7, 'wa-10', 'delivered', 1700000005);
  assert.equal(webhooks.length, 1);

  await handleMessageStatusUpdate(7, 'wa-10', 'read', 1700000010);
  assert.equal(row.status, 'read');
  assert.equal(webhooks.length, 2);
  assert.equal(webhooks[1].evt, 'message.read');

  await handleMessageStatusUpdate(7, 'wa-10', 'delivered', 1700000020);
  assert.equal(row.status, 'read');
  assert.equal(webhooks.length, 2);
});

test('Phase 2 Behavioral: markMessageSent persists provider_message_id and markMessageFailed distinguishes uncertain vs permanent', async () => {
  const queries = [];
  const db = {
    async execute(sql, params = []) {
      queries.push({ sql: sql.replace(/\s+/g, ' ').trim(), params });
      return [{ affectedRows: 1 }];
    }
  };
  const queue = createOutboundQueue({
    db,
    logger: { info() {}, warn() {}, error() {} },
    workerId: 'w-status',
    sessions: new Map(),
    activeUserRunners: new Map(),
    getSession: () => ({}),
    updateSessionRecord: async () => {},
    startSession: async () => ({}),
    destroySocket: () => {},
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

  await queue.markMessageSent({ id: 21, user_id: 7, body: 'hi', payload: null }, { key: { id: 'wa-21' } }, '15550001111');
  assert.ok(queries.some((q) => q.sql.includes('provider_message_id = COALESCE(?, provider_message_id)') && q.params[1] === 'wa-21'));

  await queue.markMessageFailed({ id: 22, user_id: 7, attempts: 1, max_attempts: 3, body: 'hi', recipient: '15550001111' }, 'ECONNRESET', '15550001111', true);
  const retryQ = queries.find((q) => q.sql.startsWith('UPDATE message_queue SET status = ?'));
  assert.equal(retryQ.params[0], 'queued');
  assert.match(retryQ.params[2], /Uncertain outcome/);
});

test('markMessageSent cannot downgrade delivered/read back to sent', async () => {
  const queries = [];
  let webhooks = 0;
  const queue = createOutboundQueue({
    db: {
      async execute(sql, params = []) {
        queries.push({ sql: sql.replace(/\s+/g, ' ').trim(), params });
        // Guarded UPDATE returns affectedRows: 0 because row is already delivered/read
        if (sql.includes("SET status = 'sent'")) return [{ affectedRows: 0 }];
        return [{ affectedRows: 1 }];
      }
    },
    logger: { info() {}, warn() {}, error() {} },
    workerId: 'w-guard',
    sessions: new Map(),
    activeUserRunners: new Map(),
    getSession: () => ({}),
    updateSessionRecord: async () => {},
    startSession: async () => ({}),
    destroySocket: () => {},
    resolveJidToPhone: async (_u, r) => r,
    normalizeRecipient: (v) => ({ jid: v, normalizedTo: v }),
    isRecipientSuppressedInDb: async () => false,
    verifyRecipientLookup: async () => ({ exists: true }),
    generateDeterministicMessageId: (id) => `det-${id}`,
    storeBaileysMessage: async () => {},
    sendWebhook: async () => { webhooks++; },
    safelyCleanupAttachment: async () => {},
    cleanupExpiredLeases: async () => {},
    claimNextMessage: async () => null,
  });

  await queue.markMessageSent(
    { id: 30, user_id: 7, body: 'hi', payload: JSON.stringify({ chat_message_id: 5 }) },
    { key: { id: 'wa-30' } },
    '15550001111'
  );
  assert.equal(webhooks, 0, 'Must not re-emit message.sent when row already delivered/read');
  assert.ok(!queries.some((q) => q.sql.includes('INSERT INTO message_logs')));
  const chatUpdate = queries.find((q) => q.sql.includes('UPDATE chat_messages'));
  assert.match(chatUpdate.sql, /status IN \("delivered", "read"\) THEN status/);
});

test('ephemeral (disappearing) wrappers unwrap so voice notes reach normalization and transcription', () => {
  assert.deepEqual(
    unwrapEphemeralContent({ ephemeralMessage: { message: { audioMessage: { seconds: 5, mimetype: 'audio/ogg' } } } }),
    { audioMessage: { seconds: 5, mimetype: 'audio/ogg' } }
  );
  assert.deepEqual(
    unwrapEphemeralContent({ ephemeralMessage: { message: { ephemeralMessage: { message: { conversation: 'hi' } } } } }),
    { conversation: 'hi' }
  );
  assert.deepEqual(unwrapEphemeralContent({ audioMessage: { seconds: 1 } }), { audioMessage: { seconds: 1 } });
  const vo = { viewOnceMessage: { message: { audioMessage: {} } } };
  assert.deepEqual(unwrapEphemeralContent(vo), vo);

  const norm = normalizeInboundMessage(7, {
    key: { remoteJid: '15550001111@s.whatsapp.net', id: 'eph-1' },
    message: { ephemeralMessage: { message: { audioMessage: { seconds: 5, mimetype: 'audio/ogg', ptt: true } } } }
  });
  assert.equal(norm.messageType, 'audio');
  assert.equal(norm.payload.media.seconds, 5);
});
