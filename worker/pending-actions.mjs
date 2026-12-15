/**
 * Central Pending Action Lifecycle & Expiry Helpers (Flaws 11, 13, 15)
 * --------------------------------------------------------------------
 * Single source of truth for ai_pending_actions TTL (15 minutes),
 * stale/expired cleanup, crash-recovery for stuck 'confirmed' rows,
 * and expired-draft user notices.
 */

export const PENDING_ACTION_TTL_MS = 15 * 60 * 1000;
export const STUCK_CONFIRMED_RECOVERY_MINUTES = 2;

export function getPendingActionExpiresAt(nowMs = Date.now()) {
  return new Date(nowMs + PENDING_ACTION_TTL_MS);
}

/**
 * Marks expired 'pending' rows as 'expired' and recovers 'confirmed' rows
 * that were stranded by a worker crash (> 2 minutes old).
 */
export async function cleanupPendingActions(db, userId, conversationId = null) {
  if (!db || !userId) return { expired: 0, recovered: 0, failedExpired: 0 };
  let expired = 0;
  let recovered = 0;
  let failedExpired = 0;

  try {
    const scopeSql = conversationId !== null && conversationId !== undefined
      ? 'AND conversation_id = ?'
      : '';
    const scopeParams = conversationId !== null && conversationId !== undefined
      ? [userId, conversationId]
      : [userId];

    // 1. Mark expired pending rows as 'expired'
    const [expRes] = await db.execute(
      `UPDATE ai_pending_actions
       SET status = 'expired', updated_at = NOW()
       WHERE user_id = ? ${scopeSql} AND status = 'pending' AND expires_at <= NOW()`,
      scopeParams
    );
    expired = Number(expRes?.affectedRows || 0);

    // 2. Crash recovery (Flaw 13): 'confirmed' rows older than 2 min that are still within TTL -> back to 'pending'
    const [recRes] = await db.execute(
      `UPDATE ai_pending_actions
       SET status = 'pending', updated_at = NOW()
       WHERE user_id = ? ${scopeSql} AND status = 'confirmed'
         AND updated_at < DATE_SUB(NOW(), INTERVAL ${STUCK_CONFIRMED_RECOVERY_MINUTES} MINUTE)
         AND expires_at > NOW()`,
      scopeParams
    );
    recovered = Number(recRes?.affectedRows || 0);

    // 3. Crash recovery for 'confirmed' rows older than 2 min whose TTL already passed -> 'expired'
    const [failExpRes] = await db.execute(
      `UPDATE ai_pending_actions
       SET status = 'expired', updated_at = NOW()
       WHERE user_id = ? ${scopeSql} AND status = 'confirmed'
         AND updated_at < DATE_SUB(NOW(), INTERVAL ${STUCK_CONFIRMED_RECOVERY_MINUTES} MINUTE)
         AND expires_at <= NOW()`,
      scopeParams
    );
    failedExpired = Number(failExpRes?.affectedRows || 0);
  } catch {
    // Non-fatal on mock DBs or unmigrated schemas
  }

  return { expired, recovered, failedExpired };
}

/**
 * Checks if a pending action for this conversation recently expired (within 30 min)
 * so we can notify the user when they reply "Yes"/"Ok" to an expired draft.
 */
export async function findRecentlyExpiredPendingAction(db, userId, conversationId) {
  if (!db || !userId || !conversationId) return null;
  try {
    const [rows] = await db.execute(
      `SELECT id, action_code, tool_slug, preview_summary, expires_at
       FROM ai_pending_actions
       WHERE user_id = ? AND conversation_id = ?
         AND status IN ('pending', 'expired')
         AND expires_at <= NOW()
         AND expires_at >= DATE_SUB(NOW(), INTERVAL 30 MINUTE)
       ORDER BY id DESC LIMIT 1`,
      [userId, conversationId]
    );
    return rows && rows.length > 0 ? rows[0] : null;
  } catch {
    return null;
  }
}

/**
 * Flaw 49: Bounded retention cleanup for old expired pending actions (>7d) and audit logs (>30d).
 */
export async function pruneOldOperationalRecords(db) {
  if (!db) return { prunedPending: 0, prunedInvocations: 0 };
  let prunedPending = 0;
  let prunedInvocations = 0;
  try {
    const [pRes] = await db.execute(
      `DELETE FROM ai_pending_actions
       WHERE status IN ('expired', 'cancelled', 'confirmed')
         AND updated_at < DATE_SUB(NOW(), INTERVAL 7 DAY)
       LIMIT 500`
    );
    prunedPending = Number(pRes?.affectedRows || 0);
  } catch { /* non-fatal */ }
  try {
    const [iRes] = await db.execute(
      `DELETE FROM ai_tool_invocations
       WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)
       LIMIT 1000`
    );
    prunedInvocations = Number(iRes?.affectedRows || 0);
  } catch { /* non-fatal */ }
  return { prunedPending, prunedInvocations };
}
