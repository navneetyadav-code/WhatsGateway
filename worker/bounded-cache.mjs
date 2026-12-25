/**
 * Shared bounded TTL/LRU cache (Phase 5).
 *
 * Several worker caches were plain Maps keyed by tenant/sender/domain
 * with no size bound, so distinct senders/domains grew memory without
 * limit for the life of the process. This is the one implementation
 * they share: hard maxEntries (LRU eviction, get() touches), optional
 * per-entry TTL, and a size getter for tests/monitoring.
 */
export function createBoundedCache({ maxEntries = 1000, ttlMs = 0, now = Date.now } = {}) {
  const cap = Math.max(1, Math.floor(Number(maxEntries) || 1000));
  const entries = new Map(); // key -> { value, expiresAt }
  return {
    get(key) {
      const entry = entries.get(key);
      if (!entry) return undefined;
      if (entry.expiresAt !== null && now() >= entry.expiresAt) {
        entries.delete(key);
        return undefined;
      }
      // LRU touch: re-insert as most-recently-used.
      entries.delete(key);
      entries.set(key, entry);
      return entry.value;
    },
    set(key, value, entryTtlMs = ttlMs) {
      entries.delete(key);
      entries.set(key, {
        value,
        expiresAt: entryTtlMs > 0 ? now() + entryTtlMs : null,
      });
      while (entries.size > cap) {
        entries.delete(entries.keys().next().value);
      }
    },
    has(key) {
      return this.get(key) !== undefined;
    },
    delete(key) {
      return entries.delete(key);
    },
    clear() {
      entries.clear();
    },
    /** Drop expired entries; returns how many were removed. */
    prune() {
      if (!(ttlMs > 0)) return 0;
      let removed = 0;
      const at = now();
      for (const [key, entry] of entries) {
        if (entry.expiresAt !== null && at >= entry.expiresAt) {
          entries.delete(key);
          removed += 1;
        }
      }
      return removed;
    },
    get size() {
      return entries.size;
    },
    get maxEntries() {
      return cap;
    },
  };
}
