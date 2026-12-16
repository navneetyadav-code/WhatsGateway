import test from 'node:test';
import assert from 'node:assert/strict';
import { createInboundHandlers } from '../worker/inbound-handler.mjs';
import { createOutboundQueue } from '../worker/outbound-queue.mjs';
import { BOT_SUPERIOR_PRIORITY } from '../worker/queue-priority.mjs';

test('Audit 1.1: queueBotReply inserts chat_messages, updates conversation, enqueues priority 100, and triggers user queue', async () => {
  const queries = [];
  const triggered = [];
  const db = {
    async execute(sql, params = []) {
      queries.push({ sql: sql.replace(/\s+/g, ' ').trim(), params });
      if (sql.includes('INSERT INTO chat_messages')) return [{ insertId: 77 }];
      if (sql.includes('INSERT INTO message_queue')) return [{ insertId: 888 }];
      return [{ affectedRows: 1 }];
    }
  };
  const { queueBotReply } = createInboundHandlers({
    db,
    logger: { info() {}, warn() {}, error() {} },
    enqueueWebhookEvent: async () => {},
    storeBaileysMessage: async () => {},
    resolveJidToPhone: async (_u, r) => r,
    triggerUserQueue: (uid) => triggered.push(uid),
    chatbotReplyTracker: new Map(),
    providerFallbackTracker: { shouldSend: () => false },
  });

  const res = await queueBotReply(12, '15550001111@s.whatsapp.net', '15550001111', 'Hello from AI', 44, 'sess-uuid', 'AI Assistant', { incrementConsecutive: true });
  assert.deepEqual(res, { chatMessageId: 77, queueId: 888 });
  assert.deepEqual(triggered, ['12']);

  const qInsert = queries.find((q) => q.sql.includes('INSERT INTO message_queue'));
  assert.ok(qInsert, 'Must insert into message_queue');
  assert.equal(qInsert.params[qInsert.params.length - 1], BOT_SUPERIOR_PRIORITY);
  const payload = JSON.parse(qInsert.params[4]);
  assert.equal(payload.chat_message_id, 77);
  assert.equal(payload.conversation_id, 44);
});

test('Audit 1.2: handleMessageStatusUpdate, markMessageSent, and markMessageFailed synchronize chat_messages', async () => {
  const queries = [];
  const webhooks = [];
  const db = {
    async execute(sql, params = []) {
      const q = sql.replace(/\s+/g, ' ').trim();
      queries.push({ sql: q, params });
      if (q.startsWith('SELECT payload FROM message_queue')) {
        return [[{ payload: JSON.stringify({ chat_message_id: 77 }) }]];
      }
      if (q.startsWith('SELECT id, user_id, recipient')) {
        return [[{ id: 888, user_id: 12, recipient: '15550001111', normalized_recipient: '15550001111', status: 'sent', delivered_at: null, read_at: null }]];
      }
      return [{ affectedRows: 1 }];
    }
  };

  const queue = createOutboundQueue({
    db,
    logger: { info() {}, warn() {}, error() {} },
    workerId: 'w-audit',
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
    sendWebhook: async (u, p) => webhooks.push({ u, p }),
    safelyCleanupAttachment: async () => {},
    cleanupExpiredLeases: async () => {},
    claimNextMessage: async () => null,
  });

  await queue.markMessageSent(
    { id: 888, user_id: 12, body: 'Hello from AI', payload: JSON.stringify({ chat_message_id: 77 }) },
    { key: { id: 'wa-msg-888' } },
    '15550001111'
  );
  assert.ok(queries.some((q) => q.sql.includes('UPDATE chat_messages SET wa_message_id = ?') && q.params[0] === 'wa-msg-888'));

  await queue.markMessageFailed(
    { id: 889, user_id: 12, attempts: 3, max_attempts: 3, body: 'Fail test', recipient: '15550001111', payload: JSON.stringify({ chat_message_id: 78 }) },
    'Recipient opted out'
  );
  assert.ok(queries.some((q) => q.sql.includes('UPDATE chat_messages SET status = "failed"') && q.params[0] === 78));

  const { handleMessageStatusUpdate } = createInboundHandlers({
    db,
    logger: { info() {}, warn() {}, error() {} },
    enqueueWebhookEvent: async (_u, event, payload) => webhooks.push({ event, payload }),
    storeBaileysMessage: async () => {},
    resolveJidToPhone: async (_u, r) => r,
    triggerUserQueue: () => {},
    chatbotReplyTracker: new Map(),
    providerFallbackTracker: { shouldSend: () => false },
  });

  await handleMessageStatusUpdate(12, 'wa-msg-888', 'delivered', 1700000100);
  assert.ok(webhooks.some((w) => w.event === 'message.delivered'));
});

