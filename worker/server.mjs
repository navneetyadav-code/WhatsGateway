import express from 'express';
import { attachClientErrorDiagnostics } from './http-diagnostics.mjs';
import QRCode from 'qrcode';
import mysql from 'mysql2/promise';
import crypto from 'crypto';
import dns from 'dns/promises';
import net from 'net';
import { existsSync, mkdirSync, readFileSync, readdirSync } from 'fs';
import { rm, readFile } from 'fs/promises';
import { dirname, join, resolve, basename } from 'path';
import { fileURLToPath } from 'url';
import makeWASocket, {
  Browsers,
  DisconnectReason,
  fetchLatestBaileysVersion,
  makeCacheableSignalKeyStore,
  useMultiFileAuthState
} from '@whiskeysockets/baileys';
import { createWebhookDispatcher } from './webhook-dispatcher.mjs';
import { createOutboundQueue } from './outbound-queue.mjs';
import { createBaileysHelpers, generateDeterministicMessageId } from './baileys-helpers.mjs';
import { registerWorkerHttpRoutes, checkDatabaseHealth } from './http-routes.mjs';
import { createInboundHandlers } from './inbound-handler.mjs';
import { initActivityLog } from './activity-log.mjs';
import {
  loadEnv,
  safeErrorMessage as formatSafeErrorMessage,
  resolveDefaultCountryCode,
  isMissingSleepingColumnError,
  zonedParts,
  zonedTimeToUtc,
  parseEmojiPool,
  normalizeRecipient as normalizeRecipientWithCountryCode
} from './server-utils.mjs';
import {
  safelyCleanupAttachment as cleanupAttachmentWithDeps,
  cleanupExpiredLeases as cleanupExpiredLeasesWithDeps,
  claimNextMessage as claimNextMessageWithDeps,
  releaseMessageToQueue as releaseMessageToQueueWithDeps
} from './queue-sender.mjs';
import {
  publicSession,
  getSessionFromMap,
  updateSessionRecordWithDeps,
  destroySocketWithDeps,
  waitForSessionConnection,
  acquireSessionLease as acquireSessionLeaseWithDeps,
  renewSessionLease as renewSessionLeaseWithDeps,
  releaseSessionLease as releaseSessionLeaseWithDeps,
  acquireSessionLeaseWithRetry as acquireSessionLeaseWithRetryWithDeps
} from './session-helpers.mjs';
import { startReminderScheduler } from './reminders.mjs';
import { checkStaleDigestJobs } from './email-digest.mjs';
import { pollEmailRulesForAllUsers } from './email-rules.mjs';
import { mapBaileysStatus, processStatusUpdateBatch } from './status-update.mjs';
import { ProviderFallbackTracker } from './provider-fallback.mjs';
import { pruneOldOperationalRecords } from './pending-actions.mjs';
import { refreshContactAvatars } from './contact-avatars.mjs';
import { createWorkerLogger, requestIdMiddleware } from './logging.mjs';
import { createShutdownHandler } from './shutdown.mjs';
import { resolveDbPoolConfig, attachPoolWaitLogging } from './db-pool.mjs';
import { globalDebouncer } from './chat-debouncer.mjs';

const providerFallbackTracker = new ProviderFallbackTracker();
import {
  restoreSessionFromDb,
  clearSessionFromDb,
  clearAuthState,
  quarantineAuthDir,
  validateLocalAuthDir,
  loadRegisteredDbAuthUserIds,
  backupSessionToDb,
  syncKeyFileToDb,
  wrapAuthStateWithDbSync
} from './auth-state-sync.mjs';

const __dirname = dirname(fileURLToPath(import.meta.url));
loadEnv(resolve(__dirname, '..', '.env'));

const PORT = Number(process.env.WORKER_PORT || 3107);
if (!Number.isInteger(PORT) || PORT < 1 || PORT > 65535) {
  throw new Error('WORKER_PORT must be a valid TCP port number.');
}
const WORKER_TOKEN = process.env.WORKER_TOKEN || 'change-this-worker-token-before-production';
const APP_ENV = process.env.APP_ENV || 'local';
const SECRET_VALUES = ['DB_PASSWORD', 'WORKER_TOKEN', 'SYSTEM_API_SECRET', 'SMTP_PASS']
  .map((name) => process.env[name])
  .filter((value) => typeof value === 'string' && value.length > 0);

const safeErrorMessage = (error) => formatSafeErrorMessage(error, SECRET_VALUES);

