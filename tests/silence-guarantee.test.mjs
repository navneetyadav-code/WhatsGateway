import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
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

test('sentViaToolCallback is declared in debounced-callback scope, not inside the LLM else-branch', async () => {
  const src = await readFile(new URL('../worker/inbound-handler.mjs', import.meta.url), 'utf8');
  const decls = [...src.matchAll(/let sentViaToolCallback/g)];
  assert.equal(decls.length, 1, 'exactly one declaration');
  const declIdx = decls[0].index;
  const replyDeclIdx = src.indexOf('let replyText = null;');
  const useIdx = src.indexOf('!sentViaToolCallback');
  assert.ok(replyDeclIdx > 0 && declIdx > replyDeclIdx, 'declared next to replyText');
  assert.ok(declIdx < useIdx, 'declared before use');
  // The declaration must sit before the inner try that contains the LLM branch,
  // otherwise the empty-reply check throws ReferenceError (spurious fallback / silence).
  const innerTryIdx = src.indexOf('consolidatedText = sanitizeInput(consolidatedText);', declIdx);
  assert.ok(innerTryIdx > declIdx, 'declared before LLM block');
  // isPersonalMode must be hoisted above the debounced try so the catch
  // fallback cannot TDZ-throw when the first DB read fails.
  assert.match(src, /const isPersonalMode = aiSettings\.agent_mode === 'personal';\r?\n\s+try \{/, 'isPersonalMode hoisted above debounced try');
});

test('empty/error fallback paths force-send for personal admin owner', async () => {
  const src = await readFile(new URL('../worker/inbound-handler.mjs', import.meta.url), 'utf8');
  const forced = [...src.matchAll(/providerFallbackTracker\.shouldSend\(userId, conv\.id, Date\.now\(\), \{ force: isPersonalMode && isAdminCaller \}\)/g)];
  assert.equal(forced.length, 2, 'both empty-reply and error paths force for owner');
});