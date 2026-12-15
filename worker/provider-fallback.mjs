/**
 * Rate-limited Provider Failure Fallback Helper
 * ---------------------------------------------
 * Ensures that when all LLM providers fail (503/429/400) during a debounced
 * reply, the user receives one short deterministic fallback message instead of
 * silence, without spamming if repeated failures occur within the cooldown.
 */

export const PROVIDER_FAILURE_FALLBACK_TEXT =
  'Sorry, I could not process that right now. Please try again in a minute.';

const DEFAULT_COOLDOWN_MS = 3 * 60 * 1000;

export class ProviderFallbackTracker {
  constructor(cooldownMs = DEFAULT_COOLDOWN_MS) {
    this.cooldownMs = cooldownMs;
    this.lastSent = new Map();
  }

  shouldSend(userId, conversationId, now = Date.now(), { force = false } = {}) {
    if (!userId || !conversationId) return false;
    const key = `${userId}:${conversationId}`;
    const prev = this.lastSent.get(key) || 0;
    // force = the owner's own personal chat: every message he sends gets an
    // answer, so the anti-spam cooldown must never turn a failure into silence.
    if (!force && now - prev < this.cooldownMs) {
      return false;
    }
    this.lastSent.set(key, now);
    if (this.lastSent.size > 2000) {
      for (const [k, ts] of this.lastSent.entries()) {
        if (now - ts >= this.cooldownMs) this.lastSent.delete(k);
      }
    }
    return true;
  }
}
