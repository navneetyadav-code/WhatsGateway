import test from 'node:test';
import assert from 'node:assert/strict';
import { ChatPresenceManager } from '../worker/chat-presence.mjs';
import { ProviderFallbackTracker } from '../worker/provider-fallback.mjs';

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

test('typing presence refreshes during long LLM calls instead of dying at 15s', async () => {
  const calls = [];
  const socket = {
    async sendPresenceUpdate(state, jid) { calls.push([state, jid]); },
  };
  const stop = await ChatPresenceManager.startTyping(socket, '123@s.whatsapp.net', { refreshMs: 10, maxMs: 1000 });
  await sleep(55);
  const composing = calls.filter(([s]) => s === 'composing').length;
  assert.ok(composing >= 3, `expected refreshed composing, got ${composing}`);
  await stop();
  const afterStop = calls.filter(([s]) => s === 'composing').length;
  await sleep(35);
  assert.equal(calls.filter(([s]) => s === 'composing').length, afterStop, 'no composing after stop');
  assert.ok(calls.some(([s]) => s === 'paused'));
});

test('typing presence still auto-stops at the safety cap', async () => {
  const calls = [];
  const socket = {
    async sendPresenceUpdate(state, jid) { calls.push([state, jid]); },
  };
  await ChatPresenceManager.startTyping(socket, '123@s.whatsapp.net', { refreshMs: 10, maxMs: 30 });
  await sleep(70);
  assert.ok(calls.some(([s]) => s === 'paused'), 'paused sent at cap');
  const composing = calls.filter(([s]) => s === 'composing').length;
  await sleep(35);
  assert.equal(calls.filter(([s]) => s === 'composing').length, composing, 'no composing after cap');
});

test('forced fallback (owner personal chat) is never suppressed by cooldown', () => {
  const tracker = new ProviderFallbackTracker(180_000);
  const t0 = 1_000_000;
  assert.equal(tracker.shouldSend(1, 55, t0), true);
  assert.equal(tracker.shouldSend(1, 55, t0 + 10_000), false, 'support path keeps cooldown');
  assert.equal(tracker.shouldSend(1, 55, t0 + 10_000, { force: true }), true, 'owner always answered');
  assert.equal(tracker.shouldSend(1, 55, t0 + 20_000, { force: true }), true);
});

test('ProviderFallbackTracker force-send bypasses cooldown for personal admin owner on empty/error paths', () => {
  const tracker = new ProviderFallbackTracker(60_000);
  const now = 1_700_000_000_000;
  assert.equal(tracker.shouldSend(1, 10, now, { force: true }), true);
  assert.equal(tracker.shouldSend(1, 10, now + 1000, { force: false }), false);
  assert.equal(tracker.shouldSend(1, 10, now + 1000, { force: true }), true);
});