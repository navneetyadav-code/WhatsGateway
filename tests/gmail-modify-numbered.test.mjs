import test from 'node:test';
import assert from 'node:assert/strict';
import { encryptCredential } from '../worker/crypto-helper.mjs';
import { SYSTEM_TOOLS, isSystemToolEnabled } from '../worker/system-tools/index.mjs';
import { gmailModifyTool, normalizeModifyAction } from '../worker/system-tools/gmail-modify.mjs';

const READ = 'https://www.googleapis.com/auth/gmail.readonly';
const MODIFY = 'https://www.googleapis.com/auth/gmail.modify';

function makeDb({ scopes = `${READ} ${MODIFY}`, items = [
  { item_number: 3, gmail_message_id: 'msg-3', sender: 'Canva', subject: 'Promo sale', category: 'promo' },
  { item_number: 25, gmail_message_id: 'msg-25', sender: 'GitHub', subject: 'CI failed', category: 'github' },
] } = {}) {
  return {
    async execute(sql, params = []) {
      if (sql.includes('user_oauth_connectors')) {
        return [[{
          status: 'connected',
          access_token_enc: encryptCredential('test-access-token'),
          refresh_token_enc: encryptCredential('test-refresh'),
          client_id_enc: encryptCredential('cid'),
          client_secret_enc: encryptCredential('csecret'),
          token_expires_at: '2999-01-01 00:00:00',
          scopes,
          connected_email: 'owner@example.com',
        }]];
      }
      if (sql.includes('ai_email_digest_items')) {
        const userId = params[0];
        if (userId !== 1) return [[]]; // other users see nothing
        if (sql.includes('item_number = ?')) {
          return [items.filter((i) => i.item_number === Number(params[1]))];
        }
        return [items];
      }
      return [[]];
    },
  };
}

function mockFetch(calls) {
  return async (url, opts = {}) => {
    calls.push({ url: String(url), method: opts.method || 'GET', body: opts.body ? JSON.parse(opts.body) : null });
    if (String(url).endsWith('/labels') && (!opts.method || opts.method === 'GET')) {
      return { ok: true, status: 200, json: async () => ({ labels: [{ id: 'Label_9', name: 'Khana' }] }) };
    }
    return { ok: true, status: 200, json: async () => ({ id: 'x' }) };
  };
}

test('tool is registered personal-only, admin, draft-confirm, no delete action', () => {
  assert.ok(SYSTEM_TOOLS.some((t) => t.tool_slug === 'gmail_modify'));
  assert.equal(gmailModifyTool.agent_mode, 'personal');
  assert.deepEqual(gmailModifyTool.rbac_roles, ['admin']);
  assert.equal(gmailModifyTool.requires_confirmation, true);
  assert.equal(normalizeModifyAction('delete'), null);
  assert.equal(normalizeModifyAction('trash'), null);
  assert.equal(normalizeModifyAction('mark as seen'), 'mark_read');
  assert.equal(normalizeModifyAction('remove_from_inbox'), 'archive');
  assert.equal(isSystemToolEnabled('gmail_modify', JSON.stringify({ system_tools: { gmail_modify: false } })), false);
});

test('prepare resolves numbered mail to message_id with sender/subject preview', async () => {
  const r = await gmailModifyTool.prepare(
    { action: 'mark_read', item_number: 25 },
    { db: makeDb(), userId: 1, userText: '25 wala read mark karo' }
  );
  assert.equal(r.error, undefined);
  assert.equal(r.preparedArgs.message_id, 'msg-25');
  assert.equal(r.preparedArgs.action, 'mark_read');
  assert.match(r.previewSummary, /#25/);
  assert.match(r.previewSummary, /GitHub/);
  assert.match(r.previewSummary, /CI failed/);
  assert.doesNotMatch(r.previewSummary, /gmail_modify/);
});

test('prepare: unknown number and other user stage nothing', async () => {
  const r = await gmailModifyTool.prepare(
    { action: 'archive', item_number: 99 },
    { db: makeDb(), userId: 1, userText: 'archive mail 99' }
  );
  assert.ok(r.error);
  assert.equal(r.preparedArgs, undefined);
  const other = await gmailModifyTool.prepare(
    { action: 'archive', item_number: 3 },
    { db: makeDb(), userId: 2, userText: '3 wala archive karo' }
  );
  assert.ok(other.error);
  assert.equal(other.preparedArgs, undefined);
});

test('prepare rejects delete and label without name', async () => {
  const del = await gmailModifyTool.prepare(
    { action: 'delete', item_number: 3 },
    { db: makeDb(), userId: 1, userText: '3 wala delete karo' }
  );
  assert.ok(del.error);
  const lab = await gmailModifyTool.prepare(
    { action: 'label', item_number: 3 },
    { db: makeDb(), userId: 1, userText: '3 wale pe label laga do' }
  );
  assert.ok(lab.error);
});

test('execute maps each action to exact Gmail label ids', async () => {
  const cases = [
    ['mark_read', { addLabelIds: [], removeLabelIds: ['UNREAD'] }],
    ['mark_unread', { addLabelIds: ['UNREAD'], removeLabelIds: [] }],
    ['archive', { addLabelIds: [], removeLabelIds: ['INBOX'] }],
    ['star', { addLabelIds: ['STARRED'], removeLabelIds: [] }],
    ['unstar', { addLabelIds: [], removeLabelIds: ['STARRED'] }],
    ['important', { addLabelIds: ['IMPORTANT'], removeLabelIds: [] }],
  ];
  for (const [action, expected] of cases) {
    const calls = [];
    const r = await gmailModifyTool.execute(
      { action, message_id: 'msg-3', item_number: 3, sender: 'Canva', subject: 'Promo sale' },
      { db: makeDb(), userId: 1, fetchImpl: mockFetch(calls) }
    );
    assert.equal(r.error, undefined, action);
    assert.equal(r.success, true, action);
    const modify = calls.find((c) => c.url.includes('/messages/msg-3/modify'));
    assert.ok(modify, action);
    assert.deepEqual(modify.body, expected, action);
    assert.doesNotMatch(r.message, /gmail_modify/);
  }
});

test('execute label action resolves existing label id', async () => {
  const calls = [];
  const r = await gmailModifyTool.execute(
    { action: 'label', message_id: 'msg-3', label_name: 'Khana', item_number: 3, sender: 'Canva', subject: 'Promo sale' },
    { db: makeDb(), userId: 1, fetchImpl: mockFetch(calls) }
  );
  assert.equal(r.success, true);
  const modify = calls.find((c) => c.url.includes('/modify'));
  assert.deepEqual(modify.body, { addLabelIds: ['Label_9'], removeLabelIds: [] });
});

test('missing modify scope: honest reconnect error, zero modify calls', async () => {
  const calls = [];
  const db = makeDb({ scopes: READ });
  const prep = await gmailModifyTool.prepare(
    { action: 'mark_read', item_number: 3 },
    { db, userId: 1, userText: '3 wala read mark karo' }
  );
  assert.ok(prep.error);
  assert.match(prep.error, /[Rr]econnect|Connectors/);
  const r = await gmailModifyTool.execute(
    { action: 'mark_read', message_id: 'msg-3' },
    { db, userId: 1, fetchImpl: mockFetch(calls) }
  );
  assert.ok(r.error);
  assert.equal(calls.filter((c) => c.url.includes('/modify')).length, 0);
});