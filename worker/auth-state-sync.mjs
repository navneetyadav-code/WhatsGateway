// worker/auth-state-sync.mjs
// Configurable persistent storage & synchronization for WhatsApp Baileys authentication state.
// Supports:
// 1. 'database_encrypted' - AES-256-GCM encrypted persistence in MySQL (ideal for Render/cloud containers)
// 2. 'persistent_disk'     - Local filesystem storage only (ideal for dedicated VPS / Render with Persistent Disk)

import { existsSync } from 'fs';
import { mkdir, readdir, readFile, rename, rm, writeFile } from 'fs/promises';
import { basename, join } from 'path';
import { BufferJSON } from '@whiskeysockets/baileys';
import { encryptCredential, decryptCredentialStrict, CredentialDecryptError } from './crypto-helper.mjs';

// Per-user write serialization: Baileys fires creds.update / keys.set
// fire-and-forget and the DB pool runs writes concurrently, so unordered
// upserts could land an older snapshot after a newer one (session rollback)
// or resurrect a deleted/cleared key. Every DB writer below enqueues here;
// enqueue order = invocation order. Cross-process overlap is fenced by
// whatsapp_sessions.lease_epoch (migration 055): writers that pass a
// fence { workerId, epoch } verify ownership inside the chain slot
// before writing. Residual window: check-then-write is not one atomic
// statement, so a takeover landing between check and upsert can still
// interleave one batch; the stale worker self-fences within two lease
// heartbeats and its later writes are rejected here.
const _authWriteChains = new Map();
function enqueueAuthWrite(uid, fn) {
  const prev = _authWriteChains.get(uid) || Promise.resolve();
  const run = prev.then(fn, fn);
  const tail = run.catch(() => {});
  _authWriteChains.set(uid, tail);
  tail.then(() => { if (_authWriteChains.get(uid) === tail) _authWriteChains.delete(uid); });
  return run;
}

// Bounded chunk sizes for the batched auth-key writes below. Each bound
// keeps the placeholder count far under MySQL's 65535 prepared-statement
// parameter limit and caps how many encrypted values one statement carries,
// so packet size and memory stay flat no matter how large a keys.set burst
// or a session backup is. (Same bounds as worker/email-rules.mjs; kept local
// rather than extracted so Phase 1 code is not churned for two 6-line
// helpers.)
const AUTH_KEY_UPSERT_CHUNK = 100; // rows per INSERT: 3 params/row = <= 300 params
const AUTH_KEY_DELETE_CHUNK = 100; // key ids per IN list: <= 101 params incl. user_id
const BACKUP_READ_CONCURRENCY = 10; // auth files read in parallel, as before

function chunkArray(values, size) {
  const chunks = [];
  for (let i = 0; i < values.length; i += size) {
    chunks.push(values.slice(i, i + size));
  }
  return chunks;
}

function placeholders(count) {
  return Array.from({ length: count }, () => '?').join(', ');
}

function resolveFence(fence) {
  const resolved = typeof fence === 'function' ? fence() : fence;
  if (!resolved || resolved.epoch === null || resolved.epoch === undefined || !resolved.workerId) {
    return null; // no fence supplied / legacy schema: writes proceed
  }
  return resolved;
}

/**
 * Lease-epoch guard for auth-state DB writes. Returns true when the
 * write may proceed. A fenced writer whose epoch no longer matches
 * (another worker took over) is skipped, never queued for later.
 */
export async function assertAuthWriteFence(uid, db, logger, fence) {
  const resolved = resolveFence(fence);
  if (!resolved) return true;
  try {
    const [rows] = await db.execute(
      'SELECT locked_by, lease_epoch FROM whatsapp_sessions WHERE user_id = ? LIMIT 1',
      [uid]
    );
    const row = rows?.[0];
    if (row && row.locked_by === resolved.workerId && Number(row.lease_epoch) === Number(resolved.epoch)) {
      return true;
    }
    logger?.warn?.(
      { userId: uid, workerId: resolved.workerId, epoch: resolved.epoch, heldBy: row?.locked_by ?? null, currentEpoch: row ? Number(row.lease_epoch) : null },
      'Stale auth writer fenced out (lease epoch mismatch); skipping DB auth write'
    );
    return false;
  } catch (err) {
    if (err?.code === 'ER_BAD_FIELD_ERROR' || err?.errno === 1054) return true; // pre-055 schema
    logger?.warn?.({ err: err.message, userId: uid }, 'Auth write fence check failed; skipping DB auth write');
    return false;
  }
}