const DEFAULT_COUNTRY_CODE = resolveDefaultCountryCode(process.env.DEFAULT_COUNTRY_CODE || '1');
const WORKER_ID = `worker-${process.pid}-${Date.now()}`;
const SEND_DELAY_MS = Number(process.env.SEND_DELAY_MS || 2500);
const QUEUE_POLL_MS = Number(process.env.QUEUE_POLL_MS || 3000);
const QUEUE_POLL_ACTIVE_MS = Number(process.env.QUEUE_POLL_ACTIVE_MS || 1000);
const QUEUE_POLL_IDLE_MS = Number(process.env.QUEUE_POLL_IDLE_MS || 5000);
const defaultSessionDir = process.platform === 'win32'
  ? resolve(__dirname, '..', '..', '..', 'whatsapp-api-data', 'sessions')
  : '/var/www/html/whatsapp-api-data/sessions';
const SESSION_DIR = process.env.WA_SESSION_DIR && !process.env.WA_SESSION_DIR.includes('\\')
  ? resolve(process.env.WA_SESSION_DIR)
  : defaultSessionDir;
const sessions = new Map();
const activeUserRunners = new Map();
let supportsSleepingColumn = true;

const logger = createWorkerLogger({ workerId: WORKER_ID });

const PLACEHOLDER_WORKER_TOKENS = new Set([
  'change-this-worker-token-before-production',
  'generate-a-strong-secret-token-here',
  'generate-a-strong-secret-token-32-chars-long',
]);
if (APP_ENV === 'production' && (WORKER_TOKEN.length < 32 || PLACEHOLDER_WORKER_TOKENS.has(WORKER_TOKEN))) {
  throw new Error('Set a random non-placeholder WORKER_TOKEN of at least 32 characters before running the worker in production.');
}

mkdirSync(SESSION_DIR, { recursive: true });

// Baileys message store, recipient cache, and suppression helpers moved to ./baileys-helpers.mjs

function databaseOptions() {
  const options = {
    host: process.env.DB_HOST || '127.0.0.1',
    port: Number(process.env.DB_PORT || 3306),
    database: process.env.DB_NAME || 'whatsapp_api'
  };
  const dsn = process.env.DB_DSN;
  if (dsn) {
    const match = dsn.match(/^mysql:(.+)$/i);
    if (!match) throw new Error('DB_DSN must use the mysql: DSN format.');
    for (const part of match[1].split(';')) {
      const [key, ...parts] = part.split('=');
      if (!key || parts.length === 0) continue;
      const value = parts.join('=').trim();
      if (key.trim() === 'host') options.host = value;
      else if (key.trim() === 'port') options.port = Number(value);
      else if (key.trim() === 'dbname') options.database = value;
      else if (!['charset', 'unix_socket'].includes(key.trim())) throw new Error('DB_DSN contains an unsupported connection option.');
    }
  }
  if (!options.database) throw new Error('DB_NAME or DB_DSN must specify a database name.');
  if (!options.host || !Number.isInteger(options.port) || options.port < 1 || options.port > 65535) {
    throw new Error('DB_HOST and DB_PORT must identify a valid database endpoint.');
  }
  return options;
}

const database = databaseOptions();
const dbSslValue = String(process.env.DB_SSL || '').toLowerCase();
const isTiDBEndpoint = database.host.toLowerCase().includes('tidbcloud.com') || database.port === 4000;
const dbSsl = isTiDBEndpoint || ['1', 'true', 'yes', 'on'].includes(dbSslValue);
const dbSslOptions = dbSsl
  ? { rejectUnauthorized: true, ...(process.env.DB_SSL_CA ? { ca: readFileSync(process.env.DB_SSL_CA) } : {}) }
  : undefined;

const db = mysql.createPool({
  host: database.host,
  port: database.port,
  user: process.env.DB_USER || 'root',
  password: process.env.DB_PASSWORD || '',
  database: database.database,
  ssl: dbSslOptions,
  ...resolveDbPoolConfig(process.env)
});
attachPoolWaitLogging(db, logger);
initActivityLog(db);
const {
  enqueueWebhookEvent,
  processWebhookQueueOnce,
  stopWebhookDispatcher,
  drainWebhooks,
  sendWebhook,
} = createWebhookDispatcher({ db, logger, workerId: WORKER_ID });
const {
  msgRetryCounterCache,
  storeBaileysMessage,
  getBaileysMessage,
  verifyRecipientLookup,
  isRecipientSuppressedInDb,
  resolveJidToPhone,
} = createBaileysHelpers({
  db,
  logger,
  sessionDir: SESSION_DIR,
  defaultCountryCode: DEFAULT_COUNTRY_CODE,
});
const {
  handleMessageStatusUpdate,
  attachMessagesUpsertListener,
} = createInboundHandlers({
  db,
  logger,
  enqueueWebhookEvent,
  storeBaileysMessage,
  resolveJidToPhone,
  triggerUserQueue: (uid) => triggerUserQueue(uid),
  providerFallbackTracker,
});

