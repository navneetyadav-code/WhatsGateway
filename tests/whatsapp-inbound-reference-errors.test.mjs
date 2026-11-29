// Regression tests for F-WA-02 / F-WA-03 (worker/server.mjs inbound handlers).
// Belongs in: tests/whatsapp-inbound-reference-errors.test.mjs
// Run: node --test tests/whatsapp-inbound-reference-errors.test.mjs
// No dependencies: executes the verbatim escalation / wake-up / topic-reset blocks
// extracted from worker/server.mjs with stubbed collaborators and exactly the
// variables in scope in the real messages.upsert handler.
// On baseline fbb0915 all three tests FAIL (ReferenceError: conv / activeSessionUuid
// is not defined). With the F-WA-02 / F-WA-03 fixes they pass.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const SRC = readFileSync(new URL('../worker/server.mjs', import.meta.url), 'utf8').split('\n');
const AsyncFunction = Object.getPrototypeOf(async function () {}).constructor;

function extract(startLine, endLine) {
  return SRC.slice(startLine - 1, endLine).join('\n');
}

function findBlock(startMarker, endMarker) {
  const start = SRC.findIndex((l) => l.includes(startMarker));
  const end = SRC.findIndex((l, i) => i > start && l.includes(endMarker));
  assert.ok(start >= 0, `start marker not found: ${startMarker}`);
  assert.ok(end > start, `end marker not found: ${endMarker}`);
  // end is exclusive: the marker line itself is NOT part of the block.
  return { start: start + 1, end };
}

function makeStubs() {
  const calls = { db: [], queueBotReply: [], warn: [] };
  const db = {
    execute: async (sql) => {
      calls.db.push(String(sql).replace(/\s+/g, ' ').slice(0, 80));
      if (String(sql).includes('SELECT id FROM chat_conversations')) return [[{ id: 7 }]];
      return [[]];
    },
  };
  const logger = {
    warn: (...a) => calls.warn.push(a),
    info: () => {},
    error: (...a) => calls.warn.push(a),
  };
  const queueBotReply = async (...a) => { calls.queueBotReply.push(a); return { chatMessageId: 1, queueId: 1 }; };
  return { calls, db, logger, queueBotReply };
}

function scope(stubs) {
  return {
    userId: 1,
    msg: { key: { remoteJid: '919507286092@s.whatsapp.net' }, pushName: 'Test User' },
    senderPhone: '919507286092',
    senderName: 'Test User',
    conversationId: 7,
    currentSessionUuid: 'SES-20261129-OLD123',
    isBotPaused: 0,
    convStatus: 'open',
    feedbackHandled: false,
    wasEscalated: false,
    isPersonalMode: false,
    isAdminCaller: false,
    ownerName: 'Boss',
    norm: { body: 'I am very angry, this is terrible', senderName: 'Test User' },
    rawInboundText: '/start',
    aiHandled: false,
    db: stubs.db,
    logger: stubs.logger,
    queueBotReply: stubs.queueBotReply,
    detectFrustrationAndEscalation: () => ({ shouldEscalate: true, reason: 'TEST_FRUSTRATION', score: 9 }),
    isWakeupTrigger: () => true,
    isTopicResetTrigger: () => true,
    generateSessionUuid: () => 'SES-20261129-NEW456',
  };
}

async function runBlock(startMarker, endMarker) {
  const { start, end } = findBlock(startMarker, endMarker);
  const stubs = makeStubs();
  const ctx = scope(stubs);
  const names = Object.keys(ctx);
  const body = `for (let __i = 0; __i < 1; __i++) {\n${extract(start, end)}\n}`;
  const fn = new AsyncFunction(...names, body);
  let error = null;
  try {
    await fn(...names.map((n) => ctx[n]));
  } catch (e) { error = e; }
  return { error, calls: stubs.calls };
}

test('F-WA-03: escalation handover message is actually queued', async () => {
  const { error, calls } = await runBlock(
    'if (!feedbackHandled && senderPhone && !isPersonalMode && !isAdminCaller)',
    'if (wasEscalated)');
  assert.equal(error, null, `escalation block must not throw (got: ${error})`);
  assert.equal(calls.queueBotReply.length, 1, 'handover confirmation must be queued exactly once');
  assert.ok(!calls.warn.some((a) => a.some((x) => String(x).includes('Failed to dispatch handover confirmation'))),
    'handover must not be swallowed by the inner catch');
});

test('F-WA-02: /start wake-up greeting is queued (no ReferenceError)', async () => {
  const { error, calls } = await runBlock(
    'if (rawInboundText && isWakeupTrigger(rawInboundText))',
    'Intercept topic reset triggers');
  assert.equal(error, null, `wake-up block must not throw (got: ${error})`);
  assert.equal(calls.queueBotReply.length, 1, 'welcome greeting must be queued exactly once');
  assert.ok(calls.db.some((s) => s.includes('UPDATE chat_conversations SET session_uuid')),
    'conversation reset must still run');
});

test('F-WA-02: /clear topic-reset confirmation is queued (no ReferenceError)', async () => {
  const { error, calls } = await runBlock(
    'if (rawInboundText && isTopicResetTrigger(rawInboundText))',
    "if (!feedbackHandled && isBotPaused !== 1 && convStatus === 'open')");
  assert.equal(error, null, `topic-reset block must not throw (got: ${error})`);
  assert.equal(calls.queueBotReply.length, 1, 'reset confirmation must be queued exactly once');
});
