import { join } from 'path';
import { monitorEventLoopDelay } from 'perf_hooks';
import { BOT_SUPERIOR_PRIORITY } from './queue-priority.mjs';
import { publicSession, emptySession } from './session-helpers.mjs';
import {
  clearAuthState,
  backupSessionToDb,
  restoreSessionFromDb,
  clearSessionFromDb,
  hasRegisteredDbAuth,
  validateLocalAuthDir,
} from './auth-state-sync.mjs';

// Keep identical to public/api/health.php (parity test enforces).
export const REQUIRED_TABLES = [
  'users', 'api_keys', 'api_request_logs', 'contacts',
  'login_attempts', 'message_logs', 'message_queue', 'password_resets',
  'webhooks', 'webhook_queue', 'webhook_deliveries', 'whatsapp_sessions',
  'whatsapp_auth_keys', 'chat_conversations', 'chat_messages',
  'ai_email_rules', 'ai_email_rule_audit_log', 'ai_email_rule_eval_state',
  'api_idempotency_keys', 'meta_templates'
];

let healthCache = null;

// Phase 7: event-loop delay histogram for /metrics (internal, token-gated
// by the server middleware; only /health is exempt there).
const eventLoopDelay = monitorEventLoopDelay({ resolution: 20 });
eventLoopDelay.enable();

export function workerRuntimeMetrics(sessions) {
  const mem = process.memoryUsage();
  let sessionCount = 0;
  let connectedCount = 0;
  try {
    const values = sessions && typeof sessions.values === 'function' ? [...sessions.values()] : [];
    sessionCount = values.length;
    connectedCount = values.filter((s) => s && s.state === 'connected').length;
  } catch { /* metrics are best-effort */ }
  return {
    uptime_seconds: Math.floor(process.uptime()),
    rss_bytes: mem.rss,
    heap_used_bytes: mem.heapUsed,
    heap_total_bytes: mem.heapTotal,
    external_bytes: mem.external,
    sessions: sessionCount,
    sessions_connected: connectedCount,
    event_loop_delay_ms: {
      mean: Math.round((eventLoopDelay.mean / 1e6) * 100) / 100,
      p95: Math.round((eventLoopDelay.percentile(95) / 1e6) * 100) / 100,
      max: Math.round((eventLoopDelay.max / 1e6) * 100) / 100,
    },
    version: process.env.APP_VERSION || 'dev',
    build_sha: process.env.BUILD_SHA || '',
  };
}
const HEALTH_CACHE_MS = 60_000;

export function resetHealthCacheForTests() {
  healthCache = null;
}

export async function checkDatabaseHealth(db, safeErrorMessage, { nowMs = Date.now(), useCache = true } = {}) {
  if (useCache && healthCache && nowMs - healthCache.at < HEALTH_CACHE_MS) {
    return healthCache.value;
  }
  let value;
  try {
    const connection = await db.getConnection();
    try {
      await connection.query('SELECT 1');
      const [rows] = await connection.query(
        'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
      );
      const found = new Set(rows.map((row) => row.TABLE_NAME || row.table_name));
      const missing = REQUIRED_TABLES.filter((table) => !found.has(table));

      let schemaVersion = null;
      if (found.has('schema_migrations')) {
        try {
          const [versionRows] = await connection.query(
            'SELECT version FROM schema_migrations ORDER BY version DESC LIMIT 1'
          );
          schemaVersion = versionRows?.[0]?.version ?? null;
        } catch { schemaVersion = null; }
      }

      // Global operational counts only (no tenant data), cached with
      // the schema check so probes cannot amplify into table scans.
      const queues = { message: {}, webhook: {} };
      try {
        const [messageRows] = await connection.query(
          "SELECT status, COUNT(*) AS total FROM message_queue WHERE status IN ('queued','processing','failed') GROUP BY status"
        );
        for (const row of messageRows || []) queues.message[row.status] = Number(row.total) || 0;
        const [webhookRows] = await connection.query(
          "SELECT status, COUNT(*) AS total FROM webhook_queue WHERE status IN ('queued','processing','dead_letter') GROUP BY status"
        );
        for (const row of webhookRows || []) queues.webhook[row.status] = Number(row.total) || 0;
      } catch { /* counts are best-effort health detail */ }

      value = {
        connected: true,
        schema_ready: missing.length === 0,
        missing_tables: process.env.APP_ENV === 'production' ? [] : missing,
        missing_table_count: missing.length,
        schema_version: schemaVersion,
        queues,
      };
    } finally {
      connection.release();
    }
  } catch (error) {
    value = { connected: false, schema_ready: false, missing_tables: [], missing_table_count: 0, schema_version: null, queues: { message: {}, webhook: {} }, error: safeErrorMessage(error) };
  }
  if (useCache) healthCache = { at: nowMs, value };
  return value;
}

