import crypto from 'crypto';
import { decryptCredential, signWebhookPayload } from './crypto-helper.mjs';
import { assertSafeWebhookUrl } from './ssrf-validator.mjs';
import { buildMetaWebhookPayload, metaWebhookSignature } from './meta-webhook.mjs';

const MAX_CONCURRENT_WEBHOOKS = 10;

export function createWebhookDispatcher({ db, logger, workerId, fetchImpl = fetch }) {
  let activeWebhookWorkers = 0;
  let dispatcherStopped = false;
  let lastWebhookCleanupAt = 0;

  async function recordWebhookDelivery(webhook, payload, status, error, attempt) {
    try {
      await db.execute(
        `INSERT INTO webhook_deliveries
         (user_id, webhook_id, message_id, event, target_url, status_code, error_message, attempt)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)`,
        [
          webhook.user_id,
          webhook.id,
          payload.message_id || null,
          payload.event || 'message.event',
          webhook.target_url,
          status || null,
          error || null,
          attempt
        ]
      );
    } catch (deliveryError) {
      logger.warn({ error: deliveryError, userId: webhook.user_id }, 'Could not record webhook delivery');
    }
  }

  async function enqueueWebhookEvent(userId, event, payload, messageId = null) {
    try {
      const [rows] = await db.execute(
        'SELECT id, target_url, secret, secret_alt, enabled FROM webhooks WHERE user_id = ? AND enabled = 1 AND target_url IS NOT NULL LIMIT 1',
        [userId]
      );
      const webhook = rows[0];
      if (!webhook) {
        return null;
      }

      const eventId = payload?.event_id || `evt_${crypto.randomUUID()}`;
      const fullPayload = {
        event,
        event_id: eventId,
        user_id: Number(userId),
        ...payload,
        occurred_at: payload?.occurred_at || new Date().toISOString()
      };

      const payloadJson = JSON.stringify(fullPayload);
      const requestId = typeof payload?.request_id === 'string' ? payload.request_id : null;

      try {
        await db.execute(
          `INSERT INTO webhook_queue
           (event_id, user_id, webhook_id, event, request_id, payload, status)
           VALUES (?, ?, ?, ?, ?, ?, 'queued')
           ON DUPLICATE KEY UPDATE id = id`,
          [eventId, userId, webhook.id, event, requestId, payloadJson]
        );
      } catch (err) {
        if (err?.code !== 'ER_BAD_FIELD_ERROR' && err?.errno !== 1054) throw err;
        await db.execute(
          `INSERT INTO webhook_queue
           (event_id, user_id, webhook_id, event, payload, status)
           VALUES (?, ?, ?, ?, ?, 'queued')
           ON DUPLICATE KEY UPDATE id = id`,
          [eventId, userId, webhook.id, event, payloadJson]
        );
      }

      setImmediate(processWebhookQueueOnce);
      return eventId;
    } catch (error) {
      logger.warn({ error: error.message, userId, event }, 'Failed to enqueue webhook event');
      return null;
    }
  }

  // Fenced completion: only the claim owner may transition the job.
  // 0 rows = stale owner (lease expired/reclaimed): log + skip effects.
  async function fencedWebhookUpdate(job, setSql, params) {
    const owner = job.locked_by || workerId;
    const [result] = await db.execute(
      `UPDATE webhook_queue SET ${setSql} WHERE id = ? AND status = 'processing' AND locked_by = ?`,
      [...params, job.id, owner]
    );
    if (!result?.affectedRows) {
      logger.warn({ jobId: job.id, eventId: job.event_id, owner }, 'Stale webhook owner: completion fenced out, skipping side effects');
      return false;
    }
    return true;
  }

  async function deliverWebhookJob(job) {
    const [rows] = await db.execute(
      'SELECT * FROM webhooks WHERE user_id = ? AND enabled = 1 AND target_url IS NOT NULL LIMIT 1',
      [job.user_id]
    );
    const webhook = rows[0];
    if (!webhook) {
      return fencedWebhookUpdate(job, "status = 'failed', last_error = 'Webhook disabled or removed', locked_at = NULL, locked_by = NULL", []);
    }

    const payload = typeof job.payload === 'string' ? JSON.parse(job.payload) : job.payload;
    let bodyString = typeof job.payload === 'string' ? job.payload : JSON.stringify(job.payload);
    const isMetaFormat = webhook.format === 'meta';
    if (isMetaFormat) {
      // Transform the stored gateway payload into Meta entry[].changes[] shape.
      let displayPhone = '';
      try {
        const [sessionRows] = await db.execute(
          'SELECT phone FROM whatsapp_sessions WHERE user_id = ? LIMIT 1',
          [job.user_id]
        );
        displayPhone = sessionRows[0]?.phone ? `+${String(sessionRows[0].phone).replace(/\D/g, '')}` : '';
      } catch (_) {}
      const metaPayload = buildMetaWebhookPayload(job.event || payload.event, payload, {
        user_id: job.user_id,
        display_phone_number: displayPhone
      });
      if (metaPayload) {
        bodyString = JSON.stringify(metaPayload);
      }
    }

    // 1. SSRF Guard
    try {
      await assertSafeWebhookUrl(webhook.target_url);
    } catch (error) {
      const fenced = await fencedWebhookUpdate(job, "status = 'failed', last_error = ?, locked_at = NULL, locked_by = NULL", [error.message]);
      if (fenced) {
        await recordWebhookDelivery(webhook, payload, null, error.message, (job.attempts || 0) + 1);
        logger.warn({ error: error.message, userId: job.user_id }, 'Blocked unsafe webhook target');
      }
      return fenced;
    }

    // 2. Prepare headers & HMAC signatures
    const timestamp = Math.floor(Date.now() / 1000).toString();
    const headers = {
      'Content-Type': 'application/json',
      'X-WA-Hub-Event-Id': job.event_id,
      'X-WA-Hub-Timestamp': timestamp
    };

    if (webhook.secret) {
      const plainSecret = decryptCredential(webhook.secret);
      const sig = signWebhookPayload(plainSecret, timestamp, bodyString);
      headers['X-WA-Hub-Signature'] = sig;
      // Meta format: X-Hub-Signature-256 is HMAC over the raw body only.
      // Gateway format keeps the legacy timestamp-bound value for compat.
      headers['X-Hub-Signature-256'] = isMetaFormat
        ? metaWebhookSignature(plainSecret, bodyString)
        : `sha256=${sig}`;
    }

    // Secret rotation support: if secondary secret exists, sign with that too
    if (webhook.secret_alt) {
      const plainAltSecret = decryptCredential(webhook.secret_alt);
      const oldSig = signWebhookPayload(plainAltSecret, timestamp, bodyString);
      headers['X-WA-Hub-Signature-Old'] = oldSig;
    }

    const currentAttempt = (Number(job.attempts) || 0) + 1;

    // 3. Dispatch HTTP POST request
    let success = false;
    let statusCode = null;
    let deliveryError = null;

    try {
      const response = await fetchImpl(webhook.target_url, {
        method: 'POST',
        headers,
        body: bodyString,
        redirect: 'error',
        signal: AbortSignal.timeout(8000)
      });
      statusCode = response.status;
      if (response.ok) {
        success = true;
      } else {
        deliveryError = `HTTP ${response.status} ${response.statusText}`;
      }
    } catch (err) {
      deliveryError = err.message || 'Network error';
    }

    // 4. Fenced completion first; the delivery record is a side effect
    // only the claim owner may write.
    let fenced;
    if (success) {
      fenced = await fencedWebhookUpdate(job, "status = 'delivered', locked_at = NULL, locked_by = NULL, attempts = ?", [currentAttempt]);
      if (fenced) {
        logger.info({ eventId: job.event_id, userId: job.user_id, attempt: currentAttempt }, 'Webhook successfully delivered');
      }
    } else {
      const maxAttempts = Number(job.max_attempts) || 5;
      if (currentAttempt >= maxAttempts) {
        fenced = await fencedWebhookUpdate(job, "status = 'dead_letter', attempts = ?, last_error = ?, locked_at = NULL, locked_by = NULL", [currentAttempt, deliveryError]);
        if (fenced) {
          logger.warn({ eventId: job.event_id, userId: job.user_id, attempts: currentAttempt, error: deliveryError }, 'Webhook delivery reached terminal failure (dead letter)');
        }
      } else {
        const baseDelay = Math.min(300, 5 * Math.pow(2, currentAttempt - 1));
        const jitter = Math.floor(Math.random() * 5);
        const delaySeconds = baseDelay + jitter;

        fenced = await fencedWebhookUpdate(
          job,
          "status = 'queued', attempts = ?, last_error = ?, available_at = DATE_ADD(NOW(), INTERVAL ? SECOND), locked_at = NULL, locked_by = NULL",
          [currentAttempt, deliveryError, delaySeconds]
        );
        if (fenced) {
          logger.info({ eventId: job.event_id, userId: job.user_id, attempt: currentAttempt, nextRetrySeconds: delaySeconds }, 'Webhook delivery failed; scheduled retry');
        }
      }
    }
    if (fenced) {
      await recordWebhookDelivery(webhook, payload, statusCode, deliveryError, currentAttempt);
    }
    return fenced;
  }

  function stopWebhookDispatcher() {
    dispatcherStopped = true;
  }

  /** Wait for in-flight deliveries to finish (caller bounds time). */
  async function drainWebhooks() {
    while (activeWebhookWorkers > 0) {
      await new Promise((resolve) => setTimeout(resolve, 25));
    }
  }

  async function processWebhookQueueOnce() {
    if (dispatcherStopped || activeWebhookWorkers >= MAX_CONCURRENT_WEBHOOKS) {
      return;
    }

    const availableSlots = Math.max(1, Math.min(10, MAX_CONCURRENT_WEBHOOKS - activeWebhookWorkers));

    try {
      const now = Date.now();
      // Run dead letter / expired lease recovery at most once every 30 seconds
      if (now - lastWebhookCleanupAt > 30000) {
        lastWebhookCleanupAt = now;
        await db.execute(
          `UPDATE webhook_queue
           SET status = 'dead_letter', locked_at = NULL, locked_by = NULL,
               last_error = COALESCE(last_error, 'Webhook worker lease expired after final attempt.')
           WHERE status = 'processing'
             AND (locked_at IS NULL OR locked_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))
             AND attempts >= max_attempts`
        );

        await db.execute(
          `UPDATE webhook_queue
           SET status = 'queued', locked_at = NULL, locked_by = NULL,
               last_error = COALESCE(last_error, 'Webhook worker lease expired; returned to retry queue.')
           WHERE status = 'processing'
             AND (locked_at IS NULL OR locked_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))
             AND attempts < max_attempts`
        );
      }

      let jobs = [];
      const conn = await db.getConnection();
      try {
        await conn.beginTransaction();
        const [rows] = await conn.execute(
          `SELECT * FROM webhook_queue
           WHERE status = 'queued' AND available_at <= NOW()
           ORDER BY id ASC
           LIMIT ${availableSlots}
           FOR UPDATE SKIP LOCKED`
        );

        if (rows && rows.length > 0) {
          jobs = rows.map((row) => ({ ...row, locked_by: workerId, attempts: Number(row.attempts) || 0 }));
          const jobIds = jobs.map(j => j.id);
          const placeholders = jobIds.map(() => '?').join(',');
          await conn.execute(
            `UPDATE webhook_queue
             SET status = 'processing', locked_at = NOW(), locked_by = ?, attempts = attempts + 1
             WHERE id IN (${placeholders})`,
            [workerId, ...jobIds]
          );
        }
        await conn.commit();
      } catch (err) {
        try { await conn.rollback(); } catch (_) {}
        throw err;
      } finally {
        conn.release();
      }

      if (!jobs || jobs.length === 0) {
        return;
      }

      // Dispatch claimed jobs concurrently up to MAX_CONCURRENT_WEBHOOKS
      for (const job of jobs) {
        activeWebhookWorkers++;
        (async () => {
          try {
            await deliverWebhookJob(job);
          } catch (jobErr) {
            logger.error({ err: jobErr.message, jobId: job.id }, 'Error delivering webhook job');
          } finally {
            activeWebhookWorkers--;
            if (!dispatcherStopped) setImmediate(processWebhookQueueOnce);
          }
        })();
      }
    } catch (err) {
      logger.error({ err: err.message }, 'Webhook queue processor error');
    }
  }

  async function sendWebhook(userId, payload) {
    return enqueueWebhookEvent(userId, payload?.event || 'message.event', payload, payload?.message_id || null);
  }

  return {
    recordWebhookDelivery,
    enqueueWebhookEvent,
    deliverWebhookJob,
    processWebhookQueueOnce,
    stopWebhookDispatcher,
    drainWebhooks,
    activeWebhookCount: () => activeWebhookWorkers,
    sendWebhook,
  };
}
