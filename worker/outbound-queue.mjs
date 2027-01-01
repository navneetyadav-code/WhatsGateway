import { buildMetaContent } from './meta-content.mjs';
import { assistantRecipientIdentity, isAssistantReply, isPersonalAssistantExcluded } from './personal-assistant-exclusions.mjs';
import { existsSync, statSync } from 'fs';
import { shouldSkipQueuePacing } from './inbound-context.mjs';
import { isMissingSleepingColumnError } from './server-utils.mjs';
import { waitForSessionConnection, evictIdleSessions } from './session-helpers.mjs';

export function createOutboundQueue(deps) {
  const {
    db,
    logger,
    workerId,
    sessions,
    activeUserRunners,
    getSession,
    updateSessionRecord,
    startSession,
    destroySocket,
    resolveJidToPhone,
    normalizeRecipient,
    isRecipientSuppressedInDb,
    verifyRecipientLookup,
    generateDeterministicMessageId,
    storeBaileysMessage,
    sendWebhook,
    safelyCleanupAttachment,
    cleanupExpiredLeases,
    claimNextMessage,
    sendDelayMs = 2500,
    queuePollActiveMs = 1000,
    queuePollIdleMs = 5000,
    getSupportsSleepingColumn = () => true,
    setSupportsSleepingColumn = () => {},
    // Global runner cap (Phase 5): per-user runners are unbounded
    // today, so 100 tenants with due work spawn 100 concurrent
    // claim/send loops against a 10-connection pool. FIFO semaphore
    // bounds concurrency; per-user pacing (sendDelayMs) is unchanged
    // and remains the anti-ban ceiling per tenant.
    maxConcurrentRunners = 50,
  } = deps;
  const runnerCap = Math.max(1, Math.min(200, Math.floor(Number(maxConcurrentRunners) || 50)));
  let runnersActive = 0;
  const runnerWaiters = [];
  function acquireRunnerSlot() {
    if (runnersActive < runnerCap) {
      runnersActive += 1;
      return Promise.resolve();
    }
    return new Promise((resolve) => runnerWaiters.push(resolve));
  }
  function releaseRunnerSlot() {
    const next = runnerWaiters.shift();
    if (next) {
      next(); // hand the slot directly to the oldest waiter (FIFO)
    } else {
      runnersActive = Math.max(0, runnersActive - 1);
    }
  }

  let currentQueuePollMs = queuePollIdleMs;
  let queuePollTimer = null;
  let pollerStopped = false;

  function scheduleNextQueuePoll(delayMs = null) {
    if (pollerStopped) return;
    if (queuePollTimer) {
      clearTimeout(queuePollTimer);
      queuePollTimer = null;
    }
    const delay = (delayMs !== null && delayMs !== undefined) ? delayMs : currentQueuePollMs;
    queuePollTimer = setTimeout(async () => {
      try {
        await processQueueOnce();
      } catch (err) {
        logger.error({ err: err.message }, 'Scheduled queue poll failed');
      } finally {
        scheduleNextQueuePoll();
      }
    }, delay);
    if (typeof queuePollTimer.unref === 'function') {
      queuePollTimer.unref();
    }
  }

  function stopQueuePoller() {
    pollerStopped = true;
    if (queuePollTimer) {
      clearTimeout(queuePollTimer);
      queuePollTimer = null;
    }
  }

  /** Wait for active per-user runners to finish (caller bounds time). */
  async function drainQueueRunners() {
    while (activeUserRunners.size > 0) {
      await Promise.allSettled([...activeUserRunners.values()]);
    }
  }

  function wakeQueuePoller(userId = null) {
    if (pollerStopped) return;
    currentQueuePollMs = queuePollActiveMs;
    scheduleNextQueuePoll(0);
    if (userId) {
      triggerUserQueue(String(userId));
    } else {
      setImmediate(processQueueOnce);
    }
  }

  // Queue fencing: a completion only lands while this worker still owns
  // the claim (status='processing' AND locked_by=owner). A stale owner
  // (lease expired, another worker reclaimed) gets 0 rows, logs, and
  // skips every side effect so it cannot double-log/double-webhook.
  function claimOwner(message) {
    return message?.locked_by || workerId;
  }

  // Phase 5: completion DB writes (queue row + message log + chat
  // status) commit or roll back together; the webhook is emitted
  // only AFTER commit so consumers never see message.sent/failed for
  // a completion that rolled back. Falls back to plain db.execute
  // for test doubles without getConnection.
  async function runCompletionTx(fn) {
    if (typeof db.getConnection !== 'function') {
      return fn(db);
    }
    const conn = await db.getConnection();
    try {
      await conn.beginTransaction();
      const result = await fn(conn);
      await conn.commit();
      return result;
    } catch (err) {
      try { await conn.rollback(); } catch (_) {}
      throw err;
    } finally {
      conn.release();
    }
  }

  async function markMessageSent(message, result, normalizedTo) {
    const owner = claimOwner(message);
    const response = JSON.stringify({ ok: true, messageId: result?.key?.id || null, normalizedTo });
    const outcome = await runCompletionTx(async (tx) => {
      const [updateResult] = await tx.execute(
        `UPDATE message_queue
         SET status = 'sent', normalized_recipient = ?, sent_at = NOW(),
             provider_message_id = COALESCE(?, provider_message_id),
             provider_response = ?, error_message = NULL, locked_at = NULL, locked_by = NULL
         WHERE id = ? AND status = 'processing' AND locked_by = ?`,
        [normalizedTo, result?.key?.id || null, response, message.id, owner]
      );
      let fenced = Boolean(updateResult?.affectedRows);
      let receiptAdvanced = false;
      if (!fenced) {
        // Receipt race: a delivery/read receipt may have advanced the row
        // past 'processing' while we still own the lock. Fill provider
        // fields and clear the lock without downgrading the status.
        const [receiptResult] = await tx.execute(
          `UPDATE message_queue
           SET provider_message_id = COALESCE(provider_message_id, ?),
               sent_at = COALESCE(sent_at, NOW()),
               normalized_recipient = COALESCE(normalized_recipient, ?),
               locked_at = NULL, locked_by = NULL
           WHERE id = ? AND status IN ('delivered', 'read') AND locked_by = ?`,
          [result?.key?.id || null, normalizedTo, message.id, owner]
        ).catch(() => [{ affectedRows: 0 }]);
        receiptAdvanced = Boolean(receiptResult?.affectedRows);
        fenced = receiptAdvanced;
      }
      if (!fenced) {
        return { fenced: false, receiptAdvanced };
      }
      if (!receiptAdvanced) {
        // A receipt-advanced row already emitted message.delivered/read;
        // re-emitting message.sent (or a second log row) would duplicate.
        await tx.execute(
          `INSERT INTO message_logs (user_id, recipient, message_preview, status, provider_response)
           VALUES (?, ?, ?, 'sent', ?)`,
          [message.user_id, normalizedTo, String(message.body).slice(0, 255), response]
        );
      }
      try {
        const payload = message.payload ? (typeof message.payload === 'string' ? JSON.parse(message.payload) : message.payload) : null;
        if (payload?.chat_message_id && result?.key?.id) {
          await tx.execute(
            'UPDATE chat_messages SET wa_message_id = ?, status = CASE WHEN status IN ("delivered", "read") THEN status ELSE "sent" END WHERE id = ? AND user_id = ?',
            [result.key.id, payload.chat_message_id, message.user_id]
          );
        }
      } catch (_) {}
      return { fenced: true, receiptAdvanced };
    });
    if (!outcome.fenced) {
      logger.warn({ messageId: message.id, owner }, 'Stale queue owner: sent completion fenced out, skipping side effects');
      return false;
    }
    if (!outcome.receiptAdvanced) {
      await sendWebhook(message.user_id, {
        event_id: `evt_sent_${message.id}`,
        event: 'message.sent',
        message_id: message.id,
        to: normalizedTo,
        provider_message_id: result?.key?.id || null
      });
    }
    try {
      const payload = message.payload ? (typeof message.payload === 'string' ? JSON.parse(message.payload) : message.payload) : null;
      await safelyCleanupAttachment(message, payload);
    } catch (_) {}
    return true;
  }

  async function markMessageFailed(message, error, normalizedTo = null, isUncertain = false) {
    const attempts = Number(message.attempts) || 1;
    const maxAttempts = Number(message.max_attempts) || 3;
    const errString = String(error || '');
    const isPermanent = errString.includes('not registered') ||
      errString.includes('Invalid recipient') ||
      errString.includes('opted out') ||
      errString.includes('Personal assistant exclusion') ||
      errString.includes('missing from storage');
    const finalFail = isPermanent || attempts >= maxAttempts;
    const nextStatus = finalFail ? 'failed' : 'queued';
    const baseDelay = Math.min(300, 5 * Math.pow(2, Math.max(0, attempts - 1)));
    const jitter = Math.floor(Math.random() * 5);
    const delay = baseDelay + jitter;

    const statusNote = isUncertain
      ? `Uncertain outcome (attempt ${attempts}/${maxAttempts}): ${error}. Idempotent retry scheduled in ${delay}s.`
      : error;

    const owner = claimOwner(message);
    const outcome = await runCompletionTx(async (tx) => {
      const [failResult] = await tx.execute(
        `UPDATE message_queue
         SET status = ?, normalized_recipient = COALESCE(?, normalized_recipient), error_message = ?,
             available_at = DATE_ADD(NOW(), INTERVAL ? SECOND), locked_at = NULL, locked_by = NULL
         WHERE id = ? AND status = 'processing' AND locked_by = ?`,
        [nextStatus, normalizedTo, statusNote, delay, message.id, owner]
      );
      if (!failResult?.affectedRows) {
        return { fenced: false };
      }
      if (finalFail) {
        await tx.execute(
          `INSERT INTO message_logs (user_id, recipient, message_preview, status, error_message)
           VALUES (?, ?, ?, 'failed', ?)`,
          [message.user_id, normalizedTo || message.recipient, String(message.body).slice(0, 255), error]
        );
        try {
          const payload = message.payload ? (typeof message.payload === 'string' ? JSON.parse(message.payload) : message.payload) : null;
          if (payload?.chat_message_id) {
            await tx.execute(
              'UPDATE chat_messages SET status = "failed" WHERE id = ? AND user_id = ?',
              [payload.chat_message_id, message.user_id]
            );
          }
        } catch (_) {}
      }
      return { fenced: true };
    });
    if (!outcome.fenced) {
      logger.warn({ messageId: message.id, owner }, 'Stale queue owner: failure completion fenced out, skipping side effects');
      return false;
    }
    if (finalFail) {
      await sendWebhook(message.user_id, {
        event_id: `evt_failed_${message.id}`,
        event: 'message.failed',
        message_id: message.id,
        to: normalizedTo || message.recipient,
        error
      });
      try {
        const payload = message.payload ? (typeof message.payload === 'string' ? JSON.parse(message.payload) : message.payload) : null;
        await safelyCleanupAttachment(message, payload);
      } catch (_) {}
    }
    return true;
  }

  async function sendQueuedMessage(message) {
    let payload = null;
    if (message.payload) {
      try {
        payload = typeof message.payload === 'string' ? JSON.parse(message.payload) : message.payload;
      } catch (_) {}
    }

    const currentSession = getSession(String(message.user_id));
    currentSession.lastActivityAt = Date.now();

    if (getSupportsSleepingColumn()) {
      try {
        const [sessionRows] = await db.execute(
          'SELECT sleeping, auto_sleep_enabled, auto_sleep_timeout_seconds FROM whatsapp_sessions WHERE user_id = ? LIMIT 1',
          [message.user_id]
        );
        if (sessionRows[0]) {
          if (Number(sessionRows[0].sleeping) === 1) currentSession.sleeping = true;
          if (sessionRows[0].auto_sleep_enabled !== undefined && sessionRows[0].auto_sleep_enabled !== null) {
            currentSession.autoSleepEnabled = Number(sessionRows[0].auto_sleep_enabled) === 1;
          }
          if (sessionRows[0].auto_sleep_timeout_seconds) {
            currentSession.autoSleepTimeoutSeconds = Number(sessionRows[0].auto_sleep_timeout_seconds);
          }
        }
      } catch (error) {
        if (isMissingSleepingColumnError(error)) {
          setSupportsSleepingColumn(false);
        } else {
          throw error;
        }
      }
    }

    const isApiSend = payload?.source === 'api' || payload?.source === 'meta_compat_api';
    const wasAsleep = Boolean(currentSession.sleeping || currentSession.wasSleeping || isApiSend);

    if (currentSession.sleeping) {
      currentSession.wasSleeping = true;
      currentSession.sleeping = false;
      currentSession.lastActivityAt = Date.now();
      await updateSessionRecord(currentSession.userId, currentSession);
      logger.info(`Auto-waking session for user ${currentSession.userId} to process message.`);
    }

    const session = await startSession(String(message.user_id));

    if (session.state === 'connecting') {
      await waitForSessionConnection(session, 6000);
    }

    if (session.state !== 'connected' || !session.sock) {
      logger.info(`Session for user ${message.user_id} is not connected (state: ${session.state}). Pausing message until device connects.`);
      await db.execute(
        `UPDATE message_queue
         SET status = 'queued',
             locked_at = NULL,
             locked_by = NULL,
             attempts = LEAST(attempts, 1),
             error_message = 'Paused: Waiting for WhatsApp device to be connected.',
             available_at = DATE_ADD(NOW(), INTERVAL 45 SECOND)
         WHERE id = ? AND status = 'processing' AND locked_by = ?`,
        [message.id, claimOwner(message)]
      );
      return;
    }

    session.lastActivityAt = Date.now();
    if (wasAsleep) {
      session.wasSleeping = true;
    }

    const [cancelCheck] = await db.execute('SELECT status FROM message_queue WHERE id = ? LIMIT 1', [message.id]);
    if (cancelCheck && cancelCheck[0]?.status === 'cancelled') {
      logger.info({ messageId: message.id }, 'Message was cancelled while awaiting dispatch; aborting send.');
      return;
    }

    const assistantReply = isAssistantReply(message, payload);
    const targetRecipient = await resolveJidToPhone(
      message.user_id, message.recipient, session, { preserveInternational: assistantReply }
    );
    const assistantPhone = assistantReply
      ? (assistantRecipientIdentity(message.recipient, targetRecipient).phone
        || assistantRecipientIdentity(message.recipient, message.normalized_recipient).phone)
      : null;
    // Keep an authoritative international number qualified as a PN JID, so
    // normalizeRecipient cannot prepend the default country code a second time.
    const recipientInput = assistantPhone
      ? `${assistantPhone}@s.whatsapp.net`
      : (targetRecipient || message.recipient);
    const recipient = normalizeRecipient(recipientInput);
    if (!recipient.jid) {
      await markMessageFailed(message, 'Invalid recipient. Use an international number or a 10-digit Indian mobile number.', recipient.normalizedTo);
      return;
    }

    const allowSuppressedConfirmation =
      (message.api_key_id === null || message.api_key_id === undefined) &&
      payload?.source === 'opt_out_confirmation' &&
      payload?.allow_suppressed_confirmation === true;
    const isSuppressed = allowSuppressedConfirmation
      ? false
      : await isRecipientSuppressedInDb(message.user_id, recipient.normalizedTo);
    if (isSuppressed) {
      logger.warn({ userId: message.user_id, recipient: recipient.normalizedTo }, 'Recipient is suppressed or opted out; cancelling message.');
      await markMessageFailed(message, 'Recipient opted out or suppressed.', recipient.normalizedTo);
      return;
    }

    const isExcludedAssistantReply = () => assistantReply &&
      isPersonalAssistantExcluded(db, message.user_id, message.recipient, assistantPhone);
    if (await isExcludedAssistantReply()) {
      await markMessageFailed(message, 'Personal assistant exclusion: automated reply blocked.', recipient.normalizedTo);
      return;
    }

    const skipPacing = await shouldSkipQueuePacing(db, message, payload, recipient.normalizedTo);
    if (!skipPacing) {
      await new Promise((resolve) => setTimeout(resolve, sendDelayMs));
    }

    if (!recipient.isGroup && !recipient.isLid && typeof session.sock.onWhatsApp === 'function') {
      const verified = await verifyRecipientLookup(session.sock, recipient.jid, recipient.normalizedTo);
      if (!verified.exists && !verified.transientError) {
        await markMessageFailed(message, `The number ${recipient.normalizedTo} is not registered on WhatsApp.`, recipient.normalizedTo);
        return;
      }
      if (verified.jid) {
        recipient.jid = verified.jid;
      }

      const isHumanized = Boolean(payload?.humanize);
      const isAudio = Boolean(payload?.media_url && String(payload.media_url).match(/\.(mp3|ogg|wav)$/i));

      if (isHumanized && typeof session.sock.sendPresenceUpdate === 'function') {
        const presenceStatus = isAudio ? 'recording' : 'composing';
        try {
          await session.sock.sendPresenceUpdate('available');
          await session.sock.sendPresenceUpdate(presenceStatus, recipient.jid);
          const delayMs = Math.floor(Math.random() * 3000) + 2000;
          await new Promise(resolve => setTimeout(resolve, delayMs));
          await session.sock.sendPresenceUpdate('paused', recipient.jid);
        } catch (err) {
          logger.warn({ err }, 'Failed to send presence update, continuing anyway.');
        }
      }
    }

    const attachment = payload?.attachment;
    let outgoingMessage;

    const metaContent = buildMetaContent(payload, recipient.jid);
    if (metaContent) {
      outgoingMessage = metaContent;
    } else if (attachment?.path) {
      if (!existsSync(attachment.path)) {
        await markMessageFailed(message, 'Attachment file is missing from storage.', recipient.normalizedTo);
        return;
      }

      const attachmentType = String(attachment.type || message.message_type || 'document');
      const hasCaption = String(message.body || '').trim() !== '';
      const commonMedia = {
        mimetype: attachment.mime || undefined,
        fileName: attachment.name || undefined
      };
      if (hasCaption) {
        commonMedia.caption = String(message.body || '');
      }

      const fileStats = statSync(attachment.path);
      if (!fileStats.isFile()) {
        await markMessageFailed(message, 'Attachment path is invalid.', recipient.normalizedTo);
        return;
      }

      if (attachmentType === 'image') {
        outgoingMessage = { image: { url: attachment.path }, ...commonMedia };
      } else if (attachmentType === 'video') {
        outgoingMessage = { video: { url: attachment.path }, ...commonMedia };
      } else if (attachmentType === 'sticker') {
        outgoingMessage = { sticker: { url: attachment.path }, mimetype: attachment.mime || 'image/webp' };
      } else if (attachmentType === 'audio') {
        outgoingMessage = {
          audio: { url: attachment.path },
          mimetype: attachment.mime || 'audio/mp4',
          ptt: Boolean(payload?.ptt || attachment.ptt)
        };
      } else {
        outgoingMessage = { document: { url: attachment.path }, ...commonMedia };
      }
    } else {
      outgoingMessage = { text: String(message.body) };
    }

    if (!session.sock) {
      throw new Error('WhatsApp connection lost during humanized delay.');
    }

    const [currentQueueStatus] = await db.execute(
      'SELECT status, provider_message_id, delivered_at, read_at FROM message_queue WHERE id = ? LIMIT 1',
      [message.id]
    );
    if (currentQueueStatus[0] && currentQueueStatus[0].status === 'cancelled') {
      logger.info({ messageId: message.id }, 'Message was cancelled during pacing/humanize delay; aborting send.');
      return;
    }
    if (currentQueueStatus[0] && ['sent', 'delivered', 'read'].includes(currentQueueStatus[0].status)) {
      logger.info({ messageId: message.id, status: currentQueueStatus[0].status }, 'Message already confirmed via async receipt reconciliation; skipping redundant resend.');
      return;
    }

    let clientMessageId = message.provider_message_id || currentQueueStatus[0]?.provider_message_id;
    if (!clientMessageId) {
      clientMessageId = generateDeterministicMessageId(message.id);
      message.provider_message_id = clientMessageId;
      try {
        await db.execute(
          "UPDATE message_queue SET provider_message_id = ? WHERE id = ? AND provider_message_id IS NULL AND status = 'processing' AND locked_by = ?",
          [clientMessageId, message.id, claimOwner(message)]
        );
      } catch (_) {}
    }

    session.activeOperations = (session.activeOperations || 0) + 1;
    session.lastActivityAt = Date.now();
    let result;
    try {
      const sendOptions = { messageId: clientMessageId };
      if (payload?.context_message_id) {
        try {
          const [quotedRows] = await db.execute(
            'SELECT remote_jid, message_id, from_me, participant, message_data FROM baileys_message_store WHERE user_id = ? AND message_id = ? LIMIT 1',
            [message.user_id, String(payload.context_message_id)]
          );
          if (quotedRows[0]) {
            const quotedMessage = typeof quotedRows[0].message_data === 'string'
              ? JSON.parse(quotedRows[0].message_data) : quotedRows[0].message_data;
            sendOptions.quoted = {
              key: {
                remoteJid: quotedRows[0].remote_jid,
                id: quotedRows[0].message_id,
                fromMe: Boolean(quotedRows[0].from_me),
                ...(quotedRows[0].participant ? { participant: quotedRows[0].participant } : {})
              },
              message: quotedMessage
            };
          }
        } catch (_) {}
      }
      if (await isExcludedAssistantReply()) {
        await markMessageFailed(message, 'Personal assistant exclusion: automated reply blocked.', recipient.normalizedTo);
        return;
      }
      result = await session.sock.sendMessage(recipient.jid, outgoingMessage, sendOptions);
      if (result?.key?.id && result?.message) {
        await storeBaileysMessage(message.user_id, recipient.jid, result.key.id, true, null, result.message);
      }
    } finally {
      session.activeOperations = Math.max(0, (session.activeOperations || 1) - 1);
      session.lastActivityAt = Date.now();
    }
    await markMessageSent(message, result, recipient.normalizedTo);
  }

  function triggerUserQueue(userId) {
    if (!userId) return;
    const uid = String(userId);
    if (activeUserRunners.has(uid)) {
      return activeUserRunners.get(uid);
    }

    const runnerPromise = (async () => {
      await acquireRunnerSlot();
      try {
        await runUserQueue(uid);
      } catch (err) {
        logger.error({ err: err.message, userId: uid }, 'User queue runner encountered an error');
      } finally {
        releaseRunnerSlot();
        activeUserRunners.delete(uid);
      }
    })();

    activeUserRunners.set(uid, runnerPromise);
    return runnerPromise;
  }

  async function runUserQueue(userId) {
    const uid = String(userId);
    const session = getSession(uid);

    while (true) {
      if (session.state === 'disconnected' || session.state === 'error') {
        logger.info({ userId: uid, state: session.state }, 'Stopping queue runner: session is disconnected or in error');
        break;
      }

      const message = await claimNextMessage(uid);
      if (!message) {
        break;
      }

      try {
        await sendQueuedMessage(message);
      } catch (error) {
        const isUncertain = error.code === 'ECONNRESET' || error.message?.includes('socket') || error.message?.includes('timeout');
        await markMessageFailed(message, error.message, null, isUncertain);
        if (isUncertain || session.state !== 'connected') {
          break;
        }
      }
    }
  }

  async function processQueueOnce() {
    await cleanupExpiredLeases();
    // Bound the sessions Map: drop idle disconnected shells (Phase 5).
    evictIdleSessions(sessions, { activeUserRunners });

    let hasPending = false;
    try {
      const [rows] = await db.execute(
        // GROUP BY + MIN(available_at) is semantically identical to
        // DISTINCT user_id ... available_at <= NOW() and walks the
        // (status,user_id,available_at) index per user group instead
        // of scanning every due row into a temporary (Phase 5).
        `SELECT user_id FROM message_queue
         WHERE status = 'queued'
         GROUP BY user_id
         HAVING MIN(available_at) <= NOW()`
      );

      if (rows && rows.length > 0) {
        hasPending = true;
        for (const row of rows) {
          triggerUserQueue(String(row.user_id));
        }
      }
    } catch (error) {
      logger.error({ error: error.message }, 'Failed to scan users with pending queue');
    }

    if (hasPending || activeUserRunners.size > 0) {
      currentQueuePollMs = queuePollActiveMs;
    } else {
      currentQueuePollMs = queuePollIdleMs;
    }

    const now = Date.now();
    // Idle-expired candidates first (same in-memory filters and expiry
    // check as the old per-session loop), then the two DB checks below are
    // batched per chunk of candidate user ids instead of 2 SELECTs per
    // session on every poll.
    const idleCandidates = [];
    for (const session of sessions.values()) {
      if (!session.autoSleepEnabled) {
        continue;
      }
      if (session.state !== 'connected' || !session.sock || session.sleeping) {
        continue;
      }
      if ((session.activeOperations || 0) > 0) {
        continue;
      }
      if (activeUserRunners.has(String(session.userId))) {
        continue;
      }

      const timeoutSeconds = Math.max(15, Math.min(86400, Number(session.autoSleepTimeoutSeconds) || 60));
      const timeoutMs = timeoutSeconds * 1000;
      const lastActivity = session.lastActivityAt || now;

      if (now - lastActivity >= timeoutMs) {
        idleCandidates.push({ session, timeoutSeconds });
      }
    }

    const applyDbSleepSettings = (session, dbRow) => {
      if (!dbRow) return;
      if (dbRow.auto_sleep_enabled !== undefined && dbRow.auto_sleep_enabled !== null) {
        session.autoSleepEnabled = Number(dbRow.auto_sleep_enabled) === 1;
      }
      if (dbRow.auto_sleep_timeout_seconds) {
        session.autoSleepTimeoutSeconds = Math.max(15, Math.min(86400, Number(dbRow.auto_sleep_timeout_seconds) || 60));
      }
    };

    const SLEEP_CHECK_CHUNK = 100; // candidate user ids per IN list
    for (let i = 0; i < idleCandidates.length; i += SLEEP_CHECK_CHUNK) {
      const chunk = idleCandidates.slice(i, i + SLEEP_CHECK_CHUNK);
      const chunkUserIds = chunk.map(({ session }) => session.userId);
      const inPlaceholders = chunkUserIds.map(() => '?').join(', ');

      // Refresh auto-sleep settings from DB (a settings change made while
      // the session was idle must be honoured before sleeping it). If the
      // batched read fails, fall back to the old per-session read, whose
      // own failure leaves the in-memory settings in place.
      let settingsByUserId = null;
      try {
        const [dbRows] = await db.execute(
          `SELECT user_id, auto_sleep_enabled, auto_sleep_timeout_seconds FROM whatsapp_sessions WHERE user_id IN (${inPlaceholders})`,
          chunkUserIds
        );
        settingsByUserId = new Map((dbRows || []).map((row) => [String(row.user_id), row]));
      } catch (_) {
        settingsByUserId = null;
      }
      for (const { session } of chunk) {
        if (settingsByUserId) {
          applyDbSleepSettings(session, settingsByUserId.get(String(session.userId)));
        } else {
          try {
            const [dbRows] = await db.execute(
              'SELECT auto_sleep_enabled, auto_sleep_timeout_seconds FROM whatsapp_sessions WHERE user_id = ? LIMIT 1',
              [session.userId]
            );
            applyDbSleepSettings(session, dbRows && dbRows[0]);
          } catch (_) {}
        }
      }

      // Active-queue check for the candidates still enabled after the
      // settings refresh. If the batched read fails, the apply loop below
      // falls back to the old per-session check (whose failure propagates
      // out of the poll, as before).
      const enabledChunk = chunk.filter(({ session }) => session.autoSleepEnabled);
      let activeQueueUserIds = null;
      if (enabledChunk.length > 0) {
        try {
          const enabledIds = enabledChunk.map(({ session }) => session.userId);
          const [activeRows] = await db.execute(
            `SELECT DISTINCT user_id FROM message_queue WHERE user_id IN (${enabledIds.map(() => '?').join(', ')}) AND status IN ('queued', 'processing') AND available_at <= NOW()`,
            enabledIds
          );
          activeQueueUserIds = new Set((activeRows || []).map((row) => String(row.user_id)));
        } catch (_) {
          activeQueueUserIds = null;
        }
      }

      for (const { session, timeoutSeconds } of chunk) {
        if (!session.autoSleepEnabled) {
          continue;
        }

        let hasActiveQueue;
        if (activeQueueUserIds) {
          hasActiveQueue = activeQueueUserIds.has(String(session.userId));
        } else {
          const [activeQueue] = await db.execute(
            `SELECT id FROM message_queue WHERE user_id = ? AND status IN ('queued', 'processing') AND available_at <= NOW() LIMIT 1`,
            [session.userId]
          );
          hasActiveQueue = Boolean(activeQueue && activeQueue.length > 0);
        }
        if (hasActiveQueue) {
          session.lastActivityAt = now;
          continue;
        }

        logger.info(`Session for user ${session.userId} reached idle timeout of ${timeoutSeconds}s without activity. Entering auto-sleep.`);
        session.wasSleeping = false;
        session.sleeping = true;
        session.qr = null;
        session.hasQr = false;
        session.error = null;
        destroySocket(session);
        session.state = session.phone ? 'connected' : 'idle';
        await updateSessionRecord(session.userId, session);
      }
    }
  }

  return {
    scheduleNextQueuePoll,
    stopQueuePoller,
    drainQueueRunners,
    activeRunnerCount: () => activeUserRunners.size,
    runnerStats: () => ({ cap: runnerCap, active: runnersActive, waiting: runnerWaiters.length }),
    wakeQueuePoller,
    sendQueuedMessage,
    markMessageSent,
    markMessageFailed,
    triggerUserQueue,
    runUserQueue,
    processQueueOnce,
    getCurrentQueuePollMs: () => currentQueuePollMs,
  };
}
