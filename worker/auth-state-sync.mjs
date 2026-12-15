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
// enqueue order = invocation order. (Cross-process overlap during a rolling
// deploy is NOT covered — that needs a DB version/fencing column.)
const _authWriteChains = new Map();
function enqueueAuthWrite(uid, fn) {
  const prev = _authWriteChains.get(uid) || Promise.resolve();
  const run = prev.then(fn, fn);
  const tail = run.catch(() => {});
  _authWriteChains.set(uid, tail);
  tail.then(() => { if (_authWriteChains.get(uid) === tail) _authWriteChains.delete(uid); });
  return run;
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

/**
 * Upserts a single auth key file content into MySQL with AES-256-GCM encryption.
 * Skips write if driver is 'persistent_disk'.
 */
async function syncKeyFileToDbInternal(userId, keyId, content, db, logger, skipDriverCheck = false) {
  if (!keyId || typeof content !== 'string') return false;
  const uid = Number(userId);

  try {
    if (!skipDriverCheck) {
      const driver = await getStorageDriver(uid, db);
      if (driver === 'persistent_disk') {
        return false; // Isolated to filesystem only
      }
    }

    const payload = encryptCredential(content);
    await db.execute(
      `INSERT INTO whatsapp_auth_keys (user_id, key_id, value, updated_at)
       VALUES (?, ?, ?, NOW())
       ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = NOW()`,
      [uid, keyId, payload]
    );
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
async function backupSessionToDbInternal(userId, authDir, db, logger) {
  const uid = Number(userId);
  if (!existsSync(authDir)) return 0;

  try {
    const driver = await getStorageDriver(uid, db);
    if (driver === 'persistent_disk') {
      return 0; // Persistent disk mode strictly avoids DB storage
    }

    const files = await readdir(authDir).catch(() => []);
    const jsonFiles = files.filter(f => f.endsWith('.json'));
    if (jsonFiles.length === 0 || !jsonFiles.includes('creds.json')) {
      return 0;
    }

    let synced = 0;
    const batchSize = 10;
    for (let i = 0; i < jsonFiles.length; i += batchSize) {
      const batch = jsonFiles.slice(i, i + batchSize);
      const results = await Promise.allSettled(
        batch.map(async (file) => {
          const content = await readFile(join(authDir, file), 'utf8').catch(() => null);
          if (!content) return false;
          return await syncKeyFileToDbInternal(uid, file, content, db, logger, true);
        })
      );
      for (const r of results) {
        if (r.status === 'fulfilled' && r.value) synced++;
      }
    }

    logger?.info?.({ userId: uid, synced }, 'Encrypted and backed up active WhatsApp session auth keys to database');
    return synced;
  } catch (err) {
    logger?.warn?.({ err: err.message, userId: uid }, 'Failed to back up WhatsApp session auth keys to database');
    return 0;
  }
}

export function syncKeyFileToDb(userId, keyId, content, db, logger, skipDriverCheck = false) {
  return enqueueAuthWrite(Number(userId), () => syncKeyFileToDbInternal(userId, keyId, content, db, logger, skipDriverCheck));
}

export function deleteKeyFileFromDb(userId, keyId, db, logger) {
  return enqueueAuthWrite(Number(userId), () => deleteKeyFileFromDbInternal(userId, keyId, db, logger));
}

export function clearSessionFromDb(userId, db, logger) {
  return enqueueAuthWrite(Number(userId), () => clearSessionFromDbInternal(userId, db, logger));
}

export function backupSessionToDb(userId, authDir, db, logger) {
  // Files are read inside the chain slot, so a backup queued behind a
  // keys.set reads the post-update files, not a stale snapshot.
  return enqueueAuthWrite(Number(userId), () => backupSessionToDbInternal(userId, authDir, db, logger));
}

/**
 * Wraps Baileys auth state saveCreds and keys.set to automatically mirror all updates into MySQL if encrypted DB driver is enabled.
 */
export function wrapAuthStateWithDbSync(userId, authDir, state, saveCreds, db, logger) {
  const uid = Number(userId);

  const wrappedSaveCreds = () => {
    // Snapshot synchronously at invocation so chain order matches call order
    // even though state.creds keeps mutating.
    const serialized = state.creds ? JSON.stringify(state.creds, BufferJSON.replacer) : null;
    return enqueueAuthWrite(uid, async () => {
      await saveCreds();
      try {
        if (serialized) {
          await syncKeyFileToDbInternal(uid, 'creds.json', serialized, db, logger);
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
        for (const { keyId, serialized } of entries) {
          if (serialized) await syncKeyFileToDbInternal(uid, keyId, serialized, db, logger);
          else await deleteKeyFileFromDbInternal(uid, keyId, db, logger);
        }
      } catch (err) {
        logger?.warn?.({ err: err.message, userId: uid }, 'Non-fatal error syncing keys to DB');
      }
    });
  };

  return { state, saveCreds: wrappedSaveCreds };
}
