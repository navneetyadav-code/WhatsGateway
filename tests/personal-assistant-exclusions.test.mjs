import test from 'node:test';
import assert from 'node:assert/strict';
import { assistantRecipientIdentity, isPersonalAssistantExcluded, isAssistantReply } from '../worker/personal-assistant-exclusions.mjs';
import { createOutboundQueue } from '../worker/outbound-queue.mjs';
import { normalizeRecipient } from '../worker/server-utils.mjs';

const excludedPhone = '919876543210';
const excludedJid = excludedPhone + '@s.whatsapp.net';

function policyDb() {
  const exclusions = new Map([[1, new Set([excludedPhone])], [2, new Set()]]);
  const workspaceModes = new Map([[1, 'personal'], [2, 'personal']]);
  const agentModes = new Map([[1, 'personal'], [2, 'personal']]);
  const queries = [];
  return {
    exclusions, workspaceModes, agentModes, queries,
    async execute(sql, params = []) {
      queries.push({ sql, params });
      if (sql.includes('FROM personal_assistant_exclusions')) {
        const [userId, phone, nullable] = params;
        assert.match(sql, /e\.user_id = \?/);
        assert.match(sql, /u\.workspace_mode = 'personal'/);
        assert.match(sql, /COALESCE\(s\.agent_mode, 'personal'\) = 'personal'/);
        assert.equal(nullable, phone);
        const entries = exclusions.get(userId) || new Set();
        const personal = workspaceModes.get(userId) === 'personal' && (agentModes.get(userId) ?? 'personal') === 'personal';
        const match = personal && (phone === null ? entries.size > 0 : entries.has(phone));
        return [match ? [{ excluded: 1 }] : []];
      }
      if (sql.includes('SELECT status, provider_message_id')) return [[{ status: 'processing' }]];
      if (sql.includes('SELECT status FROM message_queue')) return [[{ status: 'processing' }]];
      return [{ affectedRows: 1 }];
    }
  };
}

test('matches exact international numbers, scoped to the tenant and personal mode', async () => {
  const db = policyDb();
  assert.equal(await isPersonalAssistantExcluded(db, 1, excludedJid, excludedPhone), true);
  assert.equal(await isPersonalAssistantExcluded(db, 2, excludedJid, excludedPhone), false);
  assert.equal(await isPersonalAssistantExcluded(db, 1, '449876543210@s.whatsapp.net', '449876543210'), false);
  db.agentModes.set(1, 'support');
  assert.equal(await isPersonalAssistantExcluded(db, 1, excludedJid, excludedPhone), false);
  db.agentModes.set(1, 'personal');
  db.exclusions.get(1).delete(excludedPhone);
  assert.equal(await isPersonalAssistantExcluded(db, 1, excludedJid, excludedPhone), false);
});

test('live workspace mode gates stored exclusions even if agent settings remain personal', async () => {
  const db = policyDb();
  for (const workspace of ['crm', 'api_only', 'support']) {
    db.workspaceModes.set(1, workspace);
    assert.equal(await isPersonalAssistantExcluded(db, 1, excludedJid, excludedPhone), false);
    assert.equal(await isPersonalAssistantExcluded(db, 1, '12345678901234@lid', '12345678901234'), false);
  }
  db.workspaceModes.set(1, 'personal');
  db.agentModes.delete(1); // New personal workspace: before its default agent row is initialized.
  assert.equal(await isPersonalAssistantExcluded(db, 1, excludedJid, excludedPhone), true);
  db.agentModes.set(1, 'support');
  assert.equal(await isPersonalAssistantExcluded(db, 1, excludedJid, excludedPhone), false);
});

test('an authoritative 10-digit international PN overrides a locally prefixed resolver result', async () => {
  const db = policyDb();
  const pn = '4512345678';
  const wronglyPrefixed = '91' + pn;
  const jid = pn + '@s.whatsapp.net';
  db.exclusions.get(1).add(pn);
  assert.deepEqual(assistantRecipientIdentity(jid, wronglyPrefixed), { direct: true, phone: pn });
  assert.deepEqual(assistantRecipientIdentity(pn + ':12@s.whatsapp.net', wronglyPrefixed), { direct: true, phone: pn });
  assert.equal(await isPersonalAssistantExcluded(db, 1, jid, wronglyPrefixed), true);
  assert.equal(await isPersonalAssistantExcluded(db, 1, '12345678901234@lid', wronglyPrefixed, jid), true);
  db.exclusions.get(1).delete(pn);
  db.exclusions.get(1).add(wronglyPrefixed);
  assert.equal(await isPersonalAssistantExcluded(db, 1, jid, wronglyPrefixed), false);
});

test('handles device-qualified PN JIDs, LID mappings, alternate PN and unresolved LIDs safely', async () => {
  const db = policyDb();
  assert.deepEqual(assistantRecipientIdentity(excludedPhone + ':12@s.whatsapp.net', ''), { direct: true, phone: excludedPhone });
  assert.equal(await isPersonalAssistantExcluded(db, 1, '12345678901234@lid', excludedPhone), true);
  assert.equal(await isPersonalAssistantExcluded(db, 1, '12345678901234@lid', '12345678901234', excludedJid), true);
  assert.equal(await isPersonalAssistantExcluded(db, 1, '12345678901234@lid', '12345678901234'), true);
  assert.equal(await isPersonalAssistantExcluded(db, 2, '12345678901234@lid', '12345678901234'), false);
  const before = db.queries.length;
  assert.equal(await isPersonalAssistantExcluded(db, 1, '120363000000000000@g.us', excludedPhone), false);
  assert.equal(db.queries.length, before);
});

