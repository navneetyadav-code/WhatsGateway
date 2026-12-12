import test from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import { signWebhookPayload } from '../worker/crypto-helper.mjs';
import { handleDraftEmail, handleConfirmAction } from '../worker/tools-engine.mjs';

test('Webhook timestamp signing binds timestamp to body', () => {
  const secret = 'whsec_test_secret_32_chars_minimum';
  const body = JSON.stringify({ event: 'message.received', data: { id: 1 } });

  const sig1 = signWebhookPayload(secret, '1700000000', body);
  const sig2 = signWebhookPayload(secret, '1700000001', body);

  assert.equal(sig1.length, 64);
  assert.notEqual(sig1, sig2, 'Changing timestamp must invalidate signature');
  assert.equal(
    sig1,
    crypto.createHmac('sha256', secret).update(`1700000000.${body}`).digest('hex')
  );
});

test('handleDraftEmail generates 6-digit cryptographic draft codes', async () => {
  const mockDb = {
    async execute() {
      return [{ affectedRows: 1 }];
    },
  };
  const res = await handleDraftEmail(
    { to: 'alice@example.com', subject: 'Hi', body: 'Hello' },
    { db: mockDb, userId: 1, conversationId: 10, ownerName: 'Owner' }
  );
  assert.equal(res.success, true);
  assert.match(res.draft_code, /^DRAFT-\d{6}$/);
});

test('handleConfirmAction rejects expired drafts before dispatch', async () => {
  const mockDb = {
    async execute(sql) {
      if (sql.includes('SELECT id, draft_code')) {
        return [[{
          id: 42,
          draft_code: 'DRAFT-123456',
          action_type: 'send_email',
          recipient: 'alice@example.com',
          subject: 'Hi',
          body_content: 'Hello',
          metadata: '{}',
          status: 'pending',
          expires_at: '2020-01-01 00:00:00',
        }]];
      }
      return [{ affectedRows: 1 }];
    },
  };

  const res = await handleConfirmAction(
    { action: 'confirm', draft_code: 'DRAFT-123456' },
    { db: mockDb, userId: 1, conversationId: 10, callerRole: 'admin' }
  );
  assert.equal(res.success, false);
  assert.match(res.error, /expired/i);
});

test('handleConfirmAction prevents double-send when atomic claim affectedRows is 0', async () => {
  const mockDb = {
    async execute(sql) {
      if (sql.includes('SELECT id, draft_code')) {
        return [[{
          id: 43,
          draft_code: 'DRAFT-654321',
          action_type: 'send_email',
          recipient: 'alice@example.com',
          subject: 'Hi',
          body_content: 'Hello',
          metadata: '{}',
          status: 'pending',
          expires_at: '2099-01-01 00:00:00',
        }]];
      }
      if (sql.includes("SET status = 'approved'")) {
        return [{ affectedRows: 0 }];
      }
      return [{ affectedRows: 1 }];
    },
  };

  const res = await handleConfirmAction(
    { action: 'confirm', draft_code: 'DRAFT-654321' },
    { db: mockDb, userId: 1, conversationId: 10, callerRole: 'admin' }
  );
  assert.equal(res.success, false);
  assert.match(res.error, /already claimed/i);
});
