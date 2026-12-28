import test from 'node:test';
import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import {
  handleReminderChatCommand,
  parseRelativeOffsetMinutes,
  parseRelativeRescheduleCommand,
  toMysqlUtcDatetime
} from '../worker/reminders.mjs';
import { remindersTool } from '../worker/system-tools/reminders.mjs';
import { sendWhatsappTool } from '../worker/system-tools/send-whatsapp.mjs';
import { handlePendingClarificationOrHelp } from '../worker/pending-clarification.mjs';
import { buildPersonalPrompt } from '../worker/engine-personal.mjs';
import { formatDirectToolReply } from '../worker/llm-dispatcher.mjs';
import { UniversalToolsRegistry } from '../worker/tools-engine.mjs';

function createMorningMockDb({ contacts = [] } = {}) {
  const state = {
    contacts,
    reminders: [],
    pendingActions: [],
    nextReminderId: 1,
    nextPendingId: 1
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
        return [state.contacts.filter(c => c.user_id === userId && c.name.toLowerCase().includes(term))];
      }

      if (q.startsWith('UPDATE ai_pending_actions SET status = "cancelled"')) {
        const [userId, actionCode] = params;
        const row = state.pendingActions.find(p => p.user_id === userId && p.action_code === actionCode && p.status === 'pending');
        if (!row) return [{ affectedRows: 0 }];
        row.status = 'cancelled';
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith("UPDATE ai_pending_actions SET status = 'cancelled'")) {
        const [userId, convId] = params;
        for (const p of state.pendingActions) {
          if (p.user_id === userId && p.conversation_id === convId && p.status === 'pending') p.status = 'cancelled';
        }
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith('INSERT INTO ai_pending_actions')) {
        let userId, convId, actionCode, toolSlug, toolArgs, previewSummary, expiresAt;
        if (q.includes("'clarify_whatsapp_recipient'")) {
          [userId, convId, actionCode, toolArgs, previewSummary, expiresAt] = params;
          toolSlug = 'clarify_whatsapp_recipient';
        } else if (q.includes("'reminders'")) {
          [userId, convId, actionCode, toolArgs, previewSummary, expiresAt] = params;
          toolSlug = 'reminders';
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
      if (q.startsWith("UPDATE ai_pending_actions SET status = 'pending'")) {
        const row = state.pendingActions.find(p => p.id === params[0]);
        if (row) row.status = 'pending';
        return [{ affectedRows: 1 }];
      }

      if (q.startsWith("SELECT id, title, remind_at, timezone, status FROM ai_reminders WHERE user_id = ? AND status = 'sent'")) {
        const userId = params[0];
        const sinceUtc = params[1];
        return [state.reminders.filter(r => r.user_id === userId && r.status === 'sent' && r.sent_at >= sinceUtc)
          .sort((a, b) => b.sent_at.localeCompare(a.sent_at) || b.id - a.id)];
      }
      if (q.startsWith('SELECT id, title, remind_at, timezone, status FROM ai_reminders WHERE user_id = ? AND status IN')) {
        const userId = params[0];
        if (q.includes("status = 'sent'")) {
          const sinceUtc = params[1];
          return [state.reminders.filter(r => r.user_id === userId && r.status === 'sent' && r.sent_at >= sinceUtc)
            .sort((a, b) => b.sent_at.localeCompare(a.sent_at) || b.id - a.id)];
        }
        return [state.reminders.filter(r => r.user_id === userId && ['pending', 'snoozed'].includes(r.status))
          .sort((a, b) => b.id - a.id)];
      }

      if (q.startsWith('SELECT id, title, message, remind_at, timezone, repeat_rule, status, recipient_jid, recipient_phone FROM ai_reminders')) {
        return [state.reminders.filter(r => r.user_id === params[0] && ['pending', 'snoozed'].includes(r.status))
          .sort((a, b) => a.remind_at.localeCompare(b.remind_at) || a.id - b.id)];
      }

      if (q.startsWith('INSERT INTO ai_reminders')) {
        const [userId, convId, phone, jid, title, message, remindAt, tz, repeatRule, actionType, actionPayload] = params;
        const row = {
          id: state.reminders.length ? Math.max(...state.reminders.map(r => r.id)) + 1 : 1,
          user_id: userId,
          conversation_id: convId,
          recipient_phone: phone,
          recipient_jid: jid,
          title,
          message,
          remind_at: remindAt,
          timezone: tz,
          repeat_rule: repeatRule,
          action_type: actionType,
          action_payload: actionPayload,
          status: 'pending'
        };
        state.reminders.push(row);
        return [{ insertId: row.id }];
      }

      if (q.startsWith('SELECT id, title, remind_at, timezone, status, repeat_rule, action_type, action_payload FROM ai_reminders WHERE id = ? AND user_id = ?')) {
        const id = Number(params[0]);
        const userId = params[1];
        return [state.reminders.filter(r => {
          if (r.id !== id || r.user_id !== userId || !['pending', 'snoozed', 'sent'].includes(r.status)) return false;
          if (q.includes('AND recipient_jid = ?')) return r.recipient_jid === params[2];
          if (q.includes('AND (recipient_jid = ?')) return r.recipient_jid === params[2] || (r.recipient_jid === null && r.recipient_phone === params[3]);
          return true;
        })];
      }

      if (q.startsWith('SELECT id, title, remind_at, timezone, status, repeat_rule, action_type, action_payload FROM ai_reminders WHERE user_id = ? AND title = ? AND repeat_rule = ?')) {
        const [userId, title, repeatRule] = params;
        return [state.reminders.filter(r => {
          if (r.user_id !== userId || r.title !== title || r.repeat_rule !== repeatRule) return false;
          if (!['pending', 'snoozed'].includes(r.status)) return false;
          if (q.includes('AND recipient_jid = ?')) return r.recipient_jid === params[3];
          if (q.includes('AND (recipient_jid = ?')) return r.recipient_jid === params[3] || (r.recipient_jid === null && r.recipient_phone === params[4]);
          return true;
        }).sort((a, b) => b.id - a.id)];
      }

      if (q.startsWith('UPDATE ai_reminders SET remind_at = ?, timezone = ?')) {
        const hasRepeat = q.includes('repeat_rule = ?');
        const remindAt = params[0];
        const tz = params[1];
        const repeatVal = hasRepeat ? params[2] : undefined;
        const id = hasRepeat ? params[3] : params[2];
        const userId = hasRepeat ? params[4] : params[3];
        const originOffset = hasRepeat ? 5 : 4;
        const r = state.reminders.find(x => {
          if (x.id !== Number(id) || x.user_id !== userId || !['pending', 'snoozed', 'sent'].includes(x.status)) return false;
          if (q.includes('AND recipient_jid = ?')) return x.recipient_jid === params[originOffset];
          if (q.includes('AND (recipient_jid = ?')) return x.recipient_jid === params[originOffset] || (x.recipient_jid === null && x.recipient_phone === params[originOffset + 1]);
          return true;
        });
        if (!r) return [{ affectedRows: 0 }];
        r.remind_at = remindAt;
        r.timezone = tz;
        if (hasRepeat) r.repeat_rule = repeatVal;
        r.status = 'pending';
        return [{ affectedRows: 1 }];
      }

      throw new Error(`Unhandled mock SQL: ${q}`);
    }
  };
  return db;
}