test('database outage propagates rather than permitting an assistant reply', async () => {
  const db = { execute: async () => { throw new Error('database offline'); } };
  await assert.rejects(isPersonalAssistantExcluded(db, 1, excludedJid, excludedPhone), /database offline/);
});

test('the queue policy only applies to gateway-generated bot and consent confirmations', () => {
  assert.equal(isAssistantReply({ api_key_id: null }, { source: 'ai_assistant' }), true);
  assert.equal(isAssistantReply({ api_key_id: null }, { source: 'opt_out_confirmation' }), true);
  assert.equal(isAssistantReply({ api_key_id: null }, { source: 'manual' }), false);
  assert.equal(isAssistantReply({ api_key_id: null }, { source: 'ai_assistant', campaign_id: 1 }), false);
  assert.equal(isAssistantReply({ api_key_id: 7 }, { source: 'ai_assistant' }), false);
});

function queueFixture(db, beforeSend, resolvedPhone = excludedPhone) {
  const sentJids = [];
  const resolverOptions = [];
  const socket = {
    onWhatsApp: async () => [],
    sendMessage: async jid => { sentJids.push(jid); return { key: { id: 'sent-id' } }; }
  };
  const session = { userId: '1', state: 'connected', sock: socket };
  const queue = createOutboundQueue({
    db, logger: { info() {}, warn() {}, error() {} },
    workerId: 'test-worker', sessions: new Map(), activeUserRunners: new Map(),
    getSession: () => session, updateSessionRecord: async () => {}, startSession: async () => session,
    resolveJidToPhone: async (_u, _jid, _session, options) => { resolverOptions.push(options); return resolvedPhone; },
    normalizeRecipient: v => normalizeRecipient(v, '91'),
    isRecipientSuppressedInDb: async () => false,
    verifyRecipientLookup: async () => { beforeSend?.(); return { exists: true }; },
    generateDeterministicMessageId: id => 'det-' + id, storeBaileysMessage: async () => {},
    sendWebhook: async () => {}, safelyCleanupAttachment: async () => {},
    cleanupExpiredLeases: async () => {}, claimNextMessage: async () => null,
    sendDelayMs: 0, getSupportsSleepingColumn: () => false,
  });
  const message = (source, override = {}) => ({
    id: 1, user_id: 1, api_key_id: null, recipient: excludedJid, body: 'hello',
    normalized_recipient: excludedPhone, attempts: 1, max_attempts: 3, priority: 100,
    payload: JSON.stringify({ source, chat_message_id: 7 }), ...override,
  });
  return { queue, message, sentJids, resolverOptions, sendCount: () => sentJids.length };
}

test('excluded queued assistant replies fail permanently and update chat status; manual/API replies still deliver', async () => {
  const db = policyDb();
  const { queue, message, sendCount } = queueFixture(db);
  await queue.sendQueuedMessage(message('ai_assistant'));
  await queue.sendQueuedMessage(message('opt_out_confirmation'));
  assert.equal(sendCount(), 0);
  assert.ok(db.queries.some(({ sql, params }) => sql.includes('SET status = ?') && params[0] === 'failed'));
  assert.ok(db.queries.some(({ sql, params }) => sql.includes('UPDATE chat_messages SET status = "failed"') && params[0] === 7));
  await queue.sendQueuedMessage(message('manual'));
  await queue.sendQueuedMessage(message('api', { api_key_id: 7 }));
  assert.equal(sendCount(), 2);
});

test('rechecks policy after recipient verification, immediately before sending', async () => {
  const db = policyDb();
  db.exclusions.get(1).clear();
  const { queue, message, sendCount } = queueFixture(db, () => db.exclusions.get(1).add(excludedPhone));
  await queue.sendQueuedMessage(message('ai_assistant'));
  assert.equal(sendCount(), 0);
});

test('queued assistant replies preserve 10-digit international PNs and respect live exclusions', async () => {
  const db = policyDb();
  const pn = '4512345678';
  const jid = pn + '@s.whatsapp.net';
  // Simulate a resolver still returning a local-country-prefixed direct PN.
  const { queue, message, sentJids, resolverOptions } = queueFixture(db, null, '91' + pn);
  db.exclusions.get(1).add(pn);
  const overrides = { recipient: jid, normalized_recipient: pn };
  await queue.sendQueuedMessage(message('ai_assistant', overrides));
  assert.deepEqual(sentJids, []);
  db.exclusions.get(1).delete(pn);
  await queue.sendQueuedMessage(message('ai_assistant', overrides));
  assert.deepEqual(sentJids, [jid]);
  assert.equal(resolverOptions[0].preserveInternational, true);
});

test('queued mapped LID replies use the canonical international number instead of adding a local code', async () => {
  const db = policyDb();
  const pn = '4512345678';
  const { queue, message, sentJids } = queueFixture(db, null, pn);
  const overrides = { recipient: '12345678901234@lid', normalized_recipient: pn };
  db.exclusions.get(1).add(pn);
  await queue.sendQueuedMessage(message('ai_assistant', overrides));
  assert.deepEqual(sentJids, []);
  db.exclusions.get(1).delete(pn);
  await queue.sendQueuedMessage(message('ai_assistant', overrides));
  assert.deepEqual(sentJids, [pn + '@s.whatsapp.net']);
});

test('consent confirmations in CRM/API workspaces are not silenced by a stored personal exclusion', async () => {
  const db = policyDb();
  const { queue, message, sentJids } = queueFixture(db);
  for (const workspace of ['crm', 'api_only']) {
    db.workspaceModes.set(1, workspace);
    await queue.sendQueuedMessage(message('opt_out_confirmation'));
  }
  assert.deepEqual(sentJids, [excludedJid, excludedJid]);
});
