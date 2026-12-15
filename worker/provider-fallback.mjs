/**
 * Rate-limited Provider Failure Fallback Helper
 * ---------------------------------------------
 * Ensures that when all LLM providers fail (503/429/400) during a debounced
 * reply, the user receives one short deterministic fallback message instead of
 * silence, without spamming if repeated failures occur within the cooldown.
 */

import { detectUserLanguage } from './digest-i18n.mjs';

export const PROVIDER_FAILURE_FALLBACK_TEXT =
  'Sorry, I could not process that right now. Please try again in a minute.';

export function getProviderFailureFallbackText(userText = '') {
  const lang = detectUserLanguage(userText);
  if (lang === 'hi') {
    return 'माफ़ कीजिए, अभी यह अनुरोध पूरा नहीं हो सका। कृपया थोड़ी देर में फिर से कोशिश करें।';
  }
  if (lang === 'hinglish') {
    return 'Sorry, abhi AI service respond nahi kar pa rahi hai. Thodi der me dubara try karein.';
  }
  return PROVIDER_FAILURE_FALLBACK_TEXT;
}

export async function recordFailedAiRequest(db, { userId, conversationId, sessionUuid = null, userText = '', errorMessage = '' } = {}) {
  if (!db || !userId || !conversationId) return;
  try {
    await db.execute(
      `INSERT INTO ai_action_audit_log (user_id, conversation_id, session_uuid, tool_slug, input_payload, output_payload)
       VALUES (?, ?, ?, 'ai_provider_failure', ?, ?)`,
      [
        userId,
        conversationId,
        sessionUuid,
        JSON.stringify({ text: String(userText || '').slice(0, 300) }),
        JSON.stringify({ error: String(errorMessage || 'Provider failure').slice(0, 300) }),
      ]
    );
  } catch {
    // Non-fatal
  }
}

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
