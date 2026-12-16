import test from 'node:test';
import assert from 'node:assert/strict';
import { createOutboundQueue } from '../worker/outbound-queue.mjs';
import {
  OPT_OUT_COMMANDS,
  OPT_IN_COMMANDS,
  OPT_OUT_CONFIRMATION_TEXT,
  OPT_IN_CONFIRMATION_TEXT,
  ADMIN_OPT_OUT_DENIED_TEXT,
  parseAdminPhones,
  isPhoneMatch,
  isOwnerOrAdminNumber,
  selfHealAdminSuppression,
  processInboundOptCommand,
  handleInboundOptAndSelfHeal,
} from '../worker/opt-out.mjs';

function createMockDb({
  users = {},
  aiSettings = {},
  suppressions = [],
} = {}) {
  const state = {
    suppressions: [...suppressions],
    contactsUpdates: [],
    queueCancellations: [],
    queries: [],
  };

  const db = {
    state,
    async execute(sql, params = []) {
      const q = String(sql).trim();
      state.queries.push(q);
      if (q.startsWith('SELECT 1 FROM recipient_suppressions')) {
        const [userId, normalizedPhone, phone] = params;
        const hit = state.suppressions.some(
          (r) =>
            r.user_id === userId &&
            (r.normalized_phone === normalizedPhone || r.phone === phone)
        );
        return [hit ? [{ '1': 1 }] : []];
      }
      if (q.startsWith('SELECT phone FROM users')) {
        const phone = users[params[0]] ?? null;
        return [phone ? [{ phone }] : []];
      }
      if (q.startsWith('SELECT tools_config FROM ai_agent_settings')) {
        const tools_config = aiSettings[params[0]] ?? null;
        return [tools_config !== null ? [{ tools_config }] : []];
      }
      if (q.startsWith('INSERT INTO recipient_suppressions')) {
        const [userId, phone, normalizedPhone] = params;
        const exists = state.suppressions.find(
          (r) => r.user_id === userId && r.normalized_phone === normalizedPhone
        );
        if (!exists) {
          state.suppressions.push({ user_id: userId, phone, normalized_phone: normalizedPhone });
        }
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith('DELETE FROM recipient_suppressions')) {
        const [userId, normalizedPhone, phone] = params;
        const before = state.suppressions.length;
        state.suppressions = state.suppressions.filter(
          (r) =>
            !(
              r.user_id === userId &&
              (r.normalized_phone === normalizedPhone || r.phone === phone)
            )
        );
        return [{ affectedRows: before - state.suppressions.length }];
      }
      if (q.startsWith('UPDATE contacts SET opt_in')) {
        state.contactsUpdates.push({ sql: q, params });
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith('UPDATE message_queue')) {
        state.queueCancellations.push(params);
        return [{ affectedRows: 0 }];
      }
      return [[]];
    },
  };

  return db;
}

test('OPT_OUT_COMMANDS and OPT_IN_COMMANDS contain only /stop and /start', () => {
  assert.deepEqual(OPT_OUT_COMMANDS, ['/stop']);
  assert.deepEqual(OPT_IN_COMMANDS, ['/start']);
});

test('Plain words cancel, stop, start, unsubscribe, optout have NO opt-out/opt-in effect', async () => {
  const db = createMockDb();
  for (const word of ['Cancel', 'cancel', 'stop', 'start', 'unsubscribe', 'optout', 'opt out', 'quit']) {
    let sent = null;
    const res = await processInboundOptCommand({
      db,
      userId: 1,
      remoteJid: '919800000001@s.whatsapp.net',
      senderPhone: '919800000001',
      rawText: word,
      isOwnNumber: false,
      sendConfirmation: async (msg) => {
        sent = msg;
      },
    });
    assert.equal(res.handled, false, `"${word}" must not be handled as opt command`);
    assert.equal(res.action, 'none');
    assert.equal(sent, null);
    assert.equal(db.state.suppressions.length, 0);
  }
});

