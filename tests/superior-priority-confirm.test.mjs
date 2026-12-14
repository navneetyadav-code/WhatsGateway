import test from 'node:test';
import assert from 'node:assert/strict';
import { BOT_SUPERIOR_PRIORITY, CAMPAIGN_NORMAL_PRIORITY } from '../worker/queue-priority.mjs';
import { handlePendingClarificationOrHelp, isPendingConfirmReply, isPendingCancelReply } from '../worker/pending-clarification.mjs';
import { processDueReminders, toMysqlUtcDatetime } from '../worker/reminders.mjs';
import { remindersTool } from '../worker/system-tools/reminders.mjs';
import { sendWhatsappTool } from '../worker/system-tools/send-whatsapp.mjs';
import { classifyProviderError } from '../worker/provider-keys.mjs';

function createPriorityAndConfirmMockDb() {
  const state = {
    reminders: [],
    pendingActions: [],
    messageQueue: [],
    nextReminderId: 1,
    nextQueueId: 1
  };

  // Seed 1000 queued campaign/normal rows (priority 5)
  for (let i = 1; i <= 1000; i++) {
    state.messageQueue.push({
      id: state.nextQueueId++,
      user_id: 1,
      recipient: `1555000${String(i).padStart(4, '0')}@s.whatsapp.net`,
      normalized_recipient: `1555000${String(i).padStart(4, '0')}`,
      body: `Campaign message #${i}`,
      payload: JSON.stringify({ source: 'campaign', campaign_id: 99 }),
      priority: CAMPAIGN_NORMAL_PRIORITY,
      status: 'queued',
      available_at: '2026-12-15 00:00:00'
    });
  }

  const db = {
    state,
    async execute(sql, params = []) {
      const q = sql.replace(/\s+/g, ' ').trim();

      if (q.startsWith('SELECT tools_config FROM ai_agent_settings')) {
        return [[{ tools_config: null }]];
      }
      if (q.startsWith('SELECT phone FROM users WHERE id = ?')) {
        return [[{ phone: '15550009999' }]];
      }

      if (q.startsWith('SELECT * FROM ai_pending_actions WHERE user_id = ? AND action_code = ?')) {
        const [userId, actionCode] = params;
        const now = Date.now();
        const found = state.pendingActions.filter(p =>
          p.user_id === userId &&
          p.action_code === actionCode &&
          p.status === 'pending' &&
          new Date(p.expires_at).getTime() > now
        );
        return [found];
      }
      if (q.startsWith("UPDATE ai_pending_actions SET status = 'confirmed'")) {
        const [id] = params;
        const row = state.pendingActions.find(p => p.id === id && p.status === 'pending' && new Date(p.expires_at).getTime() > Date.now());
        if (!row) return [{ affectedRows: 0 }];
        row.status = 'confirmed';
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith('UPDATE ai_pending_actions SET status = "cancelled"')) {
        const [userId, actionCode] = params;
        let count = 0;
        for (const p of state.pendingActions) {
          if (p.user_id === userId && p.action_code === actionCode && p.status === 'pending') {
            p.status = 'cancelled';
            count++;
          }
        }
        return [{ affectedRows: count }];
      }

      if (q.startsWith('INSERT INTO ai_reminders')) {
        const [userId, convId, phone, recipientJid, title, message, remindAt, tz, repeatRule] = params;
        const row = {
          id: state.nextReminderId++,
          user_id: userId,
          conversation_id: convId,
          recipient_phone: phone,
          recipient_jid: recipientJid,
          title,
          message,
          remind_at: remindAt,
          timezone: tz,
          repeat_rule: repeatRule,
          status: 'pending',
          claim_token: null,
          claimed_at: null,
          sent_at: null
        };
        state.reminders.push(row);
        return [{ insertId: row.id }];
      }
      if (q.startsWith("UPDATE ai_reminders SET status = 'pending', claim_token = NULL")) {
        return [{ affectedRows: 0 }];
      }
      if (q.startsWith("SELECT * FROM ai_reminders WHERE status = 'pending' AND remind_at <= ?")) {
        const [nowUtc] = params;
        return [state.reminders.filter(r => r.status === 'pending' && r.remind_at <= nowUtc)];
      }
      if (q.startsWith("UPDATE ai_reminders SET status = 'processing'")) {
        const [claimToken, claimedAt, id] = params;
        const r = state.reminders.find(x => x.id === id && x.status === 'pending' && x.sent_at === null);
        if (!r) return [{ affectedRows: 0 }];
        r.status = 'processing';
        r.claim_token = claimToken;
        r.claimed_at = claimedAt;
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith("UPDATE ai_reminders SET status = 'sent'")) {
        const [sentAt, id, claimToken] = params;
        const r = state.reminders.find(x => x.id === id && x.claim_token === claimToken);
        if (!r) return [{ affectedRows: 0 }];
        r.status = 'sent';
        r.sent_at = sentAt;
        r.claim_token = null;
        return [{ affectedRows: 1 }];
      }

      if (q.startsWith('INSERT INTO message_queue')) {
        const [userId, recipient, normalizedRecipient, body, payload, priority] = params;
        const row = {
          id: state.nextQueueId++,
          user_id: userId,
          recipient,
          normalized_recipient: normalizedRecipient,
          body,
          payload,
          priority,
          status: 'queued',
          available_at: '2026-12-15 00:01:00'
        };
        state.messageQueue.push(row);
        return [{ insertId: row.id }];
      }

      throw new Error(`Unhandled mock SQL: ${q}`);
    }
  };

  return db;
}

