import test from 'node:test';
import assert from 'node:assert/strict';
import {
  acquireSessionLeaseWithEpoch,
  renewSessionLease,
  releaseSessionLease,
  destroySocketWithDeps,
  updateSessionRecordWithDeps,
  emptySession,
} from '../worker/session-helpers.mjs';
import { assertAuthWriteFence } from '../worker/auth-state-sync.mjs';

// In-memory whatsapp_sessions implementing the lease SQL semantics:
// conditional acquire (owner/null/expired), epoch bump on takeover
// only, epoch-fenced renew/release/session-record update.
function fakeSessionDb() {
  const rows = new Map(); // userId -> row
  return {
    rows,
    async execute(sql, params = []) {
      const q = String(sql).replace(/\s+/g, ' ').trim();
      if (q.startsWith('UPDATE whatsapp_sessions SET locked_by = ?')) {
        const [workerId, , epochWorker, userId] = params;
        const row = rows.get(String(userId));
        if (!row) return [{ affectedRows: 0 }];
        const expired = !row.lease_expires_at || row.lease_expires_at < Date.now();
        if (row.locked_by && row.locked_by !== workerId && !expired) return [{ affectedRows: 0 }];
        if (row.locked_by !== epochWorker) row.lease_epoch += 1;
        row.locked_by = workerId;
        row.lease_expires_at = Date.now() + 30_000;
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith('SELECT lease_epoch FROM whatsapp_sessions')) {
        const row = rows.get(String(params[0]));
        return [row && row.locked_by === params[1] ? [{ lease_epoch: row.lease_epoch }] : []];
      }
      if (q.startsWith('SELECT locked_by, lease_expires_at')) {
        const row = rows.get(String(params[0]));
        return [row ? [{ locked_by: row.locked_by, lease_expires_at: row.lease_expires_at }] : []];
      }
      if (q.startsWith('INSERT IGNORE INTO whatsapp_sessions')) {
        const [userId, workerId] = params;
        if (!rows.has(String(userId))) {
          rows.set(String(userId), { user_id: userId, locked_by: workerId, lease_epoch: 1, lease_expires_at: Date.now() + 30_000, status: 'idle' });
          return [{ affectedRows: 1 }];
        }
        return [{ affectedRows: 0 }];
      }
      if (q.startsWith('SELECT locked_by, lease_epoch')) {
        const row = rows.get(String(params[0]));
        return [row ? [{ locked_by: row.locked_by, lease_epoch: row.lease_epoch }] : []];
      }
      if (q.includes('SET lease_expires_at = DATE_ADD')) {
        const [, userId, workerId, epoch] = params;
        const row = rows.get(String(userId));
        if (row && row.locked_by === workerId && row.lease_epoch === epoch) {
          row.lease_expires_at = Date.now() + 30_000;
          return [{ affectedRows: 1 }];
        }
        return [{ affectedRows: 0 }];
      }
      if (q.includes('SET locked_by = NULL')) {
        const [userId, workerId, epoch] = params;
        const row = rows.get(String(userId));
        if (row && row.locked_by === workerId && (epoch === undefined || row.lease_epoch === epoch)) {
          row.locked_by = null;
          row.lease_expires_at = null;
          return [{ affectedRows: 1 }];
        }
        return [{ affectedRows: 0 }];
      }
      if (q.startsWith('UPDATE whatsapp_sessions SET status = ?')) {
        // session-record update; fenced form carries locked_by/epoch tail params
        const fenced = q.includes('AND locked_by = ? AND lease_epoch = ?');
        const userId = fenced ? params.at(-3) : params.at(-1);
        const row = rows.get(String(userId));
        if (!row) return [{ affectedRows: 0 }];
        if (fenced && (row.locked_by !== params.at(-2) || row.lease_epoch !== params.at(-1))) {
          return [{ affectedRows: 0 }];
        }
        row.status = params[0];
        return [{ affectedRows: 1 }];
      }
      return [{ affectedRows: 0 }];
    },
  };
}

