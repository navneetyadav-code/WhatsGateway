import test from 'node:test';
import assert from 'node:assert/strict';
import { sanitizeJsonSchemaForOpenAi } from '../worker/llm-dispatcher.mjs';
import { UniversalToolsRegistry } from '../worker/tools-engine.mjs';
import { sendWhatsappTool } from '../worker/system-tools/send-whatsapp.mjs';
import { sendMailTool } from '../worker/system-tools/send-mail.mjs';
import { CLARIFICATION_TOOL_SLUG } from '../worker/pending-clarification.mjs';
import { ProviderFallbackTracker, PROVIDER_FAILURE_FALLBACK_TEXT } from '../worker/provider-fallback.mjs';
import { mapBaileysStatus, applyMessageStatusUpdate } from '../worker/status-update.mjs';

test('A. sanitizeJsonSchemaForOpenAi makes optional properties nullable and preserves required', () => {
  const waSchema = sanitizeJsonSchemaForOpenAi(sendWhatsappTool.parameters_schema);
  assert.deepEqual(waSchema.required, ['message']);
  assert.deepEqual(waSchema.properties.message.type, 'string');
  assert.deepEqual(waSchema.properties.recipient_name.type, ['string', 'null']);
  assert.deepEqual(waSchema.properties.phone.type, ['string', 'null']);

  const mailSchema = sanitizeJsonSchemaForOpenAi(sendMailTool.parameters_schema);
  assert.deepEqual(mailSchema.required, ['to', 'body']);
  assert.deepEqual(mailSchema.properties.to.type, 'string');
  assert.deepEqual(mailSchema.properties.body.type, 'string');
  assert.deepEqual(mailSchema.properties.subject.type, ['string', 'null']);
  assert.deepEqual(mailSchema.properties.cc.type, ['string', 'null']);
});

test('A+B. stripNullishArgs + send_whatsapp with null optional field stages clarification when ambiguous or draft when phone given', async () => {
  const pending = [];
  const db = {
    async execute(sql, params = []) {
      const q = String(sql).trim();
      if (q.includes('FROM contacts') && q.includes('normalized_phone = ?')) {
        return [[]];
      }
      if (q.includes('FROM contacts')) {
        return [[
          { id: 1, user_id: 1, name: 'Shivam One', phone: '+15550100111', normalized_phone: '15550100111', opt_in: 1 },
          { id: 2, user_id: 1, name: 'Shivam Two', phone: '+15550100222', normalized_phone: '15550100222', opt_in: 1 },
        ]];
      }
      if (q.startsWith('INSERT INTO ai_pending_actions')) {
        pending.push({ sql: q, params });
        return [{ insertId: pending.length, affectedRows: 1 }];
      }
      return [[]];
    },
  };

  // Case 1: Model passes phone: null, recipient_name: "Shivam" -> still stages clarification
  const ambRes = await UniversalToolsRegistry.executeTool(
    'send_whatsapp',
    { recipient_name: 'Shivam', phone: null, message: 'Hello there' },
    [sendWhatsappTool],
    { userId: 1, db, callerRole: 'admin', agentMode: 'personal', conversationId: 12 }
  );
  assert.equal(ambRes.ambiguous, true);
  assert.equal(ambRes.skip_followup_llm, true);
  assert.equal(pending.length, 1);
  assert.match(pending[0].sql, new RegExp(CLARIFICATION_TOOL_SLUG));

  // Case 2: Model passes recipient_name: null, phone: "+15550100999" -> stages draft cleanly
  const draftRes = await UniversalToolsRegistry.executeTool(
    'send_whatsapp',
    { recipient_name: null, phone: '+15550100999', message: 'Hello there' },
    [sendWhatsappTool],
    { userId: 1, db, callerRole: 'admin', agentMode: 'personal', conversationId: 12 }
  );
  assert.equal(draftRes.staged, true);
  assert.equal(draftRes.draft.message, 'Hello there');
});