test('/STOP and /Stop opt out a normal user and send fixed confirmation with allowSuppressed=true', async () => {
  for (const cmd of ['/STOP', '/Stop', ' /stop ']) {
    const db = createMockDb();
    const sent = [];
    const res = await processInboundOptCommand({
      db,
      userId: 1,
      remoteJid: '919800000002@s.whatsapp.net',
      senderPhone: '919800000002',
      rawText: cmd,
      isOwnNumber: false,
      sendConfirmation: async (msg, opts) => {
        sent.push({ msg, opts });
      },
    });
    assert.equal(res.handled, true);
    assert.equal(res.action, 'opt_out');
    assert.equal(db.state.suppressions.length, 1);
    assert.equal(db.state.suppressions[0].normalized_phone, '919800000002');
    assert.equal(sent.length, 1);
    assert.equal(sent[0].msg, OPT_OUT_CONFIRMATION_TEXT);
    assert.equal(sent[0].opts.allowSuppressed, true);
  }
});

test('/start from suppressed user removes suppression and sends fixed confirmation', async () => {
  const db = createMockDb({
    suppressions: [{ user_id: 1, phone: '919800000003', normalized_phone: '919800000003' }],
  });
  const sent = [];
  const res = await processInboundOptCommand({
    db,
    userId: 1,
    remoteJid: '919800000003@s.whatsapp.net',
    senderPhone: '919800000003',
    rawText: '/Start',
    isOwnNumber: false,
    sendConfirmation: async (msg, opts) => {
      sent.push({ msg, opts });
    },
  });
  assert.equal(res.handled, true);
  assert.equal(res.action, 'opt_in');
  assert.equal(db.state.suppressions.length, 0);
  assert.equal(sent.length, 1);
  assert.equal(sent[0].msg, OPT_IN_CONFIRMATION_TEXT);
});

test('admin_phones in ai_agent_settings.tools_config is matched (including country-code variants) and never suppressed', async () => {
  const db = createMockDb({
    aiSettings: {
      1: JSON.stringify({ admin_phones: ['+91 95072 86092'] }),
    },
  });

  assert.deepEqual(parseAdminPhones({ admin_phones: ['+91 95072 86092'] }), ['919507286092']);
  assert.equal(isPhoneMatch('+919507286092', '9507286092'), true);

  const isAdmin = await isOwnerOrAdminNumber({
    db,
    userId: 1,
    sessionPhone: '910000000000',
    senderPhone: '919507286092',
  });
  assert.equal(isAdmin, true);

  const sent = [];
  const res = await processInboundOptCommand({
    db,
    userId: 1,
    remoteJid: '919507286092@s.whatsapp.net',
    senderPhone: '919507286092',
    rawText: '/stop',
    isOwnNumber: isAdmin,
    sendConfirmation: async (msg, opts) => {
      sent.push({ msg, opts });
    },
  });
  assert.equal(res.handled, true);
  assert.equal(res.action, 'admin_exempt');
  assert.equal(db.state.suppressions.length, 0);
  assert.equal(sent[0].msg, ADMIN_OPT_OUT_DENIED_TEXT);
});

test('Pre-existing suppression row for an admin number is self-healed automatically', async () => {
  const db = createMockDb({
    suppressions: [{ user_id: 1, phone: '919507286092', normalized_phone: '919507286092' }],
  });
  const healed = await selfHealAdminSuppression({
    db,
    userId: 1,
    senderPhone: '919507286092',
  });
  assert.equal(healed, true);
  assert.equal(db.state.suppressions.length, 0);
});

