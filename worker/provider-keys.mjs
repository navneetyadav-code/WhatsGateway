/**
 * Multi-Key Provider Rotation, Cooldown & Usage Tracking
 * -----------------------------------------------------
 * Builds ordered key lists per provider (ai_provider_keys priority ASC, with legacy
 * ai_agent_settings keys as last resort), tracks per-key rate-limit/error cooldowns
 * in memory, classifies request errors (400) vs key/transient errors (429/503/5xx),
 * and updates ai_provider_keys.last_used_at without ever logging key secrets.
 */

import crypto from 'node:crypto';
import { decryptCredential } from './crypto-helper.mjs';

const TEN_MINUTES_MS = 10 * 60 * 1000;
const ONE_MINUTE_MS = 60 * 1000;
const THIRTY_SECONDS_MS = 30 * 1000;

function keyFingerprint(keyEntry) {
  if (keyEntry?.id) return `id:${keyEntry.id}`;
  const hash = crypto.createHash('sha256').update(String(keyEntry?.apiKey || '')).digest('hex').slice(0, 12);
  return `h:${hash}`;
}

export function parseRetryAfterMs(retryAfter) {
  if (!retryAfter) return null;
  const raw = String(retryAfter).trim();
  if (/^\d+(\.\d+)?$/.test(raw)) {
    const secs = Number(raw);
    return Math.max(5_000, Math.min(secs * 1000, 3_600_000));
  }
  const dateMs = Date.parse(raw);
  if (!Number.isNaN(dateMs)) {
    const delta = dateMs - Date.now();
    if (delta > 0) {
      return Math.max(5_000, Math.min(delta, 3_600_000));
    }
  }
  return null;
}

export function classifyProviderError(err) {
  const status = Number(err?.status || 0) || (() => {
    const m = String(err?.message || '').match(/\bstatus\s+(\d{3})\b/i);
    return m ? Number(m[1]) : 0;
  })();
  const msg = String(err?.message || '');

  // HTTP 400 (schema / tool-call validation / bad request) is a request error, not a key error,
  // EXCEPT when the 400 is actually an invalid/expired API key or key-specific model error (e.g. Gemini API_KEY_INVALID).
  const isKeyOrModelAuthError = /api.?key|invalid.?key|expired|permission|quota|billing|model.*not.*found|not_found/i.test(msg);
  const isRequestError = status === 400 && !isKeyOrModelAuthError;
  const isDailyLimit = /tokens per day|TPD|daily|quota/i.test(msg);
  const isRateLimit = status === 429 || /rate limit|too many requests/i.test(msg);
  const isAuthOrQuota = status === 401 || status === 403 || status === 402;

  return {
    status,
    isRequestError,
    isRateLimit,
    isDailyLimit,
    isAuthOrQuota,
  };
}

export class KeyCooldownTracker {
  constructor() {
    this.cooldowns = new Map();
    this.roundRobinCursor = new Map();
  }

  /**
   * Flaw 9 & 10: Check both in-memory cooldown and persisted DB key health/circuit-breaker state
   * (so dead/rate-limited keys stay skipped across deploys, and >=5 consecutive failures trip circuit).
   */
  isCooledDown(keyEntry, now = Date.now()) {
    const fp = keyFingerprint(keyEntry);
    const until = this.cooldowns.get(fp);
    if (until) {
      if (now < until) return true;
      this.cooldowns.delete(fp);
    }

    const dbStatus = String(keyEntry?.status || '').toLowerCase();
    const failCount = Number(keyEntry?.fail_count || 0);
    const lastUsedMs = keyEntry?.last_used_at ? Date.parse(String(keyEntry.last_used_at).replace(' ', 'T') + (String(keyEntry.last_used_at).includes('T') || String(keyEntry.last_used_at).endsWith('Z') ? '' : 'Z')) : NaN;
    if (dbStatus === 'invalid' && Number.isFinite(lastUsedMs) && (now - lastUsedMs) < TEN_MINUTES_MS) {
      return true;
    }
    if ((dbStatus === 'quota_exceeded' || failCount >= 5) && Number.isFinite(lastUsedMs) && (now - lastUsedMs) < TEN_MINUTES_MS) {
      return true;
    }
    if (dbStatus === 'rate_limited' && Number.isFinite(lastUsedMs) && (now - lastUsedMs) < ONE_MINUTE_MS) {
      return true;
    }
    return false;
  }

  /**
   * Flaw 9: Round-robin load-balance active DB keys for a provider so key-1 is not exhausted first every time.
   * Preserves legacy/env fallback keys at the end.
   */
  orderKeysBalanced(entries, provider) {
    if (!Array.isArray(entries) || entries.length <= 1) return entries;
    const dbKeys = entries.filter(e => e.source === 'ai_provider_keys');
    const tailKeys = entries.filter(e => e.source !== 'ai_provider_keys');
    if (dbKeys.length <= 1) return entries;
    const prov = String(provider || 'default');
    const idx = (this.roundRobinCursor.get(prov) || 0) % dbKeys.length;
    this.roundRobinCursor.set(prov, (idx + 1) % dbKeys.length);
    return [...dbKeys.slice(idx), ...dbKeys.slice(0, idx), ...tailKeys];
  }

  markFailed(keyEntry, err, now = Date.now()) {
    const fp = keyFingerprint(keyEntry);
    const info = classifyProviderError(err);
    let durationMs = THIRTY_SECONDS_MS;

    const retryMs = parseRetryAfterMs(err?.retryAfter);
    if (retryMs !== null) {
      durationMs = retryMs;
    } else if (info.isDailyLimit || info.isAuthOrQuota) {
      durationMs = TEN_MINUTES_MS;
    } else if (info.isRateLimit) {
      durationMs = ONE_MINUTE_MS;
    } else if (info.status >= 500) {
      durationMs = THIRTY_SECONDS_MS;
    }

    this.cooldowns.set(fp, now + durationMs);
    return durationMs;
  }

