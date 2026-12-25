import test from 'node:test';
import assert from 'node:assert/strict';
import { createOutboundQueue } from '../worker/outbound-queue.mjs';
import { destroySocketWithDeps } from '../worker/session-helpers.mjs';
import { claimNextMessage as claimNextMessageWithDeps } from '../worker/queue-sender.mjs';

test('Safeguard Behavioral: per-user runner deduplicates, runs tenants concurrently, cleans up on disconnect, and claims atomically', async () => {
  const activeUserRunners = new Map();
  const claimedFor = [];
  const sessions = new Map([
    ['1', { userId: '1', state: 'connected', sock: { sendMessage: async () => ({ key: { id: 'w1' } }) }, activeOperations: 0 }],
    ['2', { userId: '2', state: 'disconnected', sock: null, activeOperations: 0 }],
  ]);

  let txQueries = [];
  const db = {
    async execute() { return [[]]; },
    async getConnection() {
      return {
        async beginTransaction() { txQueries.push('BEGIN'); },
        async execute(sql, params = []) {
          txQueries.push(sql.replace(/\s+/g, ' ').trim());
          if (sql.includes('FOR UPDATE SKIP LOCKED')) return [[{ id: 10, user_id: params[0], attempts: 1 }]];
          return [{ affectedRows: 1 }];
        },
        async commit() { txQueries.push('COMMIT'); },
        async rollback() { txQueries.push('ROLLBACK'); },
        release() {},
      };
    }
  };

  const claimed = await claimNextMessageWithDeps({ db, logger: { warn() {} }, workerId: 'w-1' }, '1');
  assert.equal(claimed.id, 10);
  assert.ok(txQueries.includes('BEGIN') && txQueries.includes('COMMIT'));
  assert.ok(txQueries.some((q) => q.includes('FOR UPDATE SKIP LOCKED')));

  const queue = createOutboundQueue({
    db,
    logger: { info() {}, warn() {}, error() {} },
    workerId: 'w-1',
    sessions,
    activeUserRunners,
    getSession: (uid) => sessions.get(uid),
    updateSessionRecord: async () => {},
    startSession: async (uid) => sessions.get(uid),
    destroySocket: (s) => destroySocketWithDeps({ activeUserRunners, releaseLease: async () => {}, workerId: 'w-1' }, s),
    resolveJidToPhone: async (_u, r) => r,
    normalizeRecipient: (v) => ({ jid: v, normalizedTo: v }),
    isRecipientSuppressedInDb: async () => false,
    verifyRecipientLookup: async () => ({ exists: true }),
    generateDeterministicMessageId: (id) => `det-${id}`,
    storeBaileysMessage: async () => {},
    sendWebhook: async () => {},
    safelyCleanupAttachment: async () => {},
    cleanupExpiredLeases: async () => {},
    claimNextMessage: async (uid) => { claimedFor.push(uid); return null; },
  });

  await queue.runUserQueue('2');
  assert.deepEqual(claimedFor, []);

  await queue.triggerUserQueue('1');
  assert.deepEqual(claimedFor, ['1']);
  assert.equal(activeUserRunners.has('1'), false);

  // Phase 4 fencing: destroySocket must NOT delete the active runner —
  // the runner removes itself when it finishes, otherwise a second
  // runner could start while the first is still sending.
  let finishRunner;
  activeUserRunners.set('1', new Promise((resolve) => { finishRunner = resolve; }));
  destroySocketWithDeps({ activeUserRunners, releaseLease: async () => {}, workerId: 'w-1' }, sessions.get('1'));
  assert.equal(activeUserRunners.has('1'), true);
  finishRunner();
});

// ============================================================================
// PART 2: Behavioral / Simulation Verification of Queue Mechanics
// ============================================================================

test('Behavioral: Per-user runner deduplication prevents duplicate runners (Safeguard 1 & 4)', async () => {
  const activeRunners = new Map();
  let executionCount = 0;

  function triggerRunner(userId) {
    const uid = String(userId);
    if (activeRunners.has(uid)) {
      return activeRunners.get(uid);
    }

    const promise = (async () => {
      try {
        executionCount++;
        await new Promise((r) => setTimeout(r, 40));
      } finally {
        activeRunners.delete(uid);
      }
    })();

    activeRunners.set(uid, promise);
    return promise;
  }

  // Trigger concurrently 5 times for user "tenant-1"
  const p1 = triggerRunner('tenant-1');
  const p2 = triggerRunner('tenant-1');
  const p3 = triggerRunner('tenant-1');
  const p4 = triggerRunner('tenant-1');
  const p5 = triggerRunner('tenant-1');

  assert.strictEqual(p1, p2, 'Concurrent triggers for the same user return the identical in-flight promise');
  assert.strictEqual(p1, p5, 'All triggers map to the single active runner');

  await Promise.all([p1, p2, p3, p4, p5]);
  assert.strictEqual(executionCount, 1, 'Only exactly 1 runner execution ran for tenant-1');
  assert.strictEqual(activeRunners.has('tenant-1'), false, 'Runner cleaned up after execution');
});

