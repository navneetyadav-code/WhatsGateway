/**
 * Short-TTL in-process caches for inbound-message configuration reads.
 *
 * Why: every inbound WhatsApp message used to re-SELECT the same
 * ai_agent_settings row, ai_provider_keys rows, users.phone and (per
 * debounced AI turn) the contacts caller-role lookup. A burst of
 * fragmented messages from one sender therefore repeated those reads
 * once per fragment, before the debouncer consolidated them into one
 * AI turn.
 *
 * Freshness contract (explicit bound): entries live at most
 * INBOUND_CONFIG_CACHE_TTL_MS (default 5000 ms, env-overridable,
 * 0 disables caching). There is no PHP-dashboard -> worker invalidation
 * channel, so dashboard settings saves, provider-key rotation/demotion
 * and contact add/remove become visible to the inbound pipeline within
 * that TTL, and never later: expiry is checked on every read against
 * the stored timestamp, per worker process. Opt-out/opt-in handling is
 * NOT cached (suppression checks always hit the DB), and failed or
 * missing-row loads are never cached, so error paths retry on the next
 * message exactly as before.
 *
 * Tenant isolation: keys are always scoped by user_id (config bundle)
 * or user_id + sender digits (caller role); values are cloned on both
 * store and read so downstream mutation (credential decryption,
 * provider-key ordering) can never leak into a later message or tenant.
 */

function resolveTtlMs(env = process.env) {
  const raw = Number(env.INBOUND_CONFIG_CACHE_TTL_MS);
  if (Number.isFinite(raw) && raw >= 0) return Math.min(raw, 60_000);
  return 5_000;
}

export const INBOUND_CONFIG_CACHE_TTL_MS = resolveTtlMs();

function cloneValue(value) {
  if (value === null || typeof value !== 'object') return value;
  try {
    return structuredClone(value);
  } catch {
    return Array.isArray(value) ? value.map(cloneValue) : { ...value };
  }
}

export function createTtlCache({ ttlMs = INBOUND_CONFIG_CACHE_TTL_MS, now = Date.now, maxEntries = 1000 } = {}) {
  const entries = new Map();
  return {
    get(key) {
      if (!(ttlMs > 0)) return undefined;
      const entry = entries.get(key);
      if (!entry) return undefined;
      if (now() - entry.storedAt >= ttlMs) {
        entries.delete(key);
        return undefined;
      }
      return cloneValue(entry.value);
    },
    set(key, value) {
      if (!(ttlMs > 0)) return;
      entries.delete(key);
      entries.set(key, { value: cloneValue(value), storedAt: now() });
      while (entries.size > maxEntries) {
        entries.delete(entries.keys().next().value);
      }
    },
    invalidate(key) {
      entries.delete(key);
    },
    clear() {
      entries.clear();
    },
    get size() {
      return entries.size;
    },
  };
}

/** Per-user bundle: { settings, providerKeyRows, userPhone } raw DB rows. */
export const inboundConfigCache = createTtlCache();

/** Per user_id+sender-digits caller role: 'customer' | 'guest'.
 * Authorization-adjacent, so its TTL is hard-capped at 10s (Phase 5)
 * even if INBOUND_CONFIG_CACHE_TTL_MS is raised: a contact removed
 * from the allowlist loses caller role within 10 seconds. API-key
 * authentication itself is never cached (revoked keys fail on the
 * very next request; see ApiCredentials.php). */
export const inboundCallerRoleCache = createTtlCache({ ttlMs: Math.min(INBOUND_CONFIG_CACHE_TTL_MS, 10000) });