/**
 * Resolves the configured storage driver for a user ('database_encrypted' | 'persistent_disk').
 */
export async function getStorageDriver(userId, db) {
  const uid = Number(userId);
  try {
    const [rows] = await db.execute(
      'SELECT storage_driver FROM whatsapp_sessions WHERE user_id = ? LIMIT 1',
      [uid]
    );
    if (rows?.[0]?.storage_driver) {
      return rows[0].storage_driver;
    }
  } catch (err) {
    throw new Error(`Failed to resolve storage_driver for user ${uid}: ${err.message}`);
  }
  return 'database_encrypted';
}

/**
 * Validates that a local Baileys auth directory contains parseable creds.json
 * and valid, non-empty signal key files when registered.
 */
export async function validateLocalAuthDir(authDir) {
  const credsPath = join(authDir, 'creds.json');
  if (!existsSync(credsPath)) {
    return { valid: false, registered: false, reason: 'missing_creds', totalJsonFiles: 0 };
  }
  try {
    const raw = await readFile(credsPath, 'utf8');
    const creds = JSON.parse(raw);
    const registered = Boolean(creds?.registered && creds?.me?.id);

    const files = await readdir(authDir);
    const jsonFiles = files.filter((f) => f.endsWith('.json'));
    for (const file of jsonFiles) {
      if (file === 'creds.json') continue;
      const content = await readFile(join(authDir, file), 'utf8');
      JSON.parse(content);
    }

    const keyFileCount = jsonFiles.length - 1;
    if (registered && keyFileCount === 0) {
      return {
        valid: false,
        registered: true,
        reason: 'missing_signal_keys',
        creds,
        totalJsonFiles: jsonFiles.length
      };
    }

    return { valid: true, registered, creds, keyFileCount, totalJsonFiles: jsonFiles.length };
  } catch (err) {
    return { valid: false, registered: false, reason: 'corrupt_auth_file', error: err.message, totalJsonFiles: 0 };
  }
}

/**
 * Checks whether registered DB auth exists for a user (used for startup auto-reconnect).
 */
export async function hasRegisteredDbAuth(userId, db) {
  const uid = Number(userId);
  try {
    const [rows] = await db.execute(
      "SELECT 1 FROM whatsapp_auth_keys WHERE user_id = ? AND key_id = 'creds.json' LIMIT 1",
      [uid]
    );
    return Boolean(rows && rows.length > 0);
  } catch {
    return false;
  }
}

const REGISTERED_AUTH_LOOKUP_CHUNK = 500; // user ids per IN list

/**
 * Batched form of hasRegisteredDbAuth() for worker startup: one
 * `key_id = 'creds.json'` SELECT per chunk of user ids instead of one
 * SELECT per user. Returns a Set of user-id strings (the shape startup
 * session keys use) that have registered DB auth.
 *
 * Failure semantics match the per-user check: a failed chunk resolves to
 * "no DB auth" for its users (hasRegisteredDbAuth returns false on error),
 * never throws, and other chunks still resolve.
 */
export async function loadRegisteredDbAuthUserIds(userIds, db) {
  const registered = new Set();
  const uniqueIds = [...new Set((userIds || []).map((id) => Number(id)).filter((id) => Number.isFinite(id)))];
  for (const chunk of chunkArray(uniqueIds, REGISTERED_AUTH_LOOKUP_CHUNK)) {
    try {
      const [rows] = await db.execute(
        `SELECT user_id FROM whatsapp_auth_keys WHERE key_id = 'creds.json' AND user_id IN (${placeholders(chunk.length)})`,
        chunk
      );
      for (const row of rows || []) {
        registered.add(String(row.user_id));
      }
    } catch {
      // Same fail-closed result as hasRegisteredDbAuth() for these users.
    }
  }
  return registered;
}

/**
 * Quarantines a corrupt/stale local auth directory without deleting DB backup.
 */
export async function quarantineAuthDir(authDir, logger) {
  if (!existsSync(authDir)) return null;
  const quarantinePath = `${authDir}.quarantine-${Date.now()}`;
  try {
    await rename(authDir, quarantinePath);
    logger?.warn?.({ authDir, quarantinePath }, 'Quarantined local WhatsApp auth directory');
    return quarantinePath;
  } catch (err) {
    logger?.warn?.({ authDir, err: err.message }, 'Failed to quarantine auth dir; removing local copy only');
    await rm(authDir, { recursive: true, force: true }).catch(() => {});
    return null;
  }
}

