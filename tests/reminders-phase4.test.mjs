import test from 'node:test';
import assert from 'node:assert/strict';
import { processDueReminders, toMysqlUtcDatetime } from '../worker/reminders.mjs';
import { remindersTool } from '../worker/system-tools/reminders.mjs';
import { sendWhatsappTool } from '../worker/system-tools/send-whatsapp.mjs';
import { handlePendingClarificationOrHelp } from '../worker/pending-clarification.mjs';
import { UniversalToolsRegistry } from '../worker/tools-engine.mjs';
import { BOT_SUPERIOR_PRIORITY } from '../worker/queue-priority.mjs';

function createPhase4MockDb({ contacts = [] } = {}) {
  const state = {
    contacts,
    reminders: [],
    pendingActions: [],
    messageQueue: [],
    nextReminderId: 1,
    nextPendingId: 1,
    nextQueueId: 1
  };

  const db = {
    state,
    async execute(sql, params = []) {
      const q = sql.replace(/\s+/g, ' ').trim();

      if (q.startsWith('SELECT tools_config FROM ai_agent_settings')) return [[{ tools_config: null }]];
      if (q.startsWith('SELECT phone FROM users WHERE id = ?')) return [[{ phone: '15550002222' }]];

      if (q.includes('FROM contacts WHERE user_id = ?')) {
        const userId = params[0];
        const term = String(params[1] || '').replace(/%/g, '').toLowerCase();
        const matches = state.contacts.filter(c =>
          c.user_id === userId &&
          (c.name.toLowerCase().includes(term) || c.phone_digits.includes(term))
        );
        return [matches];
      }

      if (q.startsWith("UPDATE ai_pending_actions SET status = 'cancelled'")) {
        const [userId, convId] = params;
        for (const p of state.pendingActions) {
          if (p.user_id === userId && p.conversation_id === convId && p.status === 'pending') {
            p.status = 'cancelled';
          }
        }
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith('UPDATE ai_pending_actions SET status = "cancelled"')) {
        const [userId, actionCode] = params;
        const row = state.pendingActions.find(p => p.user_id === userId && p.action_code === actionCode && p.status === 'pending');
        if (!row) return [{ affectedRows: 0 }];
        row.status = 'cancelled';
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith('INSERT INTO ai_pending_actions')) {
        let userId, convId, actionCode, toolSlug, toolArgs, previewSummary, expiresAt;
        if (q.includes("'clarify_whatsapp_recipient'")) {
          [userId, convId, actionCode, toolArgs, previewSummary, expiresAt] = params;
          toolSlug = 'clarify_whatsapp_recipient';
        } else if (q.includes("'send_whatsapp'")) {
          [userId, convId, actionCode, toolArgs, previewSummary, expiresAt] = params;
          toolSlug = 'send_whatsapp';
        } else {
          [userId, convId, actionCode, toolSlug, toolArgs, previewSummary, expiresAt] = params;
        }
        const row = {
          id: state.nextPendingId++,
          user_id: userId,
          conversation_id: convId,
          action_code: actionCode,
          tool_slug: toolSlug,
          tool_arguments: toolArgs,
          preview_summary: previewSummary,
          status: 'pending',
          expires_at: expiresAt
        };
        state.pendingActions.push(row);
        return [{ insertId: row.id }];
      }
      if (q.startsWith('SELECT * FROM ai_pending_actions WHERE user_id = ? AND action_code = ?')) {
        return [state.pendingActions.filter(p => p.user_id === params[0] && p.action_code === params[1] && p.status === 'pending')];
      }
      if (q.startsWith("UPDATE ai_pending_actions SET status = 'confirmed'")) {
        const row = state.pendingActions.find(p => p.id === params[0] && p.status === 'pending');
        if (!row) return [{ affectedRows: 0 }];
        row.status = 'confirmed';
        return [{ affectedRows: 1 }];
      }

      if (q.startsWith('INSERT INTO ai_reminders')) {
        const [userId, convId, phone, recipientJid, title, message, remindAt, tz, repeatRule, actionType, actionPayload] = params;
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
          action_type: actionType,
          action_payload: actionPayload,
          status: 'pending',
          claim_token: null,
          claimed_at: null,
          sent_at: null
        };
        state.reminders.push(row);
        return [{ insertId: row.id }];
      }
      if (q.startsWith("UPDATE ai_reminders SET status = 'pending', claim_token = NULL, claimed_at = NULL WHERE status = 'processing'")) return [{ affectedRows: 0 }];
      if (q.startsWith("SELECT * FROM ai_reminders WHERE status = 'pending' AND remind_at <= ?")) {
        return [state.reminders.filter(r => r.status === 'pending' && r.remind_at <= params[0]).map(r => ({ ...r }))];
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
        state.messageQueue.push({ user_id: userId, recipient, normalized_recipient: normalizedRecipient, body, payload, priority });
        return [{ insertId: state.nextQueueId++ }];
      }

      throw new Error(`Unhandled mock SQL: ${q}`);
    }
  };
  return db;
}

