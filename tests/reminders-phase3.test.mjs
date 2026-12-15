import test from 'node:test';
import assert from 'node:assert/strict';
import {
  normalizeRepeatRule,
  computeNextOccurrenceUtc,
  processDueReminders,
  handleReminderChatCommand,
  toMysqlUtcDatetime
} from '../worker/reminders.mjs';
import { remindersTool } from '../worker/system-tools/reminders.mjs';
import { UniversalToolsRegistry } from '../worker/tools-engine.mjs';

function createPhase3MockDb() {
  const state = {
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
      if (q.startsWith("UPDATE ai_pending_actions SET status = 'cancelled'")) return [{ affectedRows: 0 }];
      if (q.startsWith('INSERT INTO ai_pending_actions')) {
        const [userId, convId, actionCode, toolSlug, toolArgs, previewSummary, expiresAt] = params;
        const row = { id: state.nextPendingId++, user_id: userId, conversation_id: convId, action_code: actionCode, tool_slug: toolSlug, tool_arguments: toolArgs, preview_summary: previewSummary, status: 'pending', expires_at: expiresAt };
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
          sent_at: null,
          snooze_count: 0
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
      if (q.startsWith("UPDATE ai_reminders SET status = 'expired'")) {
        const [errMsg, id, claimToken] = params;
        const r = state.reminders.find(x => x.id === id && x.claim_token === claimToken);
        if (!r) return [{ affectedRows: 0 }];
        r.status = 'expired';
        r.claim_token = null;
        r.error_message = errMsg;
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
        state.messageQueue.push({ recipient: params[1], body: params[3], priority: params[5] });
        return [{ insertId: state.nextQueueId++ }];
      }
      if (q.startsWith("SELECT id, title, timezone, status FROM ai_reminders WHERE user_id = ? AND status = 'sent'")) {
        return [state.reminders.filter(r => r.user_id === params[0] && r.status === 'sent' && r.sent_at >= params[1])
          .sort((a, b) => b.sent_at.localeCompare(a.sent_at) || b.id - a.id)];
      }
      if (q.startsWith("UPDATE ai_reminders SET status = 'pending', remind_at = ?, sent_at = NULL")) {
        const [nextUtc, id, userId] = params;
        const r = state.reminders.find(x => x.id === id && x.user_id === userId);
        if (!r) return [{ affectedRows: 0 }];
        r.status = 'pending';
        r.remind_at = nextUtc;
        r.sent_at = null;
        r.repeat_rule = null;
        r.snooze_count += 1;
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith('SELECT id, title, message, remind_at, timezone, repeat_rule, status, recipient_jid, recipient_phone FROM ai_reminders')) {
        return [state.reminders.filter(r => r.user_id === params[0] && ['pending', 'snoozed'].includes(r.status))
          .sort((a, b) => a.remind_at.localeCompare(b.remind_at) || a.id - b.id)];
      }
      if (q.startsWith("UPDATE ai_reminders SET status = 'cancelled', claim_token = NULL WHERE id = ? AND user_id = ?")) {
        const r = state.reminders.find(x => x.id === Number(params[0]) && x.user_id === params[1] && ['pending', 'snoozed'].includes(x.status));
        if (!r) return [{ affectedRows: 0 }];
        r.status = 'cancelled';
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith('SELECT id, title, remind_at, timezone, status, repeat_rule, action_type, action_payload FROM ai_reminders WHERE id = ? AND user_id = ?')) {
        return [state.reminders.filter(r => r.id === Number(params[0]) && r.user_id === params[1] && ['pending', 'snoozed'].includes(r.status))];
      }
      if (q.startsWith('UPDATE ai_reminders SET remind_at = ?, timezone = ?')) {
        const hasRepeat = q.includes('repeat_rule = ?');
        const remindAt = params[0];
        const tz = params[1];
        const repeatRule = hasRepeat ? params[2] : undefined;
        const id = hasRepeat ? params[3] : params[2];
        const userId = hasRepeat ? params[4] : params[3];
        const r = state.reminders.find(x => x.id === Number(id) && x.user_id === userId && ['pending', 'snoozed'].includes(x.status));
        if (!r) return [{ affectedRows: 0 }];
        r.remind_at = remindAt;
        r.timezone = tz;
        if (hasRepeat) r.repeat_rule = repeatRule;
        return [{ affectedRows: 1 }];
      }

      throw new Error(`Unhandled mock SQL: ${q}`);
    }
  };
  return db;
}