const GROUP_UPSERT_CHUNK = 50; // rows per INSERT: 9 params/row = <= 450 params

function groupUpsertParams(userId, g) {
  return [
    userId,
    g.id,
    g.subject,
    g.participants_count,
    g.is_admin ? 1 : 0,
    g.announce ? 1 : 0,
    g.desc || null,
    g.profile_picture || null,
    g.creation ? new Date(g.creation) : null
  ];
}

const GROUP_UPSERT_ON_DUPLICATE = `ON DUPLICATE KEY UPDATE
               subject = VALUES(subject),
               participants_count = VALUES(participants_count),
               is_admin = VALUES(is_admin),
               announce = VALUES(announce),
               description = VALUES(description),
               profile_picture = VALUES(profile_picture),
               last_synced_at = NOW()`;

/**
 * Persists the fetched-groups cache for one user: stale-row delete
 * (chunked IN, bounded params) plus chunked multi-row upserts instead of
 * one INSERT per group.
 *
 * Partial failure matches the old per-group loop: groups are applied in
 * input order, and if a chunk statement fails its rows are retried one by
 * one in order, stopping (and rethrowing) at the first row that fails —
 * so rows before the failure persist, the failing row and everything
 * after it do not, exactly as the sequential loop behaved. The caller
 * logs the failure and still returns the live groups.
 */
export async function persistGroupsCache(db, userId, groups) {
  const fetchedJids = groups.map((g) => g.id).filter(Boolean);
  if (fetchedJids.length === 0) {
    await db.execute('DELETE FROM whatsapp_groups WHERE user_id = ?', [userId]);
  } else {
    // Stale delete without an unbounded NOT IN list (Phase 5): fetch
    // existing jids, diff in JS, delete stale rows in 400-jid chunks
    // (<=401 bound params per statement at any group count).
    const [existingRows] = await db.execute(
      'SELECT group_jid FROM whatsapp_groups WHERE user_id = ?',
      [userId]
    );
    const keep = new Set(fetchedJids);
    const staleJids = (existingRows || [])
      .map((r) => r.group_jid)
      .filter((jid) => jid && !keep.has(jid));
    for (let i = 0; i < staleJids.length; i += 400) {
      const chunk = staleJids.slice(i, i + 400);
      const placeholders = chunk.map(() => '?').join(',');
      await db.execute(
        `DELETE FROM whatsapp_groups WHERE user_id = ? AND group_jid IN (${placeholders})`,
        [userId, ...chunk]
      );
    }
  }

  for (let i = 0; i < groups.length; i += GROUP_UPSERT_CHUNK) {
    const chunk = groups.slice(i, i + GROUP_UPSERT_CHUNK);
    try {
      const valuesSql = chunk.map(() => '(?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())').join(', ');
      await db.execute(
        `INSERT INTO whatsapp_groups (user_id, group_jid, subject, participants_count, is_admin, announce, description, profile_picture, created_time, last_synced_at)
             VALUES ${valuesSql}
             ${GROUP_UPSERT_ON_DUPLICATE}`,
        chunk.flatMap((g) => groupUpsertParams(userId, g))
      );
    } catch (chunkErr) {
      for (const g of chunk) {
        await db.execute(
          `INSERT INTO whatsapp_groups (user_id, group_jid, subject, participants_count, is_admin, announce, description, profile_picture, created_time, last_synced_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
             ${GROUP_UPSERT_ON_DUPLICATE}`,
          groupUpsertParams(userId, g)
        );
      }
    }
  }
}