test('Phase 4 action reminder: create draft shows action -> fire stages WhatsApp draft (no auto-send, provider down) -> Yes sends once / Cancel sends nothing', async () => {
  const originalFetch = globalThis.fetch;
  globalThis.fetch = async () => { throw new Error('Provider down'); };

  try {
    const db = createPhase4MockDb({
      contacts: [{ id: 5, user_id: 1, name: 'Shivam', phone_number: '15550007777', normalized_phone: '15550007777', phone_digits: '15550007777', phone_masked: '+1***7777', opt_in: 1, notes: '' }]
    });
    const nowMs = Date.parse('2026-12-15T10:00:00Z');
    const ctx = {
      userId: 1,
      conversationId: 88,
      db,
      callerRole: 'admin',
      callerPhone: '15550002222',
      callerJid: '15550002222@s.whatsapp.net',
      agentMode: 'personal',
      nowMs
    };

    // 1. Create action-linked reminder
    const stage = await UniversalToolsRegistry.executeTool(
      'reminders',
      {
        action: 'create',
        title: 'Message Shivam',
        remind_at: '2026-12-15T16:00:00',
        action_type: 'send_whatsapp',
        action_recipient_name: 'Shivam',
        action_message: 'Meeting is tomorrow'
      },
      [remindersTool],
      ctx
    );
    assert.equal(stage.staged, true);
    assert.match(stage.summary, /stage WhatsApp draft to Shivam/i);

    const conf = await UniversalToolsRegistry.executeTool('confirm_pending_action', { action_code: stage.action_code }, [remindersTool], ctx);
    assert.equal(conf.success, true);
    assert.equal(db.state.reminders.length, 1);
    assert.equal(db.state.reminders[0].action_type, 'send_whatsapp');
    assert.equal(db.state.messageQueue.length, 0);

    // 2. Concurrent fire -> stages send_whatsapp draft ONLY, never auto-sends to Shivam!
    const fireMs = Date.parse('2026-12-15T10:30:05Z');
    const [f1, f2] = await Promise.all([
      processDueReminders({ db, triggerQueue: () => {}, nowMs: fireMs, instanceId: 'w1' }),
      processDueReminders({ db, triggerQueue: () => {}, nowMs: fireMs, instanceId: 'w2' })
    ]);
    assert.equal(f1.sent + f2.sent, 1);
    assert.equal(db.state.messageQueue.length, 1);
    assert.equal(db.state.messageQueue[0].recipient, '15550002222@s.whatsapp.net');
    assert.equal(db.state.messageQueue[0].priority, BOT_SUPERIOR_PRIORITY);
    assert.match(db.state.messageQueue[0].body, /WhatsApp Draft/);
    assert.match(db.state.messageQueue[0].body, /Meeting is tomorrow/);

    const stagedSend = db.state.pendingActions.find(p => p.tool_slug === 'send_whatsapp' && p.status === 'pending');
    assert.ok(stagedSend, 'Expected staged send_whatsapp pending action');
    assert.equal(db.state.pendingActions.filter(p => p.tool_slug === 'send_whatsapp' && p.status === 'pending').length, 1);

    // 3. Owner replies Yes -> sends ONCE to Shivam at priority 100
    const yesRes = await handlePendingClarificationOrHelp({
      db,
      userId: 1,
      conversationId: 88,
      activeAgentMode: 'personal',
      pendingAction: stagedSend,
      consolidatedText: 'Yes',
      tools: [remindersTool, sendWhatsappTool],
      toolsContext: ctx
    });
    assert.equal(yesRes.handled, true);
    assert.match(yesRes.replyText, /WhatsApp Queued/);
    assert.equal(db.state.messageQueue.length, 2);
    assert.equal(db.state.messageQueue[1].recipient, '15550007777@s.whatsapp.net');
    assert.equal(db.state.messageQueue[1].body, 'Meeting is tomorrow');
    assert.equal(db.state.messageQueue[1].priority, BOT_SUPERIOR_PRIORITY);

    // 4. Cancel path -> nothing sent to contact
    db.state.reminders.push({
      id: 2,
      user_id: 1,
      conversation_id: 88,
      recipient_phone: '15550002222',
      recipient_jid: '15550002222@s.whatsapp.net',
      title: 'Message Shivam 2',
      message: null,
      remind_at: toMysqlUtcDatetime(fireMs - 1000),
      timezone: 'Asia/Calcutta',
      repeat_rule: null,
      action_type: 'send_whatsapp',
      action_payload: JSON.stringify({ recipient_name: 'Shivam', message: 'Do not send me' }),
      status: 'pending',
      claim_token: null,
      claimed_at: null,
      sent_at: null
    });
    await processDueReminders({ db, triggerQueue: () => {}, nowMs: fireMs + 5000 });
    const staged2 = db.state.pendingActions.find(p => p.tool_slug === 'send_whatsapp' && p.status === 'pending');
    const cancelRes = await handlePendingClarificationOrHelp({
      db,
      userId: 1,
      conversationId: 88,
      activeAgentMode: 'personal',
      pendingAction: staged2,
      consolidatedText: 'Cancel',
      tools: [remindersTool, sendWhatsappTool],
      toolsContext: ctx
    });
    assert.equal(cancelRes.handled, true);
    assert.match(cancelRes.replyText, /Cancelled/);
    assert.equal(db.state.messageQueue.filter(m => m.body === 'Do not send me').length, 0);
  } finally {
    globalThis.fetch = originalFetch;
  }
});

