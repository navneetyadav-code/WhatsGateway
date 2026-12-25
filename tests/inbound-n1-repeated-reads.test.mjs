import test from 'node:test';
import assert from 'node:assert/strict';
import { createInboundHandlers } from '../worker/inbound-handler.mjs';
import { globalDebouncer } from '../worker/chat-debouncer.mjs';
import { resolveActiveSession } from '../worker/chat-session-manager.mjs';
import { createTtlCache, INBOUND_CONFIG_CACHE_TTL_MS } from '../worker/inbound-config-cache.mjs';

// Inbound repeated-reads: settings/provider-keys/user-phone bundle cache,
// conversation pass-through, caller-role cache, fromMe insertId.
// Fake DB + stubbed LLM fetch; no real WhatsApp/DB traffic.

for (const k of ['GEMINI_API_KEY', 'GROQ_API_KEY', 'CUSTOM_API_KEY', 'OPENROUTER_API_KEY', 'OPENAI_API_KEY', 'ALLOW_GLOBAL_AI_FALLBACK', 'ADMIN_WHITELIST_PHONES']) {
  delete process.env[k];
}
globalThis.fetch = async () => ({
  ok: true,
  status: 200,
  json: async () => ({ candidates: [{ content: { parts: [{ text: 'ok reply' }] } }] }),
  text: async () => '{}',
});

function makeDb(state = {}) {
  const counts = { settings: 0, settingsByUser: {}, providerKeys: 0, users: 0, contacts: 0, contactsByUser: {},
    convResolve: 0, convGate: 0, convFresh: 0, convByIdSelect: 0, queueInserts: 0, settingsInserts: 0 };
  const convs = new Map();
  let nextConv = 1000;
  let nextId = 5000;
  const convFor = (userId, phone) => {
    const k = `${userId}:${phone}`;
    if (!convs.has(k)) {
      convs.set(k, { id: nextConv++, user_id: userId, phone, session_uuid: 'SES-TEST', status: 'open', crm_status: 'open', bot_paused: 0, consecutive_bot_replies: 0, ...(state.convSeed || {}) });
    }
    return convs.get(k);
  };
  const db = {
    counts,
    convs,
    async execute(sql, params = []) {
      const q = sql.replace(/\s+/g, ' ').trim();
      if (q.startsWith('SELECT * FROM ai_agent_settings')) {
        counts.settings++; counts.settingsByUser[params[0]] = (counts.settingsByUser[params[0]] || 0) + 1;
        if (state.settingsMissing) return [[]];
        const per = state.settingsByUser?.[params[0]] || {};
        return [[{
          user_id: params[0], enabled: 1, auto_reply_enabled: 1, provider_priority: 'gemini',
          gemini_api_key: 'test-fake-key', gemini_model: 'gemini-2.0-flash',
          agent_mode: 'personal', owner_name: 'Test Owner', tools_config: null,
          ...(state.settings || {}), ...per,
        }]];
      }
      if (q.startsWith('SELECT tools_config FROM ai_agent_settings')) { counts.settings++; return [[{ tools_config: null }]]; }
      if (q.startsWith('INSERT INTO ai_agent_settings')) { counts.settingsInserts++; return [{ affectedRows: 1, insertId: 1 }]; }
      if (q.includes('FROM ai_provider_keys')) {
        counts.providerKeys++;
        if (state.providerKeysThrow) throw new Error('keys boom');
        if (state.providerKeysEmpty) return [[]];
        return [[{ id: 7, provider: 'gemini', label: 'k', api_key: 'test-fake-key', model: 'gemini-2.0-flash', endpoint: null, priority: 1, status: 'active', fail_count: 0, last_used_at: null }]];
      }
      if (q.startsWith('SELECT phone, workspace_mode FROM users')) { counts.users++; return [[{ phone: '19990001111', workspace_mode: state.workspaceMode || 'personal' }]]; }
      if (q.includes('FROM contacts WHERE')) {
        counts.contacts++; counts.contactsByUser[params[0]] = (counts.contactsByUser[params[0]] || 0) + 1;
        const has = state.contactsByUser ? Boolean(state.contactsByUser[params[0]]) : !state.contactMissing;
        return [has ? [{ id: 55 }] : []];
      }
      if (q.startsWith('SELECT id, session_uuid, status, bot_paused, consecutive_bot_replies, crm_status FROM chat_conversations')) {
        counts.convResolve++;
        if (state.failResolve) throw new Error('resolve boom');
        return [[{ ...convFor(params[0], params[1]) }]];
      }
      if (q.startsWith('SELECT id, session_uuid, consecutive_bot_replies, status, bot_paused FROM chat_conversations')) {
        counts.convGate++;
        return [[{ ...convFor(params[0], params[1]) }]];
      }
      if (q.startsWith('SELECT id, session_uuid, status, bot_paused FROM chat_conversations WHERE id = ?')) {
        counts.convFresh++;
        const c = [...convs.values()].find((x) => x.id === params[0]);
        return [c ? [{ ...c }] : []];
      }
      if (q.startsWith('SELECT id FROM chat_conversations')) {
        counts.convByIdSelect++;
        return [[{ id: convFor(params[0], params[1]).id }]];
      }
      if (q.startsWith('INSERT INTO chat_conversations')) {
        const existed = convs.has(`${params[0]}:${params[1]}`);
        const c = convFor(params[0], params[1]);
        const insertId = state.fromMeInsertIdZero ? 0 : (!existed ? c.id : (q.includes('LAST_INSERT_ID(id)') ? c.id : 0));
        return [{ affectedRows: existed ? 2 : 1, insertId }];
      }
      if (q.startsWith('INSERT INTO message_queue')) { counts.queueInserts++; return [{ insertId: nextId++ }]; }
      if (q.startsWith('SELECT')) return [[]];
      return [{ affectedRows: 1, insertId: nextId++ }];
    },
  };
  return db;
}