test('Normal non-keyword message from normal user skips users/ai_agent_settings/DELETE queries', async () => {
  const db = createMockDb({
    users: { 1: '910000000000' },
    aiSettings: { 1: JSON.stringify({ admin_phones: ['+15550100123'] }) },
  });

  const res = await handleInboundOptAndSelfHeal({
    db,
    userId: 1,
    sessionPhone: '910000000000',
    remoteJid: '919800000099@s.whatsapp.net',
    senderPhone: '919800000099',
    rawText: 'Hello, how are you?',
  });

  assert.equal(res.handled, false);
  assert.equal(db.state.queries.length, 1);
  assert.match(db.state.queries[0], /^SELECT 1 FROM recipient_suppressions/);
  assert.equal(
    db.state.queries.some((q) => q.includes('FROM users') || q.includes('FROM ai_agent_settings') || q.startsWith('DELETE')),
    false
  );
});

test('Normal non-keyword message from suppressed admin self-heals automatically', async () => {
  const db = createMockDb({
    aiSettings: { 1: JSON.stringify({ admin_phones: ['+15550100123'] }) },
    suppressions: [{ user_id: 1, phone: '15550100123', normalized_phone: '15550100123' }],
  });

  const res = await handleInboundOptAndSelfHeal({
    db,
    userId: 1,
    sessionPhone: '910000000000',
    remoteJid: '15550100123@s.whatsapp.net',
    senderPhone: '15550100123',
    rawText: 'Cancel',
  });

  assert.equal(res.handled, false);
  assert.equal(db.state.suppressions.length, 0);
  assert.equal(db.state.queries.some((q) => q.startsWith('DELETE FROM recipient_suppressions')), true);
});

test('outbound-queue narrows suppression bypass strictly to internal opt_out_confirmation', async () => {
  let sendCount = 0;
  const db = {
    async execute(sql) {
      if (sql.includes('SELECT sleeping')) return [[{ sleeping: 0, auto_sleep_enabled: 0 }]];
      if (sql.includes('SELECT status, provider_message_id, delivered_at, read_at')) {
        return [[{ status: 'processing', provider_message_id: 'det-1' }]];
      }
      return [[{ status: 'processing' }]];
    }
  };
  const queue = createOutboundQueue({
    db,
    logger: { info() {}, warn() {}, error() {} },
    workerId: 'w-opt',
    sessions: new Map(),
    activeUserRunners: new Map(),
    getSession: (uid) => ({ userId: uid, state: 'connected', activeOperations: 0 }),
    updateSessionRecord: async () => {},
    startSession: async (uid) => ({
      userId: uid,
      state: 'connected',
      sock: { sendMessage: async () => { sendCount++; return { key: { id: 'wa-opt' } }; } }
    }),
    destroySocket: () => {},
    resolveJidToPhone: async (_u, r) => r,
    normalizeRecipient: (v) => ({ jid: `${v}@s.whatsapp.net`, normalizedTo: v, isGroup: false, isLid: false }),
    isRecipientSuppressedInDb: async () => true,
    verifyRecipientLookup: async () => ({ exists: true }),
    generateDeterministicMessageId: (id) => `det-${id}`,
    storeBaileysMessage: async () => {},
    sendWebhook: async () => {},
    safelyCleanupAttachment: async () => {},
    cleanupExpiredLeases: async () => {},
    claimNextMessage: async () => null,
    sendDelayMs: 0,
  });

  await queue.sendQueuedMessage({
    id: 1,
    user_id: 1,
    api_key_id: 99,
    recipient: '15550001111',
    body: 'promo',
    payload: JSON.stringify({ source: 'opt_out_confirmation', allow_suppressed_confirmation: true })
  });
  assert.equal(sendCount, 0, 'API-key message cannot bypass suppression');

  await queue.sendQueuedMessage({
    id: 2,
    user_id: 1,
    api_key_id: null,
    recipient: '15550001111',
    body: 'You have been unsubscribed.',
    payload: JSON.stringify({ source: 'opt_out_confirmation', allow_suppressed_confirmation: true })
  });
  assert.equal(sendCount, 1, 'Internal opt_out_confirmation bypasses suppression');
});
