import test from 'node:test';
import assert from 'node:assert/strict';
import {
  safeErrorMessage,
  resolveDefaultCountryCode,
  isMissingSleepingColumnError,
  zonedParts,
  zonedTimeToUtc,
  parseEmojiPool,
  normalizeRecipient
} from '../worker/server-utils.mjs';

test('server-utils pure helpers: safeErrorMessage, country code, timezone, emoji pool, normalizeRecipient', () => {
  assert.equal(safeErrorMessage(new Error('DB password=secretpass failed'), ['secretpass']), 'DB password=[redacted] failed');
  assert.equal(resolveDefaultCountryCode('in'), '91');
  assert.equal(resolveDefaultCountryCode('us'), '1');
  assert.equal(resolveDefaultCountryCode('971'), '971');

  assert.equal(isMissingSleepingColumnError({ code: 'ER_BAD_FIELD_ERROR', sqlMessage: "Unknown column 'sleeping'" }), true);
  assert.equal(isMissingSleepingColumnError({ code: 'ER_BAD_FIELD_ERROR', sqlMessage: "Unknown column 'other'" }), false);

  const utc = zonedTimeToUtc({ year: 2026, month: 12, day: 15, hour: 9, minute: 0, second: 0 }, 'Asia/Calcutta');
  assert.equal(utc.toISOString(), '2026-12-15T03:30:00.000Z');
  const parts = zonedParts(utc, 'Asia/Calcutta');
  assert.equal(parts.hour, 9);
  assert.equal(parts.minute, 0);

  assert.deepEqual(parseEmojiPool('["👍","❤️"]'), ['👍', '❤️']);
  assert.deepEqual(parseEmojiPool('🔥, ✅'), ['🔥', '✅']);

  assert.deepEqual(normalizeRecipient('123456789012345@lid', '91'), { jid: '123456789012345@lid', normalizedTo: '123456789012345', isGroup: false, isLid: true });
  assert.deepEqual(normalizeRecipient('9876543210', '91'), { jid: '919876543210@s.whatsapp.net', normalizedTo: '919876543210', isGroup: false });
  assert.deepEqual(normalizeRecipient('120363000000@g.us', '91'), { jid: '120363000000@g.us', normalizedTo: '120363000000@g.us', isGroup: true, isLid: false });
});