function makeHandler(db, userId, caches) {
  let handler = null;
  const sock = {
    ev: { on(ev, fn) { if (ev === 'messages.upsert') handler = fn; } },
    sendPresenceUpdate: async () => {},
    sendMessage: async () => {},
  };
  const { attachMessagesUpsertListener } = createInboundHandlers({
    db,
    logger: { info() {}, warn() {}, error() {} },
    enqueueWebhookEvent: async () => {},
    storeBaileysMessage: async () => {},
    resolveJidToPhone: async (_u, r) => String(r).replace(/@.*$/, ''),
    triggerUserQueue: () => {},
    providerFallbackTracker: { shouldSend: () => true },
    ...(caches || {}),
  });
  attachMessagesUpsertListener(sock, { sock, phone: '19990001111' }, userId);
  return handler;
}

const msg = (id, phone, text, fromMe = false) => ({
  type: 'notify',
  messages: [{ key: { id, remoteJid: `${phone}@s.whatsapp.net`, fromMe }, message: { conversation: text }, messageTimestamp: 1700000100, pushName: 'Tester' }],
});

function fakeClockCaches(ttlMs = 5000) {
  let now = 1_000_000;
  const caches = {
    inboundConfigCache: createTtlCache({ ttlMs, now: () => now }),
    inboundCallerRoleCache: createTtlCache({ ttlMs, now: () => now }),
  };
  return { caches, advance: (ms) => { now += ms; } };
}

test('burst from one sender loads settings/keys/phone once and skips the conversation re-SELECT', async () => {
  const db = makeDb();
  const { caches } = fakeClockCaches();
  const h = makeHandler(db, 501, caches);
  for (let i = 0; i < 20; i++) {
    await h(msg(`burst-${i}`, '15550002222', `please tell me about pricing plans part ${i}`));
  }
  await globalDebouncer.flushAll();
  assert.equal(db.counts.settings, 1, 'settings (incl. tools_config) loaded once for the burst');
  assert.equal(db.counts.providerKeys, 1);
  assert.equal(db.counts.users, 1);
  assert.equal(db.counts.convResolve, 20, 'session resolution still runs per message');
  assert.equal(db.counts.convGate, 0, 'no conversation re-SELECT before debounce');
  assert.equal(db.counts.convFresh, 1, 'fresh bot_paused check inside debounced turn is kept');
  assert.equal(db.counts.contacts, 1);
  assert.equal(db.counts.queueInserts, 1, 'one consolidated reply queued');
});

test('settings change is visible within the stated TTL bound, and only then', async () => {
  const state = { settings: { enabled: 1 } };
  const db = makeDb(state);
  const { caches, advance } = fakeClockCaches(5000);
  const h = makeHandler(db, 502, caches);

  await h(msg('ttl-1', '15550002222', 'please tell me about pricing plans'));
  await globalDebouncer.flushAll();
  assert.equal(db.counts.queueInserts, 1);
  assert.equal(db.counts.settings, 1);

  // Owner disables the agent in the dashboard: within the TTL the cached
  // bundle may still be served (the documented bound)...
  state.settings = { enabled: 0 };
  await h(msg('ttl-2', '15550002222', 'and what about delivery timelines'));
  await globalDebouncer.flushAll();
  assert.equal(db.counts.settings, 1, 'no reload inside TTL');

  // ...but after the TTL the new setting must be picked up.
  advance(5001);
  const queuedBefore = db.counts.queueInserts;
  await h(msg('ttl-3', '15550002222', 'also tell me about refund policy'));
  await globalDebouncer.flushAll();
  assert.equal(db.counts.settings, 2, 'settings reloaded after TTL expiry');
  assert.equal(db.counts.queueInserts, queuedBefore, 'disabled agent does not reply after TTL');
});