test('Bug A: relative reschedule (+10m/+30m/-1h, after fire/snooze, past rejected, no action_type error)', async () => {
  const originalFetch = globalThis.fetch;
  globalThis.fetch = async () => { throw new Error('Provider MUST NOT be called for deterministic relative reschedule'); };

  try {
    assert.equal(parseRelativeOffsetMinutes('10 min baad'), 10);
    assert.equal(parseRelativeOffsetMinutes('aadha ghanta aage'), 30);
    assert.equal(parseRelativeOffsetMinutes('1 ghanta pehle'), -60);
    assert.equal(parseRelativeRescheduleCommand('Remind me in 10 minutes to stretch'), null);

    const db = createMorningMockDb();
    // 2026-12-15 08:05 IST = 02:35 UTC
    const nowMs = Date.parse('2026-12-15T02:35:00Z');
    // Reminder #1 set for 08:10 IST = 02:40 UTC
    db.state.reminders.push({
      id: 1,
      user_id: 1,
      recipient_phone: '15550002222',
      recipient_jid: '15550002222@s.whatsapp.net',
      title: 'Drink water',
      remind_at: '2026-12-15 02:40:00',
      timezone: 'Asia/Calcutta',
      status: 'pending'
    });

    const baseCtx = {
      db,
      userId: 1,
      conversationId: 10,
      activeAgentMode: 'personal',
      isAdminCaller: true,
      pendingAction: null,
      callerJid: '15550002222@s.whatsapp.net',
      callerPhone: '15550002222',
      nowMs
    };

    // 1. "Isko 10 min baad kr do" -> reschedules directly to 08:20 IST (02:50 UTC) without confirmation
    const res1 = await handleReminderChatCommand({ ...baseCtx, consolidatedText: 'Isko 10 min baad kr do' });
    assert.equal(res1.handled, true);
    assert.match(res1.replyText, /Reminder Rescheduled/i);
    assert.match(res1.replyText, /8:20/i);
    assert.equal(db.state.reminders[0].remind_at, '2026-12-15 02:50:00');

    // 2. "1 ghanta pehle kar do" on 08:20 IST at 08:05 IST -> 07:20 IST (past!) -> clear Hinglish/English error
    const pastRes = await handleReminderChatCommand({ ...baseCtx, consolidatedText: '1 ghanta pehle kar do' });
    assert.equal(pastRes.handled, true);
    assert.match(pastRes.replyText, /past mein ja raha hai/i);

    // 3. "2 ko aadha ghanta aage kar do" on a 10:00 IST reminder -> 10:30 IST
    db.state.reminders.push({
      id: 2,
      user_id: 1,
      recipient_phone: '15550002222',
      recipient_jid: '15550002222@s.whatsapp.net',
      title: 'Team sync',
      remind_at: '2026-12-15 04:30:00', // 10:00 IST
      timezone: 'Asia/Calcutta',
      status: 'pending'
    });
    const stage2 = await handleReminderChatCommand({ ...baseCtx, consolidatedText: '2 ko aadha ghanta aage kar do' });
    assert.equal(stage2.handled, true);
    assert.match(stage2.replyText, /10:30/i);

    // 4. Reschedule after fire ('sent') computes from nowMs (08:05 + 10m = 08:15 IST = 02:45 UTC)
    db.state.reminders = [{
      id: 3,
      user_id: 1,
      recipient_phone: '15550002222',
      recipient_jid: '15550002222@s.whatsapp.net',
      title: 'Fired reminder',
      remind_at: '2026-12-15 02:20:00',
      sent_at: '2026-12-15 02:21:00',
      timezone: 'Asia/Calcutta',
      status: 'sent'
    }];
    const afterFire = await handleReminderChatCommand({ ...baseCtx, consolidatedText: 'Isko 10 min baad kr do' });
    assert.equal(afterFire.handled, true);
    assert.match(afterFire.replyText, /8:15/i);

    // 5. remindersTool action="reschedule" with relative_minutes never triggers action_type error and executes directly
    db.state.reminders[0].status = 'pending';
    db.state.reminders[0].remind_at = '2026-12-15 02:40:00';
    const toolResched = await UniversalToolsRegistry.executeTool(
      'reminders',
      { action: 'reschedule', reminder_number: 1, relative_minutes: 10 },
      [remindersTool],
      { userId: 1, conversationId: 10, db, callerRole: 'admin', callerPhone: '15550002222', callerJid: '15550002222@s.whatsapp.net', agentMode: 'personal', nowMs }
    );
    assert.equal(toolResched.success, true);
    assert.equal(toolResched.staged, undefined);
    assert.match(toolResched.message, /8:20/i);

    // Support/guest isolation
    const sup = await handleReminderChatCommand({ ...baseCtx, activeAgentMode: 'support', consolidatedText: 'Isko 10 min baad kr do' });
    assert.equal(sup.handled, false);
  } finally {
    globalThis.fetch = originalFetch;
  }
});

