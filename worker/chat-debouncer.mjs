import { structuredConsole } from './structured-log.mjs';
/**
 * WhatsApp Inbound Message Debouncer & Fragment Consolidator
 * ---------------------------------------------------------
 * Solves the rapid-fire texting problem where users send fragmented messages
 * (e.g. "When will my order arrive", followed 1s later by "?").
 * Buffers incoming texts within a sliding window (default 2500ms) and consolidates
 * them into a single coherent prompt for the AI engine, preventing token waste
 * and double-reply anomalies.
 */

export function isFastPathPendingReply(text) {
  const clean = String(text || '').trim().toLowerCase().replace(/[.!?]+$/g, '').trim();
  if (!clean || clean.length > 24) return false;
  return /^(?:yes|y|yep|yeah|no|n|nope|ok|okay|cancel|confirm|send|haan|ha|han|nahi|nhi|nahin|rehne do|bhej do|kar do|theek hai|thik hai)$/.test(clean);
}

export class MessageDebouncer {
  /**
   * @param {Object} options
   * @param {number} [options.debounceMs=2500] - Sliding debounce delay in ms
   * @param {number} [options.maxWaitMs=6000] - Hard cap on delay before forced flush
   */
  constructor({ debounceMs = 2500, maxWaitMs = 6000 } = {}) {
    this.debounceMs = debounceMs;
    this.maxWaitMs = maxWaitMs;
    /** @type {Map<string, { timer: NodeJS.Timeout, hardTimer: NodeJS.Timeout, items: Array<any>, firstAt: number, onFlush: Function }>} */
    this.buffers = new Map();
    /** @type {Map<string, Promise<any>>} */
    this.inFlightLocks = new Map();
  }

  /**
   * Build unique buffer key
   * @param {string|number} userId
   * @param {string} remoteJid
   * @returns {string}
   */
  getKey(userId, remoteJid, participant = '') {
    // Group chats share one remoteJid across senders: key by participant too,
    // otherwise different people's fragments merge into one prompt/callback.
    // Strip device suffix (123:4@...) so one sender's devices share a buffer.
    const sender = String(participant || '').replace(/:\d+(?=@)/, '');
    return sender ? `${userId}:${remoteJid}:${sender}` : `${userId}:${remoteJid}`;
  }

  /**
   * Check if text is just orphan punctuation (e.g. "?", "??", "!", "...")
   * @param {string} text
   * @returns {boolean}
   */
  isPunctuationOnly(text) {
    if (!text || typeof text !== 'string') return false;
    const clean = text.trim();
    return clean.length > 0 && clean.length <= 4 && /^[\?\!\.\,\;\:\-\_\~\s]+$/.test(clean);
  }

  /**
   * Enqueue message into the sliding debounce buffer
   * @param {string|number} userId
   * @param {string} remoteJid
   * @param {Object} item - Message packet ({ text, norm, msg, session, senderPhone })
   * @param {Function} onFlush - Callback invoked with consolidated message batch
   */
  enqueue(userId, remoteJid, item, onFlush, options = {}) {
    const key = this.getKey(userId, remoteJid, item?.participant ?? item?.msg?.key?.participant ?? '');
    const text = (item.text || '').trim();
    const now = Date.now();
    const effectiveDebounceMs = Math.max(Number(options?.debounceMs ?? this.debounceMs) || this.debounceMs, 0);
    const effectiveMaxWaitMs = Math.max(Number(options?.maxWaitMs ?? this.maxWaitMs) || this.maxWaitMs, effectiveDebounceMs);

    let entry = this.buffers.get(key);

    if (entry) {
      // Clear sliding timer
      clearTimeout(entry.timer);

      // Append text to existing buffer
      if (this.isPunctuationOnly(text)) {
        // Attach punctuation to the previous message
        const last = entry.items[entry.items.length - 1];
        if (last) {
          last.text = `${(last.text || '').trim()} ${text}`.trim();
        } else {
          entry.items.push(item);
        }
      } else {
        entry.items.push(item);
      }

      // Reset sliding timer
      entry.timer = setTimeout(() => this.flush(key), entry.debounceMs);
    } else {
      // New buffer entry
      entry = {
        items: [item],
        firstAt: now,
        onFlush,
        debounceMs: effectiveDebounceMs,
        timer: null,
        hardTimer: null
      };

      // Flaw 25: Yes/Cancel fast-path flushes immediately without waiting for debounce timer
      if (options?.fastPath !== false && isFastPathPendingReply(text)) {
        this.buffers.set(key, entry);
        this.flush(key);
        return;
      }

      entry.timer = setTimeout(() => this.flush(key), effectiveDebounceMs);
      entry.hardTimer = setTimeout(() => this.flush(key), effectiveMaxWaitMs);
      this.buffers.set(key, entry);
    }
  }

