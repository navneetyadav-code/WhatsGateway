import test from 'node:test';
import assert from 'node:assert/strict';
import {
  waitForSessionConnection,
  acquireSessionLease,
  releaseSessionLease,
} from '../worker/session-helpers.mjs';
import { createWebhookDispatcher } from '../worker/webhook-dispatcher.mjs';
import { MessageDebouncer } from '../worker/chat-debouncer.mjs';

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