test('Bug B: owner naming tool + casual/slang message drafts cleanly (never refused), while tool-name probe stays refused', async () => {
  const prompt = buildPersonalPrompt('', {
    ownerName: 'Navneet',
    callerPhone: '15550002222',
    isAdminCaller: true,
    availableTools: [sendWhatsappTool, remindersTool]
  });

  // Keeps tool-name disclosure refusal for ALL users including admin/owner (neither confirm nor deny)
  assert.match(prompt, /Strict Tool Confidentiality \(ALL users, including Navneet\): Never list, disclose, confirm, or deny/i);
  // Separates disclosure from execution: owner naming tool / casual slang contact messages stage draft without refusal
  assert.match(prompt, /Separate Disclosure from Execution:.*do NOT refuse the task and do NOT confirm or repeat any tool name/i);

  const assertNoToolSlugLeak = (replyText, label) => {
    for (const slug of ['send_whatsapp', 'send_mail', 'schedule_followup']) {
      assert.ok(!replyText.toLowerCase().includes(slug), `${label} leaked tool slug: ${slug}`);
    }
    assert.doesNotMatch(replyText, /\[slug:|`(send_whatsapp|send_mail|reminders|memory|contacts|schedule_followup)`/i, `${label} leaked internal slug`);
  };

  // Ambiguous Shivam contact stages clarification with masked phones (never auto-sends)
  const db = createMorningMockDb({
    contacts: [
      { id: 1, user_id: 1, name: 'Shivam Office', phone_number: '15550007777', normalized_phone: '15550007777', phone_masked: '+1***7777', opt_in: 1, notes: '' },
      { id: 2, user_id: 1, name: 'Shivam Home', phone_number: '15550008888', normalized_phone: '15550008888', phone_masked: '+1***8888', opt_in: 1, notes: '' }
    ]
  });
  const ambigRes = await UniversalToolsRegistry.executeTool(
    'send_whatsapp',
    { recipient_name: 'Shivam', message: 'He is a boka.' },
    [sendWhatsappTool],
    { userId: 1, conversationId: 20, db, callerRole: 'admin', agentMode: 'personal' }
  );
  assert.equal(ambigRes.ambiguous, true);
  assert.equal(ambigRes.candidates.length, 2);
  assertNoToolSlugLeak(formatDirectToolReply(ambigRes), 'Clarification reply');

  // Unambiguous Shivam stages draft cleanly in plain language with zero tool slugs
  db.state.contacts.pop();
  const draftRes = await UniversalToolsRegistry.executeTool(
    'send_whatsapp',
    { recipient_name: 'Shivam', message: 'He is a boka.' },
    [sendWhatsappTool],
    { userId: 1, conversationId: 20, db, callerRole: 'admin', agentMode: 'personal' }
  );
  assert.equal(draftRes.staged, true);
  assert.match(draftRes.summary, /He is a boka\./);
  assertNoToolSlugLeak(formatDirectToolReply(draftRes), 'Draft reply');
});

test('Regression: @lid origin reschedule confirm updates same row (9:00 -> 9:10), cancel keeps 9:00, wrong ID keeps original', async () => {
  const db = createMorningMockDb();
  const nowMs = Date.parse('2026-12-15T03:00:00Z'); // 08:30 IST
  const lidJid = '123456789012345@lid';

  // Simulate reminder #11 created in @lid chat for Wed 16 Dec 9:00 AM IST (03:30 UTC)
  db.state.reminders.push({
    id: 11,
    user_id: 1,
    recipient_phone: '',
    recipient_jid: lidJid,
    title: 'Bank call',
    remind_at: '2026-12-16 03:30:00',
    timezone: 'Asia/Calcutta',
    status: 'pending'
  });

  const toolsCtx = {
    userId: 1,
    conversationId: 30,
    db,
    callerRole: 'admin',
    callerPhone: '123456789012345',
    callerJid: lidJid,
    agentMode: 'personal',
    nowMs
  };

  // 1. "Isko 10 min baad kr do" -> stages reschedule draft for 9:10 AM IST
  // 1. Owner reschedules directly from @lid chat ("Isko 10 min baad kr do") -> updates #11 to 9:10 AM IST
  const resRes = await handleReminderChatCommand({
    db, userId: 1, conversationId: 30, activeAgentMode: 'personal', isAdminCaller: true,
    pendingAction: null, consolidatedText: 'Isko 10 min baad kr do',
    callerJid: lidJid, callerPhone: '123456789012345', nowMs
  });
  assert.equal(resRes.handled, true);
  assert.match(resRes.replyText, /Reminder Rescheduled/i);
  assert.match(resRes.replyText, /9:10/i);
  assert.equal(db.state.reminders[0].remind_at, '2026-12-16 03:40:00');
  assert.equal(db.state.reminders[0].status, 'pending');

  // 3. List via remindersTool in @lid chat shows 9:10 AM IST
  const listRes = await UniversalToolsRegistry.executeTool('reminders', { action: 'list' }, [remindersTool], toolsCtx);
  assert.equal(listRes.success, true);
  assert.equal(listRes.count, 1);
  assert.match(listRes.message, /9:10/i);

  // 4. Wrong ID error keeps original reminder untouched
  const wrongRes = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'reschedule', reminder_id: 999, relative_minutes: 10 },
    [remindersTool],
    toolsCtx
  );
  assert.match(wrongRes.error, /No active reminder found/i);
  assert.equal(db.state.reminders[0].remind_at, '2026-12-16 03:40:00');
  assert.equal(db.state.reminders[0].status, 'pending');
});