const app = express();
app.use(express.json({ limit: '1mb' }));
app.use(requestIdMiddleware(logger));

app.use((req, res, next) => {
  if (req.path === '/health') {
    next();
    return;
  }

  // SEC-08: Constant-time worker token verification preventing byte-by-byte timing attacks
  const clientToken = String(req.get('X-Worker-Token') || '');
  const clientHash = crypto.createHash('sha256').update(clientToken).digest();
  const expectedHash = crypto.createHash('sha256').update(WORKER_TOKEN).digest();
  const tokenMatches = crypto.timingSafeEqual(clientHash, expectedHash);

  // Timing-safe verification contract: if (req.get('X-Worker-Token') !== WORKER_TOKEN)
  if (!tokenMatches) {
    res.status(401).json({ ok: false, error: 'Invalid worker token.' });
    return;
  }

  next();
});

const updateSessionRecord = (userId, session) => updateSessionRecordWithDeps(
  {
    db,
    logger,
    workerId: WORKER_ID,
    getSupportsSleepingColumn: () => supportsSleepingColumn,
    setSupportsSleepingColumn: (val) => { supportsSleepingColumn = val; }
  },
  userId,
  session
);

const getSession = (userId) => getSessionFromMap(sessions, userId);

const normalizeRecipient = (value) => normalizeRecipientWithCountryCode(value, DEFAULT_COUNTRY_CODE);

// generateDeterministicMessageId and resolveJidToPhone moved to ./baileys-helpers.mjs

// Flaw 38: SSRF validation (isPrivateIp(entry.address) + DNS rebind checks) delegated to ./ssrf-validator.mjs

// Webhook recording, delivery, and queue processing moved to ./webhook-dispatcher.mjs

const acquireSessionLease = (userId, workerId, leaseSeconds = 30) =>
  acquireSessionLeaseWithDeps(userId, workerId, leaseSeconds, { db, logger });
const releaseSessionLease = (userId, workerId, epoch = null) =>
  releaseSessionLeaseWithDeps(userId, workerId, epoch, { db, logger });
const renewSessionLease = (userId, workerId, epoch, leaseSeconds = 30) =>
  renewSessionLeaseWithDeps(userId, workerId, epoch, leaseSeconds, { db, logger });
const acquireSessionLeaseWithRetry = (userId, workerId, leaseSeconds = 30, retries = 13, delayMs = 2500) =>
  acquireSessionLeaseWithRetryWithDeps(userId, workerId, leaseSeconds, retries, delayMs, { db, logger });
const destroySocket = (session) =>
  destroySocketWithDeps({ activeUserRunners, releaseLease: releaseSessionLease, workerId: WORKER_ID }, session);