  /**
   * Flush and process consolidated buffer
   * @param {string} key
   */
  flush(key) {
    const entry = this.buffers.get(key);
    if (!entry) return;

    // Clear timers
    clearTimeout(entry.timer);
    clearTimeout(entry.hardTimer);
    this.buffers.delete(key);

    const items = entry.items || [];
    if (items.length === 0) return;

    // Consolidate texts
    const consolidatedText = items
      .map(it => (it.text || '').trim())
      .filter(Boolean)
      .join('\n');

    // Primary representative message (use the latest for timestamp and metadata)
    const primary = items[items.length - 1];

    // Flaw 25: Per-conversation lock ensures parallel flushes execute strictly in order
    const prevLock = this.inFlightLocks.get(key) || Promise.resolve();
    const runTask = prevLock.catch(() => {}).then(async () => {
      try {
        return await entry.onFlush({
          consolidatedText,
          itemCount: items.length,
          items,
          primaryItem: primary
        });
      } catch (err) {
        structuredConsole.error(`[MessageDebouncer] Error in onFlush for ${key}:`, err);
      }
    });
    const tracked = runTask.finally(() => {
      if (this.inFlightLocks.get(key) === tracked) {
        this.inFlightLocks.delete(key);
      }
    });
    this.inFlightLocks.set(key, tracked);
    return tracked;
  }

  /**
  * DIST-04: Flush and process all pending buffers immediately.
   * @returns {Promise<void>}
   */
  async flushAll() {
    const keys = Array.from(this.buffers.keys());
    const promises = [];
    for (const key of keys) {
      try {
        const res = this.flush(key);
        if (res && typeof res.then === 'function') {
          promises.push(res);
        }
      } catch (err) {
        structuredConsole.error(`[MessageDebouncer] Error in flushAll for ${key}:`, err);
      }
    }
    if (promises.length > 0) {
      await Promise.allSettled(promises);
    }
  }

  /**
   * Cancel and discard any pending buffer for a user
   * @param {string|number} userId
   * @param {string} remoteJid
   */
  cancel(userId, remoteJid, participant = '') {
    const key = this.getKey(userId, remoteJid, participant);
    const entry = this.buffers.get(key);
    if (entry) {
      clearTimeout(entry.timer);
      clearTimeout(entry.hardTimer);
      this.buffers.delete(key);
    }
  }

  /**
   * Check if a buffer is currently accumulating messages
   * @param {string|number} userId
   * @param {string} remoteJid
   * @returns {boolean}
   */
  hasPending(userId, remoteJid, participant = '') {
    return this.buffers.has(this.getKey(userId, remoteJid, participant));
  }
}

export function getDebounceTimingConfig(env = process.env) {
  return {
    defaultDebounceMs: Math.max(Number(env.INBOUND_DEBOUNCE_MS || 2500) || 2500, 50),
    defaultMaxWaitMs: Math.max(Number(env.INBOUND_MAX_WAIT_MS || 6000) || 6000, 100),
    ownerDebounceMs: Math.max(Number(env.OWNER_DEBOUNCE_MS || 800) || 800, 50),
    ownerMaxWaitMs: Math.max(Number(env.OWNER_MAX_WAIT_MS || 1500) || 1500, 100)
  };
}

export function resolveDebounceOptions({ isPersonalMode = false, isAdminCaller = false } = {}, env = process.env) {
  const cfg = getDebounceTimingConfig(env);
  if (isPersonalMode && isAdminCaller) {
    return { debounceMs: cfg.ownerDebounceMs, maxWaitMs: cfg.ownerMaxWaitMs };
  }
  return { debounceMs: cfg.defaultDebounceMs, maxWaitMs: cfg.defaultMaxWaitMs };
}

// Global debouncer instance
const _defaultTiming = getDebounceTimingConfig();
export const globalDebouncer = new MessageDebouncer({
  debounceMs: _defaultTiming.defaultDebounceMs,
  maxWaitMs: _defaultTiming.defaultMaxWaitMs
});


// Alias export for backwards/flexible compatibility
export { MessageDebouncer as ChatDebouncer };
