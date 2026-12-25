import { existsSync, statSync } from 'node:fs';
import { copyFile, rm } from 'node:fs/promises';
import { basename, dirname, extname, join, resolve } from 'node:path';
import crypto from 'node:crypto';

/**
 * Safely cleans up ephemeral temp media attachments once no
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

    // 1. Check if any other queued or processing messages still reference this attachment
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

    // 2. Atomically decrement or delete the media_assets record
    // (Phase 5). The old SELECT-then-branch raced: two cleanups could
    // both read reference_count=2 and both decrement (or one delete
    // while the other decremented a gone row). Now the branch is in
    // the WHERE clause: exactly one caller wins each transition, and
    // only the caller that deletes the row (or finds none) removes
    // the file. Tenant-scoped by the message owner.
    try {
      const [assetRows] = await db.execute(
        `SELECT id FROM media_assets
         WHERE user_id = ? AND (file_path = ? OR storage_key = ? OR file_path LIKE ?)
         LIMIT 1`,
        [message.user_id, attachment.path, filename, `%${filename}`]
      );
      if (assetRows.length > 0) {
        const assetId = assetRows[0].id;
        const [decResult] = await db.execute(
          `UPDATE media_assets SET reference_count = reference_count - 1
           WHERE id = ? AND reference_count > 1`,
          [assetId]
        );
        if (decResult?.affectedRows) {
          return; // other references remain; keep the file
        }
        const [delResult] = await db.execute(
          `DELETE FROM media_assets WHERE id = ? AND reference_count <= 1`,
          [assetId]
        );
        if (!delResult?.affectedRows) {
          return; // a concurrent cleanup owns the final transition
        }
      }
    } catch (_) {}

    // Preserve a history copy for chat rendering (CRM document/image
    // open) before deleting the temp file: tenant media, 30-day expiry.
    if (payload?.chat_message_id) {
      try {
        const [chatRows] = await db.execute(
          'SELECT media_url FROM chat_messages WHERE id = ? AND user_id = ? LIMIT 1',
          [payload.chat_message_id, message.user_id]
        );
        if (chatRows?.[0] && !chatRows[0].media_url) {
          const mediaId = crypto.randomBytes(16).toString('hex');
          const ext = extname(attachmentPath).replace('.', '').toLowerCase() || 'bin';
          const historyPath = join(dirname(attachmentPath), `media_${mediaId}.${ext}`);
          await copyFile(attachmentPath, historyPath);
          await db.execute(
            `INSERT INTO meta_media (id, user_id, file_path, original_name, mime_type, file_size, source, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, 'upload', DATE_ADD(NOW(), INTERVAL 30 DAY))`,
            [mediaId, message.user_id, historyPath, attachment.name || filename,
             attachment.mime || 'application/octet-stream', statSync(historyPath).size]
          );
          await db.execute(
            'UPDATE chat_messages SET media_url = ? WHERE id = ? AND user_id = ? AND (media_url IS NULL OR media_url = \'\')',
            [`meta-media:${mediaId}`, payload.chat_message_id, message.user_id]
          );
        }
      } catch (_) { /* history copy is best-effort */ }
    }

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
export async function releaseMessageToQueue({ db, logger }, message) {
  // Fenced release: without a known claim owner there is nothing safe
  // to release (an unfenced update could steal another worker's claim).
  // The expired-lease cleanup requeues orphaned rows instead.
  if (!message?.locked_by) {
    logger?.warn?.({ messageId: message?.id }, 'Release skipped: no claim owner to fence on');
    return false;
  }
  const [result] = await db.execute(
    `UPDATE message_queue
     SET status = 'queued', locked_at = NULL, locked_by = NULL
     WHERE id = ? AND status = 'processing' AND locked_by = ?`,
    [message.id, message.locked_by]
  );
  return Boolean(result?.affectedRows);
}
