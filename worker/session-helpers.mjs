import { isMissingSleepingColumnError } from './server-utils.mjs';

export function emptySession(userId) {
  return {
    userId,
    state: 'idle',
    sleeping: false,
    autoSleepEnabled: true,
    autoSleepTimeoutSeconds: 60,
    activeOperations: 0,
    lastActivityAt: Date.now(),
    qr: null,
    hasQr: false,
    pairingCode: null,
    phone: null,
    pushName: null,
    error: null,
    sock: null,
    starting: null,
    reconnectTimer: null,
    badSessionRetries: 0,
    leaseEpoch: null,
    fenceWrites: false,
    leaseHeartbeatFailures: 0
  };
}

export function publicSession(session) {
  return {
    userId: session.userId,
    state: session.state,
    sleeping: Boolean(session.sleeping),
    auto_sleep_enabled: session.autoSleepEnabled !== false,
    auto_sleep_timeout_seconds: Number(session.autoSleepTimeoutSeconds) || 60,
    last_activity_at: session.lastActivityAt || Date.now(),
    qr: session.qr,
    hasQr: Boolean(session.qr),
    pairingCode: session.pairingCode || null,
    phone: session.phone,
    pushName: session.pushName,
    profilePicture: session.profilePicture,
    error: session.error
  };
}

export function getSessionFromMap(sessions, userId) {
  if (!sessions.has(userId)) {
    sessions.set(userId, emptySession(userId));
  }
  return sessions.get(userId);
}

/**
 * Evict idle, disconnected session shells (Phase 5). getSessionFromMap
 * lazily creates an entry for any user id ever polled, so without
 * eviction the Map grows for the life of the process. Only shells
 * with no socket, no in-flight start, no active runner/operations and
 * no activity for maxIdleMs are removed; a later request recreates
 * the shell lazily. Connected/sleeping sessions are never evicted.
 * Returns the number evicted.
 */
export function evictIdleSessions(sessions, {
  now = Date.now(),
  maxIdleMs = 30 * 60 * 1000,
  activeUserRunners = null,
} = {}) {
  let evicted = 0;
  for (const [userId, session] of sessions) {
    if (!session || session.sock || session.starting || session.sleeping) continue;
    if (!['idle', 'disconnected', 'error'].includes(session.state)) continue;
    if ((session.activeOperations || 0) > 0) continue;
    if (activeUserRunners?.has(String(userId))) continue;
    if (now - (session.lastActivityAt || 0) < maxIdleMs) continue;
    if (session.reconnectTimer) clearTimeout(session.reconnectTimer);
    if (session.leaseHeartbeat) clearInterval(session.leaseHeartbeat);
    sessions.delete(userId);
    evicted += 1;
  }
  return evicted;
}

export async function updateSessionRecordWithDeps(
  { db, logger, getSupportsSleepingColumn, setSupportsSleepingColumn, workerId = null },
  userId,
  session
) {
  const includeSleeping = getSupportsSleepingColumn();
  const sets = [
    'status = ?',
    ...(includeSleeping ? ['sleeping = ?'] : []),
    'phone = ?',
    'push_name = ?',
    "connected_at = IF(? = 'connected', NOW(), connected_at)",
    "disconnected_at = IF(? IN ('disconnected', 'error', 'idle'), NOW(), disconnected_at)",
    'last_error = ?'
  ];
  const params = [
    session.state,
    ...(includeSleeping ? [Number(Boolean(session.sleeping))] : []),
    session.phone,
    session.pushName,
    session.state,
    session.state,
    session.error,
    userId
  ];

  // Fencing: while this worker holds the lease (fenceWrites), session
  // record writes must still match our lease epoch; a stale worker
  // whose lease was taken over gets 0 rows instead of clobbering the
  // new owner's record. Unguarded writes remain for pre-lease states.
  const fenced = Boolean(session?.fenceWrites && workerId && session.leaseEpoch !== null && session.leaseEpoch !== undefined);
  const whereSql = fenced ? 'user_id = ? AND locked_by = ? AND lease_epoch = ?' : 'user_id = ?';
  const whereParams = fenced ? [workerId, session.leaseEpoch] : [];

  try {
    const [result] = await db.execute(
      `UPDATE whatsapp_sessions SET ${sets.join(', ')} WHERE ${whereSql}`,
      [...params, ...whereParams]
    );
    if (fenced && !result?.affectedRows) {
      logger?.warn?.({ userId, workerId, leaseEpoch: session.leaseEpoch }, 'Stale session writer fenced out (lease epoch mismatch)');
      return false;
    }
    return true;
  } catch (error) {
    if (includeSleeping && isMissingSleepingColumnError(error)) {
      setSupportsSleepingColumn(false);
      return updateSessionRecordWithDeps(
        { db, logger, getSupportsSleepingColumn, setSupportsSleepingColumn, workerId },
        userId,
        session
      );
    }
    logger?.warn?.({ error, userId }, 'Could not update session record');
  }
}

