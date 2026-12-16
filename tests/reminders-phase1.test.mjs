import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {
  DEFAULT_TIMEZONE,
  parseRemindAt,
  formatDateTimeIST,
  toMysqlUtcDatetime,
  processDueReminders,
  handleReminderChatCommand,
  parseSnoozeCommand
} from '../worker/reminders.mjs';
import { remindersTool } from '../worker/system-tools/reminders.mjs';
import { UniversalToolsRegistry } from '../worker/tools-engine.mjs';

/**
 * Lightweight in-memory mock DB for reminders + ai_pending_actions + message_queue + users.
 */
function createFakeRemindersDb({ users = [{ id: 1, phone: '15550001111' }] } = {}) {
  const state = {
    users,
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

      if (q.startsWith('SELECT tools_config FROM ai_agent_settings')) {
        return [[{ tools_config: null }]];
      }

      if (q.startsWith('SELECT phone FROM users WHERE id = ?')) {
        const u = state.users.find(x => x.id === Number(params[0]));
        return [u ? [{ phone: u.phone }] : []];
      }

      // ai_pending_actions
      if (q.startsWith('UPDATE ai_pending_actions SET status = \'cancelled\'')) {
        const [userId, convId, slug] = params;
        for (const p of state.pendingActions) {
          if (p.user_id === userId && p.conversation_id === convId && (!slug || p.tool_slug === slug) && p.status === 'pending') {
            p.status = 'cancelled';
          }
        }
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
        const row = state.pendingActions.find(p => p.id === id && p.status === 'pending');
        if (!row) return [{ affectedRows: 0 }];
        row.status = 'confirmed';
        return [{ affectedRows: 1 }];
      }

      // ai_reminders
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
          snooze_count: 0,
          error_message: null
        };
        state.reminders.push(row);
        return [{ insertId: row.id }];
      }

      if (q.startsWith("UPDATE ai_reminders SET status = 'pending', claim_token = NULL, claimed_at = NULL WHERE status = 'processing'")) {
        const [staleBefore] = params;
        let count = 0;
        for (const r of state.reminders) {
          if (r.status === 'processing' && r.sent_at === null && r.claimed_at < staleBefore) {
            r.status = 'pending';
            r.claim_token = null;
            r.claimed_at = null;
            count++;
          }
        }
        return [{ affectedRows: count }];
      }

      if (q.startsWith("SELECT * FROM ai_reminders WHERE status = 'pending' AND remind_at <= ?")) {
        const [nowUtc] = params;
        const rows = state.reminders
          .filter(r => r.status === 'pending' && r.remind_at <= nowUtc)
          .sort((a, b) => a.remind_at.localeCompare(b.remind_at))
          .slice(0, 20)
          .map(r => ({ ...r }));
        return [rows];
      }

      if (q.startsWith("UPDATE ai_reminders SET status = 'processing', claim_token = ?, claimed_at = ? WHERE id = ? AND status = 'pending' AND sent_at IS NULL")) {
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

      if (q.startsWith("UPDATE ai_reminders SET status = 'failed'")) {
        const [errMsg, id, claimToken] = params;
        const r = state.reminders.find(x => x.id === id && x.claim_token === claimToken);
        if (!r) return [{ affectedRows: 0 }];
        r.status = 'failed';
        r.claim_token = null;
        r.error_message = errMsg;
        return [{ affectedRows: 1 }];
      }

      if (q.startsWith("UPDATE ai_reminders SET status = 'sent', sent_at = ?, claim_token = NULL WHERE id = ? AND claim_token = ?")) {
        const [sentAt, id, claimToken] = params;
        const r = state.reminders.find(x => x.id === id && x.claim_token === claimToken);
        if (!r) return [{ affectedRows: 0 }];
        r.status = 'sent';
        r.sent_at = sentAt;
        r.claim_token = null;
        return [{ affectedRows: 1 }];
      }

      if (q.startsWith('INSERT INTO message_queue')) {
        const [userId, recipient, normalizedRecipient, body, payload] = params;
        const row = {
          id: state.nextQueueId++,
          user_id: userId,
          recipient,
          normalized_recipient: normalizedRecipient,
          body,
          payload,
          priority: 10,
          status: 'queued'
        };
        state.messageQueue.push(row);
        return [{ insertId: row.id }];
      }

      if (q.startsWith('SELECT id, title, remind_at, timezone FROM ai_reminders WHERE id = ? AND user_id = ?')) {
        const [id, userId] = params;
        const rows = state.reminders.filter(r => r.id === Number(id) && r.user_id === userId && ['pending', 'snoozed'].includes(r.status));
        return [rows];
      }

      if (q.startsWith('SELECT id, title, remind_at, timezone FROM ai_reminders WHERE user_id = ? AND status IN')) {
        const [userId, likePat] = params;
        const needle = likePat.replace(/%/g, '');
        const rows = state.reminders
          .filter(r => r.user_id === userId && ['pending', 'snoozed'].includes(r.status) && r.title.toLowerCase().includes(needle))
          .sort((a, b) => a.remind_at.localeCompare(b.remind_at));
        return [rows];
      }

      if (q.startsWith("UPDATE ai_reminders SET status = 'cancelled', claim_token = NULL WHERE id = ? AND user_id = ? AND status IN")) {
        const [id, userId] = params;
        const r = state.reminders.find(x => x.id === Number(id) && x.user_id === userId && ['pending', 'snoozed'].includes(x.status));
        if (!r) return [{ affectedRows: 0 }];
        r.status = 'cancelled';
        r.claim_token = null;
        return [{ affectedRows: 1 }];
      }

      if (q.startsWith("SELECT id, title, timezone, status FROM ai_reminders WHERE user_id = ? AND status = 'sent' AND sent_at >= ?")) {
        const [userId, sinceUtc] = params;
        const rows = state.reminders
          .filter(r => r.user_id === userId && r.status === 'sent' && r.sent_at >= sinceUtc)
          .sort((a, b) => b.sent_at.localeCompare(a.sent_at) || b.id - a.id);
        return [rows];
      }

      if (q.startsWith("SELECT id, title FROM ai_reminders WHERE user_id = ? AND status = 'sent' AND sent_at >= ?")) {
        const [userId, sinceUtc] = params;
        const rows = state.reminders
          .filter(r => r.user_id === userId && r.status === 'sent' && r.sent_at >= sinceUtc)
          .sort((a, b) => b.sent_at.localeCompare(a.sent_at) || b.id - a.id);
        return [rows];
      }

      if (q.startsWith("UPDATE ai_reminders SET status = 'pending', remind_at = ?, sent_at = NULL")) {
        const [nextUtc, id, userId] = params;
        const r = state.reminders.find(x => x.id === Number(id) && x.user_id === userId);
        if (!r) return [{ affectedRows: 0 }];
        r.status = 'pending';
        r.remind_at = nextUtc;
        r.sent_at = null;
        r.claim_token = null;
        r.claimed_at = null;
        r.snooze_count += 1;
        return [{ affectedRows: 1 }];
      }

      if (q.startsWith("UPDATE ai_reminders SET status = 'cancelled', claim_token = NULL WHERE id = ? AND user_id = ?")) {
        const [id, userId] = params;
        const r = state.reminders.find(x => x.id === Number(id) && x.user_id === userId);
        if (!r) return [{ affectedRows: 0 }];
        r.status = 'cancelled';
        r.claim_token = null;
        return [{ affectedRows: 1 }];
      }

      throw new Error(`Unhandled mock SQL: ${q}`);
    }
  };

  return db;
}