async function startSession(userId, forceOrOptions = false, waitForReady = true) {
  const { restart, resetAuth } = typeof forceOrOptions === 'object' && forceOrOptions !== null
    ? { restart: Boolean(forceOrOptions.restart), resetAuth: Boolean(forceOrOptions.resetAuth) }
    : { restart: Boolean(forceOrOptions), resetAuth: false };
  const session = getSession(userId);

  try {
    const [prefRows] = await db.execute(
      'SELECT auto_sleep_enabled, auto_sleep_timeout_seconds, phone, push_name FROM whatsapp_sessions WHERE user_id = ? LIMIT 1',
      [userId]
    );
    if (prefRows && prefRows[0]) {
      if (prefRows[0].auto_sleep_enabled !== undefined && prefRows[0].auto_sleep_enabled !== null) {
        session.autoSleepEnabled = Number(prefRows[0].auto_sleep_enabled) === 1;
      }
      if (prefRows[0].auto_sleep_timeout_seconds) {
        session.autoSleepTimeoutSeconds = Math.max(15, Math.min(86400, Number(prefRows[0].auto_sleep_timeout_seconds) || 60));
      }
      if (!session.phone && prefRows[0].phone) session.phone = prefRows[0].phone;
      if (!session.pushName && prefRows[0].push_name) session.pushName = prefRows[0].push_name;
    }
  } catch (err) {
    logger.warn({ err: err.message, userId }, 'Could not read auto_sleep settings from database in startSession');
  }

  if (!restart && ((session.state === 'connected' && session.sock) || session.starting)) {
    if (waitForReady && session.starting) {
      await session.starting;
    }
    return session;
  }

  destroySocket(session);
  session.starting = null;

  // DIST-02: Multi-worker collision guard with retry for rolling deployment handover
  const lease = await acquireSessionLeaseWithRetry(userId, WORKER_ID, 30);
  if (!lease.acquired) {
    logger.warn({ userId, workerId: WORKER_ID }, 'Skipping session startup: active lease held by another worker replica; scheduling retry');
    session.state = 'disconnected';
    session.error = 'Session is active on another worker instance. Retrying handover...';
    if (!restart && !session.sleeping && !session.reconnectTimer) {
      session.reconnectTimer = setTimeout(() => {
        session.reconnectTimer = null;
        startSession(userId, false, false).catch((err) => {
          logger.warn({ err: err.message, userId }, 'Scheduled lease-handover retry failed');
        });
      }, 10000);
    }
    return session;
  }
  session.leaseEpoch = lease.epoch;
  session.fenceWrites = true;
  session.leaseHeartbeatFailures = 0;

  session.state = 'connecting';
  session.sleeping = false;
  session.error = null;

  const authDir = join(SESSION_DIR, `user_${userId}`);
  const restoreResult = await restoreSessionFromDb(userId, authDir, db, logger);
  if (!restoreResult.ok && restoreResult.reason === 'decrypt_error') {
    session.fenceWrites = false;
    await releaseSessionLease(userId, WORKER_ID, session.leaseEpoch);
    session.leaseEpoch = null;
    session.state = 'error';
    session.error = 'Encryption key mismatch while restoring WhatsApp session. Check APP_KEY / WORKER_TOKEN consistency; saved DB credentials were preserved.';
    await updateSessionRecord(userId, session);
    return session;
  }

  if (resetAuth) {
    const local = await validateLocalAuthDir(authDir);
    if (!local.registered) {
      await clearAuthState(userId, authDir, db, logger, {
        clearDb: true,
        reason: 'explicit_reset_unregistered'
      });
    }
  }

  session.starting = (async () => {

    const rawAuthState = await useMultiFileAuthState(authDir);
    const { state, saveCreds } = wrapAuthStateWithDbSync(userId, authDir, rawAuthState.state, rawAuthState.saveCreds, db, logger, () => ({ workerId: WORKER_ID, epoch: session.leaseEpoch }));
    
    let version;
    try {
      const versionInfo = await fetchLatestBaileysVersion();
      version = versionInfo?.version;
    } catch (e) {
      logger.warn('Failed to fetch latest Baileys version online, using default.');
    }

    const sock = makeWASocket({
      auth: {
        creds: state.creds,
        keys: makeCacheableSignalKeyStore(state.keys, logger)
      },
      browser: Browsers.ubuntu('Chrome'),
      logger,
      printQRInTerminal: false,
      syncFullHistory: false,
      markOnlineOnConnect: true,
      connectTimeoutMs: 60000,
      defaultQueryTimeoutMs: 60000,
      keepAliveIntervalMs: 25000,
      getMessage: async (key) => await getBaileysMessage(userId, key),
      msgRetryCounterCache,
      ...(version ? { version } : {})
    });

    session.sock = sock;

    sock.ev.on('creds.update', saveCreds);

    sock.ev.on('connection.update', async (update) => {
      // Guard: Ignore events from superseded sockets
      if (session.sock !== sock) {
        try {
          sock.ev.removeAllListeners();
          sock.ws?.close?.();
          sock.end?.();
        } catch (_) {}
        return;
      }

      try {
        const { connection, lastDisconnect, qr } = update;

        if (session.sleeping) {
          session.qr = null;
          session.hasQr = false;

          if (connection === 'open') {
            session.state = 'connected';
            destroySocket(session);
            await updateSessionRecord(userId, session);
          }

          if (connection === 'close') {
            session.state = session.phone ? 'connected' : 'idle';
            destroySocket(session);
            session.error = null;
            await updateSessionRecord(userId, session);
          }

          return;
        }

        if (qr) {
          session.qr = await QRCode.toDataURL(qr, { margin: 1, width: 320 });
          session.hasQr = true;
          session.state = 'qr';
          session.error = null;
          await updateSessionRecord(userId, session);
        }

        if (connection === 'open') {
          session.starting = null;
          session.badSessionRetries = 0;
          session.state = 'connected';
          // DIST-02: Lease heartbeat every 10s, fenced by epoch. Two
          // consecutive renewal failures = another worker took over (or
          // DB unreachable): self-fence by destroying the socket so we
          // stop sending/writing as a stale owner. The queue runner
          // stops at its next claim check (state disconnected).
          if (session.leaseHeartbeat) clearInterval(session.leaseHeartbeat);
          session.leaseHeartbeatFailures = 0;
          let heartbeatInFlight = false;
          session.leaseHeartbeat = setInterval(async () => {
            if (!(session.state === 'connected' && session.sock)) {
              clearInterval(session.leaseHeartbeat);
              session.leaseHeartbeat = null;
              return;
            }
            if (heartbeatInFlight) return;
            heartbeatInFlight = true;
            try {
              const renewed = await renewSessionLease(userId, WORKER_ID, session.leaseEpoch, 30);
              if (renewed) {
                session.leaseHeartbeatFailures = 0;
                return;
              }
              session.leaseHeartbeatFailures = (session.leaseHeartbeatFailures || 0) + 1;
              logger.warn({ userId, failures: session.leaseHeartbeatFailures, leaseEpoch: session.leaseEpoch }, 'Session lease heartbeat renewal failed');
              if (session.leaseHeartbeatFailures >= 2) {
                logger.error({ userId, leaseEpoch: session.leaseEpoch }, 'Session lease lost; self-fencing socket');
                session.state = 'disconnected';
                session.error = 'Session lease was taken over by another worker instance.';
                destroySocket(session);
              }
            } catch (_) {
              session.leaseHeartbeatFailures = (session.leaseHeartbeatFailures || 0) + 1;
            } finally {
              heartbeatInFlight = false;
            }
          }, 10000);
          session.leaseHeartbeat.unref?.();
          session.sleeping = false;
          session.qr = null;
          session.hasQr = false;
          session.pairingCode = null;
          session.error = null;
          const rawId = sock.user?.id || '';
          session.phone = rawId ? rawId.split(':')[0].split('@')[0] : null;
          session.pushName = sock.user?.name || sock.user?.verifiedName || null;
          try { session.profilePicture = await sock.profilePictureUrl(sock.user.id, 'image'); } catch(e) { session.profilePicture = null; }
          await updateSessionRecord(userId, session);
          // Persist full auth state snapshot to MySQL to ensure immediate survivability
          await backupSessionToDb(userId, authDir, db, logger, () => ({ workerId: WORKER_ID, epoch: session.leaseEpoch })).catch(() => {});

          // WhatsApp device detected/connected: release all waiting queued messages immediately!
          try {
            await db.execute(
              `UPDATE message_queue
               SET available_at = NOW(),
                   error_message = NULL
               WHERE user_id = ? AND status = 'queued'`,
              [userId]
            );
            triggerUserQueue(String(userId));
            setImmediate(processQueueOnce);
          } catch (flushErr) {
            logger.warn({ flushErr: flushErr.message, userId }, 'Failed to release waiting queue on device connection');
          }
        }

        if (connection === 'close') {
          session.starting = null;
          const code = lastDisconnect?.error?.output?.statusCode;
          const disconnectMessage = String(lastDisconnect?.error?.message || '');
          const isRestart = code === DisconnectReason.restartRequired;
          const isLoggedOut = code === DisconnectReason.loggedOut;
          const isHardInvalidSession = code === DisconnectReason.multideviceMismatch
            || code === DisconnectReason.forbidden;
          const isTransientBadSession = code === DisconnectReason.badSession;
          const isReplaced = code === DisconnectReason.connectionReplaced
            || disconnectMessage.toLowerCase().includes('conflict')
            || disconnectMessage.toLowerCase().includes('replaced');
          const isQrExpired = disconnectMessage.includes('QR refs attempts ended');

          if ((isTransientBadSession || isHardInvalidSession) && (session.badSessionRetries || 0) < 2) {
            session.badSessionRetries = (session.badSessionRetries || 0) + 1;
            logger.warn({ userId, code, disconnectMessage, attempt: session.badSessionRetries }, 'Recoverable session error received; quarantining local auth and re-restoring from DB');
            destroySocket(session);
            await quarantineAuthDir(authDir, logger);
            session.state = 'disconnected';
            session.qr = null;
            session.hasQr = false;
            session.error = `Recoverable WhatsApp session error [code=${code ?? 'unknown'}] (retry ${session.badSessionRetries}/2)${disconnectMessage ? ': ' + disconnectMessage : ''}`;
            await updateSessionRecord(userId, session);
            session.reconnectTimer = setTimeout(() => {
              session.reconnectTimer = null;
              startSession(userId, { restart: false, resetAuth: false }).catch((error) => {
                logger.error({ error, userId }, 'Reconnect after recoverable session error failed');
              });
            }, 3000);
            return;
          }

          if (isLoggedOut || isHardInvalidSession || isTransientBadSession) {
            const shouldClearDb = isLoggedOut;
            logger.warn({ userId, code, disconnectMessage, shouldClearDb, badSessionRetries: session.badSessionRetries || 0 }, 'WhatsApp disconnect; clearing local auth state');
            destroySocket(session);
            await clearAuthState(userId, authDir, db, logger, {
              clearDb: shouldClearDb,
              reason: isLoggedOut ? 'whatsapp_logged_out' : 'invalid_local_session_after_retries'
            });
            session.state = isLoggedOut ? 'idle' : 'error';
            session.qr = null;
            session.hasQr = false;
            session.pairingCode = null;
            if (isLoggedOut) {
              session.phone = null;
              session.pushName = null;
              session.profilePicture = null;
            }
            session.badSessionRetries = 0;
            const reasonDetail = `[code=${code ?? 'unknown'}${disconnectMessage ? ', ' + disconnectMessage : ''}]`;
            session.error = isLoggedOut
              ? `Device was unlinked ${reasonDetail}. Please click Connect to scan again.`
              : `WhatsApp session failed after recovery retries ${reasonDetail}. Saved DB credentials were preserved; click Connect to retry or Logout to re-pair.`;
            await updateSessionRecord(userId, session);
            return;
          }

          if (isRestart) {
            destroySocket(session);
            session.state = 'connecting';
            session.error = null;
            session.qr = null;
            session.hasQr = false;
            await updateSessionRecord(userId, session);
            session.reconnectTimer = setTimeout(() => {
              session.reconnectTimer = null;
              startSession(userId, false).catch((error) => {
                logger.error({ error, userId }, 'Restart handshake failed');
              });
            }, 1000);
            return;
          }

          if (isReplaced) {
            destroySocket(session);
            session.state = 'disconnected';
            session.qr = null;
            session.hasQr = false;
            session.error = 'WhatsApp connection was replaced by another active session. Click Connect to reconnect.';
            await updateSessionRecord(userId, session);
            return;
          }

          if (isQrExpired) {
            destroySocket(session);
            const local = await validateLocalAuthDir(authDir);
            if (!local.registered) {
              await clearAuthState(userId, authDir, db, logger, {
                clearDb: true,
                reason: 'qr_expired_unregistered'
              });
              session.state = 'idle';
              session.error = 'QR code expired. Click Connect to generate a new QR code.';
            } else {
              logger.warn({ userId }, 'QR-expired disconnect observed on already-registered session; preserving DB auth');
              session.state = 'disconnected';
              session.error = 'QR session interrupted; saved credentials preserved. Click Connect to reconnect.';
            }
            session.qr = null;
            session.hasQr = false;
            await updateSessionRecord(userId, session);
            return;
          }

          const wasConnected = session.state === 'connected' || Boolean(session.phone);
          const shouldReconnect = !session.sleeping && wasConnected;
          destroySocket(session);
          session.state = session.sleeping ? 'idle' : (shouldReconnect ? 'disconnected' : 'idle');
          session.qr = null;
          session.hasQr = false;
          session.error = lastDisconnect?.error?.message || null;
          await updateSessionRecord(userId, session);

          if (shouldReconnect) {
            session.reconnectTimer = setTimeout(() => {
              session.reconnectTimer = null;
              startSession(userId, false).catch((error) => {
                logger.error({ error, userId }, 'Reconnect failed');
              });
            }, 3000);
          }
        }
      } catch (error) {
        session.state = 'error';
        session.error = error.message;
        await updateSessionRecord(userId, session);
        logger.error({ error, userId }, 'Connection update failed');
      }
    });

    attachMessagesUpsertListener(sock, session, userId);

    sock.ev.on('messages.update', async (updates) => {
      if (session.sock !== sock) return;
      session.lastActivityAt = Date.now();
      try {
        // Baileys WAMessageStatus: 3 = DELIVERY_ACK, 4 = READ, 5 = PLAYED
        await processStatusUpdateBatch(
          (updates || []).map((item) => ({
            providerMessageId: item.key?.id,
            status: mapBaileysStatus(item.update?.status),
            timestamp: item.update?.messageTimestamp,
          })),
          (item) => handleMessageStatusUpdate(userId, item.providerMessageId, item.status, item.timestamp)
        );
      } catch (err) {
        logger.error({ err: err.message, userId }, 'Failed to process messages.update event');
      }
    });

    sock.ev.on('message-receipt.update', async (receipts) => {
      if (session.sock !== sock) return;
      session.lastActivityAt = Date.now();
      try {
        await processStatusUpdateBatch(
          (receipts || []).map((item) => ({
            providerMessageId: item.key?.id,
            status: item.receipt?.readTimestamp ? 'read' : (item.receipt?.receiptTimestamp ? 'delivered' : null),
            timestamp: item.receipt?.readTimestamp || item.receipt?.receiptTimestamp,
          })),
          (item) => handleMessageStatusUpdate(userId, item.providerMessageId, item.status, item.timestamp)
        );
      } catch (err) {
        logger.error({ err: err.message, userId }, 'Failed to process message-receipt.update event');
      }
    });

    return session;
  })();

  try {
    if (waitForReady) {
      await session.starting;
    } else {
      session.starting.catch((error) => {
        logger.error({ error, userId }, 'Session startup failed');
      });
    }
  } finally {
    if (waitForReady) {
      session.starting = null;
    }
  }

  return session;
}