const logger = { info() {}, warn() {}, error() {} };

test('two workers: takeover bumps epoch, stale worker fenced everywhere', async () => {
  const db = fakeSessionDb();
  db.rows.set('7', { user_id: 7, locked_by: null, lease_epoch: 0, lease_expires_at: null, status: 'idle' });

  const a = await acquireSessionLeaseWithEpoch('7', 'worker-A', 30, { db, logger });
  assert.equal(a.acquired, true);
  assert.equal(a.epoch, 1);

  // B cannot take a live lease; A renewal keeps epoch.
  assert.equal((await acquireSessionLeaseWithEpoch('7', 'worker-B', 30, { db, logger })).acquired, false);
  assert.equal(await renewSessionLease('7', 'worker-A', a.epoch, 30, { db, logger }), true);
  assert.equal(db.rows.get('7').lease_epoch, 1);

  // Lease expires (A hung): B takes over, epoch bumps.
  db.rows.get('7').lease_expires_at = Date.now() - 1000;
  const b = await acquireSessionLeaseWithEpoch('7', 'worker-B', 30, { db, logger });
  assert.equal(b.acquired, true);
  assert.equal(b.epoch, 2);

  // Stale A heartbeat fails (self-fence trigger), release is fenced out.
  assert.equal(await renewSessionLease('7', 'worker-A', a.epoch, 30, { db, logger }), false);
  await releaseSessionLease('7', 'worker-A', a.epoch, { db, logger });
  assert.equal(db.rows.get('7').locked_by, 'worker-B');

  // Stale A session-record write fenced; B write lands.
  const sessionA = { ...emptySession('7'), state: 'connected', fenceWrites: true, leaseEpoch: a.epoch };
  const deps = { db, logger, getSupportsSleepingColumn: () => true, setSupportsSleepingColumn: () => {} };
  assert.equal(await updateSessionRecordWithDeps({ ...deps, workerId: 'worker-A' }, '7', sessionA), false);
  assert.notEqual(db.rows.get('7').status, 'connected');
  const sessionB = { ...emptySession('7'), state: 'connected', fenceWrites: true, leaseEpoch: b.epoch };
  assert.equal(await updateSessionRecordWithDeps({ ...deps, workerId: 'worker-B' }, '7', sessionB), true);
  assert.equal(db.rows.get('7').status, 'connected');

  // Auth writes: stale epoch rejected, current epoch allowed.
  assert.equal(await assertAuthWriteFence(7, db, logger, { workerId: 'worker-A', epoch: a.epoch }), false);
  assert.equal(await assertAuthWriteFence(7, db, logger, { workerId: 'worker-B', epoch: b.epoch }), true);
  assert.equal(await assertAuthWriteFence(7, db, logger, null), true);
});

test('missing session row is provisioned and claimed', async () => {
  const db = fakeSessionDb();
  const res = await acquireSessionLeaseWithEpoch('42', 'worker-A', 30, { db, logger });
  assert.equal(res.acquired, true);
  assert.equal(res.provisioned, true);
  assert.equal(res.epoch, 1);
  assert.equal(db.rows.get('42').locked_by, 'worker-A');
});

test('destroySocket does not delete the active queue runner', async () => {
  const activeUserRunners = new Map([['7', Promise.resolve()]]);
  let released = null;
  const session = { ...emptySession('7'), sock: { ev: { removeAllListeners() {} }, ws: { close() {} }, end() {} }, leaseEpoch: 3, fenceWrites: true };
  destroySocketWithDeps(
    { activeUserRunners, releaseLease: async (uid, wid, epoch) => { released = { uid, wid, epoch }; }, workerId: 'worker-A' },
    session
  );
  assert.equal(activeUserRunners.has('7'), true, 'runner entry survives socket destroy');
  assert.deepEqual(released, { uid: '7', wid: 'worker-A', epoch: 3 });
  assert.equal(session.fenceWrites, false);
  assert.equal(session.leaseEpoch, null);
});