test('Timezone conversion & validation: Asia/Calcutta default, explicit offsets, past time rejected', () => {
  const nowMs = Date.parse('2026-12-15T00:00:00Z'); // 2026-12-15 05:30 IST

  // Naive local datetime defaults to Asia/Calcutta (+05:30) -> 09:00 IST = 03:30 UTC
  const istParsed = parseRemindAt('2026-12-15T09:00:00', DEFAULT_TIMEZONE, nowMs);
  assert.equal(istParsed.error, undefined);
  assert.equal(istParsed.utcDatetime, '2026-12-15 03:30:00');
  assert.match(istParsed.formattedIst, /9:00/i);
  assert.match(istParsed.formattedIst, /IST$/);

  // Explicit +05:30 offset
  const explicitParsed = parseRemindAt('2026-12-15T18:30:00+05:30', DEFAULT_TIMEZONE, nowMs);
  assert.equal(explicitParsed.utcDatetime, '2026-12-15 13:00:00');

  // Past time rejected
  const pastRes = parseRemindAt('2026-12-15T04:00:00', DEFAULT_TIMEZONE, nowMs); // 04:00 IST < 05:30 IST
  assert.match(pastRes.error, /must be in the future/i);

  // Invalid timezone rejected
  const badTz = parseRemindAt('2026-12-16T09:00:00', 'Mars/Olympus', nowMs);
  assert.match(badTz.error, /Invalid timezone/i);
});