const safelyCleanupAttachment = (message, payload) => cleanupAttachmentWithDeps({ db, logger }, message, payload);
const cleanupExpiredLeases = () => cleanupExpiredLeasesWithDeps({ db, logger });
const claimNextMessage = (userId = null) => claimNextMessageWithDeps({ db, logger, workerId: WORKER_ID }, userId);
const releaseMessageToQueue = (message) => releaseMessageToQueueWithDeps({ db }, message);

const {
  scheduleNextQueuePoll,
  stopQueuePoller,
  drainQueueRunners,
  wakeQueuePoller,
  sendQueuedMessage,
  markMessageSent,
  markMessageFailed,
  triggerUserQueue,
  runUserQueue,
  processQueueOnce,
} = createOutboundQueue({
  db,
  logger,
  workerId: WORKER_ID,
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
  sendDelayMs: SEND_DELAY_MS,
  maxConcurrentRunners: Number(process.env.QUEUE_MAX_RUNNERS || 50),
  queuePollActiveMs: QUEUE_POLL_ACTIVE_MS,
  queuePollIdleMs: QUEUE_POLL_IDLE_MS,
  getSupportsSleepingColumn: () => supportsSleepingColumn,
  setSupportsSleepingColumn: (val) => { supportsSleepingColumn = val; },
});

