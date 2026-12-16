import test from 'node:test';
import assert from 'node:assert/strict';
import { createBaileysHelpers, generateDeterministicMessageId } from '../worker/baileys-helpers.mjs';
import { checkDatabaseHealth } from '../worker/http-routes.mjs';
import { normalizeInboundMessage, createInboundHandlers } from '../worker/inbound-handler.mjs';

test('baileys-helpers: deterministic message IDs and JID/phone resolution work without server.mjs', async () => {
  const idA = generateDeterministicMessageId(123);
  const idB = generateDeterministicMessageId(123);
  assert.equal(idA, idB);
  assert.ok(idA.startsWith('3EB0'));

  const helpers = createBaileysHelpers({
    db: { async execute() { return [[]]; } },
    logger: { warn() {} },
    sessionDir: '.',
    defaultCountryCode: '91',
  });

  assert.equal(await helpers.resolveJidToPhone(1, '9876543210@s.whatsapp.net'), '919876543210');
  assert.equal(await helpers.resolveJidToPhone(1, 'status@broadcast'), '');
  assert.equal(await helpers.resolveJidToPhone(1, '120363000000000000@g.us'), '120363000000000000@g.us');
});

test('http-routes: checkDatabaseHealth reports missing tables accurately', async () => {
  const db = {
    async getConnection() {
      return {
        async query(sql) {
          if (sql.includes('information_schema.tables')) {
            return [[{ table_name: 'users' }, { table_name: 'message_queue' }]];
          }
          return [[]];
        },
        release() {}
      };
    }
  };

  const health = await checkDatabaseHealth(db, (e) => e.message);
  assert.equal(health.connected, true);
  assert.equal(health.schema_ready, false);
  assert.ok(health.missing_tables.includes('whatsapp_sessions'));
});

test('inbound-handler: normalizeInboundMessage and queueBotReply work standalone', async () => {
  const norm = normalizeInboundMessage(7, {
    key: { remoteJid: '919876543210@s.whatsapp.net', id: 'msg-1' },
    pushName: 'Alice',
    messageTimestamp: 1700000000,
    message: { conversation: 'Hello!' }
  }, {}, '919876543210');

  assert.equal(norm.messageType, 'text');
  assert.equal(norm.body, 'Hello!');
  assert.equal(norm.payload.from, '919876543210');
  assert.ok(norm.eventId.startsWith('evt_'));

  const triggered = [];
  const executed = [];
  const handlers = createInboundHandlers({
    db: {
      async execute(sql, params) {
        executed.push({ sql, params });
        return [{ insertId: 55 }];
      }
    },
    logger: { info() {}, warn() {}, error() {} },
    enqueueWebhookEvent: async () => {},
    storeBaileysMessage: async () => {},
    resolveJidToPhone: async () => '919876543210',
    triggerUserQueue: (uid) => triggered.push(uid),
    chatbotReplyTracker: new Map(),
    providerFallbackTracker: { shouldSend: () => false },
  });

  const res = await handlers.queueBotReply(7, '919876543210@s.whatsapp.net', '919876543210', 'Hi back', 12, 'sess-1');
  assert.deepEqual(res, { chatMessageId: 55, queueId: 55 });
  assert.deepEqual(triggered, ['7']);
  assert.ok(executed.some(q => q.sql.includes('INSERT INTO message_queue')));
});
