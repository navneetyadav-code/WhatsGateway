// Regression tests for F-WA-04 (receipt status monotonicity + log attribution).
// Belongs in: tests/whatsapp-status-monotonic.test.mjs
// Run: node --test tests/whatsapp-status-monotonic.test.mjs
// On baseline fbb0915 the source tests FAIL (chat_messages UPDATE has no guard;
// message_logs is matched by recipient + newest-first).
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const SRC = readFileSync(new URL('../worker/server.mjs', import.meta.url), 'utf8');

test('F-WA-04: chat_messages receipt sync is monotonic (no downgrade read -> delivered)', () => {
  const fn = SRC.slice(SRC.indexOf('async function handleMessageStatusUpdate'));
  assert.match(fn, /const CHAT_RANK_SQL = `\(CASE status WHEN 'pending' THEN 0 WHEN 'queued' THEN 1 WHEN 'sent' THEN 2 WHEN 'delivered' THEN 3 WHEN 'read' THEN 4 ELSE -1 END\)`/,
    'monotonic rank expression must be defined');
  const updates = [...fn.matchAll(/UPDATE chat_messages SET status = \?[^;]+;/gs)];
  assert.ok(updates.length >= 2, 'both chat_messages receipt UPDATEs must exist');
  for (const [sql] of updates) {
    assert.match(sql, /\$\{CHAT_RANK_SQL\} < \?/,
      'every chat_messages receipt UPDATE must carry the monotonic rank guard');
  }
});

test('F-WA-04: message_logs receipts are attributed by provider message id', () => {
  assert.match(SRC, /async function updateMessageLogByProvider/,
    'provider-scoped message_logs helper must exist');
  assert.match(SRC, /UPDATE message_logs SET status = \? WHERE user_id = \? AND provider_message_id = \?/,
    'receipt must first try the provider-scoped message_logs UPDATE');
  assert.match(SRC, /INSERT INTO message_logs \(user_id, recipient, message_preview, status, provider_response, provider_message_id\)/,
    'markMessageSent must record the provider id in message_logs');
});

test('F-WA-04: monotonic transition table (mock of the guarded SQL)', () => {
  const RANK = { pending: 0, queued: 1, sent: 2, delivered: 3, read: 4 };
  // Mirrors: UPDATE ... SET status=? WHERE ... AND rank(status) < rank(newStatus)
  function applyReceipt(current, incoming) {
    return RANK[current] < RANK[incoming] ? incoming : current;
  }
  assert.equal(applyReceipt('read', 'delivered'), 'read', 'late delivered must not downgrade read');
  assert.equal(applyReceipt('sent', 'delivered'), 'delivered');
  assert.equal(applyReceipt('delivered', 'read'), 'read');
  assert.equal(applyReceipt('sent', 'read'), 'read');
  assert.equal(applyReceipt('delivered', 'delivered'), 'delivered');
});
