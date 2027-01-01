import crypto from 'crypto';
import { readFile, readdir } from 'fs/promises';
import { join } from 'path';
import { generateMessageID } from '@whiskeysockets/baileys';
import { createBoundedCache } from './bounded-cache.mjs';

export function createMemoryCache(maxEntries = 2000, ttlMs = 15 * 60 * 1000) {
  const store = createBoundedCache({ maxEntries, ttlMs });
  return {
    get(key) { return store.get(key); },
    set(key, value) { store.set(key, value); },
    del(key) { store.delete(key); },
    flushAll() { store.clear(); },
    get size() { return store.size; },
  };
}

export function generateDeterministicMessageId(queueId) {
  if (!queueId) {
    return (typeof generateMessageID === 'function') ? generateMessageID() : `WG_${Date.now()}`;
  }
  if (process.env.WA_MESSAGE_ID_FORMAT === 'literal') {
    return `WG_${queueId}`;
  }
  const hash = crypto.createHash('sha256').update(`WG_${queueId}`).digest('hex').toUpperCase();
  return '3EB0' + hash.substring(0, 18);
}

export function createBaileysHelpers({ db, logger, sessionDir, defaultCountryCode = '1' }) {
  const msgRetryCounterCache = createMemoryCache(2000, 15 * 60 * 1000);
  // Bounded TTL/LRU (Phase 5). Recipient cache: 5000 entries, per-entry
  // expiry in the value (24h exists / 15min not-exists) inside a 24h cap.
  const memoryMessageStore = createBoundedCache({ maxEntries: 2000, ttlMs: 15 * 60 * 1000 });
  const recipientLookupCache = createBoundedCache({ maxEntries: 5000, ttlMs: 24 * 3600 * 1000 });
  const recipientLookupInFlight = createBoundedCache({ maxEntries: 5000, ttlMs: 60 * 1000 });

  async function storeBaileysMessage(userId, remoteJid, messageId, fromMe, participant, messageProto) {
    if (!messageId || !messageProto) return;
    try {
      // Tenant-scoped key: message ids are not globally unique across
      // tenants, so user+remote+id prevents cross-tenant collisions.
      memoryMessageStore.set(`${userId}:${remoteJid}:${messageId}`, messageProto);

      const dataStr = JSON.stringify(messageProto);
      await db.execute(
        `INSERT INTO baileys_message_store (user_id, remote_jid, message_id, from_me, participant, message_data)
         VALUES (?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE message_data = VALUES(message_data)`,
        [userId, remoteJid, messageId, fromMe ? 1 : 0, participant || null, dataStr]
      );
    } catch (err) {
      logger.warn({ err: err.message, messageId }, 'Could not persist message to baileys_message_store');
    }
  }

  async function getBaileysMessage(userId, key) {
    if (!key?.id || userId === null || userId === undefined) return undefined;
    const memoryKey = `${userId}:${key.remoteJid || ''}:${key.id}`;
    if (memoryMessageStore.has(memoryKey)) {
      return memoryMessageStore.get(memoryKey);
    }

    try {
      // Tenant-scoped: uses unique (user_id, remote_jid, message_id).
      // The old message_id+remote_jid lookup full-scanned the store
      // and could return another tenant's message on id collision.
      const [rows] = await db.execute(
        'SELECT message_data FROM baileys_message_store WHERE user_id = ? AND remote_jid = ? AND message_id = ? LIMIT 1',
        [userId, key.remoteJid || '', key.id]
      );
      if (rows && rows[0]?.message_data) {
        return typeof rows[0].message_data === 'string' ? JSON.parse(rows[0].message_data) : rows[0].message_data;
      }

      const [queueRows] = await db.execute(
        'SELECT body FROM message_queue WHERE user_id = ? AND provider_message_id = ? LIMIT 1',
        [userId, key.id]
      );
      if (queueRows && queueRows[0]?.body) {
        return { conversation: String(queueRows[0].body) };
      }
    } catch (err) {
      logger.warn({ err: err.message, keyId: key.id }, 'Error retrieving message in getMessage');
    }
    return undefined;
  }

  async function verifyRecipientLookup(sock, recipientJid, cleanPhone) {
    const cacheKey = cleanPhone || recipientJid;
    const cached = recipientLookupCache.get(cacheKey);
    if (cached && cached.expiresAt > Date.now()) {
      return cached;
    }

    if (recipientLookupInFlight.has(cacheKey)) {
      return await recipientLookupInFlight.get(cacheKey);
    }

    const lookupPromise = (async () => {
      try {
        const matches = await sock.onWhatsApp(recipientJid);
        const match = Array.isArray(matches) ? matches.find((m) => m.exists) : null;
        const result = {
          exists: Boolean(match),
          jid: match?.jid || recipientJid,
          transientError: false,
          expiresAt: Date.now() + (match ? 24 * 3600 * 1000 : 15 * 60 * 1000)
        };

        recipientLookupCache.set(cacheKey, result);
        return result;
      } catch (err) {
        logger.warn({ err: err.message, recipientJid }, 'onWhatsApp upstream query error; treating as transient');
        return { exists: true, jid: recipientJid, transientError: true, expiresAt: Date.now() + 60000 };
      } finally {
        recipientLookupInFlight.delete(cacheKey);
      }
    })();

    recipientLookupInFlight.set(cacheKey, lookupPromise);
    return await lookupPromise;
  }

  async function isRecipientSuppressedInDb(userId, normalizedRecipient) {
    if (!normalizedRecipient) return false;
    try {
      const [rows] = await db.execute(
        'SELECT 1 FROM recipient_suppressions WHERE user_id = ? AND (normalized_phone = ? OR phone = ?) LIMIT 1',
        [userId, normalizedRecipient, normalizedRecipient]
      );
      return rows.length > 0;
    } catch (error) {
      if (error?.code === 'ER_NO_SUCH_TABLE' || error?.errno === 1146) {
        return false;
      }
      logger.warn({ error: error.message, userId }, 'Failed checking recipient suppressions table');
      return false;
    }
  }

  // Assistant callers opt into preserving the canonical international PN from
  // WhatsApp JIDs and LID mappings, while bare local numbers and legacy
  // callers retain their existing default-country normalization.
  async function resolveJidToPhone(userId, jid, session = null, { preserveInternational = false } = {}) {
    if (!jid) return '';
    const rawJid = String(jid).trim();

    if (rawJid === 'status@broadcast' || rawJid.endsWith('@newsletter') || rawJid.endsWith('@broadcast')) {
      return '';
    }

    if (rawJid.endsWith('@g.us')) {
      return rawJid;
    }

    if (rawJid.endsWith('@s.whatsapp.net')) {
      let digits = rawJid.split('@')[0].split(':')[0].replace(/\D/g, '');
      if (digits.length === 10 && defaultCountryCode && !preserveInternational) {
        digits = `${defaultCountryCode}${digits}`;
      }
      return digits;
    }

    if (rawJid.endsWith('@lid')) {
      const lidUser = rawJid.split('@')[0].split(':')[0].replace(/\D/g, '');
      let resolvedPn = null;

      try {
        if (session?.sock?.signalRepository?.lidMapping?.getPNForLID) {
          resolvedPn = await session.sock.signalRepository.lidMapping.getPNForLID(rawJid);
        }
      } catch (_) {}

      if (!resolvedPn) {
        try {
          const authDir = join(sessionDir, `user_${userId}`);
          const reverseFile = join(authDir, `lid-mapping-${lidUser}_reverse.json`);
          const raw = await readFile(reverseFile, 'utf8').catch(() => null);
          if (raw) {
            resolvedPn = JSON.parse(raw.trim());
          }
        } catch (_) {}
      }

      if (!resolvedPn) {
        try {
          const authDir = join(sessionDir, `user_${userId}`);
          const files = await readdir(authDir).catch(() => []);
          for (const f of files) {
            if (f.startsWith('lid-mapping-') && !f.endsWith('_reverse.json') && f.endsWith('.json')) {
              const content = await readFile(join(authDir, f), 'utf8').catch(() => '');
              if (content.includes(lidUser)) {
                const m = f.match(/^lid-mapping-(\d+)\.json$/);
                if (m && m[1]) {
                  resolvedPn = m[1];
                  break;
                }
              }
            }
          }
        } catch (_) {}
      }

      if (resolvedPn) {
        let digits = String(resolvedPn).split('@')[0].split(':')[0].replace(/\D/g, '');
        if (digits.length === 10 && defaultCountryCode && !preserveInternational) {
          digits = `${defaultCountryCode}${digits}`;
        }
        return digits;
      }

      return lidUser;
    }

    let digits = rawJid.split('@')[0].replace(/\D/g, '');
    if (digits.length > 12) {
      try {
        const authDir = join(sessionDir, `user_${userId}`);
        const reverseFile = join(authDir, `lid-mapping-${digits}_reverse.json`);
        const raw = await readFile(reverseFile, 'utf8').catch(() => null);
        if (raw) {
          const resolved = JSON.parse(raw.trim());
          if (resolved) {
            let pn = String(resolved).split('@')[0].split(':')[0].replace(/\D/g, '');
            if (pn.length === 10 && defaultCountryCode && !preserveInternational) {
              pn = `${defaultCountryCode}${pn}`;
            }
            return pn;
          }
        }
      } catch (_) {}
    }
    if (digits.startsWith('00')) {
      digits = digits.slice(2);
    }
    if (digits.length === 11 && digits.startsWith('0') && defaultCountryCode) {
      digits = `${defaultCountryCode}${digits.slice(1)}`;
    }
    if (digits.length === 10 && defaultCountryCode) {
      digits = `${defaultCountryCode}${digits}`;
    }
    return digits;
  }

  return {
    msgRetryCounterCache,
    storeBaileysMessage,
    getBaileysMessage,
    _cacheSizes: () => ({ memoryMessageStore: memoryMessageStore.size, recipientLookupCache: recipientLookupCache.size }),
    verifyRecipientLookup,
    isRecipientSuppressedInDb,
    generateDeterministicMessageId,
    resolveJidToPhone,
  };
}