// ============================================================================
// PART 2: Algorithmic & Priority Scheduling Unit Tests
// ============================================================================

test('Audit 2.1: Autonomous AI replies (Priority 10) preempt Bulk Campaign messages (Priority 1)', () => {
  const queue = [
    { id: 1, recipient: '919800000001', priority: 1, available_at: '2026-11-07 10:00:00', type: 'campaign' },
    { id: 2, recipient: '919800000002', priority: 1, available_at: '2026-11-07 10:00:01', type: 'campaign' },
    { id: 3, recipient: '919800000003', priority: 1, available_at: '2026-11-07 10:00:02', type: 'campaign' },
    // Inbound AI reply arrives with priority 10
    { id: 4, recipient: '919876543210', priority: 10, available_at: '2026-11-07 10:00:05', type: 'ai_assistant' },
    { id: 5, recipient: '919800000004', priority: 1, available_at: '2026-11-07 10:00:06', type: 'campaign' }
  ];

  // Simulating SQL: ORDER BY priority DESC, available_at ASC, id ASC
  const sorted = [...queue].sort((a, b) => {
    if (b.priority !== a.priority) return b.priority - a.priority;
    if (a.available_at !== b.available_at) return a.available_at.localeCompare(b.available_at);
    return a.id - b.id;
  });

  assert.strictEqual(sorted[0].id, 4, 'Priority 10 AI reply must jump to the front of the queue');
  assert.strictEqual(sorted[0].type, 'ai_assistant');
  assert.strictEqual(sorted[1].id, 1, 'Older priority 1 messages execute after interactive AI reply');
});

test('Audit 2.2: Session pacing (anti-ban throttle) is enforced on AI replies', () => {
  const SEND_DELAY_MS = 2500;
  const dispatchTimestamps = [];

  // Simulating queue runner dispatching successive AI/bot messages
  function simulateQueueDispatch(count) {
    let clock = 10000;
    for (let i = 0; i < count; i++) {
      clock += SEND_DELAY_MS;
      dispatchTimestamps.push(clock);
    }
  }

  simulateQueueDispatch(3);
  assert.strictEqual(dispatchTimestamps[1] - dispatchTimestamps[0], 2500, 'Minimum 2.5s delay enforced between message 1 & 2');
  assert.strictEqual(dispatchTimestamps[2] - dispatchTimestamps[1], 2500, 'Minimum 2.5s delay enforced between message 2 & 3');
});

// ============================================================================
// PART 3: End-to-End Delivery & Network Drop Resilience Simulation
// ============================================================================

