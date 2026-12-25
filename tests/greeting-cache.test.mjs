import test from 'node:test';
import assert from 'node:assert/strict';
import { GreetingCache } from '../worker/chat-greeting-cache.mjs';

test('first greeting passes through, repeat within cooldown is intercepted', () => {
  const cache = new GreetingCache({ cooldownMs: 1000 });
  const first = cache.evaluate(1, '15550001111', 'Hii');
  assert.equal(first.shouldIntercept, false, 'first greeting allowed through to LLM');
  const second = cache.evaluate(1, '15550001111', 'hii');
  assert.equal(second.shouldIntercept, true, 'repeat greeting intercepted locally');
  assert.ok(second.replyText, 'intercepted greeting carries a canned reply');
});

test('substantive query containing a greeting word is never intercepted', () => {
  const cache = new GreetingCache({ cooldownMs: 1000 });
  cache.evaluate(1, '15550001111', 'Hii');
  const res = cache.evaluate(1, '15550001111', 'Hello, can you tell me the pricing of Assistgroup?');
  assert.equal(res.shouldIntercept, false);
});