test('Reminders tool: create -> stage draft (IST) -> confirm -> cancel by reference', async () => {
  const db = createFakeRemindersDb();
  const nowMs = Date.parse('2026-12-15T00:00:00Z');
  const ctx = {
    userId: 1,
    conversationId: 42,
    db,
    callerRole: 'admin',
    callerPhone: '15550001111',
    agentMode: 'personal',
    nowMs
  };

  // 1. Direct create (no confirmation required for plain create)
  assert.equal(remindersTool.requires_confirmation({ action: 'create', title: 'Call Mom', remind_at: '2026-12-15T20:00:00' }), false);
  assert.equal(remindersTool.requires_confirmation({ action: 'reschedule', reminder_id: 1, remind_at: '2026-12-15T21:00:00' }), false);
  assert.equal(remindersTool.requires_confirmation({ action: 'cancel', reference: 'Mom' }), true);
  assert.equal(remindersTool.requires_confirmation({ action: 'stop_repeat', reminder_id: 1 }), true);

  const createRes = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'create', title: 'Call Mom', remind_at: '2026-12-15T20:00:00' },
    [remindersTool],
    ctx
  );
  assert.equal(createRes.success, true);
  assert.equal(createRes.staged, undefined);
  assert.match(createRes.message, /Call Mom/);
  assert.match(createRes.message, /8:00/i);
  assert.match(createRes.message, /IST/);
  assert.equal(db.state.reminders.length, 1);
  assert.equal(db.state.reminders[0].status, 'pending');
  assert.equal(db.state.reminders[0].remind_at, '2026-12-15 14:30:00'); // 20:00 IST = 14:30 UTC

  // 3. Stage & confirm cancel by reference
  const cancelStage = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'cancel', reference: 'Mom' },
    [remindersTool],
    ctx
  );
  assert.equal(cancelStage.staged, true);
  const cancelConfirm = await UniversalToolsRegistry.executeTool(
    'confirm_pending_action',
    { action_code: cancelStage.action_code },
    [remindersTool],
    ctx
  );
  assert.equal(cancelConfirm.success, true);
  assert.equal(db.state.reminders[0].status, 'cancelled');
});

test('Reminders tool: discard draft on cancel_pending_action & reject past time', async () => {
  const db = createFakeRemindersDb();
  const nowMs = Date.parse('2026-12-15T10:00:00Z');
  const ctx = {
    userId: 1,
    conversationId: 42,
    db,
    callerRole: 'admin',
    callerPhone: '15550001111',
    agentMode: 'personal',
    nowMs
  };

  const pastRes = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'create', title: 'Old task', remind_at: '2026-12-15T09:00:00Z' },
    [remindersTool],
    ctx
  );
  assert.match(pastRes.error, /must be in the future/i);

  // Action-linked create stages draft and can be discarded via cancel_pending_action
  const stageRes = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'create', title: 'Pay rent', remind_at: '2026-12-16T09:00:00', action_type: 'send_whatsapp', action_phone: '15550002222', action_message: 'Rent paid' },
    [remindersTool],
    ctx
  );
  assert.equal(stageRes.staged, true);

  const discardRes = await UniversalToolsRegistry.executeTool(
    'cancel_pending_action',
    { action_code: stageRes.action_code },
    [remindersTool],
    ctx
  );
  assert.equal(discardRes.cancelled, true);
  assert.equal(db.state.reminders.length, 0);
});

