// Regression tests for F-WA-05 (inbound idempotency / duplicate processing).
// Belongs in: tests/whatsapp-inbound-dedup.test.mjs
// Run: node --test tests/whatsapp-inbound-dedup.test.mjs
// On baseline fbb0915 the source tests FAIL (no dedup claim before conversation
// handling; random event ids). The mock-DB test pins the affectedRows contract
// the fix relies on: INSERT ... ON DUPLICATE KEY UPDATE id = id reports 0 when
// the (user_id, message_id) row already exists.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const SRC = readFileSync(new URL('../worker/server.mjs', import.meta.url), 'utf8');

test('F-WA-05: inbound messages are dedup-claimed before any side effect', () => {
  const dedupAt = SRC.indexOf('ON DUPLICATE KEY UPDATE id = id');
  assert.ok(dedupAt > 0, 'dedup claim (ON DUPLICATE KEY UPDATE id = id) must exist');
  const resolveAt = SRC.indexOf('resolveActiveSession(db, userId, senderPhone');
  assert.ok(dedupAt < resolveAt,
    'dedup claim must run before conversation resolution / AI / webhook side effects');
  assert.match(SRC.slice(dedupAt, dedupAt + 1200), /affectedRows === 0/,
    'a duplicate claim (affectedRows 0) must skip processing');
  assert.match(SRC.slice(dedupAt, dedupAt + 1200), /continue;/,
    'a duplicate claim must continue to the next message');
});

test('F-WA-05: inbound persistence is not duplicated later in the handler', () => {
  assert.equal(
    (SRC.match(/INSERT INTO inbound_messages/g) || []).length, 1,
    'there must be exactly one inbound_messages INSERT (the dedup claim)');
});

test('F-WA-05: webhook event ids are deterministic per WhatsApp message', () => {
  assert.match(SRC, /const eventId = messageId \? `evt_\$\{userId\}_\$\{messageId\}` : `evt_\$\{crypto\.randomUUID\(\)\}`/,
    'normalizeInboundMessage must derive event_id from (user_id, message_id)');
});

test('F-WA-05: mock-DB dedup contract (affectedRows semantics)', async () => {
  // Minimal stand-in for MySQL ON DUPLICATE KEY UPDATE id = id behaviour.
  const seen = new Set();
  async function insertInbound(userId, messageId) {
    const key = `${userId}:${messageId}`;
    if (seen.has(key)) return { affectedRows: 0 }; // update changed nothing
    seen.add(key);
    return { affectedRows: 1 };
  }
  const first = await insertInbound(1, '3EB0AAA');
  const redelivery = await insertInbound(1, '3EB0AAA');
  const otherUser = await insertInbound(2, '3EB0AAA');
  assert.equal(first.affectedRows, 1);
  assert.equal(redelivery.affectedRows, 0, 'redelivery must be detectable as a duplicate');
  assert.equal(otherUser.affectedRows, 1, 'same message id for another tenant is NOT a duplicate');
});