test('tenant isolation: one user bundle/role is never served to another', async () => {
  const state = {
    settingsByUser: { 601: { enabled: 1 }, 602: { enabled: 0 } },
    contactsByUser: { 601: true, 602: false },
  };
  const db = makeDb(state);
  const { caches } = fakeClockCaches();
  const hA = makeHandler(db, 601, caches);
  const hB = makeHandler(db, 602, caches);

  await hA(msg('iso-a1', '15550002222', 'please tell me about pricing plans'));
  await globalDebouncer.flushAll();
  assert.equal(db.counts.queueInserts, 1);

  // Same sender phone, different tenant, agent disabled there: must load
  // tenant B settings (not reuse A) and stay silent.
  await hB(msg('iso-b1', '15550002222', 'please tell me about pricing plans'));
  await globalDebouncer.flushAll();
  assert.equal(db.counts.settingsByUser[601], 1);
  assert.equal(db.counts.settingsByUser[602], 1, 'tenant B loaded its own settings');
  assert.equal(db.counts.queueInserts, 1, 'tenant B disabled agent did not reply');

  // Caller role is also tenant-scoped: B (enabled now via fresh handler
  // state would need TTL expiry, so assert the lookup keying directly).
  const roleCache = caches.inboundCallerRoleCache;
  assert.equal(roleCache.get('601:15550002222'), 'customer');
  assert.equal(roleCache.get('602:15550002222'), undefined);
});

test('caller role is cached across turns within TTL and rechecked after', async () => {
  const state = {};
  const db = makeDb(state);
  const { caches, advance } = fakeClockCaches(5000);
  const h = makeHandler(db, 503, caches);

  await h(msg('role-1', '15550002222', 'please tell me about pricing plans'));
  await globalDebouncer.flushAll();
  await h(msg('role-2', '15550002222', 'and what about delivery timelines'));
  await globalDebouncer.flushAll();
  assert.equal(db.counts.contacts, 1, 'second turn reuses cached caller role');

  state.contactMissing = true;
  advance(5001);
  await h(msg('role-3', '15550002222', 'also tell me about refund policy'));
  await globalDebouncer.flushAll();
  assert.equal(db.counts.contacts, 2, 'contact removal visible after TTL');
});

test('paused conversation from session resolution does not enqueue a reply', async () => {
  const db = makeDb({ convSeed: { bot_paused: 1 } });
  const { caches } = fakeClockCaches();
  const h = makeHandler(db, 504, caches);
  await h(msg('paused-1', '15550002222', 'please tell me about pricing plans'));
  await globalDebouncer.flushAll();
  assert.equal(db.counts.queueInserts, 0);
  assert.equal(db.counts.convGate, 0);
});

test('conversation gate SELECT is the fallback when session resolution fails', async () => {
  const db = makeDb({ failResolve: true });
  const { caches } = fakeClockCaches();
  const h = makeHandler(db, 505, caches);
  await h(msg('fallback-1', '15550002222', 'please tell me about pricing plans'));
  await globalDebouncer.flushAll();
  assert.equal(db.counts.convGate, 1, 'original lookup used when no session info');
  assert.equal(db.counts.queueInserts, 1, 'reply still queued via fallback conversation');
});

test('missing settings row is not cached and retries next message', async () => {
  const db = makeDb({ settingsMissing: true });
  const { caches } = fakeClockCaches();
  const h = makeHandler(db, 506, caches);
  await h(msg('missing-1', '15550002222', 'please tell me about pricing plans'));
  await h(msg('missing-2', '15550002222', 'please tell me about pricing plans'));
  await globalDebouncer.flushAll();
  assert.equal(db.counts.settingsInserts, 2, 'creation attempted per message');
  assert.equal(db.counts.settings, 4, 'select + reselect per message, nothing cached');
  assert.equal(db.counts.providerKeys, 0, 'keys not queried without settings');
  assert.equal(db.counts.queueInserts, 0);
});