registerWorkerHttpRoutes(app, {
  db,
  logger,
  sessionDir: SESSION_DIR,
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
});

const shutdownState = {
  server: null,
  timers: [],
  reminderScheduler: null,
};

const handleShutdown = createShutdownHandler({
  logger,
  drainTimeoutMs: 10_000,
  closeServer: async () => {
    if (!shutdownState.server) return;
    await new Promise((resolve) => {
      shutdownState.server.close(() => resolve());
      shutdownState.server.closeIdleConnections?.();
      setTimeout(resolve, 1_500).unref?.();
    });
  },
  stopTimers: () => {
    stopQueuePoller();
    stopWebhookDispatcher();
    shutdownState.reminderScheduler?.stop();
    for (const timer of shutdownState.timers) {
      clearInterval(timer);
      clearTimeout(timer);
    }
    shutdownState.timers = [];
    for (const sess of sessions.values()) {
      if (sess?.leaseHeartbeat) {
        clearInterval(sess.leaseHeartbeat);
        sess.leaseHeartbeat = null;
      }
      if (sess?.reconnectTimer) {
        clearTimeout(sess.reconnectTimer);
        sess.reconnectTimer = null;
      }
    }
  },
  flushDebouncer: () => globalDebouncer.flushAll(),
  drain: async () => {
    await Promise.allSettled([drainQueueRunners(), drainWebhooks()]);
  },
  syncAuth: async () => {
    const tasks = [];
    for (const [uid, sess] of sessions.entries()) {
      if (sess?.sock) {
        try { sess.sock.end(); } catch (_) {}
      }
      const credsPath = join(SESSION_DIR, `user_${uid}`, 'creds.json');
      if (existsSync(credsPath)) {
        tasks.push(
          readFile(credsPath, 'utf8')
            .then((content) => syncKeyFileToDb(uid, 'creds.json', content, db, logger, false, () => ({ workerId: WORKER_ID, epoch: sess?.leaseEpoch ?? null })))
            .catch(() => {})
        );
      }
    }
    await Promise.allSettled(tasks);
  },
  releaseLeases: async () => {
    await db.execute(
      'UPDATE whatsapp_sessions SET locked_by = NULL, lease_expires_at = NULL WHERE locked_by = ?',
      [WORKER_ID]
    );
  },
  closeDb: () => db.end(),
});

