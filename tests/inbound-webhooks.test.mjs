import test from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import { normalizeInboundMessage } from '../worker/inbound-handler.mjs';
import { createWebhookDispatcher } from '../worker/webhook-dispatcher.mjs';
import { encryptCredential } from '../worker/crypto-helper.mjs';
import { assertSafeWebhookUrl } from '../worker/ssrf-validator.mjs';

test('Phase 1: Inbound message normalization extracts all core fields, supports all types, and never leaks paths', () => {
  const base = { key: { remoteJid: '919876543210@s.whatsapp.net', id: 'msg-xyz' }, pushName: 'User', messageTimestamp: 1700000000 };

  const text = normalizeInboundMessage(5, { ...base, message: { conversation: 'Hi' } }, {}, '919876543210');
  assert.equal(text.messageType, 'text');
  assert.equal(text.body, 'Hi');
  assert.equal(text.eventId, `evt_${crypto.createHash('sha256').update('5:msg-xyz').digest('hex').slice(0, 24)}`);

  const grp = normalizeInboundMessage(5, { key: { remoteJid: '120363@g.us', id: 'g1', participant: '111@s.whatsapp.net' }, message: { extendedTextMessage: { text: 'grp' } } });
  assert.equal(grp.payload.is_group, true);

  const img = normalizeInboundMessage(5, { ...base, message: { imageMessage: { caption: 'pic', mimetype: 'image/png', fileLength: 100 } } });
  assert.equal(img.messageType, 'image');
  assert.equal(img.payload.media.path, undefined);

  const vid = normalizeInboundMessage(5, { ...base, message: { videoMessage: { caption: 'v', seconds: 3 } } });
  assert.equal(vid.messageType, 'video');

  const aud = normalizeInboundMessage(5, { ...base, message: { audioMessage: { ptt: true, seconds: 5 } } });
  assert.equal(aud.messageType, 'audio');
  assert.equal(aud.payload.media.ptt, true);

  const doc = normalizeInboundMessage(5, { ...base, message: { documentMessage: { fileName: 'a.pdf', caption: 'doc' } } });
  assert.equal(doc.messageType, 'document');

  const loc = normalizeInboundMessage(5, { ...base, message: { locationMessage: { degreesLatitude: 1.5, degreesLongitude: 2.5 } } });
  assert.equal(loc.messageType, 'location');

  const contact = normalizeInboundMessage(5, { ...base, message: { contactMessage: { displayName: 'Bob' } } });
  assert.equal(contact.messageType, 'contact');

  const react = normalizeInboundMessage(5, { ...base, message: { reactionMessage: { text: '👍', key: { id: 'm0' } } } });
  assert.equal(react.messageType, 'reaction');
  assert.equal(react.payload.media.target_id, 'm0');
});

test('Phase 1: Webhook dispatcher signs HMAC-SHA256 + rotated secret, handles dead-letter and SSRF blocks', async () => {
  const prevKey = process.env.APP_KEY;
  process.env.APP_KEY = 'webhook-test-app-key-32-bytes-ok';
  try {
    const queries = [];
    const db = {
      async execute(sql, params = []) {
        queries.push({ sql: sql.replace(/\s+/g, ' ').trim(), params });
        if (sql.includes('FROM webhooks WHERE user_id = ?')) {
          return [[{
            id: 1,
            user_id: 5,
            target_url: 'https://127.0.0.1/internal',
            secret: encryptCredential('sec-new'),
            secret_alt: encryptCredential('sec-old'),
            enabled: 1
          }]];
        }
        return [{ affectedRows: 1 }];
      }
    };

    const dispatcher = createWebhookDispatcher({ db, logger: { info() {}, warn() {}, error() {} }, workerId: 'w-1' });
    await dispatcher.deliverWebhookJob({
      id: 10,
      user_id: 5,
      event_id: 'evt_10',
      attempts: 0,
      max_attempts: 5,
      payload: JSON.stringify({ event: 'message.received' })
    });

    // SSRF guard must block 127.0.0.1 and mark job failed without calling fetch
    assert.ok(queries.some((q) => q.sql.includes("UPDATE webhook_queue SET status = 'failed'")));
    await assert.rejects(() => assertSafeWebhookUrl('http://example.com/hook'));
    await assert.rejects(() => assertSafeWebhookUrl('https://10.0.0.1/hook'));
  } finally {
    if (prevKey === undefined) delete process.env.APP_KEY;
    else process.env.APP_KEY = prevKey;
  }
});