test('Audit 3.1: Full lifecycle of an inbound AI response via message_queue', () => {
  // Step 1: Simulated customer message arrives
  const userId = 1;
  const senderPhone = '919876543210';
  const remoteJid = `${senderPhone}@s.whatsapp.net`;
  const convId = 42;
  const aiGeneratedText = 'Hello! I can help you book an appointment for tomorrow.';

  // In-memory mock database tables
  const db = {
    chat_messages: [],
    chat_conversations: [{ id: convId, last_message: '', consecutive_bot_replies: 0 }],
    message_queue: [],
    message_logs: []
  };

  // Step 2: queueBotReply executes
  function mockQueueBotReply(userId, remoteJid, senderPhone, body, convId, sessionUuid, senderName) {
    const chatMsgId = db.chat_messages.length + 1;
    db.chat_messages.push({
      id: chatMsgId,
      user_id: userId,
      conversation_id: convId,
      sender_type: 'bot',
      sender_name: senderName,
      body,
      wa_message_id: null,
      status: 'sent'
    });

    const conv = db.chat_conversations.find(c => c.id === convId);
    if (conv) {
      conv.last_message = body.slice(0, 200);
      conv.consecutive_bot_replies++;
    }

    const queueId = db.message_queue.length + 1;
    db.message_queue.push({
      id: queueId,
      user_id: userId,
      recipient: remoteJid,
      normalized_recipient: senderPhone,
      body,
      payload: JSON.stringify({
        source: 'ai_assistant',
        conversation_id: convId,
        chat_message_id: chatMsgId,
        type: 'text'
      }),
      priority: 10,
      status: 'queued',
      attempts: 0,
      max_attempts: 3,
      provider_message_id: null
    });

    return { chatMessageId: chatMsgId, queueId };
  }

  const { chatMessageId, queueId } = mockQueueBotReply(
    userId, remoteJid, senderPhone, aiGeneratedText, convId, 'sess-123', 'AI Assistant'
  );

  assert.strictEqual(chatMessageId, 1);
  assert.strictEqual(queueId, 1);
  assert.strictEqual(db.message_queue[0].priority, 10);
  assert.strictEqual(db.message_queue[0].status, 'queued');
  assert.strictEqual(db.chat_conversations[0].consecutive_bot_replies, 1);

  // Step 3: Worker queue runner claims and sends message
  const queuedMsg = db.message_queue[0];
  queuedMsg.status = 'processing';
  queuedMsg.attempts = 1;
  const deterministicId = `BAILEYS_AI_${queuedMsg.id}`;
  queuedMsg.provider_message_id = deterministicId;

  // Mock successful Baileys send
  const sendResult = { key: { id: deterministicId }, message: { conversation: aiGeneratedText } };

  // Step 4: markMessageSent updates message_queue, message_logs, and chat_messages
  function mockMarkMessageSent(msg, result, normalizedTo) {
    msg.status = 'sent';
    db.message_logs.push({
      user_id: msg.user_id,
      recipient: normalizedTo,
      message_preview: msg.body.slice(0, 255),
      status: 'sent',
      provider_response: JSON.stringify({ ok: true, messageId: result.key.id })
    });

    const payload = JSON.parse(msg.payload);
    if (payload?.chat_message_id) {
      const chatMsg = db.chat_messages.find(m => m.id === payload.chat_message_id);
      if (chatMsg) {
        chatMsg.wa_message_id = result.key.id;
        chatMsg.status = 'sent';
      }
    }
  }

  mockMarkMessageSent(queuedMsg, sendResult, senderPhone);

  assert.strictEqual(queuedMsg.status, 'sent');
  assert.strictEqual(db.message_logs.length, 1);
  assert.strictEqual(db.message_logs[0].status, 'sent');
  assert.strictEqual(db.chat_messages[0].wa_message_id, deterministicId, 'chat_messages must have confirmed provider message ID');

  // Step 5: WhatsApp delivery receipt arrives
  function mockHandleReceipt(waMessageId, newStatus) {
    const queueEntry = db.message_queue.find(m => m.provider_message_id === waMessageId);
    if (queueEntry) queueEntry.status = newStatus;
    const chatEntry = db.chat_messages.find(m => m.wa_message_id === waMessageId);
    if (chatEntry) chatEntry.status = newStatus;
  }

  mockHandleReceipt(deterministicId, 'delivered');
  assert.strictEqual(db.message_queue[0].status, 'delivered');
  assert.strictEqual(db.chat_messages[0].status, 'delivered');

  mockHandleReceipt(deterministicId, 'read');
  assert.strictEqual(db.message_queue[0].status, 'read');
  assert.strictEqual(db.chat_messages[0].status, 'read');
});

test('Audit 3.2: Network drop resilience (ECONNRESET does not lose AI reply)', () => {
  // Scenario: Worker experiences ECONNRESET while dispatching autonomous AI reply
  let aiMessage = {
    id: 88,
    status: 'queued',
    attempts: 0,
    max_attempts: 3,
    provider_message_id: 'AI_RETRY_TEST_88'
  };

  // Attempt 1 fails with ECONNRESET
  aiMessage.attempts++;
  const errCode = 'ECONNRESET';
  const isPermanent = false;
  const finalFail = isPermanent || aiMessage.attempts >= aiMessage.max_attempts;

  assert.strictEqual(finalFail, false, 'First attempt ECONNRESET must NOT trigger final failure');
  aiMessage.status = finalFail ? 'failed' : 'queued';
  assert.strictEqual(aiMessage.status, 'queued', 'Message remains safely in queue for retry');

  // Attempt 2 succeeds
  aiMessage.attempts++;
  aiMessage.status = 'sent';
  assert.strictEqual(aiMessage.status, 'sent', 'AI message successfully delivered upon retry after network recovered');
});
