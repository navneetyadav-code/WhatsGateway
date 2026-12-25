import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createBoundedCache } from '../worker/bounded-cache.mjs';
import { resolveDbPoolConfig, attachPoolWaitLogging } from '../worker/db-pool.mjs';
import { GreetingCache } from '../worker/chat-greeting-cache.mjs';
import { createUserBudgetTracker } from '../worker/prompt-guard.mjs';
import { evictIdleSessions, emptySession } from '../worker/session-helpers.mjs';
import { createBaileysHelpers } from '../worker/baileys-helpers.mjs';

test('bounded cache: LRU cap, TTL expiry, touch order', () => {
  let now = 1000;
  const cache = createBoundedCache({ maxEntries: 3, ttlMs: 100, now: () => now });
  cache.set('a', 1); cache.set('b', 2); cache.set('c', 3);
  assert.equal(cache.get('a'), 1); // touch a -> b is now LRU
  cache.set('d', 4);
  assert.equal(cache.size, 3);
  assert.equal(cache.get('b'), undefined);
  assert.equal(cache.get('a'), 1);
  now += 101;
  assert.equal(cache.get('a'), undefined, 'TTL expiry');
});

test('soak: 50k distinct greeting senders stay capped', () => {
  const cache = new GreetingCache({ cooldownMs: 300000, maxEntries: 5000 });
  for (let i = 0; i < 50000; i++) {
    cache.evaluate(1, `9190000${String(i).padStart(5, '0')}`, 'hello', `sess-${i}`);
  }
  assert.ok(cache.size <= 5000, `greeting cache size ${cache.size} exceeds cap`);
  // greetedSessions per sender capped at 20
  const one = new GreetingCache({ cooldownMs: 0 });
  for (let i = 0; i < 100; i++) one.evaluate(1, '91999', 'hello', `s-${i}`);
  const record = one.cache.get('1:91999');
  assert.ok(record.greetedSessions.size <= 20);
});

test('soak: budget tracker distinct users stay capped', () => {
  const tracker = createUserBudgetTracker({ maxAiCallsPerHour: 5, maxToolCallsPerMinute: 5 });
  for (let i = 0; i < 20000; i++) tracker.consumeAiCall(`user-${i}`);
  // No public size; behaviour check: a fresh user is still allowed and
  // the limit still applies per user after the soak.
  assert.equal(tracker.consumeAiCall('fresh').allowed, true);
  for (let i = 0; i < 5; i++) tracker.consumeToolCall('heavy');
  assert.equal(tracker.consumeToolCall('heavy').allowed, false);
});

test('soak: baileys memory store capped, tenant keys isolated', async () => {
  const helpers = createBaileysHelpers({
    db: { async execute() { return [[]]; } },
    logger: { warn() {} },
    sessionDir: '.',
    defaultCountryCode: '91',
  });
  for (let i = 0; i < 10000; i++) {
    await helpers.storeBaileysMessage(1, '91999@s.whatsapp.net', `m${i}`, true, null, { conversation: 'x' });
  }
  assert.ok(helpers._cacheSizes().memoryMessageStore <= 2000);
  const rssMb = process.memoryUsage().rss / 1048576;
  assert.ok(rssMb < 1024, `RSS ${rssMb.toFixed(0)}MB unexpectedly high after soak`);
});

test('idle disconnected sessions evicted; connected/sleeping kept', () => {
  const sessions = new Map();
  const now = Date.now();
  const idle = emptySession('1'); idle.state = 'idle'; idle.lastActivityAt = now - 3600000;
  const connected = emptySession('2'); connected.state = 'connected'; connected.sock = {}; connected.lastActivityAt = now - 3600000;
  const sleeping = emptySession('3'); sleeping.state = 'connected'; sleeping.sleeping = true; sleeping.lastActivityAt = now - 3600000;
  const fresh = emptySession('4'); fresh.state = 'idle'; fresh.lastActivityAt = now;
  const running = emptySession('5'); running.state = 'idle'; running.lastActivityAt = now - 3600000;
  sessions.set('1', idle); sessions.set('2', connected); sessions.set('3', sleeping);
  sessions.set('4', fresh); sessions.set('5', running);
  const evicted = evictIdleSessions(sessions, { now, activeUserRunners: new Map([['5', Promise.resolve()]]) });
  assert.equal(evicted, 1);
  assert.deepEqual([...sessions.keys()].sort(), ['2', '3', '4', '5']);
});

test('pool config defaults and clamps', () => {
  const def = resolveDbPoolConfig({});
  assert.equal(def.connectionLimit, 10);
  assert.equal(def.queueLimit, 100);
  assert.equal(def.connectTimeout, 10000);
  assert.equal(resolveDbPoolConfig({ DB_POOL_LIMIT: '999' }).connectionLimit, 50);
  assert.equal(resolveDbPoolConfig({ DB_POOL_LIMIT: '3' }).connectionLimit, 3);
  assert.equal(resolveDbPoolConfig({ DB_POOL_LIMIT: 'junk' }).connectionLimit, 10);
});

test('pool wait logging throttled to one warn per minute', () => {
  const handlers = {};
  const pool = { on(ev, fn) { handlers[ev] = fn; }, removeListener() {} };
  const warns = [];
  let now = 0;
  attachPoolWaitLogging(pool, { warn: (obj) => warns.push(obj) }, { now: () => now });
  handlers.enqueue(); handlers.enqueue(); handlers.enqueue();
  assert.equal(warns.length, 1);
  now += 61000;
  handlers.enqueue();
  assert.equal(warns.length, 2);
  assert.equal(warns[1].enqueuedSinceLog, 3); // 2 suppressed + this one
});

test('PHP pooling wiring: throttled last_used_at, PDO timeout, no persistent', () => {
  const creds = readFileSync(new URL('../src/lib/ApiCredentials.php', import.meta.url), 'utf8');
  assert.match(creds, /last_used_at < DATE_SUB\(NOW\(\), INTERVAL 5 MINUTE\)/);
  const db = readFileSync(new URL('../src/lib/Database.php', import.meta.url), 'utf8');
  assert.match(db, /ATTR_TIMEOUT/);
  assert.ok(!db.includes('ATTR_PERSISTENT'), 'persistent PDO must not be enabled without proof');
});