test('Scheduler: fires due reminder once, prevents duplicate claim under race, recovers stale claim, handles missed >24h', async () => {
  const db = createFakeRemindersDb();
  const baseMs = Date.parse('2026-12-15T12:00:00Z');

  // Due reminder
  db.state.reminders.push({
    id: 1,
    user_id: 1,
    conversation_id: 10,
    recipient_phone: '15550001111',
    title: 'Standup meeting',
    message: null,
    remind_at: toMysqlUtcDatetime(baseMs - 60_000),
    timezone: 'Asia/Calcutta',
    status: 'pending',
    claim_token: null,
    claimed_at: null,
    sent_at: null,
    snooze_count: 0
  });

  // Stale processing reminder from crashed worker (>2m old, sent_at = null)
  db.state.reminders.push({
    id: 2,
    user_id: 1,
    conversation_id: 10,
    recipient_phone: '15550001111',
    title: 'Recovered reminder',
    message: null,
    remind_at: toMysqlUtcDatetime(baseMs - 10 * 60_000), // 10m late -> delayed note
    timezone: 'Asia/Calcutta',
    status: 'processing',
    claim_token: 'dead-worker-token',
    claimed_at: toMysqlUtcDatetime(baseMs - 5 * 60_000),
    sent_at: null,
    snooze_count: 0
  });

  // Expired reminder (>24h late)
  db.state.reminders.push({
    id: 3,
    user_id: 1,
    conversation_id: 10,
    recipient_phone: '15550001111',
    title: 'Very old reminder',
    message: null,
    remind_at: toMysqlUtcDatetime(baseMs - 30 * 60 * 60_000),
    timezone: 'Asia/Calcutta',
    status: 'pending',
    claim_token: null,
    claimed_at: null,
    sent_at: null,
    snooze_count: 0
  });

  const triggered = [];
  // Run two concurrent scheduler ticks to verify atomic claim prevents duplicates
  const [res1, res2] = await Promise.all([
    processDueReminders({ db, triggerQueue: (uid) => triggered.push(uid), nowMs: baseMs, instanceId: 'w1' }),
    processDueReminders({ db, triggerQueue: (uid) => triggered.push(uid), nowMs: baseMs, instanceId: 'w2' })
  ]);

  assert.equal(res1.sent + res2.sent, 2);
  assert.equal(res1.expired + res2.expired, 1);
  assert.equal(db.state.messageQueue.length, 2);
  assert.equal(db.state.messageQueue[0].priority, 10);
  assert.equal(db.state.reminders.find(r => r.id === 1).status, 'sent');
  assert.equal(db.state.reminders.find(r => r.id === 2).status, 'sent');
  assert.equal(db.state.reminders.find(r => r.id === 3).status, 'expired');

  // Delayed note included on reminder #2
  const msg2 = db.state.messageQueue.find(m => JSON.parse(m.payload).reminder_id === 2);
  assert.match(msg2.body, /Delayed/);

  // Re-running scheduler does not fire again
  const res3 = await processDueReminders({ db, triggerQueue: () => {}, nowMs: baseMs + 60_000 });
  assert.equal(res3.sent, 0);
  assert.equal(db.state.messageQueue.length, 2);
});

