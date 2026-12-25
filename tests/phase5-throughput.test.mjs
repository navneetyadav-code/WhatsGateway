import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createOutboundQueue } from '../worker/outbound-queue.mjs';
import { pollEmailRulesForAllUsers } from '../worker/email-rules.mjs';
import { processDueReminders } from '../worker/reminders.mjs';

function makeQueue({ cap, claimNextMessage, sessions }) {
  return createOutboundQueue({
    db: { async execute() { return [{ affectedRows: 1 }]; } },
    logger: { info() {}, warn() {}, error() {} },
    workerId: 'w-test',
    sessions,
    activeUserRunners: new Map(),
    getSession: (uid) => sessions.get(String(uid)),
    updateSessionRecord: async () => {},
    startSession: async () => ({}),
    destroySocket: () => {},
    resolveJidToPhone: async (_u, r) => r,
    normalizeRecipient: (v) => ({ jid: `${v}@s.whatsapp.net`, normalizedTo: v }),
    isRecipientSuppressedInDb: async () => false,
    verifyRecipientLookup: async () => ({ exists: true }),
    generateDeterministicMessageId: (id) => `det-${id}`,
    storeBaileysMessage: async () => {},
    sendWebhook: async () => {},
    safelyCleanupAttachment: async () => {},
    cleanupExpiredLeases: async () => {},
    claimNextMessage,
    maxConcurrentRunners: cap,
    sendDelayMs: 0,
  });
}

test('runner semaphore caps concurrency and starts waiters FIFO (100 users)', async () => {
  const sessions = new Map();
  for (let i = 1; i <= 100; i++) {
    sessions.set(String(i), { userId: String(i), state: 'connected', sock: {}, activeOperations: 0, lastActivityAt: Date.now() });
  }
  let inFlight = 0;
  let maxInFlight = 0;
  const startOrder = [];
  const claimed = new Set();
  const queue = makeQueue({
    cap: 10,
    sessions,
    claimNextMessage: async (uid) => {
      if (claimed.has(uid)) return null;
      claimed.add(uid);
      startOrder.push(Number(uid));
      inFlight += 1;
      maxInFlight = Math.max(maxInFlight, inFlight);
      await new Promise((r) => setTimeout(r, 5));
      inFlight -= 1;
      // Return null after the simulated claim work so the runner ends
      // without a full send; concurrency/fairness is what is measured.
      return null;
    },
  });
  const started = performance.now();
  await Promise.all(Array.from({ length: 100 }, (_, i) => queue.triggerUserQueue(String(i + 1))));
  const elapsedMs = performance.now() - started;
  assert.ok(maxInFlight <= 10, `max concurrent runners ${maxInFlight} exceeds cap 10`);
  assert.deepEqual(startOrder, Array.from({ length: 100 }, (_, i) => i + 1), 'FIFO start order');
  assert.equal(queue.runnerStats().active, 0);
  // 100 runners x 5ms at cap 10 => ~50ms floor; msgs/min equivalent
  // for claim-bound work is reported in docs, pacing dominates sends.
  assert.ok(elapsedMs < 5000, `elapsed ${elapsedMs}ms`);
});

test('email poll concurrency bounded at 4, all users checked', async () => {
  let inFlight = 0;
  let maxInFlight = 0;
  const db = {
    async execute(sql) {
      if (sql.includes('SELECT DISTINCT r.user_id')) {
        return [Array.from({ length: 12 }, (_, i) => ({ user_id: i + 1, recipient_jid: null, last_checked_at: null }))];
      }
      // hasActiveGoogleGmailConnector probe: slow, then "not connected"
      inFlight += 1;
      maxInFlight = Math.max(maxInFlight, inFlight);
      await new Promise((r) => setTimeout(r, 15));
      inFlight -= 1;
      return [[]];
    },
  };
  const result = await pollEmailRulesForAllUsers(db, { concurrency: 4, loadAiSettingsFn: async () => null });
  assert.equal(result.usersChecked, 12);
  assert.ok(maxInFlight <= 4, `email poll concurrency ${maxInFlight} exceeds 4`);
  assert.ok(maxInFlight >= 2, 'email poll should actually parallelize');
});

test('reminders due batch defaults to 100', async () => {
  const sqls = [];
  const db = {
    async execute(sql) {
      sqls.push(sql);
      return [{ affectedRows: 0 }];
    },
  };
  // dueRows must be an array for the empty path
  db.execute = async (sql) => {
    sqls.push(sql);
    if (sql.includes('SELECT * FROM ai_reminders')) return [[]];
    return [{ affectedRows: 0 }];
  };
  await processDueReminders({ db, logger: { warn() {}, info() {} } });
  assert.ok(sqls.some((s) => s.includes('LIMIT 100')), 'due reminders LIMIT 100');
});

test('groups staleness + authz cache caps wiring', () => {
  const groups = readFileSync(new URL('../public/api/groups.php', import.meta.url), 'utf8');
  assert.match(groups, /GROUPS_MAX_AGE_SECONDS/);
  assert.match(groups, /'stale' => \$groupsStale/);
  assert.match(groups, /cache_age_seconds/);
  const inbound = readFileSync(new URL('../worker/inbound-config-cache.mjs', import.meta.url), 'utf8');
  assert.match(inbound, /Math\.min\(INBOUND_CONFIG_CACHE_TTL_MS, 10000\)/);
  const creds = readFileSync(new URL('../src/lib/ApiCredentials.php', import.meta.url), 'utf8');
  const authBody = creds.split('function authenticate_api_request')[1] || '';
  assert.ok(authBody.includes('WHERE api_keys.key_hash = ?'), 'api key auth queries DB every request');
  assert.ok(!/static \$|cache/i.test(authBody), 'api key auth must not cache (revoked = immediate)');
});

import { processStatusUpdateBatch } from '../worker/status-update.mjs';

test('receipt batch dedupes to highest status, bounded concurrency', async () => {
  const applied = [];
  let inFlight = 0; let maxInFlight = 0;
  const items = [];
  for (let i = 0; i < 20; i++) {
    items.push({ providerMessageId: `m${i}`, status: 'delivered', timestamp: 1 });
    if (i % 2 === 0) items.push({ providerMessageId: `m${i}`, status: 'read', timestamp: 2 });
  }
  const count = await processStatusUpdateBatch(items, async (item) => {
    inFlight += 1; maxInFlight = Math.max(maxInFlight, inFlight);
    await new Promise((r) => setTimeout(r, 5));
    inFlight -= 1;
    applied.push(item);
  }, { concurrency: 5 });
  assert.equal(count, 20);
  assert.equal(applied.length, 20);
  assert.ok(applied.filter((a) => a.status === 'read').length === 10);
  assert.ok(maxInFlight <= 5);
});
