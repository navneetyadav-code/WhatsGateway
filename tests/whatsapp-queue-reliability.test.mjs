// Regression tests for F-WA-11 / F-WA-16 / F-WA-21 / F-WA-23 (queue reliability).
// Belongs in: tests/whatsapp-queue-reliability.test.mjs
// Run: node --test tests/whatsapp-queue-reliability.test.mjs
// Source pins for the worker-side reliability fixes. On baseline fbb0915 all FAIL.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const SRC = readFileSync(new URL('../worker/server.mjs', import.meta.url), 'utf8');

test('F-WA-11: graceful shutdown drains in-flight queue runners (bounded)', () => {
  const shutdown = SRC.slice(SRC.indexOf('const handleGracefulShutdown'));
  assert.match(shutdown, /Promise\.allSettled\(runners\)/,
    'shutdown must await in-flight user queue runners');
  assert.match(shutdown, /setTimeout\(resolve, 15000\)/,
    'the drain must be bounded (15s) so shutdown cannot hang forever');
  assert.match(shutdown, /server\.close\(\)/,
    'shutdown must stop the HTTP server before exiting');
  assert.match(shutdown, /clearTimeout\(queuePollTimer\)/,
    'shutdown must stop the queue poll timer first');
});

test('F-WA-16: chatbot reply tracker is pruned (no unbounded growth)', () => {
  assert.match(SRC, /if \(chatbotReplyTracker\.size > 1000\)/,
    'tracker must sweep expired entries once it grows');
});

test('F-WA-21: webhook signatures bind the timestamp (replay resistance)', () => {
  assert.match(SRC, /X-WA-Hub-Signature-V2/,
    'webhook deliveries must carry a timestamp-bound v2 signature');
  assert.match(SRC, /update\(`\$\{timestamp\}\.\$\{bodyString\}`\)/,
    'v2 signature must cover timestamp + body');
  assert.match(SRC, /headers\['X-WA-Hub-Signature'\]/,
    'v1 signature header must be kept for backward compatibility');
});

test('F-WA-23: dead queue plumbing is removed', () => {
  assert.ok(!SRC.includes('async function releaseMessageToQueue'),
    'unused releaseMessageToQueue must be removed');
  assert.match(SRC, /async function enqueueWebhookEvent\(userId, event, payload\) \{/,
    'enqueueWebhookEvent must not carry the unused messageId parameter');
  assert.match(SRC, /return enqueueWebhookEvent\(userId, payload\?\.event \|\| 'message\.event', payload\);/,
    'sendWebhook must not pass the dead messageId argument');
});
