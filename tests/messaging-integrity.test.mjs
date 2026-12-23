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

import { buildMetaWebhookPayload, metaWebhookSignature, metaWamid } from '../worker/meta-webhook.mjs';
import { buildMetaContent, contactToVcard } from '../worker/meta-content.mjs';
import { normalizeInboundMessage } from '../worker/inbound-handler.mjs';

test('Meta webhook: inbound text uses entry[].changes[] shape', () => {
  const payload = buildMetaWebhookPayload('message.received', {
    message: { id: 'ABC123', from: '919876543210', type: 'text', text: 'Hello', sender_name: 'Asha', timestamp: 1700000000 },
  }, { user_id: 7, display_phone_number: '+919999999999' });
  assert.equal(payload.object, 'whatsapp_business_account');
  const value = payload.entry[0].changes[0].value;
  assert.equal(payload.entry[0].changes[0].field, 'messages');
  assert.equal(value.messaging_product, 'whatsapp');
  assert.equal(value.metadata.display_phone_number, '+919999999999');
  assert.equal(value.contacts[0].wa_id, '919876543210');
  assert.equal(value.contacts[0].profile.name, 'Asha');
  assert.equal(value.messages[0].type, 'text');
  assert.equal(value.messages[0].text.body, 'Hello');
  assert.ok(value.messages[0].id.startsWith('wamid.'));
  assert.equal(value.messages[0].timestamp, '1700000000');
});

test('Meta webhook: inbound image carries media id; button reply is interactive', () => {
  const img = buildMetaWebhookPayload('message.received', {
    message: { id: 'IMG1', from: '919876543210', type: 'image', caption: 'bill', media: { id: 'deadbeef', mimetype: 'image/jpeg', sha256: 'abc' }, timestamp: 1700000000 },
  }, { user_id: 7, display_phone_number: '+919999999999' });
  const imgMsg = img.entry[0].changes[0].value.messages[0];
  assert.equal(imgMsg.type, 'image');
  assert.equal(imgMsg.image.id, 'deadbeef');
  assert.equal(imgMsg.image.caption, 'bill');

  const btn = buildMetaWebhookPayload('message.received', {
    message: { id: 'BTN1', from: '919876543210', type: 'button_reply', text: 'Yes', reply_id: 'yes_1', timestamp: 1700000000 },
  }, { user_id: 7, display_phone_number: '+919999999999' });
  const btnMsg = btn.entry[0].changes[0].value.messages[0];
  assert.equal(btnMsg.type, 'interactive');
  assert.equal(btnMsg.interactive.button_reply.id, 'yes_1');
  assert.equal(btnMsg.interactive.button_reply.title, 'Yes');
});

test('Meta webhook: statuses carry recipient, conversation and pricing', () => {
  for (const [event, expected] of [['message.sent', 'sent'], ['message.delivered', 'delivered'], ['message.read', 'read'], ['message.failed', 'failed']]) {
    const payload = buildMetaWebhookPayload(event, {
      provider_message_id: 'XYZ', to: '+919876543210', error: 'boom',
    }, { user_id: 7, display_phone_number: '+919999999999' });
    const status = payload.entry[0].changes[0].value.statuses[0];
    assert.equal(status.status, expected);
    assert.equal(status.recipient_id, '919876543210');
    assert.ok(status.id.startsWith('wamid.'));
    assert.ok(status.conversation.id);
    assert.equal(status.pricing.pricing_model, 'CBP');
    if (expected === 'failed') assert.equal(status.errors[0].code, 131000);
  }
  assert.equal(buildMetaWebhookPayload('message.unknown', {}, { user_id: 7 }), null);
});

test('Meta webhook signature is raw-body HMAC (Meta style)', () => {
  const body = '{"object":"whatsapp_business_account"}';
  assert.equal(
    metaWebhookSignature('appsecret', body),
    'sha256=' + crypto.createHmac('sha256', 'appsecret').update(body).digest('hex')
  );
  assert.ok(metaWamid('ABC').startsWith('wamid.'));
  assert.equal(metaWamid('wamid.keep'), 'wamid.keep');
});