export function destroySocketWithDeps({ activeUserRunners, releaseLease, workerId }, session) {
  // Deliberately NOT deleting activeUserRunners here: the runner
  // promise removes itself when it finishes. Deleting it early let a
  // second runner start while the first was still sending.
  void activeUserRunners;
  if (!session) return;
  if (session.reconnectTimer) {
    clearTimeout(session.reconnectTimer);
    session.reconnectTimer = null;
  }
  if (session.sock) {
    try {
      session.sock.ev.removeAllListeners();
      session.sock.ws?.close?.();
      session.sock.end?.();
    } catch (_) {}
    session.sock = null;
  }
  if (session.leaseHeartbeat) {
    clearInterval(session.leaseHeartbeat);
    session.leaseHeartbeat = null;
  }
  const leaseEpoch = session.leaseEpoch ?? null;
  session.fenceWrites = false;
  session.leaseEpoch = null;
  session.leaseHeartbeatFailures = 0;
  if (session.userId) {
    releaseLease(session.userId, workerId, leaseEpoch).catch(() => {});
  }
}

/**
 * DIST-01: Await socket connection readiness with a bounded timeout
 * Prevents premature failure and 45-second queue punting when auto-waking sessions.
 */
export async function waitForSessionConnection(session, timeoutMs = 6000) {
  if (session.state === 'connected' && session.sock) {
    return true;
  }
  if (session.state !== 'connecting') {
    return false;
  }

  return new Promise((resolve) => {
    let settled = false;
    const intervalMs = 150;
    let elapsed = 0;

    const timer = setInterval(() => {
      elapsed += intervalMs;
      if (session.state === 'connected' && session.sock) {
        finish(true);
      } else if (session.state !== 'connecting' || elapsed >= timeoutMs) {
        finish(session.state === 'connected');
      }
    }, intervalMs);

    function finish(result) {
      if (!settled) {
        settled = true;
        clearInterval(timer);
        resolve(result);
      }
    }
  });
}

/**
 * DIST-02: Acquire or renew the atomic session lease in MySQL.
 * Prevents multiple worker instances from running concurrent Baileys
 * sockets for the same user. Each takeover bumps lease_epoch; renewal
 * by the same owner keeps it. The epoch fences session-record and
 * auth-state writes (see updateSessionRecordWithDeps / auth-state-sync).
 *
 * Returns { acquired, epoch, provisioned, legacy }:
 *  - epoch: current lease_epoch when acquired (null on legacy schema)
 *  - provisioned: the whatsapp_sessions row was missing and created
 *  - legacy: lease_epoch column absent (pre-055); lease still enforced
 */
export async function acquireSessionLeaseWithEpoch(userId, workerId, leaseSeconds = 30, deps = {}) {
  const { db, logger } = deps;
  const tryAcquire = async (withEpoch) => {
    const epochSet = withEpoch
      ? ', lease_epoch = lease_epoch + CASE WHEN locked_by = ? THEN 0 ELSE 1 END'
      : '';
    const params = withEpoch
      ? [workerId, leaseSeconds, workerId, userId, workerId]
      : [workerId, leaseSeconds, userId, workerId];
    const [result] = await db.execute(
      `UPDATE whatsapp_sessions
       SET locked_by = ?,
           lease_expires_at = DATE_ADD(NOW(), INTERVAL ? SECOND)${epochSet}
       WHERE user_id = ?
         AND (locked_by IS NULL OR locked_by = ? OR lease_expires_at IS NULL OR lease_expires_at < NOW())`,
      params
    );
    return result;
  };

  try {
    let result;
    let legacy = false;
    try {
      result = await tryAcquire(true);
    } catch (err) {
      if (err?.code !== 'ER_BAD_FIELD_ERROR' && err?.errno !== 1054) throw err;
      legacy = true;
      logger?.warn?.({ userId }, 'lease_epoch column missing (run migration 055); lease enforced without epoch fencing');
      result = await tryAcquire(false);
    }
    if (result.affectedRows > 0) {
      let epoch = null;
      if (!legacy) {
        const [rows] = await db.execute(
          'SELECT lease_epoch FROM whatsapp_sessions WHERE user_id = ? AND locked_by = ? LIMIT 1',
          [userId, workerId]
        );
        epoch = rows?.[0] ? Number(rows[0].lease_epoch) : null;
      }
      return { acquired: true, epoch, provisioned: false, legacy };
    }

    const [rows] = await db.execute(
      `SELECT locked_by, lease_expires_at FROM whatsapp_sessions WHERE user_id = ? LIMIT 1`,
      [userId]
    );
    if (!rows || rows.length === 0) {
      // Missing session row: provision it (FK requires the user to
      // exist), then claim. INSERT IGNORE + conditional UPDATE keeps
      // this race-safe against a concurrent provisioner.
      await db.execute(
        `INSERT IGNORE INTO whatsapp_sessions (user_id, status, locked_by, lease_expires_at${legacy ? '' : ', lease_epoch'})
         VALUES (?, 'idle', ?, DATE_ADD(NOW(), INTERVAL ? SECOND)${legacy ? '' : ', 1'})`,
        [userId, workerId, leaseSeconds]
      );
      const [check] = await db.execute(
        `SELECT locked_by${legacy ? '' : ', lease_epoch'} FROM whatsapp_sessions WHERE user_id = ? LIMIT 1`,
        [userId]
      );
      if (check?.[0]?.locked_by === workerId) {
        return { acquired: true, epoch: legacy ? null : Number(check[0].lease_epoch), provisioned: true, legacy };
      }
      // Someone else provisioned/claimed first: one conditional retry.
      const retry = await tryAcquire(!legacy);
      if (retry.affectedRows > 0) {
        let epoch = null;
        if (!legacy) {
          const [epochRows] = await db.execute(
            'SELECT lease_epoch FROM whatsapp_sessions WHERE user_id = ? AND locked_by = ? LIMIT 1',
            [userId, workerId]
          );
          epoch = epochRows?.[0] ? Number(epochRows[0].lease_epoch) : null;
        }
        return { acquired: true, epoch, provisioned: true, legacy };
      }
      return { acquired: false, epoch: null, provisioned: true, legacy };
    }
    if (rows[0].locked_by && rows[0].locked_by !== workerId) {
      logger?.warn?.({ userId, heldBy: rows[0].locked_by, expiresAt: rows[0].lease_expires_at }, 'Another worker holds active session lease');
    }
    return { acquired: false, epoch: null, provisioned: false, legacy };
  } catch (err) {
    logger?.error?.({ err: err.message, userId }, 'Error checking session lease; failing closed to prevent split-brain session');
    return { acquired: false, epoch: null, provisioned: false, legacy: false };
  }
}