  clear(keyEntry) {
    this.cooldowns.delete(keyFingerprint(keyEntry));
  }
}

export const globalKeyCooldowns = new KeyCooldownTracker();

/**
 * Builds ordered key lists per provider (`gemini`, `groq`, `custom`).
 * `ai_provider_keys` (sorted priority ASC, id ASC) come first; legacy `ai_agent_settings`
 * keys and env fallbacks are appended only as last-resort entries if not already present.
 */
export function buildOrderedProviderKeys({
  rows = [],
  aiSettings = {},
  envKeys = {},
  canUseGlobalAiFallback = false,
  decryptFn = decryptCredential,
} = {}) {
  const lists = { gemini: [], groq: [], custom: [] };
  const seen = { gemini: new Set(), groq: new Set(), custom: new Set() };

  const pushUnique = (prov, entry) => {
    if (!lists[prov] || !entry?.apiKey) return;
    const trimmed = String(entry.apiKey).trim();
    if (!trimmed || seen[prov].has(trimmed)) return;
    seen[prov].add(trimmed);
    lists[prov].push({ ...entry, apiKey: trimmed });
  };

  for (const pk of rows || []) {
    const rawProv = String(pk.provider || '').toLowerCase();
    const prov = (rawProv === 'openrouter' || rawProv === 'custom') ? 'custom' : rawProv;
    if (!lists[prov]) continue;
    const decrypted = decryptFn(pk.api_key);
    if (!decrypted) continue;
    pushUnique(prov, {
      id: pk.id ?? null,
      provider: prov,
      label: pk.label || `Key #${pk.priority ?? lists[prov].length + 1}`,
      priority: Number(pk.priority ?? lists[prov].length + 1),
      apiKey: decrypted,
      model: pk.model || null,
      endpoint: pk.endpoint || null,
      status: pk.status || 'active',
      fail_count: Number(pk.fail_count || 0),
      last_used_at: pk.last_used_at || null,
      source: 'ai_provider_keys',
    });
  }

  // Legacy ai_agent_settings keys: last-resort fallback only, never shadow ai_provider_keys
  if (aiSettings.gemini_api_key) {
    pushUnique('gemini', {
      id: null,
      provider: 'gemini',
      label: 'Legacy Settings Key',
      priority: 999,
      apiKey: aiSettings.gemini_api_key,
      model: aiSettings.gemini_model || null,
      endpoint: null,
      source: 'legacy',
    });
  }
  if (aiSettings.groq_api_key) {
    pushUnique('groq', {
      id: null,
      provider: 'groq',
      label: 'Legacy Settings Key',
      priority: 999,
      apiKey: aiSettings.groq_api_key,
      model: aiSettings.groq_model || null,
      endpoint: null,
      source: 'legacy',
    });
  }
  const legacyCustom = aiSettings.custom_api_key || aiSettings.openrouter_api_key;
  if (legacyCustom) {
    pushUnique('custom', {
      id: null,
      provider: 'custom',
      label: 'Legacy Settings Key',
      priority: 999,
      apiKey: legacyCustom,
      model: aiSettings.custom_model || aiSettings.openrouter_model || null,
      endpoint: aiSettings.custom_endpoint || null,
      source: 'legacy',
    });
  }

  if (canUseGlobalAiFallback) {
    if (envKeys.GEMINI_API_KEY) {
      pushUnique('gemini', {
        id: null,
        provider: 'gemini',
        label: 'Env Fallback Key',
        priority: 1000,
        apiKey: envKeys.GEMINI_API_KEY,
        model: null,
        endpoint: null,
        source: 'env',
      });
    }
    if (envKeys.GROQ_API_KEY) {
      pushUnique('groq', {
        id: null,
        provider: 'groq',
        label: 'Env Fallback Key',
        priority: 1000,
        apiKey: envKeys.GROQ_API_KEY,
        model: null,
        endpoint: null,
        source: 'env',
      });
    }
    const envCustom = envKeys.CUSTOM_API_KEY || envKeys.OPENROUTER_API_KEY;
    if (envCustom) {
      pushUnique('custom', {
        id: null,
        provider: 'custom',
        label: 'Env Fallback Key',
        priority: 1000,
        apiKey: envCustom,
        model: envKeys.CUSTOM_MODEL || null,
        endpoint: envKeys.CUSTOM_ENDPOINT || null,
        source: 'env',
      });
    }
  }

  return lists;
}

/**
 * Updates ai_provider_keys.last_used_at / status / fail_count for keys from DB.
 */
export async function recordProviderKeyUsage({ db, keyEntry, ok, err = null }) {
  if (!db || !keyEntry?.id) return;
  try {
    if (ok) {
      await db.execute(
        "UPDATE ai_provider_keys SET last_used_at = NOW(), status = 'active', last_error = NULL, fail_count = 0 WHERE id = ?",
        [keyEntry.id]
      );
      return;
    }

    const info = classifyProviderError(err);
    let dbStatus = 'error';
    if (info.isDailyLimit) dbStatus = 'quota_exceeded';
    else if (info.isRateLimit) dbStatus = 'rate_limited';
    else if (info.isAuthOrQuota) dbStatus = 'invalid';

    const cleanErr = String(err?.message || 'Provider error').slice(0, 400);
    await db.execute(
      'UPDATE ai_provider_keys SET last_used_at = NOW(), status = ?, last_error = ?, fail_count = fail_count + 1 WHERE id = ?',
      [dbStatus, cleanErr, keyEntry.id]
    );
  } catch {
    // Non-fatal usage tracking
  }
}
