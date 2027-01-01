import test from 'node:test';
import assert from 'node:assert/strict';
import { createInboundHandlers } from '../worker/inbound-handler.mjs';

const phone = '919876543210';
const jid = phone + '@s.whatsapp.net';

function fixture(initiallyExcluded = true) {
  const queries = [], webhooks = [], stored = [], triggers = [], errors = [];
  let excluded = initiallyExcluded;
  let suppressed = false;
  let handler;
  const sock = { ev: { on(event, fn) { if (event === 'messages.upsert') handler = fn; } } };
  const db = {
    async execute(sql, params = []) {
      const q = sql.replace(/\s+/g, ' ').trim();
      queries.push({ q, params });
      if (q.includes('FROM personal_assistant_exclusions')) return [excluded ? [{ excluded: 1 }] : []];
      if (q.includes('FROM chat_conversations')) return [[{ id: 7, status: 'open', session_uuid: 'test-session', bot_paused: 0, awaiting_feedback: 0, consecutive_bot_replies: 0 }]];
      if (q.startsWith('SELECT agent_mode, feedback_enabled')) return [[{ agent_mode: 'personal', feedback_enabled: 0 }]];
      if (q.startsWith('SELECT 1 FROM recipient_suppressions')) return [suppressed ? [{ 1: 1 }] : []];
      if (q.startsWith('SELECT phone FROM users')) return [[{ phone: '911234567890' }]];
      if (q.startsWith('SELECT tools_config FROM ai_agent_settings')) return [[{ tools_config: '{}' }]];
      if (q.startsWith('INSERT INTO recipient_suppressions')) suppressed = true;
      if (q.startsWith('DELETE FROM recipient_suppressions')) {
        const affectedRows = suppressed ? 1 : 0;
        suppressed = false;
        return [{ affectedRows }];
      }
      if (q.startsWith('SELECT * FROM ai_agent_settings')) return [[{ agent_mode: 'personal', enabled: 1 }]];
      if (q.startsWith('SELECT id, provider, label')) return [[]];
      return [{ insertId: 7, affectedRows: 1 }];
    }
  };
  const { attachMessagesUpsertListener, queueBotReply } = createInboundHandlers({
    db,
    logger: { info() {}, warn() {}, error(...args) { errors.push(args); } },
    enqueueWebhookEvent: async (...args) => webhooks.push(args),
    storeBaileysMessage: async (...args) => stored.push(args),
    resolveJidToPhone: async () => phone,
    triggerUserQueue: id => triggers.push(id),
    providerFallbackTracker: { shouldSend: () => false },
  });
  attachMessagesUpsertListener(sock, { sock, phone: '911234567890' }, 1);
  const inbound = async (text, id = text) => handler({
    type: 'notify',
    messages: [{ key: { id, remoteJid: jid, fromMe: false }, message: { conversation: text }, messageTimestamp: 1700000100 }]
  });
  return { db, queries, webhooks, stored, triggers, errors, inbound, queueBotReply, setExcluded: v => excluded = v, isSuppressed: () => suppressed };
}

test('excluded sender is archived and delivered to inbound webhooks, but never enters assistant processing or queues a reply', async () => {
  const f = fixture();
  for (const text of ['hello', 'start', '/reset', '/new', '/start']) await f.inbound(text);
  assert.equal(f.webhooks.length, 5);
  assert.equal(f.stored.length, 5);
  assert.equal(f.queries.filter(({ q }) => q.startsWith('INSERT INTO inbound_messages')).length, 5);
  assert.equal(f.queries.filter(({ q }) => q.startsWith('INSERT IGNORE INTO chat_messages')).length, 5);
  assert.equal(f.queries.some(({ q }) => q.startsWith('SELECT * FROM ai_agent_settings')), false);
  assert.equal(f.queries.some(({ q }) => q.startsWith('INSERT INTO message_queue')), false);
  assert.deepEqual(f.errors, []);
});

test('excluded numbers can change global consent without undoing the owner exclusion or receiving bot acknowledgements', async () => {
  const f = fixture();
  await f.inbound('/stop');
  assert.equal(f.isSuppressed(), true);
  await f.inbound('/start');
  assert.equal(f.isSuppressed(), false);
  await f.inbound('start');
  assert.equal(f.queries.some(({ q }) => q.startsWith('INSERT INTO message_queue')), false);
  assert.deepEqual(f.errors, []);
});

test('queueBotReply independently rechecks live policy and permits replies after the owner removes the exclusion', async () => {
  const f = fixture();
  assert.equal(await f.queueBotReply(1, jid, phone, 'hello', 7, 'test-session'), null);
  assert.equal(f.queries.some(({ q }) => q.startsWith('INSERT INTO chat_messages')), false);
  f.setExcluded(false);
  assert.deepEqual(await f.queueBotReply(1, jid, phone, 'hello', 7, 'test-session'), { chatMessageId: 7, queueId: 7 });
  assert.deepEqual(f.triggers, ['1']);
});
