// Regression tests for F-WA-01 (direct-send vs lease-expiry race) and F-WA-19/20.
// Belongs in: tests/whatsapp-direct-send-lease.test.mjs
// Run: node --test tests/whatsapp-direct-send-lease.test.mjs
// The row shape is derived from the actual INSERT in POST /sessions/:userId/send,
// and the predicates are transcribed from cleanupExpiredLeases() in worker/server.mjs.
// On baseline fbb0915 the first test FAILS (the direct-send row carries no lock,
// so it matches the immediate-requeue branch while still in flight).
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const SRC = readFileSync(new URL('../worker/server.mjs', import.meta.url), 'utf8');

function directSendInsertColumns() {
  const m = SRC.match(/INSERT INTO message_queue \(([^)]+)\)\s*\n\s*VALUES \(\?, NULL, \?, \?, 'text', \?, \?, 10, 'processing'[^)]*\)/);
  assert.ok(m, 'direct-send INSERT not found in worker/server.mjs');
  return m[1].split(',').map((c) => c.trim());
}

// cleanupExpiredLeases() branch predicates (server.mjs), 5-minute lease window.
function matchesBranch(row, fiveMinAgo) {
  const leaseExpired = row.locked_at === null || row.locked_at < fiveMinAgo;
  if (row.status !== 'processing' || !leaseExpired) return null;
  if (row.attempts >= row.max_attempts) return 'failed';
  if (row.provider_message_id !== null) return 'requeue-15s';
  return 'requeue-immediate';
}

test('F-WA-01: direct-send rows are inserted WITH a claim lock', () => {
  const cols = directSendInsertColumns();
  assert.ok(cols.includes('locked_at'), `INSERT must set locked_at (got: ${cols.join(', ')})`);
  assert.ok(cols.includes('locked_by'), `INSERT must set locked_by (got: ${cols.join(', ')})`);
});

test('F-WA-01: a locked in-flight direct send is not rescheduled by lease cleanup', () => {
  const fiveMinAgo = Date.now() - 5 * 60 * 1000;
  const row = {
    status: 'processing',
    locked_at: Date.now(), // NOW() from the fixed INSERT
    locked_by: 'worker-1-123',
    attempts: 0,
    max_attempts: 3,
    provider_message_id: null,
    available_at: Date.now(),
  };
  assert.equal(matchesBranch(row, fiveMinAgo), null);
});

test('F-WA-01: a failed direct send is returned to the normal queue (not left processing)', () => {
  assert.match(SRC, /WHERE id = \? AND status = 'processing'/,
    'direct-send catch must requeue the row instead of leaving it processing');
  assert.match(SRC, /attempts = 1, locked_at = NULL, locked_by = NULL/,
    'requeued direct-send row must carry one consumed attempt and a free lock');
});

test('F-WA-19: outbound sends are bounded by a timeout below the 5-minute lease', () => {
  assert.match(SRC, /function withTimeout\(promise, ms, label\)/,
    'withTimeout helper must exist');
  const sends = [...SRC.matchAll(/await (?:withTimeout\()?session\.sock\.sendMessage\(/g)];
  assert.ok(sends.length >= 2, 'both sendMessage call sites must exist');
  assert.ok(SRC.includes("withTimeout(session.sock.sendMessage(recipient.jid, outgoingMessage"),
    'queue-path sendMessage must be wrapped in withTimeout');
  assert.ok(SRC.includes("withTimeout(session.sock.sendMessage(recipient.jid, { text: message })"),
    'direct-send sendMessage must be wrapped in withTimeout');
});

test('F-WA-20: expired-lease cleanup is throttled instead of running on every claim', () => {
  assert.match(SRC, /lastLeaseCleanupAt/,
    'cleanupExpiredLeases must be gated by a last-run timestamp');
});
