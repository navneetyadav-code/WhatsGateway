// Regression tests for F-WA-06 / F-WA-07 (session lease robustness).
// Belongs in: tests/whatsapp-session-lease.test.mjs
// Run: node --test tests/whatsapp-session-lease.test.mjs
// Source-level tests (the lease logic needs MySQL for a live test; the predicates
// below pin the fail-closed contract and the heartbeat placement).
// On baseline fbb0915 all four tests FAIL.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const SRC = readFileSync(new URL('../worker/server.mjs', import.meta.url), 'utf8');

test('F-WA-06: lease acquisition fails CLOSED on database errors', () => {
  assert.ok(!SRC.includes('allowing local session startup'),
    'acquireSessionLease must not fail open on DB errors');
  assert.match(SRC, /refusing session startup/,
    'acquireSessionLease must log refusal and return false on DB errors');
  const fn = SRC.slice(SRC.indexOf('async function acquireSessionLease('));
  const body = fn.slice(0, fn.indexOf('async function releaseSessionLease'));
  assert.match(body, /return false;\s*\n\s*}/,
    'acquireSessionLease catch path must return false');
});

test('F-WA-06: lease heartbeat runs from acquisition (QR/connecting), not only when connected', () => {
  const startSession = SRC.slice(SRC.indexOf('async function startSession('));
  const acquireAt = startSession.indexOf('acquireSessionLeaseWithRetry');
  const heartbeatAt = startSession.indexOf('session.leaseHeartbeat = setInterval');
  const iifeAt = startSession.indexOf('session.starting = (async () => {');
  assert.ok(acquireAt >= 0 && heartbeatAt > acquireAt && heartbeatAt < iifeAt,
    'heartbeat must be installed right after lease acquisition, before socket setup');
  const hb = startSession.slice(heartbeatAt, heartbeatAt + 600);
  assert.match(hb, /'connecting'.*'qr'.*'connected'|"connecting".*"qr"/s,
    'heartbeat must renew during connecting/qr/connected states');
  assert.ok(!startSession.includes("Maintain lease heartbeat every 10s while connected"),
    'the open-only heartbeat must be gone (replaced by the central one)');
});

test('F-WA-07: startSession does not release its own lease before re-acquiring it', () => {
  assert.match(SRC, /function destroySocket\(session, \{ releaseLease = true \} = \{\}\)/,
    'destroySocket must accept a releaseLease option defaulting to true');
  assert.match(SRC, /destroySocket\(session, \{ releaseLease: false \}\)/,
    'startSession must destroy the old socket WITHOUT releasing the lease');
  const destroy = SRC.slice(SRC.indexOf('function destroySocket('));
  assert.match(destroy.slice(0, 900), /if \(session\.userId && releaseLease\)/,
    'lease release inside destroySocket must be conditional');
});

test('F-WA-08/09: failed socket setup leaves a clean retryable error state', () => {
  const iife = SRC.slice(SRC.indexOf('session.starting = (async () => {'));
  assert.match(iife.slice(0, 400), /try \{/,
    'setup IIFE must be wrapped in try/catch');
  assert.match(SRC, /session\.state = 'error';\s*\n\s*session\.error = setupErr/,
    'setup failure must set state=error and clear the poisoned starting promise');
  assert.ok(!SRC.includes('  } finally {\n    if (waitForReady) {\n      session.starting = null;'),
    'startSession must not null `starting` after setup (it guards the QR phase)');
});
