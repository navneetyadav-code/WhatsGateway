import test from 'node:test';
import assert from 'node:assert/strict';
import { ChatPresenceManager } from '../worker/chat-presence.mjs';
import { ProviderFallbackTracker } from '../worker/provider-fallback.mjs';
import { createInboundHandlers } from '../worker/inbound-handler.mjs';
import { globalDebouncer } from '../worker/chat-debouncer.mjs';

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

test('typing presence refreshes during long LLM calls instead of dying at 15s', async () => {
  const calls = [];
  const socket = {
    async sendPresenceUpdate(state, jid) { calls.push([state, jid]); },
  };
  const stop = await ChatPresenceManager.startTyping(socket, '123@s.whatsapp.net', { refreshMs: 10, maxMs: 1000 });
  await sleep(55);
  const composing = calls.filter(([s]) => s === 'composing').length;
  assert.ok(composing >= 3, `expected refreshed composing, got ${composing}`);
  await stop();
  const afterStop = calls.filter(([s]) => s === 'composing').length;
  await sleep(35);
  assert.equal(calls.filter(([s]) => s === 'composing').length, afterStop, 'no composing after stop');
  assert.ok(calls.some(([s]) => s === 'paused'));
});

test('typing presence still auto-stops at the safety cap', async () => {
  const calls = [];
  const socket = {
    async sendPresenceUpdate(state, jid) { calls.push([state, jid]); },
  };
  await ChatPresenceManager.startTyping(socket, '123@s.whatsapp.net', { refreshMs: 10, maxMs: 30 });
  await sleep(70);
  assert.ok(calls.some(([s]) => s === 'paused'), 'paused sent at cap');
  const composing = calls.filter(([s]) => s === 'composing').length;
  await sleep(35);
  assert.equal(calls.filter(([s]) => s === 'composing').length, composing, 'no composing after cap');
});

test('forced fallback (owner personal chat) is never suppressed by cooldown', () => {
  const tracker = new ProviderFallbackTracker(180_000);
  const t0 = 1_000_000;
  assert.equal(tracker.shouldSend(1, 55, t0), true);
  assert.equal(tracker.shouldSend(1, 55, t0 + 10_000), false, 'support path keeps cooldown');
  assert.equal(tracker.shouldSend(1, 55, t0 + 10_000, { force: true }), true, 'owner always answered');
  assert.equal(tracker.shouldSend(1, 55, t0 + 20_000, { force: true }), true);
});

test('ProviderFallbackTracker force-send bypasses cooldown for personal admin owner on empty/error paths', () => {
  const tracker = new ProviderFallbackTracker(60_000);
  const now = 1_700_000_000_000;
  assert.equal(tracker.shouldSend(1, 10, now, { force: true }), true);
  assert.equal(tracker.shouldSend(1, 10, now + 1000, { force: false }), false);
  assert.equal(tracker.shouldSend(1, 10, now + 1000, { force: true }), true);
});

test('sentViaToolCallback is in debounced-callback scope and triggers fallback cleanly on empty AI response', async () => {
  let upsertHandler = null;
  const fakeSock = {
    ev: {
      on(event, fn) {
        if (event === 'messages.upsert') upsertHandler = fn;
      }
    },
    sendPresenceUpdate: async () => {},
  };
  let shouldSendCalled = false;
  const queuedBodies = [];
  const origFetch = globalThis.fetch;
  const origOpenAiKey = process.env.OPENAI_API_KEY;
  process.env.OPENAI_API_KEY = 'test-openai-key';
  globalThis.fetch = async () => ({
    ok: true,
    status: 200,
    json: async () => ({ choices: [{ message: { content: '' } }] }),
    text: async () => JSON.stringify({ choices: [{ message: { content: '' } }] }),
  });

  const db = {
    async execute(sql, params = []) {
      const q = sql.replace(/\s+/g, ' ').trim();
      if (q.startsWith('SELECT phone, workspace_mode FROM users')) return [[{ phone: '15550001111', workspace_mode: 'personal' }]];
      if (q.startsWith('SELECT 1 FROM recipient_suppressions')) return [[]];
      if (q.startsWith('SELECT * FROM ai_agent_settings')) {
        return [[{
          user_id: 1,
          enabled: 1,
          auto_reply_enabled: 1,
          global_ai_fallback: 1,
          provider_priority: 'custom',
          custom_api_key: 'test-key',
          custom_endpoint: 'https://api.example.com/v1/chat/completions',
          custom_model: 'gpt-4o-mini',
          system_prompt: 'Helpful assistant',
          debounce_ms: 10,
          max_debounce_ms: 20,
          admin_phones: '15550001111',
          agent_mode: 'personal',
        }]];
      }
      if (q.includes('FROM chat_conversations')) {
        return [[{ id: 77, bot_paused: 0, status: 'open', session_uuid: 'sess-77', consecutive_bot_replies: 0 }]];
      }
      if (q.startsWith('SELECT id, sender_type, body, message_type FROM chat_messages')) return [[]];
      if (q.startsWith('SELECT * FROM user_tools')) return [[]];
      if (q.startsWith('INSERT INTO message_queue')) {
        queuedBodies.push(params[3]);
        return [{ insertId: queuedBodies.length }];
      }
      return [{ affectedRows: 1, insertId: 77 }];
    }
  };

  try {
    const { attachMessagesUpsertListener } = createInboundHandlers({
      db,
      logger: { info() {}, warn() {}, error() {} },
      enqueueWebhookEvent: async () => {},
      storeBaileysMessage: async () => {},
      resolveJidToPhone: async (_u, r) => String(r).replace(/@.*$/, ''),
      triggerUserQueue: () => {},
      providerFallbackTracker: {
        shouldSend(_u, _c, _t, opts) {
          shouldSendCalled = Boolean(opts);
          return true;
        }
      },
    });

    const session = { sock: fakeSock };
    attachMessagesUpsertListener(fakeSock, session, 1);
    await upsertHandler({
      type: 'notify',
      messages: [{
        key: { id: 'scope-msg-1', remoteJid: '15550001111@s.whatsapp.net', fromMe: false },
        message: { conversation: 'hello' },
        messageTimestamp: 1700000100,
      }],
    });

    await globalDebouncer.flushAll();
    assert.equal(shouldSendCalled, true, '!sentViaToolCallback branch must evaluate without ReferenceError and invoke providerFallbackTracker.shouldSend');
    assert.ok(queuedBodies.length >= 1, 'Fallback reply must be queued when replyText is empty and sentViaToolCallback is false');
  } finally {
    globalThis.fetch = origFetch;
    if (origOpenAiKey === undefined) delete process.env.OPENAI_API_KEY;
    else process.env.OPENAI_API_KEY = origOpenAiKey;
  }
});