test('Snooze and cancel from chat: deterministic handling & mode/RBAC isolation', async () => {
  const db = createFakeRemindersDb();
  const baseMs = Date.parse('2026-12-15T12:00:00Z');

  db.state.reminders.push({
    id: 1,
    user_id: 1,
    conversation_id: 10,
    recipient_phone: '15550001111',
    title: 'Take medicine',
    message: null,
    remind_at: toMysqlUtcDatetime(baseMs - 60_000),
    timezone: 'Asia/Calcutta',
    status: 'sent',
    claim_token: null,
    claimed_at: null,
    sent_at: toMysqlUtcDatetime(baseMs - 30_000),
    snooze_count: 0
  });

  assert.equal(parseSnoozeCommand('snooze 10m'), 10);
  assert.equal(parseSnoozeCommand('snooze 1h'), 60);
  assert.equal(parseSnoozeCommand('snooze'), 10);

  // Support mode or non-admin ignored
  const supportCmd = await handleReminderChatCommand({
    db, userId: 1, activeAgentMode: 'support', isAdminCaller: true, pendingAction: null, consolidatedText: 'snooze 10m', nowMs: baseMs
  });
  assert.equal(supportCmd.handled, false);

  const guestCmd = await handleReminderChatCommand({
    db, userId: 1, activeAgentMode: 'personal', isAdminCaller: false, pendingAction: null, consolidatedText: 'snooze 10m', nowMs: baseMs
  });
  assert.equal(guestCmd.handled, false);

  // Pending action yields
  const yieldCmd = await handleReminderChatCommand({
    db, userId: 1, activeAgentMode: 'personal', isAdminCaller: true, pendingAction: { status: 'pending' }, consolidatedText: 'snooze 10m', nowMs: baseMs
  });
  assert.equal(yieldCmd.handled, false);

  // Snooze 15m succeeds
  const snoozeCmd = await handleReminderChatCommand({
    db, userId: 1, activeAgentMode: 'personal', isAdminCaller: true, pendingAction: null, consolidatedText: 'snooze 15m', nowMs: baseMs
  });
  assert.equal(snoozeCmd.handled, true);
  assert.match(snoozeCmd.replyText, /Snoozed/i);
  assert.equal(db.state.reminders[0].status, 'pending');
  assert.equal(db.state.reminders[0].snooze_count, 1);
  assert.equal(db.state.reminders[0].remind_at, toMysqlUtcDatetime(baseMs + 15 * 60_000));

  // Mark sent again and test chat cancel/dismiss
  db.state.reminders[0].status = 'sent';
  db.state.reminders[0].sent_at = toMysqlUtcDatetime(baseMs + 15 * 60_000);
  const cancelCmd = await handleReminderChatCommand({
    db, userId: 1, activeAgentMode: 'personal', isAdminCaller: true, pendingAction: null, consolidatedText: 'cancel', nowMs: baseMs + 16 * 60_000
  });
  assert.equal(cancelCmd.handled, true);
  assert.match(cancelCmd.replyText, /Dismissed/i);
  assert.equal(db.state.reminders[0].status, 'cancelled');
});

test('Mode & RBAC isolation for reminders tool and migration 037 idempotency', async () => {
  const db = createFakeRemindersDb();

  const supportRes = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'create', title: 'Test', remind_at: '2026-12-20T09:00:00' },
    [remindersTool],
    { userId: 1, db, callerRole: 'admin', agentMode: 'support' }
  );
  assert.equal(supportRes.denied, true);
  assert.match(supportRes.error, /Mode Isolation Denied/i);

  const guestRes = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'create', title: 'Test', remind_at: '2026-12-20T09:00:00' },
    [remindersTool],
    { userId: 1, db, callerRole: 'guest', agentMode: 'personal' }
  );
  assert.equal(guestRes.denied, true);
  assert.match(guestRes.error, /Access Denied/i);

  const migrationSql = fs.readFileSync(path.resolve('migrations/037_reminders.sql'), 'utf8');
  assert.match(migrationSql, /CREATE TABLE IF NOT EXISTS `ai_reminders`/);
  const noComments = migrationSql.replace(/^\s*--.*$/gm, '');
  assert.doesNotMatch(noComments, /\b(DROP|TRUNCATE|DELETE FROM)\b/i);
});