test('provider-keys failure is not cached; empty key list is', async () => {
  const state = { providerKeysThrow: true };
  const db = makeDb(state);
  const { caches } = fakeClockCaches();
  const h = makeHandler(db, 507, caches);
  await h(msg('keys-1', '15550002222', 'please tell me about pricing plans'));
  await globalDebouncer.flushAll();
  await h(msg('keys-2', '15550002222', 'and what about delivery timelines'));
  await globalDebouncer.flushAll();
  assert.equal(db.counts.providerKeys, 2, 'failed keys load retries');
  assert.equal(db.counts.settings, 2, 'bundle with a failed leg is not cached');

  const db2 = makeDb({ providerKeysEmpty: true });
  const c2 = fakeClockCaches();
  const h2 = makeHandler(db2, 508, c2.caches);
  await h2(msg('keys-3', '15550002222', 'please tell me about pricing plans'));
  await globalDebouncer.flushAll();
  await h2(msg('keys-4', '15550002222', 'and what about delivery timelines'));
  await globalDebouncer.flushAll();
  assert.equal(db2.counts.providerKeys, 1, 'empty key list cached (legacy settings key still replies)');
  assert.equal(db2.counts.queueInserts, 2);
});

test('fromMe sync uses upsert insertId, SELECT only when insertId is 0', async () => {
  const db = makeDb();
  const { caches } = fakeClockCaches();
  const h = makeHandler(db, 509, caches);
  for (let i = 0; i < 3; i++) await h(msg(`fromme-${i}`, '15550002222', `sent from phone ${i}`, true));
  assert.equal(db.counts.convByIdSelect, 0, 'no conversation SELECT after upsert');

  const db2 = makeDb({ fromMeInsertIdZero: true });
  const h2 = makeHandler(db2, 510, fakeClockCaches().caches);
  await h2(msg('fromme-zero', '15550002222', 'sent from phone', true));
  assert.equal(db2.counts.convByIdSelect, 1, 'fallback SELECT when driver reports no insertId');
});

test('resolveActiveSession reports the post-update consecutive counter', async () => {
  const mk = (row) => ({
    async execute(sql) {
      const q = sql.replace(/\s+/g, ' ').trim();
      if (q.startsWith('SELECT')) return [row ? [row] : []];
      if (q.startsWith('INSERT')) return [{ insertId: 99 }];
      return [{ affectedRows: 1 }];
    },
  });
  const fresh = await resolveActiveSession(mk(null), 1, '1555', 'A', 'hi');
  assert.equal(fresh.consecutiveBotReplies, 0);
  const open = await resolveActiveSession(mk({ id: 5, session_uuid: 'SES-X', status: 'open', bot_paused: 0, consecutive_bot_replies: 7 }), 1, '1555', 'A', 'hi');
  assert.equal(open.consecutiveBotReplies, 0, 'open-path UPDATE resets the counter');
  assert.equal(open.sessionUuid, 'SES-X');
  const closed = await resolveActiveSession(mk({ id: 6, session_uuid: 'SES-Y', status: 'closed', bot_paused: 1, consecutive_bot_replies: 3 }), 1, '1555', 'A', 'hi');
  assert.equal(closed.consecutiveBotReplies, 0);
  assert.equal(closed.status, 'open');
  assert.equal(closed.botPaused, true, 'human pause preserved on reopen');
});

test('ttl cache: expiry, clone isolation, disable switch, eviction', () => {
  let now = 0;
  const cache = createTtlCache({ ttlMs: 1000, now: () => now, maxEntries: 2 });
  cache.set('a', { nested: { n: 1 } });
  const got = cache.get('a');
  got.nested.n = 99;
  assert.equal(cache.get('a').nested.n, 1, 'returned values are clones');
  now = 999;
  assert.ok(cache.get('a'), 'alive inside TTL');
  now = 1000;
  assert.equal(cache.get('a'), undefined, 'expired at TTL bound');

  const off = createTtlCache({ ttlMs: 0, now: () => now });
  off.set('x', 1);
  assert.equal(off.get('x'), undefined, 'ttl 0 disables caching');

  cache.set('k1', 1); cache.set('k2', 2); cache.set('k3', 3);
  assert.equal(cache.size, 2);
  assert.equal(cache.get('k1'), undefined, 'oldest evicted past maxEntries');

  assert.ok(INBOUND_CONFIG_CACHE_TTL_MS > 0 && INBOUND_CONFIG_CACHE_TTL_MS <= 10000,
    'default TTL is small and explicit');
});

test('assistant auto-replies only in Personal mode; CRM and API-only stay silent', async () => {
  for (const [mode, userId] of [['crm', 701], ['api_only', 702]]) {
    const db = makeDb({ workspaceMode: mode });
    const { caches } = fakeClockCaches();
    const h = makeHandler(db, userId, caches);
    await h(msg(`${mode}-1`, '15550002222', 'hello, pricing please'));
    await h(msg(`${mode}-2`, '15550002222', 'hello again'));
    await globalDebouncer.flushAll();
    assert.equal(db.counts.queueInserts, 0, `${mode} mode queues zero assistant replies, repeated messages included`);
  }
});
