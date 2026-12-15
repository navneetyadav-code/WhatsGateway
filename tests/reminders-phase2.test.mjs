import test from 'node:test';
import assert from 'node:assert/strict';
import {
  handleReminderChatCommand,
  isListRemindersCommand,
  parseCancelNumberCommand,
  toMysqlUtcDatetime
} from '../worker/reminders.mjs';
import { remindersTool } from '../worker/system-tools/reminders.mjs';
import { UniversalToolsRegistry } from '../worker/tools-engine.mjs';

function createPhase2MockDb() {
  const state = {
    reminders: [],
    pendingActions: [],
    nextReminderId: 1,
    nextPendingId: 1
  };

  function matchesOrigin(r, q, params) {
    if (q.includes('AND (recipient_jid = ? OR (recipient_jid IS NULL AND recipient_phone = ?))')) {
      const [jid, phone] = params.slice(1, 3);
      return r.recipient_jid === jid || (r.recipient_jid === null && r.recipient_phone === phone);
    }
    if (q.includes('AND recipient_jid = ?')) {
      return r.recipient_jid === params[1];
    }
    if (q.includes('AND recipient_phone = ?')) {
      return r.recipient_phone === params[1];
    }
    return true;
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
      if (q.startsWith("UPDATE ai_pending_actions SET status = 'cancelled'")) {
        return [{ affectedRows: 0 }];
      }
      if (q.startsWith('INSERT INTO ai_pending_actions')) {
        const [userId, convId, actionCode, toolSlug, toolArgs, previewSummary, expiresAt] = params;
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
        const [userId, actionCode] = params;
        return [state.pendingActions.filter(p => p.user_id === userId && p.action_code === actionCode && p.status === 'pending')];
      }
      if (q.startsWith("UPDATE ai_pending_actions SET status = 'confirmed'")) {
        const row = state.pendingActions.find(p => p.id === params[0] && p.status === 'pending');
        if (!row) return [{ affectedRows: 0 }];
        row.status = 'confirmed';
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith('UPDATE ai_pending_actions SET status = "cancelled"')) {
        const [userId, actionCode] = params;
        const row = state.pendingActions.find(p => p.user_id === userId && p.action_code === actionCode && p.status === 'pending');
        if (!row) return [{ affectedRows: 0 }];
        row.status = 'cancelled';
        return [{ affectedRows: 1 }];
      }

      if (q.startsWith('SELECT id, title, message, remind_at, timezone, repeat_rule, status, recipient_jid, recipient_phone FROM ai_reminders')) {
        const userId = params[0];
        const rows = state.reminders
          .filter(r => r.user_id === userId && ['pending', 'snoozed'].includes(r.status) && matchesOrigin(r, q, params))
          .sort((a, b) => a.remind_at.localeCompare(b.remind_at) || a.id - b.id);
        return [rows];
      }

      if (q.startsWith("UPDATE ai_reminders SET status = 'cancelled', claim_token = NULL WHERE id = ? AND user_id = ?")) {
        const [id, userId] = params;
        const r = state.reminders.find(x => x.id === Number(id) && x.user_id === userId && ['pending', 'snoozed'].includes(x.status));
        if (!r) return [{ affectedRows: 0 }];
        r.status = 'cancelled';
        return [{ affectedRows: 1 }];
      }

      if (q.startsWith('SELECT id, title, remind_at, timezone, status, repeat_rule, action_type, action_payload FROM ai_reminders WHERE id = ? AND user_id = ?')) {
        const [id, userId] = params;
        const rows = state.reminders.filter(r => r.id === Number(id) && r.user_id === userId && ['pending', 'snoozed', 'sent'].includes(r.status) && matchesOrigin(r, q, params.slice(1)));
        return [rows];
      }

      if (q.startsWith("UPDATE ai_reminders SET remind_at = ?, timezone = ?, status = 'pending'")) {
        const [remindAt, tz, id, userId] = params;
        const r = state.reminders.find(x => x.id === Number(id) && x.user_id === userId && ['pending', 'snoozed'].includes(x.status));
        if (!r) return [{ affectedRows: 0 }];
        r.remind_at = remindAt;
        r.timezone = tz;
        r.status = 'pending';
        return [{ affectedRows: 1 }];
      }

      throw new Error(`Unhandled mock SQL: ${q}`);
    }
  };
  return db;
}

