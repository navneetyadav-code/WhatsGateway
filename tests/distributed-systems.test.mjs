import test from 'node:test';
import assert from 'node:assert/strict';
import {
  waitForSessionConnection,
  acquireSessionLease,
  releaseSessionLease,
} from '../worker/session-helpers.mjs';
import { createWebhookDispatcher } from '../worker/webhook-dispatcher.mjs';
import { MessageDebouncer } from '../worker/chat-debouncer.mjs';
import { startReminderScheduler } from '../worker/reminders.mjs';

test('DIST-01: waitForSessionConnection resolves on state open and times out safely', async () => {
  assert.equal(await waitForSessionConnection({ state: 'connected', sock: {} }), true);
  assert.equal(await waitForSessionConnection({ state: 'disconnected', sock: null }), false);

  const delayedSession = { state: 'connecting', sock: null };
  setTimeout(() => {
    delayedSession.state = 'connected';
    delayedSession.sock = {};
  }, 120);
  const start = Date.now();
  assert.equal(await waitForSessionConnection(delayedSession, 1000), true);
  assert.ok(Date.now() - start >= 100);

  assert.equal(await waitForSessionConnection({ state: 'connecting', sock: null }, 160), false);
});

test('DIST-02: acquireSessionLease and releaseSessionLease enforce atomic worker ownership', async () => {
  let activeOwner = null;
  const mockDb = {
    async execute(sql, params) {
      if (sql.includes('SET locked_by = ?,')) {
        const [workerId] = params;
        if (!activeOwner || activeOwner === workerId) {
          activeOwner = workerId;
          return [{ affectedRows: 1 }];
        }
        return [{ affectedRows: 0 }];
      }
      if (sql.includes('SELECT id FROM whatsapp_sessions')) {
        return [[{ id: 1 }]];
      }
      if (sql.includes('SET locked_by = NULL, lease_expires_at = NULL')) {
        const [, workerId] = params;
        if (activeOwner === workerId) {
          activeOwner = null;
          return [{ affectedRows: 1 }];
        }
        return [{ affectedRows: 0 }];
      }
      return [{ affectedRows: 0 }];
    }
  };
  const logger = { warn() {} };

  assert.equal(await acquireSessionLease('10', 'worker-A', 30, { db: mockDb, logger }), true);
  assert.equal(await acquireSessionLease('10', 'worker-B', 30, { db: mockDb, logger }), false);
  await releaseSessionLease('10', 'worker-B', { db: mockDb, logger });
  assert.equal(activeOwner, 'worker-A');
  await releaseSessionLease('10', 'worker-A', { db: mockDb, logger });
  assert.equal(await acquireSessionLease('10', 'worker-B', 30, { db: mockDb, logger }), true);
});

test('DIST-03: createWebhookDispatcher claims bounded batches concurrently via FOR UPDATE SKIP LOCKED', async () => {
  let txSql = [];
  const db = {
    async execute() { return [[]]; },
    async getConnection() {
      return {
        async beginTransaction() {},
        async execute(sql) {
          txSql.push(sql.replace(/\s+/g, ' ').trim());
          return [[]];
        },
        async commit() {},
        async rollback() {},
        release() {},
      };
    }
  };

  const dispatcher = createWebhookDispatcher({ db, logger: { info() {}, warn() {}, error() {} }, workerId: 'w-dist' });
  await dispatcher.processWebhookQueueOnce();
  assert.ok(txSql.some((s) => /LIMIT 10\s+FOR UPDATE SKIP LOCKED/.test(s)), 'Claims bounded batch up to MAX_CONCURRENT_WEBHOOKS=10');
});

test('DIST-04: MessageDebouncer flushAll drains pending timers cleanly for graceful shutdown', async () => {
  const debouncer = new MessageDebouncer({ quietMs: 5000, maxWaitMs: 10000 });
  const flushed = [];
  debouncer.enqueue(1, 'jid1@s.whatsapp.net', { text: 'msg 1' }, async (res) => {
    flushed.push(res.consolidatedText);
  });
  await debouncer.flushAll();
  assert.deepEqual(flushed, ['msg 1']);
});

test('DIST-01b: waitForSessionConnection returns true immediately when session is already connected', async () => {
  const start = Date.now();
  const ok = await waitForSessionConnection({ state: 'connected', sock: { user: { id: '1' } } }, 5000);
  assert.equal(ok, true);
  assert.ok(Date.now() - start < 100);
});

