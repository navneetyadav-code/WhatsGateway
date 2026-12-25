/**
 * Baileys Message Status Update Handler (with ENUM Truncation Fallback)
 * ---------------------------------------------------------------------
 * Maps Baileys WAMessageStatus values to app statuses ('delivered' | 'read') and
 * safely handles legacy/live DBs where message_queue.status or message_logs.status
 * ENUMs omit 'delivered'/'read' (falling back to timestamp-only updates).
 */

export function mapBaileysStatus(status) {
  if (status === 3 || status === 'DELIVERY_ACK') return 'delivered';
  if (status === 4 || status === 5 || status === 'READ' || status === 'PLAYED') return 'read';
  return null;
}

/**
 * Process a batch of receipt/status updates (Phase 5): dedupe by
 * provider message id keeping the highest status (read > delivered,
 * so a delivered+read pair in one batch applies once, as read), then
 * apply with bounded concurrency instead of strictly serial awaits.
 * Monotonic transition guards in applyMessageStatusUpdate still make
 * each application idempotent.
 */
export async function processStatusUpdateBatch(items, handler, { concurrency = 5 } = {}) {
  const rank = { delivered: 1, read: 2 };
  const byId = new Map();
  for (const item of items || []) {
    if (!item?.providerMessageId || !rank[item.status]) continue;
    const existing = byId.get(item.providerMessageId);
    if (!existing || rank[item.status] > rank[existing.status]) {
      byId.set(item.providerMessageId, item);
    }
  }
  const queue = [...byId.values()];
  const workerCount = Math.max(1, Math.min(concurrency, queue.length || 1));
  async function worker() {
    while (queue.length > 0) {
      const item = queue.shift();
      await handler(item);
    }
  }
  await Promise.all(Array.from({ length: workerCount }, () => worker()));
  return byId.size;
}

export function isEnumTruncationError(err) {
  if (!err) return false;
  const code = String(err.code || '');
  const msg = String(err.message || '');
  return (
    code === 'ER_TRUNCATED_WRONG_VALUE_FOR_FIELD' ||
    err.errno === 1265 ||
    /Data truncated for column/i.test(msg)
  );
}

export async function applyMessageStatusUpdate({
  db,
  enqueueWebhookEvent,
  userId,
  providerMessageId,
  newStatus,
  timestamp = null,
}) {
  if (!providerMessageId || !newStatus) return { updated: false };
  const occurredAt = timestamp
    ? new Date(Number(timestamp) * 1000).toISOString()
    : new Date().toISOString();

  // Sync status to native chat_messages table (non-fatal)
  try {
    // Monotonic: a late delivered receipt must never downgrade read.
    const guard = newStatus === 'read'
      ? "status IN ('queued', 'processing', 'sent', 'delivered')"
      : "status IN ('queued', 'processing', 'sent')";
    const [res] = await db.execute(
      `UPDATE chat_messages SET status = ? WHERE wa_message_id = ? AND user_id = ? AND ${guard}`,
      [newStatus, providerMessageId, userId]
    );
    if (res.affectedRows === 0) {
      const [qRows] = await db.execute(
        'SELECT payload FROM message_queue WHERE provider_message_id = ? AND user_id = ? LIMIT 1',
        [providerMessageId, userId]
      );
      if (qRows && qRows[0]?.payload) {
        const p =
          typeof qRows[0].payload === 'string'
            ? JSON.parse(qRows[0].payload)
            : qRows[0].payload;
        if (p?.chat_message_id) {
          await db.execute(
            `UPDATE chat_messages SET status = ?, wa_message_id = ? WHERE id = ? AND user_id = ? AND ${guard}`,
            [newStatus, providerMessageId, p.chat_message_id, userId]
          );
        }
      }
    }
  } catch {
    // Non-fatal
  }

  // 1. Fetch message belonging to this exact tenant
  const [rows] = await db.execute(
    'SELECT id, user_id, recipient, normalized_recipient, status, delivered_at, read_at FROM message_queue WHERE provider_message_id = ? AND user_id = ? LIMIT 1',
    [providerMessageId, userId]
  );
  const msg = rows?.[0];
  if (!msg) {
    return { updated: false };
  }

  // 2. Monotonic state order: queued -> processing -> sent -> delivered -> read
  if (msg.status === 'read') return { updated: false };
  if (msg.status === 'delivered' && newStatus === 'delivered') return { updated: false };

  if (newStatus === 'delivered') {
    if (msg.delivered_at) return { updated: false };
    let res;
    try {
      [res] = await db.execute(
        `UPDATE message_queue
         SET status = 'delivered',
             delivered_at = COALESCE(delivered_at, NOW())
         WHERE id = ? AND status IN ('queued', 'processing', 'sent')`,
        [msg.id]
      );
    } catch (err) {
      if (!isEnumTruncationError(err)) throw err;
      [res] = await db.execute(
        `UPDATE message_queue
         SET delivered_at = COALESCE(delivered_at, NOW())
         WHERE id = ? AND delivered_at IS NULL AND status IN ('queued', 'processing', 'sent')`,
        [msg.id]
      );
    }

    if (res?.affectedRows > 0) {
      try {
        await db.execute(
          `UPDATE message_logs
           SET status = 'delivered'
           WHERE user_id = ? AND recipient = ? AND status IN ('queued', 'sent')
           ORDER BY id DESC LIMIT 1`,
          [userId, msg.normalized_recipient || msg.recipient]
        );
      } catch (err) {
        if (!isEnumTruncationError(err)) throw err;
      }

      if (typeof enqueueWebhookEvent === 'function') {
        await enqueueWebhookEvent(
          userId,
          'message.delivered',
          {
            message_id: msg.id,
            provider_message_id: providerMessageId,
            to: msg.normalized_recipient || msg.recipient,
            delivered_at: occurredAt,
            status: 'delivered',
          },
          msg.id
        );
      }
      return { updated: true, status: 'delivered' };
    }
  } else if (newStatus === 'read') {
    if (msg.read_at) return { updated: false };
    let res;
    try {
      [res] = await db.execute(
        `UPDATE message_queue
         SET status = 'read',
             read_at = COALESCE(read_at, NOW()),
             delivered_at = COALESCE(delivered_at, NOW())
         WHERE id = ? AND status IN ('queued', 'processing', 'sent', 'delivered')`,
        [msg.id]
      );
    } catch (err) {
      if (!isEnumTruncationError(err)) throw err;
      [res] = await db.execute(
        `UPDATE message_queue
         SET read_at = COALESCE(read_at, NOW()),
             delivered_at = COALESCE(delivered_at, NOW())
         WHERE id = ? AND read_at IS NULL AND status IN ('queued', 'processing', 'sent', 'delivered')`,
        [msg.id]
      );
    }

    if (res?.affectedRows > 0) {
      try {
        await db.execute(
          `UPDATE message_logs
           SET status = 'read'
           WHERE user_id = ? AND recipient = ? AND status IN ('queued', 'sent', 'delivered')
           ORDER BY id DESC LIMIT 1`,
          [userId, msg.normalized_recipient || msg.recipient]
        );
      } catch (err) {
        if (!isEnumTruncationError(err)) throw err;
      }

      if (typeof enqueueWebhookEvent === 'function') {
        await enqueueWebhookEvent(
          userId,
          'message.read',
          {
            message_id: msg.id,
            provider_message_id: providerMessageId,
            to: msg.normalized_recipient || msg.recipient,
            read_at: occurredAt,
            status: 'read',
          },
          msg.id
        );
      }
      return { updated: true, status: 'read' };
    }
  }

  return { updated: false };
}