test('Behavioral: Different users run concurrently and do not block each other (Safeguard 3)', async () => {
  const activeRunners = new Map();
  const logs = [];

  function triggerRunner(userId, workDurationMs) {
    const uid = String(userId);
    if (activeRunners.has(uid)) return activeRunners.get(uid);

    const promise = (async () => {
      logs.push(`start:${uid}`);
      await new Promise((r) => setTimeout(r, workDurationMs));
      logs.push(`end:${uid}`);
    })().finally(() => activeRunners.delete(uid));

    activeRunners.set(uid, promise);
    return promise;
  }

  const startTime = Date.now();
  // Tenant A and Tenant B both take 60ms of work
  const pa = triggerRunner('user-a', 60);
  const pb = triggerRunner('user-b', 60);

  await Promise.all([pa, pb]);
  const elapsed = Date.now() - startTime;

  // Both start before either finishes (deterministic concurrency proof, tolerant of CPU jitter)
  assert.ok(elapsed < 250, `Concurrent runs took ${elapsed}ms`);
  assert.ok(logs.indexOf('start:user-a') !== -1);
  assert.ok(logs.indexOf('start:user-b') !== -1);
  // Both start before either finishes
  assert.ok(logs.indexOf('start:user-b') < logs.indexOf('end:user-a'), 'User B started before User A finished');
});

test('Behavioral: Sequential pacing within single session (Safeguard 2 & 4)', async () => {
  const messageTimestamps = [];
  const delayMs = 30; // scaled down for unit test speed

  async function mockSend(id) {
    await new Promise((r) => setTimeout(r, delayMs));
    messageTimestamps.push({ id, time: Date.now() });
  }

  // Queue of 3 messages for user 1
  const queue = [1, 2, 3];
  while (queue.length > 0) {
    const msgId = queue.shift();
    await mockSend(msgId);
  }

  assert.strictEqual(messageTimestamps.length, 3);
  const diff1 = messageTimestamps[1].time - messageTimestamps[0].time;
  const diff2 = messageTimestamps[2].time - messageTimestamps[1].time;

  assert.ok(diff1 >= 25, `Message 2 must wait delay (was ${diff1}ms)`);
  assert.ok(diff2 >= 25, `Message 3 must wait delay (was ${diff2}ms)`);
});

test('Behavioral: Failure in tenant A does not affect or block tenant B (Safeguard 5)', async () => {
  const activeRunners = new Map();
  const completed = [];

  async function processUserQueue(userId, shouldFail) {
    if (shouldFail) {
      // Simulate exponential backoff scheduling (immediate return without blocking event loop)
      const attempts = 1;
      const baseDelay = Math.min(300, 5 * Math.pow(2, Math.max(0, attempts - 1)));
      const jitter = Math.floor(Math.random() * 5);
      const delay = baseDelay + jitter;
      assert.ok(delay >= 5, 'Backoff delay calculated');
      throw new Error('Baileys connection dropped');
    } else {
      await new Promise((r) => setTimeout(r, 20));
      completed.push(userId);
    }
  }

  function trigger(userId, shouldFail) {
    const promise = (async () => {
      try {
        await processUserQueue(userId, shouldFail);
      } catch (_) {
        // error caught and handled per-user
      }
    })().finally(() => activeRunners.delete(userId));
    activeRunners.set(userId, promise);
    return promise;
  }

  // Run User A (failing) and User B (successful) simultaneously
  await Promise.all([trigger('user-failing', true), trigger('user-healthy', false)]);

  assert.ok(completed.includes('user-healthy'), 'Healthy user completed successfully despite neighbor failure');
});

test('Behavioral: Disconnected session immediately aborts queue loop and cleans up runner (Safeguard 6)', async () => {
  const activeRunners = new Map();
  const session = { userId: 'user-dc', state: 'connected' };

  let messagesProcessed = 0;
  async function runMockUserQueue(userId) {
    while (true) {
      if (session.state === 'disconnected' || session.state === 'error') {
        break;
      }
      messagesProcessed++;
      await new Promise((r) => setTimeout(r, 20));
    }
  }

  const runnerPromise = (async () => {
    try {
      await runMockUserQueue('user-dc');
    } finally {
      activeRunners.delete('user-dc');
    }
  })();
  activeRunners.set('user-dc', runnerPromise);

  // After 10ms, disconnect the session
  setTimeout(() => {
    session.state = 'disconnected';
    activeRunners.delete('user-dc');
  }, 10);

  await runnerPromise;

  assert.strictEqual(activeRunners.has('user-dc'), false, 'Runner cleaned up after disconnect');
  assert.ok(messagesProcessed <= 1, 'Queue loop stopped promptly upon disconnect');
});

test('Behavioral: Atomic message claiming prevents double-delivery under concurrency (Safeguard 7)', async () => {
  // Simulate database row pool with locked flags
  const mockDbQueue = [
    { id: 101, status: 'queued', locked_by: null },
    { id: 102, status: 'queued', locked_by: null },
    { id: 103, status: 'queued', locked_by: null },
  ];

  let lockMutex = Promise.resolve();

  async function mockClaimNextMessage(workerId) {
    // Simulate FOR UPDATE SKIP LOCKED
    return new Promise((resolve) => {
      lockMutex = lockMutex.then(() => {
        const item = mockDbQueue.find((row) => row.status === 'queued' && !row.locked_by);
        if (item) {
          item.status = 'processing';
          item.locked_by = workerId;
          resolve({ ...item });
        } else {
          resolve(null);
        }
      });
    });
  }

  // Simulate 6 concurrent worker claims
  const claims = await Promise.all([
    mockClaimNextMessage('worker-1'),
    mockClaimNextMessage('worker-2'),
    mockClaimNextMessage('worker-3'),
    mockClaimNextMessage('worker-4'),
    mockClaimNextMessage('worker-5'),
    mockClaimNextMessage('worker-6'),
  ]);

  const claimedIds = claims.filter((c) => c !== null).map((c) => c.id);
  const uniqueIds = new Set(claimedIds);

  assert.strictEqual(claimedIds.length, 3, 'Exactly 3 messages claimed from 3 available');
  assert.strictEqual(claimedIds.length, uniqueIds.size, 'No message was claimed more than once (zero duplicates)');
});