test('Phase 4 ambiguous contact at fire time: stages clarification (no guess), reply "1" stages draft', async () => {
  const db = createPhase4MockDb({
    contacts: [
      { id: 10, user_id: 1, name: 'Rahul Sharma', phone_number: '15550003333', normalized_phone: '15550003333', phone_digits: '15550003333', phone_masked: '+1***3333', opt_in: 1, notes: '' },
      { id: 11, user_id: 1, name: 'Rahul Verma', phone_number: '15550004444', normalized_phone: '15550004444', phone_digits: '15550004444', phone_masked: '+1***4444', opt_in: 1, notes: '' }
    ]
  });
  const nowMs = Date.parse('2026-12-15T12:00:00Z');

  db.state.reminders.push({
    id: 1,
    user_id: 1,
    conversation_id: 99,
    recipient_phone: '15550002222',
    recipient_jid: '15550002222@s.whatsapp.net',
    title: 'Ping Rahul',
    message: null,
    remind_at: toMysqlUtcDatetime(nowMs - 1000),
    timezone: 'Asia/Calcutta',
    repeat_rule: null,
    action_type: 'send_whatsapp',
    action_payload: JSON.stringify({ recipient_name: 'Rahul', message: 'Are we on for 5pm?' }),
    status: 'pending',
    claim_token: null,
    claimed_at: null,
    sent_at: null
  });

  const fired = await processDueReminders({ db, triggerQueue: () => {}, nowMs });
  assert.equal(fired.sent, 1);
  assert.equal(db.state.messageQueue.length, 1);
  assert.match(db.state.messageQueue[0].body, /Multiple contacts match "Rahul"/);

  const clarPending = db.state.pendingActions.find(p => p.tool_slug === 'clarify_whatsapp_recipient' && p.status === 'pending');
  assert.ok(clarPending);

  const pick1 = await handlePendingClarificationOrHelp({
    db,
    userId: 1,
    conversationId: 99,
    activeAgentMode: 'personal',
    pendingAction: clarPending,
    consolidatedText: '1',
    tools: [remindersTool, sendWhatsappTool],
    toolsContext: { userId: 1, db, callerRole: 'admin', agentMode: 'personal' }
  });
  assert.equal(pick1.handled, true);
  assert.match(pick1.replyText, /WhatsApp Draft/);
  assert.match(pick1.replyText, /Rahul (Sharma|Verma)/);
});

test('Phase 4 fallback parser: English & Hinglish message phrasings populate action, plain reminders do NOT', async () => {
  const db = createPhase4MockDb({
    contacts: [{ id: 5, user_id: 1, name: 'Shivam', phone_number: '15550007777', normalized_phone: '15550007777', phone_masked: '+1***7777', opt_in: 1, notes: '' }]
  });
  const nowMs = Date.parse('2026-12-15T10:00:00Z');
  const ctx = {
    userId: 1,
    conversationId: 88,
    db,
    callerRole: 'admin',
    callerPhone: '15550002222',
    callerJid: '15550002222@s.whatsapp.net',
    agentMode: 'personal',
    nowMs
  };

  // English phrasing without explicit action_* args
  const engStage = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'create', title: 'Message Shivam that meeting is tomorrow', remind_at: '2026-12-15T16:00:00' },
    [remindersTool],
    ctx
  );
  assert.equal(engStage.staged, true);
  assert.match(engStage.summary, /stage WhatsApp draft to Shivam: "meeting is tomorrow"/i);

  // Hinglish phrasing without explicit action_* args
  const hiStage = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'create', title: 'Shivam ko message karna ki kal meeting hai', remind_at: '2026-12-15T16:00:00' },
    [remindersTool],
    ctx
  );
  assert.equal(hiStage.staged, true);
  assert.match(hiStage.summary, /stage WhatsApp draft to Shivam: "kal meeting hai"/i);

  // Plain reminder does NOT become an action reminder (executes directly without staging)
  const plainRes = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'create', title: 'Call Mom', remind_at: '2026-12-15T16:00:00' },
    [remindersTool],
    ctx
  );
  assert.equal(plainRes.success, true);
  assert.equal(plainRes.staged, undefined);
  assert.doesNotMatch(plainRes.message, /Action at fire/i);
});
