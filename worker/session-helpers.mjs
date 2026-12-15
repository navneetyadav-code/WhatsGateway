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
    badSessionRetries: 0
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

export async function updateSessionRecordWithDeps(
  { db, logger, getSupportsSleepingColumn, setSupportsSleepingColumn },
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

  try {
    await db.execute(
      `UPDATE whatsapp_sessions SET ${sets.join(', ')} WHERE user_id = ?`,
      params
    );
  } catch (error) {
    if (includeSleeping && isMissingSleepingColumnError(error)) {
      setSupportsSleepingColumn(false);
      await updateSessionRecordWithDeps(
        { db, logger, getSupportsSleepingColumn, setSupportsSleepingColumn },
        userId,
        session
      );
      return;
    }
    logger?.warn?.({ error, userId }, 'Could not update session record');
  }
}

export function destroySocketWithDeps({ activeUserRunners, releaseLease, workerId }, session) {
  if (session?.userId) {
    activeUserRunners.delete(String(session.userId));
  }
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
  if (session.userId) {
    releaseLease(session.userId, workerId).catch(() => {});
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
 * DIST-02: Acquire or renew atomic session lease in MySQL.
 * Prevents multiple worker instances from running concurrent Baileys sockets for the same user.
 */
export async function acquireSessionLease(userId, workerId, leaseSeconds = 30) {
  const { db, logger } = arguments[3] || {};
  try {
    const [result] = await db.execute(
      `UPDATE whatsapp_sessions
       SET locked_by = ?,
           lease_expires_at = DATE_ADD(NOW(), INTERVAL ? SECOND)
       WHERE user_id = ?
         AND (locked_by IS NULL OR locked_by = ? OR lease_expires_at IS NULL OR lease_expires_at < NOW())`,
      [workerId, leaseSeconds, userId, workerId]
    );
    if (result.affectedRows > 0) {
      return true;
    }
    const [rows] = await db.execute(
      `SELECT locked_by, lease_expires_at FROM whatsapp_sessions WHERE user_id = ? LIMIT 1`,
      [userId]
    );
    if (rows && rows[0] && rows[0].locked_by && rows[0].locked_by !== workerId) {
      logger?.warn?.({ userId, heldBy: rows[0].locked_by, expiresAt: rows[0].lease_expires_at }, 'Another worker holds active session lease');
      return false;
    }
    return false;
  } catch (err) {
    logger?.error?.({ err: err.message, userId }, 'Error checking session lease; failing closed to prevent split-brain session');
    return false;
  }
}

export async function releaseSessionLease(userId, workerId) {
  const { db, logger } = arguments[2] || {};
  try {
    await db.execute(
      `UPDATE whatsapp_sessions
       SET locked_by = NULL, lease_expires_at = NULL
       WHERE user_id = ? AND locked_by = ?`,
      [userId, workerId]
    );
  } catch (err) {
    logger?.warn?.({ err: err.message, userId }, 'Failed to release session lease');
  }
}

/**
 * Retries session lease acquisition with backoff.
 * Smooths rolling deployments on Render where the terminating container hands over to the new container.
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
    const acquired = await acquireSessionLease(userId, workerId, leaseSeconds, deps);
    if (acquired) return true;
    if (i < retries) {
      deps.logger?.info?.({ userId, attempt: i + 1, retries }, 'Session lease held by replica; waiting for handover...');
      await new Promise(r => setTimeout(r, delayMs));
    }
  }
  return false;
}