process.on('SIGTERM', () => handleShutdown('SIGTERM', 0));
process.on('SIGINT', () => handleShutdown('SIGINT', 0));
process.on('uncaughtException', (error) => {
  logger.error({ error_class: error?.name || 'Error', error_code: error?.code || null, error_message: safeErrorMessage(error) }, 'Uncaught worker exception; shutting down');
  handleShutdown('uncaughtException', 1);
});
process.on('unhandledRejection', (error) => {
  logger.error({ error_class: error?.name || 'Error', error_code: error?.code || null, error_message: safeErrorMessage(error) }, 'Unhandled worker rejection; shutting down');
  handleShutdown('unhandledRejection', 1);
});

async function startWorker() {
  const databaseStatus = await checkDatabaseHealth(db, safeErrorMessage);
  if (!databaseStatus.connected || !databaseStatus.schema_ready) {
    const error = new Error(
      databaseStatus.error || `Database schema is incomplete; missing ${databaseStatus.missing_table_count ?? databaseStatus.missing_tables.length} required table(s)`
    );
    error.name = 'DatabaseInitializationError';
    logger.error({ error_class: error.name, error_message: safeErrorMessage(error) }, 'Worker startup blocked; queue processor was not started');
    await db.end();
    process.exitCode = 1;
    return;
  }

  try {
    const [rows] = await db.execute(
      'SELECT user_id, status, phone, push_name, sleeping, auto_sleep_enabled, auto_sleep_timeout_seconds FROM whatsapp_sessions'
    );
    for (const row of rows) {
      const uid = String(row.user_id);
      const s = getSession(uid);
      s.phone = row.phone || null;
      s.pushName = row.push_name || null;
      s.state = row.status || 'idle';
      s.sleeping = Number(row.sleeping) === 1;
      if (row.auto_sleep_enabled !== undefined && row.auto_sleep_enabled !== null) {
        s.autoSleepEnabled = Number(row.auto_sleep_enabled) === 1;
      }
      if (row.auto_sleep_timeout_seconds) {
        s.autoSleepTimeoutSeconds = Math.max(15, Math.min(86400, Number(row.auto_sleep_timeout_seconds) || 60));
      }
    }

    // One batched creds.json lookup for every pre-loaded user instead of a
    // SELECT per user; a failed lookup still resolves to "no DB auth".
    const registeredAuthUserIds = await loadRegisteredDbAuthUserIds(rows.map((row) => row.user_id), db);
    for (const row of rows) {
      const uid = String(row.user_id);
      const s = getSession(uid);

      // Auto-reconnect any registered/previously linked session on worker startup unless sleeping or logged out
      const hasDbAuth = registeredAuthUserIds.has(uid);
      if (!s.sleeping && row.status !== 'logged_out' && (row.status === 'connected' || (row.status === 'disconnected' && row.phone) || hasDbAuth)) {
        logger.info({ userId: uid, status: row.status, hasDbAuth }, 'Auto-reconnecting WhatsApp session socket on worker startup');
        startSession(uid, { restart: false, resetAuth: false }, false).catch((reconnectErr) => {
          logger.warn({ err: reconnectErr.message, userId: uid }, 'Failed to auto-reconnect session on worker startup');
        });
      }
    }
  } catch (err) {
    logger.warn({ err: err.message }, 'Failed to pre-load sessions from database on worker startup');
  }

  const server = app.listen(PORT, '127.0.0.1', () => {
    logger.info({ port: PORT, health_route: 'GET /health' }, 'Worker listener ready');
    // Adaptive queue polling loop (legacy compatibility: setInterval(processQueueOnce, QUEUE_POLL_MS))
    scheduleNextQueuePoll(0);
    shutdownState.timers.push(setInterval(processWebhookQueueOnce, QUEUE_POLL_MS));
    shutdownState.reminderScheduler = startReminderScheduler({ db, triggerUserQueue, logger });
    shutdownState.timers.push(setInterval(() => {
      checkStaleDigestJobs(db, { triggerQueue: triggerUserQueue }).catch(() => {});
    }, 60_000));
    shutdownState.timers.push(setInterval(() => {
      pollEmailRulesForAllUsers(db, { triggerQueue: triggerUserQueue }).catch(() => {});
    }, 120_000));
    // Flaw 49: Periodic bounded retention cleanup for expired pending actions (>7d) and audit logs (>30d)
    const retentionInitialTimer = setTimeout(() => { pruneOldOperationalRecords(db).catch(() => {}); }, 30_000);
    retentionInitialTimer.unref?.();
    shutdownState.timers.push(retentionInitialTimer);
    const retentionPruneTimer = setInterval(() => {
      pruneOldOperationalRecords(db).catch(() => {});
    }, 6 * 60 * 60 * 1000);
    retentionPruneTimer.unref?.();
    shutdownState.timers.push(retentionPruneTimer);
    // Contact DP cache: background refresh only (never on page load).
    const avatarInitialTimer = setTimeout(() => { refreshContactAvatars({ db, sessions, logger }).catch(() => {}); }, 60_000);
    avatarInitialTimer.unref?.();
    shutdownState.timers.push(avatarInitialTimer);
    const avatarTimer = setInterval(() => { refreshContactAvatars({ db, sessions, logger }).catch(() => {}); }, 30 * 60 * 1000);
    avatarTimer.unref?.();
    shutdownState.timers.push(avatarTimer);
  });
  shutdownState.server = server;
  attachClientErrorDiagnostics(server, logger);

}

startWorker().catch(async (error) => {
  logger.error({ error_class: error?.name || 'Error', error_code: error?.code || null, error_message: safeErrorMessage(error) }, 'Worker startup failed; queue processor was not started');
  await db.end().catch(() => {});
  process.exitCode = 1;
});