test('Meta interactive buttons/list map to Baileys native-flow shapes', () => {
  const buttons = buildMetaContent({
    interactive: { kind: 'button', body: 'Continue?', footer: 'Pick', buttons: [{ id: 'yes', text: 'Yes' }, { id: 'no', text: 'No' }] },
  }, '919876543210@s.whatsapp.net');
  assert.equal(buttons.replyButtons.body, 'Continue?');
  assert.deepEqual(buttons.replyButtons.buttons, [{ id: 'yes', text: 'Yes' }, { id: 'no', text: 'No' }]);

  const list = buildMetaContent({
    interactive: { kind: 'list', body: 'Menu', button_text: 'Open', sections: [{ title: 'S', rows: [{ id: 'r1', title: 'Row', description: 'D' }] }] },
  }, '919876543210@s.whatsapp.net');
  assert.equal(list.list.buttonText, 'Open');
  assert.equal(list.list.sections[0].rows[0].id, 'r1');

  const cta = buildMetaContent({
    interactive: { kind: 'cta_url', body: 'Visit', display_text: 'Open site', url: 'https://example.com' },
  }, '919876543210@s.whatsapp.net');
  assert.equal(cta.interactive.nativeFlow.buttons[0].type, 'cta_url');
  assert.equal(cta.interactive.nativeFlow.buttons[0].url, 'https://example.com');
});

test('Meta location/contacts/reaction map to Baileys shapes', () => {
  const loc = buildMetaContent({ location: { latitude: 28.6, longitude: 77.2, name: 'Delhi' } }, 'x@s.whatsapp.net');
  assert.equal(loc.location.degreesLatitude, 28.6);
  assert.equal(loc.location.name, 'Delhi');

  const vcard = contactToVcard({
    name: { formatted_name: 'Asha Rao', first_name: 'Asha', last_name: 'Rao' },
    phones: [{ phone: '+919876543210', type: 'CELL' }],
    emails: [{ email: 'asha@example.com' }],
  });
  assert.match(vcard.vcard, /BEGIN:VCARD/);
  assert.match(vcard.vcard, /FN:Asha Rao/);
  assert.match(vcard.vcard, /waid=919876543210:\+919876543210/);

  const reaction = buildMetaContent({ reaction: { message_id: 'TARGET1', emoji: '❤️' } }, '919876543210@s.whatsapp.net');
  assert.equal(reaction.react.key.id, 'TARGET1');
  assert.equal(reaction.react.key.remoteJid, '919876543210@s.whatsapp.net');
  assert.equal(reaction.react.text, '❤️');

  assert.equal(buildMetaContent({ type: 'text' }, 'x@s.whatsapp.net'), null);
});

test('Inbound templateButtonReply and list replies preserve reply id', () => {
  const btn = normalizeInboundMessage(7, {
    key: { remoteJid: '919876543210@s.whatsapp.net', id: 'M1' },
    pushName: 'Asha',
    messageTimestamp: 1700000000,
    message: { templateButtonReplyMessage: { selectedId: 'yes_1', selectedDisplayText: 'Yes', contextInfo: { stanzaId: 'ORIG1' } } },
  }, {}, '919876543210');
  assert.equal(btn.messageType, 'button_reply');
  assert.equal(btn.payload.reply_id, 'yes_1');
  assert.equal(btn.payload.text, 'Yes');
  assert.equal(btn.payload.quoted_id, 'ORIG1');

  const list = normalizeInboundMessage(7, {
    key: { remoteJid: '919876543210@s.whatsapp.net', id: 'M2' },
    messageTimestamp: 1700000000,
    message: { listResponseMessage: { title: 'Row title', singleSelectReply: { selectedRowId: 'row_9' } } },
  }, {}, '919876543210');
  assert.equal(list.messageType, 'list_reply');
  assert.equal(list.payload.reply_id, 'row_9');
});