test('DIST-02b: acquireSessionLease returns false when session row does not exist', async () => {
  const db = { async execute() { return [[]]; } };
  const ok = await acquireSessionLease('999', 'worker-X', 30, { db, logger: { warn() {} } });
  assert.equal(ok, false);
});

test('DIST-03b: Concurrent webhook dispatcher completes fast jobs without waiting for slow consumers', async () => {
  const completionOrder = [];
  const mockFetch = async (url) => {
    const isSlow = String(url).includes('slow');
    await new Promise((r) => setTimeout(r, isSlow ? 100 : 5));
    completionOrder.push(isSlow ? 'slow' : 'fast');
    return { ok: true, status: 200, text: async () => 'ok' };
  };

  let claimed = false;
  const jobs = [
    { id: 1, user_id: 1, event: 'msg', event_id: 'e1', payload: '{}', attempts: 0 },
    { id: 2, user_id: 2, event: 'msg', event_id: 'e2', payload: '{}', attempts: 0 },
    { id: 3, user_id: 3, event: 'msg', event_id: 'e3', payload: '{}', attempts: 0 },
  ];
  const db = {
    async execute(sql, params = []) {
      if (sql.includes('FROM webhooks WHERE user_id = ?')) {
        const uid = params[0];
        const path = uid === 1 ? 'slow' : `fast-${uid}`;
        return [[{ id: uid, user_id: uid, target_url: `https://93.184.216.34/${path}`, secret: null, enabled: 1 }]];
      }
      return [{ affectedRows: 1 }];
    },
    async getConnection() {
      return {
        async beginTransaction() {},
        async execute(sql) {
          if (sql.includes('FOR UPDATE SKIP LOCKED') && !claimed) {
            claimed = true;
            return [jobs];
          }
          return [[]];
        },
        async commit() {},
        async rollback() {},
        release() {},
      };
    }
  };

  const dispatcher = createWebhookDispatcher({ db, logger: { info() {}, warn() {}, error() {} }, workerId: 'w-conc', fetchImpl: mockFetch });
  await dispatcher.processWebhookQueueOnce();
  await new Promise((r) => setTimeout(r, 150));
  assert.equal(completionOrder.length, 3);
  assert.equal(completionOrder[2], 'slow', 'Fast webhook deliveries must finish ahead of slow consumer');
});

test('DIST-04b: MessageDebouncer flushAll awaits async onFlush promises across multiple JIDs', async () => {
  const debouncer = new MessageDebouncer({ quietMs: 5000, maxWaitMs: 10000 });
  const completed = [];
  debouncer.enqueue(1, 'a@s.whatsapp.net', { text: 'A' }, async () => {
    await new Promise((r) => setTimeout(r, 20));
    completed.push('A');
  });
  debouncer.enqueue(1, 'b@s.whatsapp.net', { text: 'B' }, async () => {
    await new Promise((r) => setTimeout(r, 10));
    completed.push('B');
  });
  await debouncer.flushAll();
  assert.equal(completed.length, 2);
  assert.ok(completed.includes('A') && completed.includes('B'));
});

test('DIST-04c: Graceful shutdown sequence flushes debouncer, stops reminder scheduler, closes sockets, and releases worker leases', async () => {
  const events = [];
  const debouncer = new MessageDebouncer({ quietMs: 5000, maxWaitMs: 10000 });
  debouncer.enqueue(1, 's@s.whatsapp.net', { text: 'pending' }, async () => {
    events.push('debouncer_flushed');
  });
  const db = {
    async execute(sql) {
      if (sql.includes('SET locked_by = NULL')) events.push('lease_released');
      return [[]];
    }
  };
  const scheduler = startReminderScheduler({
    db,
    logger: { info() {}, warn() {}, error() {} },
    normalizeRecipient: (v) => ({ jid: `${v}@s.whatsapp.net`, normalizedTo: v }),
    triggerUserQueue: () => {},
  });
  const fakeSock = { end() { events.push('socket_ended'); } };

  scheduler.stop();
  events.push('scheduler_stopped');
  await debouncer.flushAll();
  fakeSock.end();
  await releaseSessionLease('1', 'w-shutdown', { db, logger: { warn() {} } });

  assert.deepEqual(events, ['scheduler_stopped', 'debouncer_flushed', 'socket_ended', 'lease_released']);
});
