import test from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import { signWebhookPayload } from '../worker/crypto-helper.mjs';
import { UniversalToolsRegistry } from '../worker/tools-engine.mjs';
import { sendMailTool } from '../worker/system-tools/send-mail.mjs';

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

test('send_mail stages draft into ai_pending_actions with cryptographic ACT- code', async () => {
  const mockDb = {
    async execute() {
      return [{ affectedRows: 1 }];
    },
  };
  const res = await UniversalToolsRegistry.executeTool(
    'send_mail',
    { to: 'alice@example.com', subject: 'Hi', body: 'Hello' },
    [sendMailTool],
    { db: mockDb, userId: 1, conversationId: 10, callerRole: 'admin', agentMode: 'personal' }
  );
  assert.equal(res.staged, true);
  assert.equal(res.requires_confirmation, true);
  assert.match(res.action_code, /^ACT-[A-F0-9]{6}$/);
});