test('Human behaviour: wrong/vague format rejected, midnight & month-end boundaries in IST', () => {
  const nowMs = Date.parse('2026-12-15T00:00:00Z');

  // Vague / invalid formats
  for (const bad of ['', 'shaam ko', 'kal subah', '2026-13-45T10:00:00', '2026-12-20T25:00:00']) {
    const res = parseRemindAt(bad, DEFAULT_TIMEZONE, nowMs);
    assert.ok(res.error, `Expected error for "${bad}"`);
  }

  // Midnight boundary in IST (+05:30): 23:59 IST = 18:29 UTC same day; 00:05 IST next day = 18:35 UTC prev day
  const beforeMidnight = parseRemindAt('2026-12-15T23:59:00', DEFAULT_TIMEZONE, nowMs);
  assert.equal(beforeMidnight.utcDatetime, '2026-12-15 18:29:00');
  const afterMidnight = parseRemindAt('2026-12-16T00:05:00', DEFAULT_TIMEZONE, nowMs);
  assert.equal(afterMidnight.utcDatetime, '2026-12-15 18:35:00');

  // Month-end & year-end boundary in IST
  const yearEnd = parseRemindAt('2026-12-31T23:59:00', DEFAULT_TIMEZONE, nowMs);
  assert.equal(yearEnd.utcDatetime, '2026-12-31 18:29:00');
  const janEnd = parseRemindAt('2027-01-31T23:30:00', DEFAULT_TIMEZONE, nowMs);
  assert.equal(janEnd.utcDatetime, '2027-01-31 18:00:00');
});

test('Human behaviour: change of mind supersedes prior draft, long text + emoji, duplicate same time, repeated snooze, no-LLM fire', async () => {
  const db = createFakeRemindersDb();
  const nowMs = Date.parse('2026-12-15T00:00:00Z');
  const ctx = {
    userId: 1,
    conversationId: 77,
    db,
    callerRole: 'admin',
    callerPhone: '15550001111',
    agentMode: 'personal',
    nowMs
  };

  // Change of mind: first action-linked draft superseded by second action-linked draft
  const draft1 = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'create', title: 'Buy milk', remind_at: '2026-12-15T18:00:00', action_type: 'send_whatsapp', action_phone: '15550002222', action_message: 'Buy milk' },
    [remindersTool],
    ctx
  );
  const draft2 = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'create', title: '💊 Take meds!', remind_at: '2026-12-15T19:00:00', action_type: 'send_whatsapp', action_phone: '15550002222', action_message: 'Take meds!' },
    [remindersTool],
    ctx
  );
  assert.equal(db.state.pendingActions.find(p => p.action_code === draft1.action_code).status, 'cancelled');
  assert.equal(db.state.pendingActions.find(p => p.action_code === draft2.action_code).status, 'pending');

  const conf2 = await UniversalToolsRegistry.executeTool(
    'confirm_pending_action',
    { action_code: draft2.action_code },
    [remindersTool],
    ctx
  );
  assert.equal(conf2.success, true);

  // Very long title (>255 chars) + duplicate same timestamp (plain create executes directly)
  const longTitle = 'A'.repeat(300);
  const res3 = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'create', title: longTitle, message: 'Full details preserved', remind_at: '2026-12-15T19:00:00' },
    [remindersTool],
    ctx
  );
  assert.equal(res3.success, true);
  assert.equal(db.state.reminders.length, 2);
  assert.equal(db.state.reminders[1].title.length, 255);
  assert.equal(db.state.reminders[1].message, 'Full details preserved');

  // Fire both at 19:00 IST (13:30 UTC) — zero LLM dependency
  const fireMs = Date.parse('2026-12-15T13:30:05Z');
  const fired = await processDueReminders({ db, triggerQueue: () => {}, nowMs: fireMs });
  assert.equal(fired.sent, 2);
  assert.equal(db.state.messageQueue.length, 2);
  assert.match(db.state.messageQueue[0].body, /💊 Take meds!/);

  // Repeated snoozing on latest fired reminder: 10m -> fire -> 15m -> fire -> 1h
  let t = fireMs + 10_000;
  for (const [cmd, mins] of [['snooze 10m', 10], ['snooze 15m', 15], ['snooze 1h', 60]]) {
    const sRes = await handleReminderChatCommand({
      db, userId: 1, activeAgentMode: 'personal', isAdminCaller: true, pendingAction: null, consolidatedText: cmd, nowMs: t
    });
    assert.equal(sRes.handled, true);
    t += mins * 60_000 + 1000;
    const fRes = await processDueReminders({ db, triggerQueue: () => {}, nowMs: t });
    assert.equal(fRes.sent, 1);
  }
  const snoozedRow = db.state.reminders[1];
  assert.equal(snoozedRow.snooze_count, 3);
});
