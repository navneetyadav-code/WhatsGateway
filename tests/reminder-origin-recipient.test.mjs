import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {
  resolveOriginRecipient,
  processDueReminders,
  handleReminderChatCommand,
  toMysqlUtcDatetime
} from '../worker/reminders.mjs';
import { remindersTool } from '../worker/system-tools/reminders.mjs';
import { UniversalToolsRegistry } from '../worker/tools-engine.mjs';

function createOriginMockDb({ ownerUserPhone = '15550009999' } = {}) {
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

      if (q.startsWith('SELECT tools_config FROM ai_agent_settings')) {
        return [[{ tools_config: null }]];
      }
      if (q.startsWith('SELECT phone FROM users WHERE id = ?')) {
        return [[{ phone: ownerUserPhone }]];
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
          priority
        };
        state.messageQueue.push(row);
        return [{ insertId: row.id }];
      }
      if (q.startsWith("SELECT id, title, timezone, status FROM ai_reminders WHERE user_id = ? AND status = 'sent'")) {
        const [userId, sinceUtc] = params;
        return [state.reminders.filter(r => r.user_id === userId && r.status === 'sent' && r.sent_at >= sinceUtc)
          .sort((a, b) => b.sent_at.localeCompare(a.sent_at) || b.id - a.id)];
      }
      if (q.startsWith("UPDATE ai_reminders SET status = 'pending', remind_at = ?, sent_at = NULL")) {
        const [nextUtc, id, userId] = params;
        const r = state.reminders.find(x => x.id === id && x.user_id === userId);
        if (!r) return [{ affectedRows: 0 }];
        r.status = 'pending';
        r.remind_at = nextUtc;
        r.sent_at = null;
        r.snooze_count += 1;
        return [{ affectedRows: 1 }];
      }
      throw new Error(`Unhandled mock SQL: ${q}`);
    }
  };
  return db;
}

test('Originating sender delivery: two different admin senders each receive their own reminder with zero cross-delivery', async () => {
  const db = createOriginMockDb({ ownerUserPhone: '15550009999' });
  const nowMs = Date.parse('2026-12-15T10:00:00Z');
  const remindAt = '2026-12-15T16:00:00'; // 10:30 UTC

  // Sender A: OpenWA test session number
  const ctxA = {
    userId: 1,
    conversationId: 101,
    db,
    callerRole: 'admin',
    callerPhone: '15550002222',
    callerJid: '15550002222@s.whatsapp.net',
    ownerNotifyPhones: ['15550009999', '15550002222'],
    agentMode: 'personal',
    nowMs
  };
  const stageA = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'create', title: 'OpenWA Stretch', remind_at: remindAt },
    [remindersTool],
    ctxA
  );
  await UniversalToolsRegistry.executeTool('confirm_pending_action', { action_code: stageA.action_code }, [remindersTool], ctxA);

  // Sender B: Personal admin number
  const ctxB = {
    userId: 1,
    conversationId: 102,
    db,
    callerRole: 'admin',
    callerPhone: '15550009999',
    callerJid: '15550009999@s.whatsapp.net',
    ownerNotifyPhones: ['15550009999', '15550002222'],
    agentMode: 'personal',
    nowMs
  };
  const stageB = await UniversalToolsRegistry.executeTool(
    'reminders',
    { action: 'create', title: 'Personal Call', remind_at: remindAt },
    [remindersTool],
    ctxB
  );
  await UniversalToolsRegistry.executeTool('confirm_pending_action', { action_code: stageB.action_code }, [remindersTool], ctxB);

  const fireMs = Date.parse('2026-12-15T10:31:00Z');
  const fired = await processDueReminders({ db, triggerQueue: () => {}, nowMs: fireMs });
  assert.equal(fired.sent, 2);
  assert.equal(db.state.messageQueue.length, 2);

  const qA = db.state.messageQueue.find(m => m.body.includes('OpenWA Stretch'));
  const qB = db.state.messageQueue.find(m => m.body.includes('Personal Call'));
  assert.equal(qA.recipient, '15550002222@s.whatsapp.net');
  assert.equal(qB.recipient, '15550009999@s.whatsapp.net');

  // Snooze from chat preserves recipient_jid
  const snoozeRes = await handleReminderChatCommand({
    db, userId: 1, activeAgentMode: 'personal', isAdminCaller: true, pendingAction: null, consolidatedText: 'snooze 10m', nowMs: fireMs + 5000
  });
  assert.equal(snoozeRes.handled, true);
  assert.equal(db.state.reminders[1].recipient_jid, '15550009999@s.whatsapp.net');
});

test('LID sender delivery: preserves @lid JID without fabricating @s.whatsapp.net phone, and old-row fallback works', async () => {
  const db = createOriginMockDb({ ownerUserPhone: '15550009999' });
  const nowMs = Date.parse('2026-12-15T10:00:00Z');

  // LID sender with unresolved 15-digit callerPhone
  const originLid = await resolveOriginRecipient(db, 1, {
    callerJid: '123456789012345@lid',
    callerPhone: '123456789012345',
    ownerNotifyPhones: ['15550009999']
  });
  assert.equal(originLid.recipientJid, '123456789012345@lid');
  assert.equal(originLid.recipientPhone, '');

  // Group JID rejected
  const groupOrigin = await resolveOriginRecipient(db, 1, { callerJid: '120363000000@g.us' });
  assert.match(groupOrigin.error, /group chats/i);

  // Row 1: LID reminder; Row 2: Legacy row with no recipient_jid and empty recipient_phone
  db.state.reminders.push({
    id: 1,
    user_id: 1,
    conversation_id: 201,
    recipient_phone: '',
    recipient_jid: '123456789012345@lid',
    title: 'LID Reminder',
    message: null,
    remind_at: toMysqlUtcDatetime(nowMs - 5000),
    timezone: 'Asia/Calcutta',
    status: 'pending',
    claim_token: null,
    claimed_at: null,
    sent_at: null
  });
  db.state.reminders.push({
    id: 2,
    user_id: 1,
    conversation_id: 202,
    recipient_phone: '',
    recipient_jid: null,
    title: 'Legacy Fallback Reminder',
    message: null,
    remind_at: toMysqlUtcDatetime(nowMs - 5000),
    timezone: 'Asia/Calcutta',
    status: 'pending',
    claim_token: null,
    claimed_at: null,
    sent_at: null
  });

  const fired = await processDueReminders({ db, triggerQueue: () => {}, nowMs });
  assert.equal(fired.sent, 2);
  assert.equal(db.state.messageQueue[0].recipient, '123456789012345@lid');
  assert.equal(db.state.messageQueue[1].recipient, '15550009999@s.whatsapp.net');

  const migSql = fs.readFileSync(path.resolve('migrations/038_ai_reminders_recipient_jid.sql'), 'utf8');
  assert.match(migSql, /ADD COLUMN `recipient_jid`/);
});