/**
 * Single shared helper for clearing WhatsApp auth state.
 * Only clears MySQL backup when clearDb === true (e.g., explicit logout or confirmed loggedOut 401).
 */
export async function clearAuthState(userId, authDir, db, logger, { clearDb = false, reason = 'unspecified' } = {}) {
  const uid = Number(userId);
  logger?.info?.({ userId: uid, clearDb, reason }, 'Clearing WhatsApp auth state');
  try {
    await rm(authDir, { recursive: true, force: true });
  } catch (err) {
    logger?.warn?.({ userId: uid, err: err.message }, 'Failed to remove local auth directory');
  }
  if (clearDb) {
    await clearSessionFromDb(uid, db, logger);
  }
}

/**
 * Restores WhatsApp auth session keys from MySQL to disk atomically via a temp directory.
 * Validates decrypted JSON before swapping into authDir.
 * Never writes ciphertext to disk and never deletes DB rows on decrypt failure.
 *
 * Returns { ok: boolean, source: 'disk'|'db'|'none', reason?: string, error?: string, restoredCount?: number }
 */
export async function restoreSessionFromDb(userId, authDir, db, logger) {
  const uid = Number(userId);
  let driver;
  try {
    driver = await getStorageDriver(uid, db);
  } catch (err) {
    logger?.error?.({ userId: uid, err: err.message }, 'Cannot resolve storage driver during restore');
    return { ok: false, source: 'none', reason: 'db_error', error: err.message };
  }

  if (driver === 'persistent_disk') {
    logger?.info?.({ userId: uid }, 'Persistent Disk driver active; skipping database restore');
    const local = await validateLocalAuthDir(authDir);
    return { ok: local.valid, source: local.valid ? 'disk' : 'none', registered: local.registered };
  }

  const local = await validateLocalAuthDir(authDir);
  if (local.valid && local.registered) {
    let dbCount = 0;
    let countChecked = false;
    try {
      const [rows] = await db.execute(
        'SELECT COUNT(*) as cnt FROM whatsapp_auth_keys WHERE user_id = ?',
        [uid]
      );
      dbCount = Number(rows?.[0]?.cnt || 0);
      countChecked = true;
      if (dbCount === 0) {
        await backupSessionToDb(uid, authDir, db, logger);
      }
    } catch (err) {
      logger?.warn?.({ err: err.message, userId: uid }, 'Non-fatal check for session backup failed');
    }
    if (!countChecked || dbCount <= local.totalJsonFiles) {
      return { ok: true, source: 'disk', registered: true };
    }
    logger?.info?.(
      { userId: uid, localFiles: local.totalJsonFiles, dbCount },
      'Local auth dir has fewer key files than DB; restoring complete set from DB'
    );
  }

  let rows;
  try {
    const [dbRows] = await db.execute(
      'SELECT key_id, value FROM whatsapp_auth_keys WHERE user_id = ?',
      [uid]
    );
    rows = dbRows;
  } catch (err) {
    logger?.error?.({ err: err.message, userId: uid }, 'Failed to query WhatsApp auth keys from database');
    return { ok: false, source: 'none', reason: 'db_error', error: err.message };
  }

  if (!rows || rows.length === 0) {
    return { ok: false, source: 'none', reason: 'empty_db' };
  }

  const tempDir = `${authDir}.tmp-${process.pid}-${Date.now()}`;
  try {
    await mkdir(tempDir, { recursive: true });
    let restoredCount = 0;

    for (const row of rows) {
      if (!row.key_id || !row.value) continue;
      const safeFileName = basename(row.key_id.replace(/\//g, '__').replace(/:/g, '-'));
      if (!safeFileName || safeFileName === '.' || safeFileName === '..') continue;

      const decrypted = decryptCredentialStrict(row.value);
      if (safeFileName.endsWith('.json')) {
        JSON.parse(decrypted);
      }
      await writeFile(join(tempDir, safeFileName), decrypted, 'utf8');
      restoredCount++;
    }

    const staged = await validateLocalAuthDir(tempDir);
    if (!staged.valid) {
      throw new Error(`Restored DB auth is missing or invalid creds.json (${staged.reason})`);
    }

    // Atomic swap: move old dir aside, promote tempDir, then remove old dir
    let backupDir = null;
    if (existsSync(authDir)) {
      backupDir = `${authDir}.old-${Date.now()}`;
      await rename(authDir, backupDir);
    }
    try {
      await rename(tempDir, authDir);
    } catch (swapErr) {
      if (backupDir && existsSync(backupDir)) {
        await rename(backupDir, authDir).catch(() => {});
      }
      throw swapErr;
    }
    if (backupDir) {
      await rm(backupDir, { recursive: true, force: true }).catch(() => {});
    }

    logger?.info?.(
      { userId: uid, restoredCount, registered: staged.registered, driver: 'database_encrypted' },
      'Successfully restored and validated WhatsApp session auth keys from database'
    );
    return { ok: true, source: 'db', restoredCount, registered: staged.registered };
  } catch (err) {
    await rm(tempDir, { recursive: true, force: true }).catch(() => {});
    const isDecryptErr = err instanceof CredentialDecryptError;
    const reason = isDecryptErr ? 'decrypt_error' : 'invalid_db_auth';
    logger?.error?.(
      { err: err.message, userId: uid, reason },
      isDecryptErr
        ? 'Encryption key mismatch while restoring WhatsApp auth keys; DB rows preserved'
        : 'Failed to validate restored WhatsApp auth keys; DB rows preserved'
    );
    return { ok: false, source: 'none', reason, error: err.message };
  }
}

async function insertAuthKeyRow(uid, keyId, payload, db) {
  await db.execute(
    `INSERT INTO whatsapp_auth_keys (user_id, key_id, value, updated_at)
     VALUES (?, ?, ?, NOW())
     ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = NOW()`,
    [uid, keyId, payload]
  );
}

/**
 * Upserts a single auth key file content into MySQL with AES-256-GCM encryption.
 * Skips write if driver is 'persistent_disk'.
 */
async function syncKeyFileToDbInternal(userId, keyId, content, db, logger, skipDriverCheck = false, fence = null) {
  if (!keyId || typeof content !== 'string') return false;
  const uid = Number(userId);

  try {
    if (!(await assertAuthWriteFence(uid, db, logger, fence))) return false;
    if (!skipDriverCheck) {
      const driver = await getStorageDriver(uid, db);
      if (driver === 'persistent_disk') {
        return false; // Isolated to filesystem only
      }
    }

    await insertAuthKeyRow(uid, keyId, encryptCredential(content), db);
    return true;
  } catch (err) {
    logger?.warn?.({ err: err.message, userId: uid, keyId }, 'Failed to sync WhatsApp auth key to database');
    return false;
  }
}

/**
 * Deletes a single auth key file from MySQL.
 */
async function deleteKeyFileFromDbInternal(userId, keyId, db, logger) {
  if (!keyId) return;
  const uid = Number(userId);
  try {
    await db.execute(
      'DELETE FROM whatsapp_auth_keys WHERE user_id = ? AND key_id = ?',
      [uid, keyId]
    );
  } catch (err) {
    logger?.warn?.({ err: err.message, userId: uid, keyId }, 'Failed to delete WhatsApp auth key from database');
  }
}

/**
 * Multi-row upsert of already-encrypted auth keys for one user, in bounded
 * chunks. Returns how many rows were written.
 *
 * Partial failure: a chunk is one statement, so if it fails none of its rows
 * land. To keep the old per-key behaviour (one bad key never blocks the
 * others) a failed chunk falls back to single-row upserts and only the rows
 * that fail individually are lost, exactly as before. The fallback only runs
 * on failure, so the happy path stays at one query per chunk. Re-upserting
 * the same payload is idempotent if a chunk somehow landed before erroring.
 */
async function upsertAuthKeysBatched(uid, rows, db, logger) {
  let written = 0;
  for (const chunk of chunkArray(rows, AUTH_KEY_UPSERT_CHUNK)) {
    try {
      const valuesSql = chunk.map(() => '(?, ?, ?, NOW())').join(', ');
      await db.execute(
        `INSERT INTO whatsapp_auth_keys (user_id, key_id, value, updated_at)
         VALUES ${valuesSql}
         ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = NOW()`,
        chunk.flatMap(({ keyId, payload }) => [uid, keyId, payload])
      );
      written += chunk.length;
    } catch (err) {
      logger?.warn?.(
        { err: err.message, userId: uid, chunkSize: chunk.length },
        'Batched WhatsApp auth key upsert failed; retrying keys individually'
      );
      for (const { keyId, payload } of chunk) {
        try {
          await insertAuthKeyRow(uid, keyId, payload, db);
          written++;
        } catch (rowErr) {
          logger?.warn?.({ err: rowErr.message, userId: uid, keyId }, 'Failed to sync WhatsApp auth key to database');
        }
      }
    }
  }
  return written;
}

/**
 * Deletes auth keys for one user with chunked IN lists, scoped by user_id
 * exactly as the single-key delete. A failed chunk falls back to single-key
 * deletes so one failure cannot block the rest (old per-key behaviour).
 */
async function deleteAuthKeysBatched(uid, keyIds, db, logger) {
  for (const chunk of chunkArray(keyIds, AUTH_KEY_DELETE_CHUNK)) {
    try {
      await db.execute(
        `DELETE FROM whatsapp_auth_keys WHERE user_id = ? AND key_id IN (${placeholders(chunk.length)})`,
        [uid, ...chunk]
      );
    } catch (err) {
      logger?.warn?.(
        { err: err.message, userId: uid, chunkSize: chunk.length },
        'Batched WhatsApp auth key delete failed; retrying keys individually'
      );
      for (const keyId of chunk) {
        await deleteKeyFileFromDbInternal(uid, keyId, db, logger);
      }
    }
  }
}

/**
 * Mirrors one Baileys keys.set batch into MySQL.
 *
 * Entries are deduped by keyId keeping the LAST occurrence: the old code
 * applied entries sequentially, so for a repeated keyId (possible when
 * sanitising category/id collides, e.g. 'a/b' vs 'a__b') only the last
 * set/delete decided the final state. Deduping preserves that final state
 * while making the set and delete sets disjoint, so batching them separately
 * cannot resurrect or wrongly delete a key.
 *
 * The storage driver is resolved once for the whole batch (previously once
 * per set key). Deletes deliberately keep the old behaviour of not checking
 * the driver: they run even for 'persistent_disk', and even if resolving the
 * driver fails (in which case the sets are skipped and logged, instead of
 * retrying the failing SELECT once per key).
 */
async function syncAuthKeyEntriesInternal(uid, entries, db, logger, fence = null) {
  if (entries.length === 0) return;
  if (!(await assertAuthWriteFence(uid, db, logger, fence))) return;
  const byKeyId = new Map();
  for (const entry of entries) byKeyId.set(entry.keyId, entry);
  const sets = [];
  const deleteKeyIds = [];
  for (const { keyId, serialized } of byKeyId.values()) {
    if (serialized) sets.push({ keyId, serialized });
    else deleteKeyIds.push(keyId);
  }

  if (sets.length > 0) {
    let driver = null;
    try {
      driver = await getStorageDriver(uid, db);
    } catch (err) {
      logger?.warn?.(
        { err: err.message, userId: uid, keyCount: sets.length },
        'Failed to resolve storage driver; skipping WhatsApp auth key sync for this batch'
      );
    }
    if (driver && driver !== 'persistent_disk') {
      const rows = [];
      for (const { keyId, serialized } of sets) {
        try {
          rows.push({ keyId, payload: encryptCredential(serialized) });
        } catch (err) {
          logger?.warn?.({ err: err.message, userId: uid, keyId }, 'Failed to sync WhatsApp auth key to database');
        }
      }
      await upsertAuthKeysBatched(uid, rows, db, logger);
    }
  }

  if (deleteKeyIds.length > 0) {
    await deleteAuthKeysBatched(uid, deleteKeyIds, db, logger);
  }
}

/**
 * Completely clears all stored auth keys for a user from MySQL (used on logout or driver switch).
 */
async function clearSessionFromDbInternal(userId, db, logger) {
  const uid = Number(userId);
  try {
    const [result] = await db.execute(
      'DELETE FROM whatsapp_auth_keys WHERE user_id = ?',
      [uid]
    );
    logger?.info?.({ userId: uid, deletedRows: result?.affectedRows || 0 }, 'Cleared WhatsApp auth keys from database');
  } catch (err) {
    logger?.warn?.({ err: err.message, userId: uid }, 'Failed to clear WhatsApp auth keys from database');
  }
}

/**
 * Scans the local session directory and encrypts all .json auth files into MySQL.
 */
async function backupSessionToDbInternal(userId, authDir, db, logger, fence = null) {
  const uid = Number(userId);
  if (!existsSync(authDir)) return 0;

  try {
    if (!(await assertAuthWriteFence(uid, db, logger, fence))) return 0;
    const driver = await getStorageDriver(uid, db);
    if (driver === 'persistent_disk') {
      return 0; // Persistent disk mode strictly avoids DB storage
    }

    const files = await readdir(authDir).catch(() => []);
    const jsonFiles = files.filter(f => f.endsWith('.json'));
    if (jsonFiles.length === 0 || !jsonFiles.includes('creds.json')) {
      return 0;
    }

    // Files are read with the same concurrency as before, but each chunk of
    // up to AUTH_KEY_UPSERT_CHUNK files lands as one multi-row upsert
    // instead of one INSERT per file. `synced` still counts files actually
    // written: unreadable/empty files and per-file encryption failures are
    // skipped, and a failed chunk falls back to per-file upserts (see
    // upsertAuthKeysBatched), so the count matches the old semantics.
    let synced = 0;
    for (const fileChunk of chunkArray(jsonFiles, AUTH_KEY_UPSERT_CHUNK)) {
      const rows = [];
      for (const readBatch of chunkArray(fileChunk, BACKUP_READ_CONCURRENCY)) {
        const results = await Promise.allSettled(
          readBatch.map(async (file) => {
            const content = await readFile(join(authDir, file), 'utf8').catch(() => null);
            if (!content) return null;
            try {
              return { keyId: file, payload: encryptCredential(content) };
            } catch (err) {
              logger?.warn?.({ err: err.message, userId: uid, keyId: file }, 'Failed to sync WhatsApp auth key to database');
              return null;
            }
          })
        );
        for (const r of results) {
          if (r.status === 'fulfilled' && r.value) rows.push(r.value);
        }
      }
      synced += await upsertAuthKeysBatched(uid, rows, db, logger);
    }

    logger?.info?.({ userId: uid, synced }, 'Encrypted and backed up active WhatsApp session auth keys to database');
    return synced;
  } catch (err) {
    logger?.warn?.({ err: err.message, userId: uid }, 'Failed to back up WhatsApp session auth keys to database');
    return 0;
  }
}

export function syncKeyFileToDb(userId, keyId, content, db, logger, skipDriverCheck = false, fence = null) {
  return enqueueAuthWrite(Number(userId), () => syncKeyFileToDbInternal(userId, keyId, content, db, logger, skipDriverCheck, fence));
}

export function deleteKeyFileFromDb(userId, keyId, db, logger) {
  return enqueueAuthWrite(Number(userId), () => deleteKeyFileFromDbInternal(userId, keyId, db, logger));
}

export function clearSessionFromDb(userId, db, logger) {
  return enqueueAuthWrite(Number(userId), () => clearSessionFromDbInternal(userId, db, logger));
}

export function backupSessionToDb(userId, authDir, db, logger, fence = null) {
  // Files are read inside the chain slot, so a backup queued behind a
  // keys.set reads the post-update files, not a stale snapshot.
  return enqueueAuthWrite(Number(userId), () => backupSessionToDbInternal(userId, authDir, db, logger, fence));
}

/**
 * Wraps Baileys auth state saveCreds and keys.set to automatically mirror all updates into MySQL if encrypted DB driver is enabled.
 */
export function wrapAuthStateWithDbSync(userId, authDir, state, saveCreds, db, logger, fence = null) {
  const uid = Number(userId);

  const wrappedSaveCreds = () => {
    // Snapshot synchronously at invocation so chain order matches call order
    // even though state.creds keeps mutating.
    const serialized = state.creds ? JSON.stringify(state.creds, BufferJSON.replacer) : null;
    return enqueueAuthWrite(uid, async () => {
      await saveCreds();
      try {
        if (serialized) {
          await syncKeyFileToDbInternal(uid, 'creds.json', serialized, db, logger, false, fence);
        }
      } catch (err) {
        logger?.warn?.({ err: err.message, userId: uid }, 'Non-fatal error syncing creds.json to DB');
      }
    });
  };

  const originalKeysSet = state.keys.set;
  state.keys.set = (data) => {
    // Serialize values at invocation; writes run sequentially in chain order.
    const entries = [];
    for (const category in data) {
      for (const id in data[category]) {
        const value = data[category][id];
        const keyId = `${category}-${id}.json`.replace(/\//g, '__').replace(/:/g, '-');
        entries.push({ keyId, serialized: value ? JSON.stringify(value, BufferJSON.replacer) : null });
      }
    }
    return enqueueAuthWrite(uid, async () => {
      await originalKeysSet(data);
      try {
        await syncAuthKeyEntriesInternal(uid, entries, db, logger, fence);
      } catch (err) {
        logger?.warn?.({ err: err.message, userId: uid }, 'Non-fatal error syncing keys to DB');
      }
    });
  };

  return { state, saveCreds: wrappedSaveCreds };
}