test('Phase 2 deterministic list & cancel-by-number (empty, one, many, Hinglish, duplicate titles, wrong number, fired, provider down)', async () => {
  const originalFetch = globalThis.fetch;
  globalThis.fetch = async () => { throw new Error('Provider MUST NOT be called for list/cancel-by-number'); };

  try {
    const db = createPhase2MockDb();
    const baseMs = Date.parse('2026-12-15T10:00:00Z');
    const chatA = { db, userId: 1, activeAgentMode: 'personal', isAdminCaller: true, pendingAction: null, callerJid: '15550002222@s.whatsapp.net', callerPhone: '15550002222', nowMs: baseMs };

    assert.equal(isListRemindersCommand('list my reminders'), true);
    assert.equal(isListRemindersCommand('mere reminders dikhao'), true);
    assert.equal(parseCancelNumberCommand('2 wala cancel karo'), 2);
    assert.equal(parseCancelNumberCommand('cancel 3'), 3);

    // 1. Empty list
    const emptyRes = await handleReminderChatCommand({ ...chatA, consolidatedText: 'list my reminders' });
    assert.equal(emptyRes.handled, true);
    assert.match(emptyRes.replyText, /No Active Reminders/i);

    // 2. Seed: 2 active (duplicate title "Call Mom"), 1 already sent, 1 in different chat B
    db.state.reminders.push(
      { id: 10, user_id: 1, recipient_phone: '15550002222', recipient_jid: '15550002222@s.whatsapp.net', title: 'Call Mom', remind_at: toMysqlUtcDatetime(baseMs + 3600_000), timezone: 'Asia/Calcutta', status: 'pending' },
      { id: 11, user_id: 1, recipient_phone: '15550002222', recipient_jid: '15550002222@s.whatsapp.net', title: 'Call Mom', remind_at: toMysqlUtcDatetime(baseMs + 7200_000), timezone: 'Asia/Calcutta', status: 'snoozed' },
      { id: 12, user_id: 1, recipient_phone: '15550002222', recipient_jid: '15550002222@s.whatsapp.net', title: 'Already Fired', remind_at: toMysqlUtcDatetime(baseMs - 600_000), timezone: 'Asia/Calcutta', status: 'sent' },
      { id: 13, user_id: 1, recipient_phone: '15550009999', recipient_jid: '15550009999@s.whatsapp.net', title: 'Other Chat Secret', remind_at: toMysqlUtcDatetime(baseMs + 1800_000), timezone: 'Asia/Calcutta', status: 'pending' }
    );

    // 3. Hinglish list: shows ONLY 1 & 2 for chat A, excludes sent & chat B
    const listRes = await handleReminderChatCommand({ ...chatA, consolidatedText: 'mere reminders dikhao' });
    assert.equal(listRes.handled, true);
    assert.match(listRes.replyText, /1\. \*Call Mom\*/);
    assert.match(listRes.replyText, /2\. \*Call Mom\*/);
    assert.doesNotMatch(listRes.replyText, /Already Fired/);
    assert.doesNotMatch(listRes.replyText, /Other Chat Secret/);

    // 4. Cancel wrong number (#99 -> error, nothing cancelled)
    const wrongRes = await handleReminderChatCommand({ ...chatA, consolidatedText: 'cancel 99' });
    assert.equal(wrongRes.handled, true);
    assert.match(wrongRes.replyText, /not found/i);

    // 5. Cancel #2 via Hinglish ("2 wala cancel karo") -> cancels id 11, keeps id 10
    const cancel2Res = await handleReminderChatCommand({ ...chatA, consolidatedText: '2 wala cancel karo' });
    assert.equal(cancel2Res.handled, true);
    assert.match(cancel2Res.replyText, /Reminder #2 Cancelled/);
    assert.equal(db.state.reminders.find(r => r.id === 10).status, 'pending');
    assert.equal(db.state.reminders.find(r => r.id === 11).status, 'cancelled');

    // 6. Trying to cancel #2 again (now out of range because #3 was already fired) -> not found
    const firedCancelRes = await handleReminderChatCommand({ ...chatA, consolidatedText: 'cancel 2' });
    assert.equal(firedCancelRes.handled, true);
    assert.match(firedCancelRes.replyText, /not found/i);
  } finally {
    globalThis.fetch = originalFetch;
  }
});

test('Phase 2 reschedule by number: past time rejected, confirm/cancel draft, origin & mode isolation', async () => {
  const db = createPhase2MockDb();
  const nowMs = Date.parse('2026-12-15T10:00:00Z');

  db.state.reminders.push(
    { id: 1, user_id: 1, recipient_phone: '15550002222', recipient_jid: '15550002222@s.whatsapp.net', title: 'Standup', remind_at: '2026-12-15 11:00:00', timezone: 'Asia/Calcutta', status: 'pending' },
    { id: 2, user_id: 1, recipient_phone: '15550009999', recipient_jid: '15550009999@s.whatsapp.net', title: 'Other Chat', remind_at: '2026-12-15 11:00:00', timezone: 'Asia/Calcutta', status: 'pending' }
  );

  const ctxA = {
    userId: 1,
    conversationId: 50,
    db,
    callerRole: 'admin',
    callerPhone: '15550002222',
    callerJid: '15550002222@s.whatsapp.net',
    agentMode: 'personal',
    nowMs
  };

  // Past time rejected
  const pastRes = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'reschedule', reminder_number: 1, remind_at: '2026-12-15T09:00:00Z' },
    [remindersTool],
    ctxA
  );
  assert.match(pastRes.error, /must be in the future/i);

  // Stage reschedule & cancel draft -> time unchanged
  const stageCancel = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'reschedule', reminder_number: 1, remind_at: '2026-12-15T20:00:00' },
    [remindersTool],
    ctxA
  );
  assert.equal(stageCancel.staged, true);
  assert.match(stageCancel.summary, /Reschedule reminder "Standup"/);
  await UniversalToolsRegistry.executeTool('cancel_pending_action', { action_code: stageCancel.action_code }, [remindersTool], ctxA);
  assert.equal(db.state.reminders[0].remind_at, '2026-12-15 11:00:00');

  // Stage reschedule & confirm -> updated to 20:00 IST (14:30 UTC), chat B untouched
  const stageOk = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'reschedule', reminder_number: 1, remind_at: '2026-12-15T20:00:00' },
    [remindersTool],
    ctxA
  );
  const confOk = await UniversalToolsRegistry.executeTool('confirm_pending_action', { action_code: stageOk.action_code }, [remindersTool], ctxA);
  assert.equal(confOk.success, true);
  assert.equal(db.state.reminders[0].remind_at, '2026-12-15 14:30:00');
  assert.equal(db.state.reminders[1].remind_at, '2026-12-15 11:00:00');

  // Support mode & guest isolation
  const supportList = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'list' },
    [remindersTool],
    { ...ctxA, agentMode: 'support' }
  );
  assert.equal(supportList.denied, true);

  const guestCmd = await handleReminderChatCommand({
    db, userId: 1, activeAgentMode: 'personal', isAdminCaller: false, pendingAction: null, consolidatedText: 'list my reminders', nowMs
  });
  assert.equal(guestCmd.handled, false);
});