test('C. ProviderFallbackTracker sends one fallback reply and rate-limits within cooldown', () => {
  const tracker = new ProviderFallbackTracker(180_000);
  const t0 = 1_000_000;
  assert.equal(tracker.shouldSend(1, 55, t0), true);
  assert.equal(tracker.shouldSend(1, 55, t0 + 10_000), false);
  assert.equal(tracker.shouldSend(1, 56, t0 + 10_000), true);
  assert.equal(tracker.shouldSend(1, 55, t0 + 180_001), true);
  assert.ok(PROVIDER_FAILURE_FALLBACK_TEXT.length > 10);
});

test('D. messages.update maps Baileys statuses and survives ENUM truncation on message_queue/message_logs', async () => {
  assert.equal(mapBaileysStatus(3), 'delivered');
  assert.equal(mapBaileysStatus('DELIVERY_ACK'), 'delivered');
  assert.equal(mapBaileysStatus(4), 'read');
  assert.equal(mapBaileysStatus(5), 'read');
  assert.equal(mapBaileysStatus('READ'), 'read');
  assert.equal(mapBaileysStatus('PLAYED'), 'read');
  assert.equal(mapBaileysStatus(2), null);

  const webhooks = [];
  const queries = [];
  const legacyEnumDb = {
    async execute(sql) {
      const q = String(sql).trim();
      queries.push(q);
      if (q.startsWith('SELECT id, user_id, recipient')) {
        return [[{
          id: 99,
          user_id: 1,
          recipient: '15550100111@s.whatsapp.net',
          normalized_recipient: '15550100111',
          status: 'sent',
          delivered_at: null,
          read_at: null,
        }]];
      }
      if (q.startsWith('UPDATE message_queue') && q.includes("SET status = 'delivered'")) {
        const err = new Error("Data truncated for column 'status' at row 1");
        err.code = 'ER_TRUNCATED_WRONG_VALUE_FOR_FIELD';
        throw err;
      }
      if (q.startsWith('UPDATE message_logs') && q.includes("SET status = 'delivered'")) {
        const err = new Error("Data truncated for column 'status' at row 1");
        err.code = 'ER_TRUNCATED_WRONG_VALUE_FOR_FIELD';
        throw err;
      }
      return [{ affectedRows: 1 }];
    },
  };

  const res = await applyMessageStatusUpdate({
    db: legacyEnumDb,
    enqueueWebhookEvent: async (uid, ev, payload) => webhooks.push({ uid, ev, payload }),
    userId: 1,
    providerMessageId: 'WA_MSG_1',
    newStatus: 'delivered',
    timestamp: 1765730000,
  });

  assert.equal(res.updated, true);
  assert.equal(res.status, 'delivered');
  assert.equal(webhooks.length, 1);
  assert.equal(webhooks[0].ev, 'message.delivered');
  assert.equal(queries.some((q) => q.includes('SET delivered_at = COALESCE(delivered_at, NOW())') && !q.includes("SET status = 'delivered'")), true);
});

test('receipt transitions are monotonic and webhooks fire once', async () => {
  const queries = [];
  const webhooks = [];
  let queueStatus = 'read';
  const db = {
    async execute(sql) {
      const q = String(sql).trim();
      queries.push(q);
      if (q.startsWith('SELECT id, user_id, recipient')) {
        return [[{ id: 5, user_id: 1, recipient: '1555', normalized_recipient: '1555', status: queueStatus, delivered_at: 'x', read_at: 'x' }]];
      }
      return [{ affectedRows: 1 }];
    },
  };
  // Late delivered receipt after read: no downgrade, no webhook.
  const late = await applyMessageStatusUpdate({
    db, enqueueWebhookEvent: async (...a) => webhooks.push(a),
    userId: 1, providerMessageId: 'WA1', newStatus: 'delivered',
  });
  assert.equal(late.updated, false);
  assert.equal(webhooks.length, 0);
  assert.ok(queries.some((q) => q.includes("UPDATE chat_messages") && q.includes("status IN ('queued', 'processing', 'sent')")),
    'chat tick update guarded against read downgrade');
});