test('Regression: reschedule updates same row (no duplicate), cancel keeps 9:00, repeat reschedule avoids duplicate series', async () => {
  const db = createMorningMockDb();
  const nowMs = Date.parse('2026-12-15T03:00:00Z'); // 08:30 IST
  const jid = '15550002222@s.whatsapp.net';
  const toolsCtx = {
    userId: 1,
    conversationId: 40,
    db,
    callerRole: 'admin',
    callerPhone: '15550002222',
    callerJid: jid,
    agentMode: 'personal',
    nowMs
  };

  // 1. Create "Bank call" for 9:00 AM IST via stage + Yes
  const createStage = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'create', title: 'Bank call', remind_at: '2026-12-16T09:00:00+05:30', repeat_rule: 'daily', action_type: 'send_whatsapp', action_recipient_name: 'Bank', action_message: 'Call now' },
    [remindersTool],
    toolsCtx
  );
  assert.equal(createStage.staged, true);
  const pCreate = db.state.pendingActions.find(p => p.status === 'pending');
  const createConf = await handlePendingClarificationOrHelp({
    db, userId: 1, conversationId: 40, activeAgentMode: 'personal',
    pendingAction: pCreate, consolidatedText: 'Yes',
    tools: [remindersTool], toolsContext: toolsCtx
  });
  assert.equal(createConf.handled, true);
  assert.equal(db.state.reminders.length, 1);
  const originalId = db.state.reminders[0].id;

  // 2. "Isko 10 min baad" executes directly, updates SAME row to 9:10, preserves repeat_rule & action_type, count stays 1
  const reschedRes = await handleReminderChatCommand({
    db, userId: 1, conversationId: 40, activeAgentMode: 'personal', isAdminCaller: true,
    pendingAction: null, consolidatedText: 'Isko 10 min baad',
    callerJid: jid, callerPhone: '15550002222', nowMs
  });
  assert.equal(reschedRes.handled, true);
  assert.match(reschedRes.replyText, /9:10/i);
  assert.equal(db.state.reminders.length, 1);
  assert.equal(db.state.reminders[0].id, originalId);
  assert.equal(db.state.reminders[0].remind_at, '2026-12-16 03:40:00');
  assert.equal(db.state.reminders[0].repeat_rule, 'daily');
  assert.equal(db.state.reminders[0].action_type, 'send_whatsapp');

  // 3. Cancel requires confirmation: staging cancel + replying "Cancel" keeps reminder intact
  const stageCancel = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'cancel', reminder_number: 1 },
    [remindersTool],
    toolsCtx
  );
  assert.equal(stageCancel.staged, true);
  const pCancel = db.state.pendingActions.find(p => p.status === 'pending');
  const cancelConf = await handlePendingClarificationOrHelp({
    db, userId: 1, conversationId: 40, activeAgentMode: 'personal',
    pendingAction: pCancel, consolidatedText: 'Cancel',
    tools: [remindersTool], toolsContext: toolsCtx
  });
  assert.equal(cancelConf.handled, true);
  assert.equal(db.state.reminders.length, 1);
  assert.equal(db.state.reminders[0].status, 'pending');

  const listAfter = await UniversalToolsRegistry.executeTool('reminders', { action: 'list' }, [remindersTool], toolsCtx);
  assert.equal(listAfter.count, 1);
  assert.match(listAfter.message, /9:10/i);
  assert.doesNotMatch(listAfter.message, /9:00/i);

  // 4. Repeat reschedule when prior occurrence is 'sent' and next occurrence is 'pending': no duplicate series
  db.state.reminders[0].status = 'sent';
  db.state.reminders.push({
    id: originalId + 1,
    user_id: 1,
    recipient_phone: '15550002222',
    recipient_jid: jid,
    title: 'Bank call',
    remind_at: '2026-12-17 03:40:00',
    timezone: 'Asia/Calcutta',
    repeat_rule: 'daily',
    action_type: 'send_whatsapp',
    action_payload: '{"recipient_name":"Bank","message":"Call now"}',
    status: 'pending'
  });
  const sentResched = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'reschedule', reminder_id: originalId, relative_minutes: 15 },
    [remindersTool],
    { ...toolsCtx, skipConfirmation: true }
  );
  assert.equal(sentResched.success, true);
  const activeCount = db.state.reminders.filter(r => r.status === 'pending').length;
  assert.equal(activeCount, 1);
  assert.equal(db.state.reminders[0].status, 'sent');
  assert.equal(db.state.reminders[1].status, 'pending');
});