test('Superior bot priority: reminder and send_whatsapp enqueue at priority 100 and jump ahead of 1000 campaign rows', async () => {
  assert.equal(BOT_SUPERIOR_PRIORITY, 100);
  assert.equal(CAMPAIGN_NORMAL_PRIORITY, 5);

  const db = createPriorityAndConfirmMockDb();
  const baseMs = Date.parse('2026-12-15T12:00:00Z');

  // Due reminder
  db.state.reminders.push({
    id: 1,
    user_id: 1,
    conversation_id: 10,
    recipient_phone: '15550009999',
    title: 'Urgent call',
    message: null,
    remind_at: toMysqlUtcDatetime(baseMs - 30_000),
    timezone: 'Asia/Calcutta',
    status: 'pending',
    claim_token: null,
    claimed_at: null,
    sent_at: null
  });

  await processDueReminders({ db, triggerQueue: () => {}, nowMs: baseMs });

  // Direct send_whatsapp tool execute
  await sendWhatsappTool.execute(
    { phone: '15550008888', recipient_name: 'Alex', message: 'On my way' },
    { userId: 1, db, callerRole: 'admin', agentMode: 'personal', skipConfirmation: true }
  );

  assert.equal(db.state.messageQueue.length, 1002);

  // Simulate claimNextMessage ORDER BY priority DESC, available_at ASC, id ASC LIMIT 1
  const sorted = [...db.state.messageQueue]
    .filter(m => m.status === 'queued')
    .sort((a, b) => (b.priority - a.priority) || a.available_at.localeCompare(b.available_at) || (a.id - b.id));

  assert.equal(sorted[0].priority, 100);
  assert.match(sorted[0].body, /Urgent call/);
  assert.equal(sorted[1].priority, 100);
  assert.equal(sorted[1].body, 'On my way');
  assert.equal(sorted[2].priority, 5);
});

