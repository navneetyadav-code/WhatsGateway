import test from 'node:test';
import assert from 'node:assert/strict';
import { resolveActiveSession } from '../worker/chat-session-manager.mjs';

function makeMockDb(existingRow) {
  const calls = [];
  return {
    calls,
    async execute(sql, params = []) {
      const q = sql.replace(/\s+/g, ' ').trim();
      calls.push({ sql: q, params });
      if (q.startsWith('SELECT')) {
        return [existingRow ? [existingRow] : []];
      }
      if (q.startsWith('INSERT INTO chat_conversations')) {
        return [{ insertId: 101 }];
      }
      return [{ affectedRows: 1 }];
    },
  };
}

test('resolveActiveSession auto-reopens resolved CRM conversation on inbound and logs history', async () => {
  const db = makeMockDb({
    id: 42,
    session_uuid: 'SES-OLD',
    status: 'open',
    crm_status: 'resolved',
    bot_paused: 1,
    consecutive_bot_replies: 2,
  });

  const res = await resolveActiveSession(db, 7, '15551234567', 'Alice', 'Need help again');
  assert.equal(res.crmStatus, 'open');
  assert.equal(res.crmReopened, true);
  assert.equal(res.crmReopenedFrom, 'resolved');
  assert.equal(res.botPaused, true, 'human pause preserved when CRM auto-reopens');

  const updateCall = db.calls.find((c) => c.sql.startsWith('UPDATE chat_conversations'));
  assert.ok(updateCall, 'updates conversation');
  assert.ok(updateCall.sql.includes("crm_status = 'open'"), 'sets crm_status open');
  assert.ok(updateCall.sql.includes('WHERE id = ? AND user_id = ?'), 'tenant-scoped update');
  assert.deepEqual(updateCall.params.slice(-2), [42, 7]);

  const histCall = db.calls.find((c) => c.sql.startsWith('INSERT INTO crm_conversation_history'));
  assert.ok(histCall, 'logs auto-reopen in crm_conversation_history');
  assert.deepEqual(histCall.params, [7, 42, 'resolved']);
  assert.ok(histCall.sql.includes("'inbound'"), 'actor_type recorded as inbound');
});

test('resolveActiveSession auto-reopens pending CRM conversation on inbound (even when closed)', async () => {
  const db = makeMockDb({
    id: 55,
    session_uuid: 'SES-CLOSED',
    status: 'closed',
    crm_status: 'pending',
    bot_paused: 0,
    consecutive_bot_replies: 0,
  });

  const res = await resolveActiveSession(db, 9, '15559998888', 'Bob', 'Here is my reply');
  assert.equal(res.status, 'open');
  assert.equal(res.crmStatus, 'open');
  assert.equal(res.crmReopened, true);
  assert.equal(res.crmReopenedFrom, 'pending');

  const histCall = db.calls.find((c) => c.sql.startsWith('INSERT INTO crm_conversation_history'));
  assert.ok(histCall, 'logs pending -> open transition');
  assert.deepEqual(histCall.params, [9, 55, 'pending']);
});

test('resolveActiveSession does not insert history when conversation is already open', async () => {
  const db = makeMockDb({
    id: 12,
    session_uuid: 'SES-OPEN',
    status: 'open',
    crm_status: 'open',
    bot_paused: 0,
    consecutive_bot_replies: 1,
  });

  const res = await resolveActiveSession(db, 3, '15550001111', 'Cara', 'Follow up');
  assert.equal(res.crmStatus, 'open');
  assert.equal(res.crmReopened, false);
  assert.equal(res.crmReopenedFrom, null);
  assert.equal(db.calls.filter((c) => c.sql.startsWith('INSERT INTO crm_conversation_history')).length, 0);
});

test('resolveActiveSession logs warning but still succeeds if history insert fails', async () => {
  const calls = [];
  const db = {
    async execute(sql, params = []) {
      const q = sql.replace(/\s+/g, ' ').trim();
      calls.push(q);
      if (q.startsWith('SELECT')) {
        return [[{ id: 77, session_uuid: 'SES-1', status: 'open', crm_status: 'resolved', bot_paused: 0, consecutive_bot_replies: 0 }]];
      }
      if (q.startsWith('INSERT INTO crm_conversation_history')) {
        throw new Error('table unavailable');
      }
      return [{ affectedRows: 1 }];
    },
  };
  const origWarn = console.warn;
  let warned = false;
  console.warn = () => { warned = true; };
  try {
    const res = await resolveActiveSession(db, 1, '15552223333', 'Dan', 'Hello');
    assert.equal(res.crmReopened, true);
    assert.equal(res.crmStatus, 'open');
    assert.equal(warned, true);
  } finally {
    console.warn = origWarn;
  }
});