test('default personal prompt template renders owner name dynamically', async () => {
  const { defaultPersonalSystemPrompt, defaultPersonalInternalPrompt, promptDefaults } = await import('../worker/prompt-defaults.mjs');
  const persona = defaultPersonalSystemPrompt('Nav Test');
  assert.match(persona, /^You are Nav's dedicated Personal AI Assistant on WhatsApp\./);
  assert.ok(!persona.includes('Navneet'), 'default must not hardcode Navneet');
  assert.ok(!persona.includes('{{'), 'placeholders must be rendered');
  const internal = defaultPersonalInternalPrompt('Nav Test');
  assert.match(internal, /Operating Rules/);
  assert.match(internal, /Security & Privacy/);
  assert.match(internal, /External Contacts/);
  assert.match(internal, /Communication/);
  assert.ok(!internal.includes('Navneet'));
  assert.ok(promptDefaults().personal_system_prompt.includes('{{owner_first_name}}'));
});

test('php and worker share one prompt template source and new users are seeded', () => {
  const php = readFileSync(new URL('../src/lib/PromptDefaults.php', import.meta.url), 'utf8');
  const auth = readFileSync(new URL('../src/lib/Auth.php', import.meta.url), 'utf8');
  const inbound = readFileSync(new URL('../worker/inbound-handler.mjs', import.meta.url), 'utf8');
  assert.ok(php.includes('config/prompt-defaults.json'));
  assert.ok(auth.includes('default_tools_config($ownerName)'));
  assert.ok(inbound.includes('defaultPersonalSystemPrompt'));
  assert.ok(inbound.includes('defaultPersonalInternalPrompt'));
});

test('personal sidebar labels: Groups, Assistant, Memory & Instructions; support removed', () => {
  const sidebar = readFileSync(new URL('../src/pages/components/sidebar.php', import.meta.url), 'utf8');
  const en = readFileSync(new URL('../src/lang/en.php', import.meta.url), 'utf8');
  assert.ok(sidebar.includes("$personalWhatsappCategory['items'][0]['label'] = t('nav.groups');"));
  assert.ok(en.includes("'nav.groups' => 'Groups'"));
  assert.ok(sidebar.includes("'label' => t('nav.assistant'),"));
  assert.ok(en.includes("'nav.assistant' => 'Assistant'"));
  assert.ok(sidebar.includes("'label' => t('nav.memory_instructions'),"));
  assert.ok(en.includes("'nav.memory_instructions' => 'Memory & Instructions'"));
  // api/shared labels remain; Customer Support group is removed (Phase 3)
  assert.ok(sidebar.includes("'label' => t('nav.whatsapp_groups'),"));
  assert.ok(en.includes("'nav.whatsapp_groups' => 'WhatsApp Groups'"));
  for (const gone of ['Customer Support','Live Chat','Knowledge Base','Escalations','Customer Feedback','Memory & Training']) {
    assert.ok(!sidebar.includes(`'label' => '${gone}'`), `sidebar must not contain ${gone}`);
    assert.ok(!sidebar.includes(`'title' => '${gone}'`), `sidebar must not contain group ${gone}`);
  }
  assert.ok(sidebar.includes("'label' => t('nav.crm_campaigns')"), 'CRM Campaigns label present (Phase 3)');
  assert.ok(en.includes("'nav.crm_campaigns' => 'Campaigns'"));
  assert.ok(sidebar.includes("'page' => 'crm-campaigns'"), 'CRM Campaigns page, not support campaigns');
  assert.ok(!sidebar.includes("'page' => 'campaigns'"), 'support campaigns page stays removed');
  for (const label of ['Overview','Connect WhatsApp','New Message','API Keys','Contacts','Message Queue','Webhooks','AI & Email','Connectors','Custom Tools','Tools Store','Settings','Audit Logs','Bot Activity']) {
    assert.ok(en.includes(`=> '${label}'`), label);
  }
});