export function registerWorkerHttpRoutes(app, deps) {
  const {
    db,
    logger,
    sessionDir,
    sessions,
    getSession,
    updateSessionRecord,
    startSession,
    destroySocket,
    resolveJidToPhone,
    normalizeRecipient,
    isRecipientSuppressedInDb,
    verifyRecipientLookup,
    wakeQueuePoller,
    processQueueOnce,
    safeErrorMessage,
  } = deps;

  app.post('/queue/notify', (req, res) => {
    const userId = req.body?.user_id;
    (req.log || logger).debug?.({ user_id: userId ?? null }, 'Queue notify received');
    wakeQueuePoller(userId ? String(userId) : null);
    res.json({ ok: true, request_id: req.requestId ?? null });
  });

  app.get('/metrics', (req, res) => {
    res.json({ ok: true, service: 'whatsapp-worker', request_id: req.requestId ?? null, metrics: workerRuntimeMetrics(sessions) });
  });

  app.get('/health', async (req, res) => {
    if (req.query?.probe === 'liveness') {
      return res.json({
        ok: true, status: 'alive', probe: 'liveness', service: 'whatsapp-worker',
        version: process.env.APP_VERSION || 'dev', build_sha: process.env.BUILD_SHA || '',
        uptime_seconds: Math.floor(process.uptime()), request_id: req.requestId ?? null,
      });
    }
    logger.info({ event: 'health_handler_started', method: 'GET', path: '/health' }, 'Worker health handler entered');
    const databaseStatus = await checkDatabaseHealth(db, safeErrorMessage);
    const ok = databaseStatus.connected && databaseStatus.schema_ready;
    const statusCode = ok ? 200 : 503;
    const outcome = ok ? 'ready' : 'database_not_ready';
    res.once('finish', () => {
      logger.info({ event: 'health_handler_finished', status: res.statusCode, outcome }, 'Worker health handler completed');
    });
    res.status(statusCode).json({
      ok,
      probe: 'readiness',
      service: 'whatsapp-worker',
      version: process.env.APP_VERSION || 'dev',
      build_sha: process.env.BUILD_SHA || '',
      schema_version: databaseStatus.schema_version ?? null,
      uptime_seconds: Math.floor(process.uptime()),
      queues: databaseStatus.queues ?? { message: {}, webhook: {} },
      request_id: req.requestId ?? null,
      error: ok ? null : { code: 'database_not_ready' },
      database: databaseStatus
    });
  });

  app.get('/sessions/:userId/groups', async (req, res) => {
    const userId = req.params.userId;
    const session = getSession(userId);

    if (session.sleeping) {
      try {
        session.sleeping = false;
        session.wasSleeping = true;
        session.lastActivityAt = Date.now();
        await updateSessionRecord(userId, session);
        await startSession(userId, false, false);
      } catch (_) {}
    }

    if (session.state !== 'connected' || !session.sock) {
      try {
        const [cached] = await db.execute(
          'SELECT group_jid AS id, subject, participants_count, is_admin, announce, description AS `desc`, profile_picture, created_time, last_synced_at FROM whatsapp_groups WHERE user_id = ? ORDER BY subject ASC, group_jid ASC LIMIT 250',
          [userId]
        );
        return res.json({
          ok: true,
          count: cached.length,
          truncated: cached.length >= 250,
          groups: cached.map(r => ({
            id: r.id,
            subject: r.subject || 'Unnamed Group',
            participants_count: Number(r.participants_count) || 0,
            is_admin: Boolean(r.is_admin),
            announce: Boolean(r.announce),
            desc: r.desc || '',
            profile_picture: r.profile_picture || null,
            created_time: r.created_time,
            last_synced_at: r.last_synced_at
          })),
          cached: true,
          session_state: session.state,
          notice: session.state !== 'connected' ? 'Device is not connected. Showing cached groups from last sync.' : null
        });
      } catch (dbErr) {
        return res.status(409).json({
          ok: false,
          error: 'WhatsApp device is not connected and no cached groups were found.',
          groups: []
        });
      }
    }

    try {
      let rawGroups = {};
      if (typeof session.sock.groupFetchAllParticipating === 'function') {
        rawGroups = await session.sock.groupFetchAllParticipating();
      }

      const myJid = session.sock.user?.id || '';
      const cleanMe = myJid ? myJid.split('@')[0].split(':')[0] : '';

      const groups = Object.values(rawGroups || {}).map((g) => {
        const participants = Array.isArray(g.participants) ? g.participants : [];
        const isAdmin = participants.some((p) => {
          const pJid = p.id || p.jid || '';
          const cleanP = pJid.split('@')[0].split(':')[0];
          return cleanMe && cleanP === cleanMe && (p.admin === 'admin' || p.admin === 'superadmin');
        });

        return {
          id: g.id,
          subject: g.subject || 'Unnamed Group',
          owner: g.owner || g.subjectOwner || null,
          creation: g.creation ? new Date(g.creation * 1000).toISOString() : null,
          participants_count: participants.length || g.size || 0,
          desc: g.desc ? String(g.desc) : '',
          restrict: Boolean(g.restrict),
          announce: Boolean(g.announce),
          is_admin: isAdmin,
          profile_picture: null
        };
      });

      groups.sort((a, b) => (a.subject || '').localeCompare(b.subject || ''));

      if (typeof session.sock.profilePictureUrl === 'function' && groups.length > 0) {
        const batchSize = 5;
        for (let i = 0; i < groups.length; i += batchSize) {
          const batch = groups.slice(i, i + batchSize);
          await Promise.allSettled(
            batch.map(async (g) => {
              try {
                const url = await Promise.race([
                  session.sock.profilePictureUrl(g.id, 'image'),
                  new Promise((_, reject) => setTimeout(() => reject(new Error('timeout')), 3000))
                ]);
                if (url && typeof url === 'string') {
                  g.profile_picture = url;
                }
              } catch (_) {
                g.profile_picture = null;
              }
            })
          );
        }
      }

      try {
        await persistGroupsCache(db, userId, groups);
      } catch (cacheErr) {
        logger.warn({ cacheErr: cacheErr.message }, 'Failed to persist groups cache');
      }

      res.json({
        ok: true,
        count: Math.min(groups.length, 250),
        total: groups.length,
        truncated: groups.length > 250,
        groups: groups.slice(0, 250),
        cached: false
      });
    } catch (error) {
      logger.error({ err: error.message }, 'Failed to fetch participating groups from Baileys');

      try {
        const [cached] = await db.execute(
          'SELECT group_jid AS id, subject, participants_count, is_admin, announce, description AS `desc`, profile_picture, created_time, last_synced_at FROM whatsapp_groups WHERE user_id = ? ORDER BY subject ASC, group_jid ASC LIMIT 250',
          [userId]
        );
        return res.json({
          ok: true,
          count: cached.length,
          truncated: cached.length >= 250,
          groups: cached.map(r => ({
            id: r.id,
            subject: r.subject || 'Unnamed Group',
            participants_count: Number(r.participants_count) || 0,
            is_admin: Boolean(r.is_admin),
            announce: Boolean(r.announce),
            desc: r.desc || '',
            profile_picture: r.profile_picture || null,
            created_time: r.created_time,
            last_synced_at: r.last_synced_at
          })),
          cached: true,
          notice: 'Live sync failed; showing cached groups from last sync.'
        });
      } catch (_) {}

      res.status(500).json({
        ok: false,
        error: 'Failed to fetch WhatsApp groups: ' + error.message,
        groups: []
      });
    }
  });

  app.get('/sessions/:userId/status', (req, res) => {
    res.json({ ok: true, session: publicSession(getSession(req.params.userId)) });
  });

  app.post('/sessions/:userId/start', async (req, res) => {
    try {
      const existing = getSession(req.params.userId);
      const restart = !['connected', 'connecting', 'qr'].includes(existing.state);
      const session = await startSession(req.params.userId, { restart, resetAuth: false }, false);
      res.json({ ok: true, session: publicSession(session) });
    } catch (error) {
      const session = getSession(req.params.userId);
      session.state = 'error';
      session.error = error.message;
      res.status(500).json({ ok: false, error: error.message, session: publicSession(session) });
    }
  });

  app.post('/sessions/:userId/pair-code', async (req, res) => {
    const userId = req.params.userId;
    const rawPhone = String(req.body?.phone || req.body?.phoneNumber || '');
    const cleanPhone = rawPhone.replace(/\D+/g, '');

    if (cleanPhone.length < 8 || cleanPhone.length > 15) {
      return res.status(422).json({
        ok: false,
        error: 'Please provide a valid phone number with country code (8 to 15 digits).'
      });
    }

    try {
      const existing = getSession(userId);
      if (existing.state === 'connected' && existing.sock?.user) {
        return res.status(409).json({
          ok: false,
          error: 'Device is already connected. Logout first to pair a new device.',
          session: publicSession(existing)
        });
      }

      const needsStart = !existing.sock || existing.sleeping || !['connecting', 'qr'].includes(existing.state);
      const session = needsStart
        ? await startSession(userId, true, false)
        : existing;

      const deadline = Date.now() + 10000;
      while (Date.now() < deadline) {
        if (session.sock && typeof session.sock.requestPairingCode === 'function' && (session.hasQr || session.state === 'qr')) {
          break;
        }
        if (session.state === 'error') {
          throw new Error(session.error || 'Failed to initialize WhatsApp socket.');
        }
        await new Promise((r) => setTimeout(r, 250));
      }

      if (!session.sock || typeof session.sock.requestPairingCode !== 'function') {
        throw new Error('WhatsApp socket is not ready yet. Please try again in a moment.');
      }

      if (session.sock.authState?.creds?.registered) {
        return res.status(409).json({
          ok: false,
          error: 'This session already has registered credentials. Click Logout Device first, then pair again.',
          session: publicSession(session)
        });
      }

      let rawCode = null;
      try {
        rawCode = await session.sock.requestPairingCode(cleanPhone);
      } catch (firstErr) {
        await new Promise((r) => setTimeout(r, 1200));
        rawCode = await session.sock.requestPairingCode(cleanPhone);
      }

      const cleanCode = String(rawCode || '').trim().toUpperCase();
      if (!cleanCode) {
        throw new Error('WhatsApp did not return a pairing code. Please try again.');
      }

      const formattedCode = cleanCode.match(/.{1,4}/g)?.join('-') || cleanCode;
      session.pairingCode = formattedCode;
      session.error = null;

      res.json({
        ok: true,
        code: formattedCode,
        rawCode: cleanCode,
        session: publicSession(session)
      });
    } catch (error) {
      logger.error({ err: error.message, userId }, 'Failed to request WhatsApp pairing code');
      const session = getSession(userId);
      session.error = error.message;
      res.status(500).json({
        ok: false,
        error: error.message || 'Failed to generate pairing code.',
        session: publicSession(session)
      });
    }
  });

  app.post('/sessions/:userId/logout', async (req, res) => {
    const session = getSession(req.params.userId);
    const authDir = join(sessionDir, `user_${req.params.userId}`);

    try {
      if (session.sock) {
        session.sock.ev.removeAllListeners();
        await session.sock.logout().catch(() => {});
      }
    } catch (error) {
      session.error = error.message;
    } finally {
      destroySocket(session);
      await clearAuthState(req.params.userId, authDir, db, logger, {
        clearDb: true,
        reason: 'explicit_user_logout'
      });
    }

    sessions.set(req.params.userId, emptySession(req.params.userId));
    await updateSessionRecord(req.params.userId, emptySession(req.params.userId));
    res.json({ ok: true, session: publicSession(getSession(req.params.userId)) });
  });

  app.post('/sessions/:userId/auto-sleep', async (req, res) => {
    const userId = req.params.userId;
    const session = getSession(userId);
    const enabled = req.body?.auto_sleep_enabled !== undefined ? Boolean(req.body.auto_sleep_enabled) : true;
    const rawTimeout = Number(req.body?.auto_sleep_timeout_seconds) || 60;
    const timeoutSeconds = Math.max(15, Math.min(86400, rawTimeout));

    session.autoSleepEnabled = enabled;
    session.autoSleepTimeoutSeconds = timeoutSeconds;
    session.lastActivityAt = Date.now();

    try {
      await db.execute(
        `UPDATE whatsapp_sessions
         SET auto_sleep_enabled = ?, auto_sleep_timeout_seconds = ?
         WHERE user_id = ?`,
        [Number(enabled), timeoutSeconds, userId]
      );
    } catch (_) {}

    if (!enabled && session.sleeping) {
      session.sleeping = false;
      session.wasSleeping = false;
      session.lastActivityAt = Date.now();
      try {
        await updateSessionRecord(userId, session);
        startSession(userId, false, false).catch((err) => {
          logger.warn({ err: err.message, userId }, 'Could not automatically wake session after disabling auto-sleep');
        });
      } catch (_) {}
    }

    res.json({
      ok: true,
      user_id: Number(userId),
      auto_sleep_enabled: enabled,
      auto_sleep_timeout_seconds: timeoutSeconds
    });
  });

  app.post('/sessions/:userId/storage-driver', async (req, res) => {
    const userId = req.params.userId;
    const rawDriver = String(req.body?.storage_driver || '').trim().toLowerCase();
    const driver = (rawDriver === 'persistent_disk') ? 'persistent_disk' : 'database_encrypted';
    const authDir = join(sessionDir, `user_${userId}`);
    const isEphemeralHost = String(process.env.RENDER || '').toLowerCase() === 'true' && !process.env.RENDER_DISK_PATH;

    try {
      let warning = null;
      if (driver === 'persistent_disk') {
        if (isEphemeralHost) {
          warning = 'Ephemeral container filesystem detected (RENDER=true without RENDER_DISK_PATH); session files may be lost on redeploy.';
        }
        let local = await validateLocalAuthDir(authDir);
        if (!local.valid && await hasRegisteredDbAuth(userId, db)) {
          const restored = await restoreSessionFromDb(userId, authDir, db, logger);
          if (!restored.ok) {
            return res.status(409).json({
              ok: false,
              error: 'Cannot switch to persistent_disk: failed to verify or restore local auth copy; DB backup preserved.'
            });
          }
          local = await validateLocalAuthDir(authDir);
        }

        await db.execute(
          `UPDATE whatsapp_sessions SET storage_driver = ? WHERE user_id = ?`,
          [driver, userId]
        );

        if (local.valid) {
          await clearSessionFromDb(userId, db, logger);
        }
      } else {
        await db.execute(
          `UPDATE whatsapp_sessions SET storage_driver = ? WHERE user_id = ?`,
          [driver, userId]
        );
        await backupSessionToDb(userId, authDir, db, logger);
      }

      res.json({ ok: true, user_id: Number(userId), storage_driver: driver, ...(warning ? { warning } : {}) });
    } catch (err) {
      res.status(500).json({ ok: false, error: err.message });
    }
  });

  app.post('/sessions/:userId/sleep', async (req, res) => {
    const session = getSession(req.params.userId);
    session.sleeping = true;
    session.wasSleeping = false;
    session.qr = null;
    session.hasQr = false;
    session.error = null;

    destroySocket(session);

    session.state = session.phone ? 'connected' : 'idle';
    await updateSessionRecord(req.params.userId, session);
    res.json({ ok: true, session: publicSession(session) });
  });

  app.post('/sessions/:userId/wake', async (req, res) => {
    try {
      const session = getSession(req.params.userId);
      session.sleeping = false;
      session.wasSleeping = Boolean(req.query.autoSleep || req.body?.autoSleep);
      session.lastActivityAt = Date.now();
      const started = await startSession(req.params.userId);
      res.json({ ok: true, session: publicSession(started) });
    } catch (error) {
      const session = getSession(req.params.userId);
      session.state = 'error';
      session.error = error.message;
      res.status(500).json({ ok: false, error: error.message, session: publicSession(session) });
    }
  });

  // Mark an inbound message as read (Meta status:"read" forwarding).
  app.post('/sessions/:userId/read', async (req, res) => {
    const session = getSession(req.params.userId);
    const remoteJid = String(req.body?.remote_jid || '').trim();
    const messageIds = (Array.isArray(req.body?.message_ids) ? req.body.message_ids : [req.body?.message_id])
      .map((id) => String(id || '').trim()).filter(Boolean).slice(0, 100);
    if (!remoteJid || messageIds.length === 0) {
      res.status(422).json({ ok: false, error: 'remote_jid and message_id are required.' });
      return;
    }
    if (!session.sock || typeof session.sock.readMessages !== 'function') {
      res.status(409).json({ ok: false, error: 'WhatsApp device is not connected.' });
      return;
    }
    try {
      const keys = messageIds.map((id) => {
        const key = { remoteJid, id, fromMe: false };
        if (req.body?.participant) key.participant = String(req.body.participant);
        return key;
      });
      await session.sock.readMessages(keys);
      res.json({ ok: true });
    } catch (error) {
      res.status(500).json({ ok: false, error: error.message });
    }
  });

  app.post('/sessions/:userId/send', async (req, res) => {
    const session = getSession(req.params.userId);
    const targetRecipient = await resolveJidToPhone(req.params.userId, req.body.to, session);
    const recipient = normalizeRecipient(targetRecipient || req.body.to);
    const message = String(req.body.message || '').trim();

    if (!recipient.jid || !message) {
      res.status(422).json({
        ok: false,
        error: 'Enter a valid recipient and message. Use an international number, or a 10-digit Indian mobile number.',
        normalizedTo: recipient.normalizedTo
      });
      return;
    }

    if (session.state !== 'connected' || !session.sock) {
      res.status(409).json({ ok: false, error: 'WhatsApp device is not connected.', session: publicSession(session) });
      return;
    }

    const isSuppressed = await isRecipientSuppressedInDb(req.params.userId, recipient.normalizedTo);
    if (isSuppressed) {
      res.status(403).json({
        ok: false,
        error: `The recipient ${recipient.normalizedTo} is suppressed or opted out.`,
        normalizedTo: recipient.normalizedTo
      });
      return;
    }

    try {
      if (!recipient.isGroup && !recipient.isLid && typeof session.sock.onWhatsApp === 'function') {
        const verified = await verifyRecipientLookup(session.sock, recipient.jid, recipient.normalizedTo);

        if (!verified.exists && !verified.transientError) {
          res.status(404).json({
            ok: false,
            error: `The number ${recipient.normalizedTo} is not registered on WhatsApp.`,
            normalizedTo: recipient.normalizedTo
          });
          return;
        }
        if (verified.jid) {
          recipient.jid = verified.jid;
        }
      }

      const payload = JSON.stringify({ source: 'direct_send', type: 'text' });
      const [insertResult] = await db.execute(
        `INSERT INTO message_queue (user_id, api_key_id, recipient, normalized_recipient, message_type, body, payload, priority, status)
         VALUES (?, NULL, ?, ?, 'text', ?, ?, ?, 'queued')`,
        [req.params.userId, recipient.jid, recipient.normalizedTo, message, payload, BOT_SUPERIOR_PRIORITY]
      );
      const queueId = insertResult.insertId;

      setImmediate(() => {
        processQueueOnce().catch((err) => {
          logger.warn({ err: safeErrorMessage(err), queueId }, 'Immediate queue trigger failed after direct-send enqueue');
        });
      });

      res.status(202).json({ ok: true, queued: true, queueId, normalizedTo: recipient.normalizedTo });
    } catch (error) {
      res.status(500).json({ ok: false, error: error.message, normalizedTo: recipient.normalizedTo });
    }
  });
}