test('Confirm-flow deterministic & LLM-free: Yes/haan/confirm/Cancel execute with provider fetch throwing', async () => {
  const originalFetch = globalThis.fetch;
  globalThis.fetch = async () => {
    throw new Error('Provider fetch MUST NOT be called during confirm/cancel');
  };

  try {
    const db = createPriorityAndConfirmMockDb();
    const futureIso = new Date(Date.now() + 2 * 3600 * 1000).toISOString();

    for (const variant of ['Yes', 'yes', 'confirm', 'haan']) {
      const actionCode = `ACT-${variant.toUpperCase()}`;
      const pendingAction = {
        id: db.state.pendingActions.length + 1,
        user_id: 1,
        conversation_id: 42,
        action_code: actionCode,
        tool_slug: 'reminders',
        tool_arguments: JSON.stringify({
          action: 'create',
          title: `Drink water (${variant})`,
          remind_at: futureIso,
          timezone: 'Asia/Calcutta',
          recipient_phone: '15550009999'
        }),
        preview_summary: `Set reminder: "Drink water (${variant})"`,
        status: 'pending',
        expires_at: new Date(Date.now() + 15 * 60 * 1000)
      };
      db.state.pendingActions.push(pendingAction);

      const res = await handlePendingClarificationOrHelp({
        db,
        userId: 1,
        conversationId: 42,
        activeAgentMode: 'personal',
        pendingAction,
        consolidatedText: variant,
        tools: [remindersTool, sendWhatsappTool],
        toolsContext: { userId: 1, db, callerRole: 'admin', agentMode: 'personal' }
      });

      assert.equal(res.handled, true);
      assert.match(res.replyText, /Reminder Set/i);
    }

    assert.equal(db.state.reminders.length, 4);

    // Confirm twice on same pendingAction -> idempotent (no duplicate reminder)
    const dupRes = await handlePendingClarificationOrHelp({
      db,
      userId: 1,
      conversationId: 42,
      activeAgentMode: 'personal',
      pendingAction: db.state.pendingActions[0], // now status = 'confirmed'
      consolidatedText: 'Yes',
      tools: [remindersTool],
      toolsContext: { userId: 1, db, callerRole: 'admin', agentMode: 'personal' }
    });
    assert.equal(dupRes.handled, false);
    assert.equal(db.state.reminders.length, 4);

    // Cancel variant
    const cancelAction = {
      id: 99,
      user_id: 1,
      conversation_id: 42,
      action_code: 'ACT-CANCEL1',
      tool_slug: 'reminders',
      tool_arguments: JSON.stringify({ action: 'create', title: 'Discard me', remind_at: futureIso }),
      preview_summary: 'Set reminder: "Discard me"',
      status: 'pending',
      expires_at: new Date(Date.now() + 15 * 60 * 1000)
    };
    db.state.pendingActions.push(cancelAction);

    const cancelRes = await handlePendingClarificationOrHelp({
      db,
      userId: 1,
      conversationId: 42,
      activeAgentMode: 'personal',
      pendingAction: cancelAction,
      consolidatedText: 'Cancel',
      tools: [remindersTool],
      toolsContext: { userId: 1, db, callerRole: 'admin', agentMode: 'personal' }
    });
    assert.equal(cancelRes.handled, true);
    assert.match(cancelRes.replyText, /Cancelled/i);
    assert.equal(db.state.reminders.length, 4);

    // Expired draft confirm -> deterministic error, no LLM call
    const expiredAction = {
      id: 100,
      user_id: 1,
      conversation_id: 42,
      action_code: 'ACT-EXPIRED1',
      tool_slug: 'reminders',
      tool_arguments: JSON.stringify({ action: 'create', title: 'Late', remind_at: futureIso }),
      preview_summary: 'Set reminder: "Late"',
      status: 'pending',
      expires_at: new Date(Date.now() - 60 * 1000)
    };
    db.state.pendingActions.push(expiredAction);

    const expRes = await handlePendingClarificationOrHelp({
      db,
      userId: 1,
      conversationId: 42,
      activeAgentMode: 'personal',
      pendingAction: expiredAction,
      consolidatedText: 'Yes',
      tools: [remindersTool],
      toolsContext: { userId: 1, db, callerRole: 'admin', agentMode: 'personal' }
    });
    assert.equal(expRes.handled, true);
    assert.match(expRes.replyText, /expired|not found/i);
    assert.equal(db.state.reminders.length, 4);

    assert.equal(isPendingConfirmReply('haan!'), true);
    assert.equal(isPendingCancelReply('mat bhejo'), true);
  } finally {
    globalThis.fetch = originalFetch;
  }
});

test('Provider error classification: 400 API_KEY_INVALID rotates keys while 400 tool-call validation stays request error', () => {
  const geminiKeyErr = Object.assign(new Error('Gemini API error status 400: API key not valid. Please pass a valid API key.'), { status: 400 });
  assert.equal(classifyProviderError(geminiKeyErr).isRequestError, false);

  const groqSchemaErr = Object.assign(new Error('Groq API error (400): {"error":{"message":"tool-call validation failed"}}'), { status: 400 });
  assert.equal(classifyProviderError(groqSchemaErr).isRequestError, true);
});