export async function acquireSessionLease(userId, workerId, leaseSeconds = 30) {
  const deps = arguments[3] || {};
  const { acquired } = await acquireSessionLeaseWithEpoch(userId, workerId, leaseSeconds, deps);
  return acquired;
}

/**
 * Heartbeat renewal fenced by epoch: only succeeds while we still own
 * this exact lease generation. False means another worker took over
 * (or the row vanished) and this worker must self-fence.
 */
export async function renewSessionLease(userId, workerId, epoch, leaseSeconds = 30, deps = {}) {
  const { db, logger } = deps;
  if (epoch === null || epoch === undefined) {
    return acquireSessionLease(userId, workerId, leaseSeconds, deps);
  }
  try {
    const [result] = await db.execute(
      `UPDATE whatsapp_sessions
       SET lease_expires_at = DATE_ADD(NOW(), INTERVAL ? SECOND)
       WHERE user_id = ? AND locked_by = ? AND lease_epoch = ?`,
      [leaseSeconds, userId, workerId, epoch]
    );
    return Boolean(result?.affectedRows);
  } catch (err) {
    logger?.warn?.({ err: err.message, userId }, 'Session lease renewal failed');
    return false;
  }
}

export async function releaseSessionLease(userId, workerId, epoch = null) {
  // Back-compat overload: releaseSessionLease(user, worker, { db, logger })
  let deps = arguments[3] || {};
  if (epoch !== null && typeof epoch === 'object') {
    deps = epoch;
    epoch = null;
  }
  const { db, logger } = deps;
  try {
    if (epoch !== null && epoch !== undefined) {
      await db.execute(
        `UPDATE whatsapp_sessions
         SET locked_by = NULL, lease_expires_at = NULL
         WHERE user_id = ? AND locked_by = ? AND lease_epoch = ?`,
        [userId, workerId, epoch]
      );
    } else {
      await db.execute(
        `UPDATE whatsapp_sessions
         SET locked_by = NULL, lease_expires_at = NULL
         WHERE user_id = ? AND locked_by = ?`,
        [userId, workerId]
      );
    }
  } catch (err) {
    logger?.warn?.({ err: err.message, userId }, 'Failed to release session lease');
  }
}

/**
 * Retries session lease acquisition with backoff.
 * Smooths rolling deployments on Render where the terminating container hands over to the new container.
 * Resolves to the acquire result object ({ acquired, epoch, ... }).
 */
export async function acquireSessionLeaseWithRetry(
  userId,
  workerId,
  leaseSeconds = 30,
  retries = 13,
  delayMs = 2500,
  deps = {}
) {
  for (let i = 0; i <= retries; i++) {
    const result = await acquireSessionLeaseWithEpoch(userId, workerId, leaseSeconds, deps);
    if (result.acquired) return result;
    if (i < retries) {
      deps.logger?.info?.({ userId, attempt: i + 1, retries }, 'Session lease held by replica; waiting for handover...');
      await new Promise(r => setTimeout(r, delayMs));
    }
  }
  return { acquired: false, epoch: null, provisioned: false, legacy: false };
}