test('Phase 3 table-driven repeat computation: daily, weekdays, weekly, monthly (Jan31->Feb, leap, year boundary, missed)', () => {
  assert.equal(normalizeRepeatRule('roz'), 'daily');
  assert.equal(normalizeRepeatRule('weekly:Monday'), 'weekly:mon');
  assert.equal(normalizeRepeatRule('none'), null);
  assert.ok(normalizeRepeatRule('hourly').error);

  const cases = [
    // [name, currentUtc, rule, nowUtc, expectedUtc]
    ['daily year boundary', '2026-12-31 18:29:00', 'daily', '2026-12-31 18:29:05', '2027-01-01 18:29:00'], // 23:59 IST Dec31 -> Jan1
    ['weekdays Fri->Mon (IST)', '2026-12-18 03:30:00', 'weekdays', '2026-12-18 03:30:05', '2026-12-21 03:30:00'], // Fri 9am IST -> Mon 9am IST
    ['weekly:mon from Fri', '2026-12-18 03:30:00', 'weekly:mon', '2026-12-18 03:30:05', '2026-12-21 03:30:00'],
    ['monthly Jan31->Feb28 non-leap 2027', '2027-01-31 03:30:00', 'monthly', '2027-01-31 03:30:05', '2027-02-28 03:30:00'],
    ['monthly Jan31->Feb29 leap 2028', '2028-01-31 03:30:00', 'monthly', '2028-01-31 03:30:05', '2028-02-29 03:30:00'],
    ['monthly:31 Feb29->Mar31 leap 2028', '2028-02-29 03:30:00', 'monthly:31', '2028-02-29 03:30:05', '2028-03-31 03:30:00'],
    ['missed 3 days skips to next future (no burst)', '2026-12-15 03:30:00', 'daily', '2026-12-18 04:00:00', '2026-12-19 03:30:00']
  ];

  for (const [name, currentUtc, rule, nowUtc, expectedUtc] of cases) {
    const next = computeNextOccurrenceUtc(currentUtc, rule, 'Asia/Calcutta', Date.parse(nowUtc.replace(' ', 'T') + 'Z'));
    assert.ok(next, `${name}: expected next occurrence`);
    assert.equal(next.utcDatetime, expectedUtc, `${name}: mismatch`);
  }
});

test('Phase 3 lifecycle: create daily -> atomic fire (provider down) -> snooze occurrence without killing series -> edit/stop series', async () => {
  const originalFetch = globalThis.fetch;
  globalThis.fetch = async () => { throw new Error('Provider down'); };

  try {
    const db = createPhase3MockDb();
    const nowMs = Date.parse('2026-12-15T00:00:00Z'); // 05:30 IST
    const ctx = {
      userId: 1,
      conversationId: 30,
      db,
      callerRole: 'admin',
      callerPhone: '15550002222',
      callerJid: '15550002222@s.whatsapp.net',
      agentMode: 'personal',
      nowMs
    };

    // 1. Create daily reminder ("roz subah 9 baje")
    const stage = await UniversalToolsRegistry.executeTool(
      'reminders',
      { action: 'create', title: 'Morning Yoga', remind_at: '2026-12-15T09:00:00', repeat_rule: 'daily' },
      [remindersTool],
      ctx
    );
    assert.equal(stage.staged, true);
    assert.match(stage.summary, /Repeat: daily/);

    const conf = await UniversalToolsRegistry.executeTool('confirm_pending_action', { action_code: stage.action_code }, [remindersTool], ctx);
    assert.equal(conf.success, true);
    assert.equal(db.state.reminders.length, 1);

    // 2. Concurrent fire at 09:00 IST (03:30 UTC) -> fires once & schedules #2 for tomorrow 09:00 IST
    const fireMs = Date.parse('2026-12-15T03:30:05Z');
    const [r1, r2] = await Promise.all([
      processDueReminders({ db, triggerQueue: () => {}, nowMs: fireMs, instanceId: 'w1' }),
      processDueReminders({ db, triggerQueue: () => {}, nowMs: fireMs, instanceId: 'w2' })
    ]);
    assert.equal(r1.sent + r2.sent, 1);
    assert.equal(db.state.messageQueue.length, 1);
    assert.equal(db.state.reminders.length, 2);
    assert.equal(db.state.reminders[0].status, 'sent');
    assert.equal(db.state.reminders[1].status, 'pending');
    assert.equal(db.state.reminders[1].remind_at, '2026-12-16 03:30:00');
    assert.equal(db.state.reminders[1].repeat_rule, 'daily');

    // 3. Snooze fired occurrence #1 -> becomes one-off snooze, series #2 stays intact!
    const snoozeRes = await handleReminderChatCommand({
      db, userId: 1, activeAgentMode: 'personal', isAdminCaller: true, pendingAction: null, consolidatedText: 'snooze 10m', nowMs: fireMs + 5000
    });
    assert.equal(snoozeRes.handled, true);
    assert.equal(db.state.reminders[0].status, 'pending');
    assert.equal(db.state.reminders[0].repeat_rule, null);
    assert.equal(db.state.reminders[1].status, 'pending');
    assert.equal(db.state.reminders[1].repeat_rule, 'daily');

    // 4. Edit repeat rule via reschedule on #2 -> weekdays
    const editStage = await UniversalToolsRegistry.executeTool(
      'reminders',
      { action: 'reschedule', reminder_id: 2, remind_at: '2026-12-16T09:30:00', repeat_rule: 'weekdays' },
      [remindersTool],
      { ...ctx, nowMs: fireMs + 10_000 }
    );
    await UniversalToolsRegistry.executeTool('confirm_pending_action', { action_code: editStage.action_code }, [remindersTool], ctx);
    assert.equal(db.state.reminders[1].repeat_rule, 'weekdays');
    assert.equal(db.state.reminders[1].remind_at, '2026-12-16 04:00:00');

    // 5. Stop repeat series
    const stopStage = await UniversalToolsRegistry.executeTool(
      'reminders',
      { action: 'stop_repeat', reminder_id: 2 },
      [remindersTool],
      ctx
    );
    assert.equal(stopStage.staged, true);
    const stopConf = await UniversalToolsRegistry.executeTool('confirm_pending_action', { action_code: stopStage.action_code }, [remindersTool], ctx);
    assert.equal(stopConf.success, true);
    assert.equal(db.state.reminders[1].status, 'cancelled');
  } finally {
    globalThis.fetch = originalFetch;
  }
});
