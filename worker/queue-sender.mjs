import { existsSync } from 'node:fs';
import { rm } from 'node:fs/promises';
import { basename, resolve } from 'node:path';

/**
 * Safely cleans up ephemeral temp media attachments once no active campaign or
 * queued/processing message still references them.
 */
export async function safelyCleanupAttachment({ db, logger }, message, payload) {
  try {
    const attachment = payload?.attachment;
    if (!attachment?.is_temp || !attachment.path) {
      return;
    }

    const attachmentPath = resolve(attachment.path);
    if (!existsSync(attachmentPath)) {
      return;
    }

    const filename = basename(attachmentPath);

    // 1. If part of an active campaign, retain media until campaign finishes or cancels
    if (payload?.campaign_id) {
      const [campRows] = await db.execute(
        `SELECT status FROM campaigns WHERE id = ? LIMIT 1`,
        [payload.campaign_id]
      );
      if (campRows[0] && ['queued', 'processing', 'running'].includes(campRows[0].status)) {
        return;
      }
    }

    // 2. Check if any other queued or processing messages still reference this attachment
    const [activeRows] = await db.execute(
      `SELECT id FROM message_queue
       WHERE id != ?
         AND status IN ('queued', 'processing')
         AND (payload LIKE ? OR payload LIKE ?)
       LIMIT 1`,
      [message.id, `%${filename}%`, `%${attachment.path.replace(/\\/g, '\\\\')}%`]
    );
    if (activeRows.length > 0) {
      return;
    }

    // 3. Decrement or check media_assets record reference count
    try {
      const [assetRows] = await db.execute(
        `SELECT id, reference_count FROM media_assets
         WHERE file_path = ? OR storage_key = ? OR file_path LIKE ?
         LIMIT 1`,
        [attachment.path, filename, `%${filename}`]
      );
      if (assetRows.length > 0) {
        const asset = assetRows[0];
        if (asset.reference_count > 1) {
          await db.execute(
            `UPDATE media_assets SET reference_count = reference_count - 1 WHERE id = ?`,
            [asset.id]
          );
          return;
        }
        await db.execute(`DELETE FROM media_assets WHERE id = ?`, [asset.id]);
      }
    } catch (_) {}

    // No active references left: safely delete file
    await rm(attachmentPath, { force: true });
    logger?.info?.({ path: attachmentPath }, 'Ephemeral media cleaned up safely.');
  } catch (err) {
    logger?.warn?.({ err: err.message }, 'Failed during safe media cleanup');
  }
}

/**
 * Reclaims expired worker leases on message_queue, marking in-flight jobs with
 * an assigned provider_message_id as uncertain with a 15-second reconciliation window.
 */
export async function cleanupExpiredLeases({ db, logger }) {
  try {
    await db.execute(
      `UPDATE message_queue
       SET status = 'failed', locked_at = NULL, locked_by = NULL,
           error_message = COALESCE(error_message, 'Worker lease expired after the final delivery attempt.')
       WHERE status = 'processing'
         AND (locked_at IS NULL OR locked_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))
         AND attempts >= max_attempts`
    );

    // Expired leases that were in-flight with an assigned provider_message_id
    // are rescheduled with a 15-second reconciliation window instead of being blindly resent
    await db.execute(
      `UPDATE message_queue
       SET status = 'queued', locked_at = NULL, locked_by = NULL,
           available_at = DATE_ADD(NOW(), INTERVAL 15 SECOND),
           error_message = 'Worker lease expired while in-flight; marked as uncertain for reconciliation.'
       WHERE status = 'processing'
         AND (locked_at IS NULL OR locked_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))
         AND provider_message_id IS NOT NULL
         AND attempts < max_attempts`
    );

    const [expiredRows] = await db.execute(
      `UPDATE message_queue
       SET status = 'queued', locked_at = NULL, locked_by = NULL,
           error_message = COALESCE(error_message, 'Worker lease expired; message returned to the retry queue.')
       WHERE status = 'processing'
         AND (locked_at IS NULL OR locked_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))
         AND provider_message_id IS NULL
         AND attempts < max_attempts`
    );
    if (expiredRows.affectedRows > 0) {
      logger?.warn?.({ count: expiredRows.affectedRows }, 'Expired worker leases returned to the retry queue');
    }
  } catch (err) {
    logger?.warn?.({ err: err.message }, 'Failed during expired worker lease cleanup');
  }
}

const LEASE_CLEANUP_INTERVAL_MS = 60_000;
let lastLeaseCleanupAt = 0;

/**
 * Atomically claims the next highest-priority due message for a tenant (or globally)
 * using FOR UPDATE SKIP LOCKED.
 */
export async function claimNextMessage({ db, logger, workerId, forceLeaseCleanup = false }, userId = null) {
  // Flaw 23: Run 3-UPDATE lease cleanup on a timer/interval (max once per 60s), not on every claim
  const now = Date.now();
  if (forceLeaseCleanup || (now - lastLeaseCleanupAt >= LEASE_CLEANUP_INTERVAL_MS)) {
    lastLeaseCleanupAt = now;
    await cleanupExpiredLeases({ db, logger });
  }

  // Atomic transaction claim with FOR UPDATE SKIP LOCKED
  const conn = await db.getConnection();
  try {
    await conn.beginTransaction();

    const userClause = (userId !== null && userId !== undefined) ? 'AND user_id = ?' : '';
    const queryParams = (userId !== null && userId !== undefined) ? [userId] : [];

    const [rows] = await conn.execute(
      `SELECT * FROM message_queue
       WHERE status = 'queued'
         AND available_at <= NOW()
         ${userClause}
       ORDER BY priority DESC, available_at ASC, id ASC
       LIMIT 1
       FOR UPDATE SKIP LOCKED`,
      queryParams
    );

    if (!rows || rows.length === 0) {
      await conn.commit();
      return null;
    }

    const message = rows[0];

    await conn.execute(
      `UPDATE message_queue
       SET status = 'processing',
           locked_at = NOW(),
           locked_by = ?,
           attempts = attempts + 1
       WHERE id = ?`,
      [workerId, message.id]
    );

    await conn.commit();

    message.status = 'processing';
    message.locked_by = workerId;
    message.locked_at = new Date();
    message.attempts = (Number(message.attempts) || 0) + 1;

    return message;
  } catch (error) {
    try {
      await conn.rollback();
    } catch (_) {}
    throw error;
  } finally {
    conn.release();
  }
}

/**
 * Releases a claimed message back to queued status without incrementing attempts,
 * guarded by status='processing' and locked_by ownership.
 */
export async function releaseMessageToQueue({ db }, message) {
  if (message?.locked_by) {
    await db.execute(
      `UPDATE message_queue
       SET status = 'queued', locked_at = NULL, locked_by = NULL
       WHERE id = ? AND status = 'processing' AND locked_by = ?`,
      [message.id, message.locked_by]
    );
    return;
  }
  await db.execute(
    `UPDATE message_queue
     SET status = 'queued', locked_at = NULL, locked_by = NULL
     WHERE id = ? AND status = 'processing'`,
    [message.id]
  );
}
