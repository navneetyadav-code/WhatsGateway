/**
 * Fake-draft guard.
 *
 * Live bug (2026-12-15): the LLM replied with a made-up draft and asked
 * for confirmation while executing ZERO tools that turn — nothing was
 * staged, so the user's "yes" hit a void. This module only checks the
 * SHAPE of the outgoing reply (format check, not intent routing): a
 * reply that claims a staged draft / awaiting confirmation / already
 * sent message is only believable when a mutating tool actually ran
 * this turn or a pending action already existed at turn start.
 *
 * The dispatcher uses this to force one corrective retry (call the
 * tool for real, or reply honestly) and otherwise swaps in an honest
 * fallback instead of letting the fake claim reach the user.
 */

import { resolveLocale, t } from './i18n.mjs';

const CLAIM_PATTERNS = [
  // Mimicry of the deterministic system draft/queued/sent formats.
  { reason: 'system_draft_format', re: /📱\s*\*?\s*WhatsApp Draft/i },
  { reason: 'system_draft_format', re: /📧\s*\*?\s*Email Draft/i },
  { reason: 'system_draft_format', re: /⏳\s*\*?\s*WhatsApp Queued/i },
  { reason: 'system_draft_format', re: /✅\s*\*?\s*Email Sent/i },
  // Confirmation asks that imply something is staged awaiting Yes/Cancel.
  { reason: 'confirmation_ask', re: /reply\s+\*?(yes|send|haan)\*?[^.\n]{0,60}(confirm|cancel|discard)/i },
  { reason: 'confirmation_ask', re: /\*?yes\*?\s*\/\s*\*?send\*?/i },
  { reason: 'confirmation_ask', re: /\b(yes|haan)\s+(bolo|bhejo|likho|karo)\b[^.\n]{0,40}\b(bhej|send|confirm)/i },
  { reason: 'confirmation_ask', re: /confirm\s+(karne|karna|ke liye)\b[^.\n]{0,30}\b(yes|haan)\b/i },
  { reason: 'confirmation_ask', re: /\b(cancel)\s+(karne|karna|ke liye)\b[^.\n]{0,30}\b(cancel|nahi)\b/i },
  // "Draft is ready / bana diya" claims.
  { reason: 'draft_claim', re: /\bdraft\s+(ready|taiyaar|tayyar|stage|staged)\b/i },
  { reason: 'draft_claim', re: /\bdraft\s+(bana|banaya|taiyaar|tayyar)\s+(diya|di|kar diya|ho gaya|hai)\b/i },
  { reason: 'draft_claim', re: /\b(message|msg|mail|email)\s+draft\s+(ready|bana|taiyaar|tayyar)\b/i },
  // "Already sent" claims for a third-party message/mail.
  { reason: 'sent_claim', re: /\b(message|msg|mail|email)\s+(bhej diya|bhej di|send kar diya|sent)\b/i },
  { reason: 'sent_claim', re: /\b(bhej diya|send kar diya)\b[^.\n]{0,30}\b(message|msg|mail|email)\b/i },
  { reason: 'sent_claim', re: /\bi(?:'ve| have)?\s+sent\s+(the\s+)?(message|msg|mail|email)\b/i },
];

// A claim wrapped in a negation ("draft ready nahi hai", "message
// bhej nahi diya", "not sent yet") is the honest opposite — never flag.
const NEGATION_NEAR = /\b(nahi|nahin|not|never|abhi tak nahi)\b/i;

/**
 * Returns { reason, match } when the reply claims a staged/confirmed/
 * sent action, else null. Pure format check on the reply text.
 */
export function detectActionClaim(text) {
  const raw = String(text || '');
  if (!raw.trim()) return null;
  for (const { reason, re } of CLAIM_PATTERNS) {
    const m = raw.match(re);
    if (!m) continue;
    // Negation inside the matched span or just after it cancels the claim.
    const after = raw.slice(m.index, m.index + m[0].length + 24);
    if (NEGATION_NEAR.test(after)) continue;
    return { reason, match: m[0] };
  }
  return null;
}

/**
 * Decide what to do with a final text reply.
 * ctx: { executedMutatingTools, hasPendingAction, toolsAvailable, alreadyRetried }
 * Returns 'pass' | 'retry' | 'fallback'.
 */
export function fakeDraftVerdict(text, ctx = {}) {
  const claim = detectActionClaim(text);
  if (!claim) return { action: 'pass', claim: null };
  if ((ctx.executedMutatingTools || 0) > 0) return { action: 'pass', claim };
  if (ctx.hasPendingAction) return { action: 'pass', claim };
  if (!ctx.toolsAvailable) return { action: 'pass', claim };
  if (ctx.alreadyRetried) return { action: 'fallback', claim };
  return { action: 'retry', claim };
}

export const FAKE_DRAFT_CORRECTION =
  '[SYSTEM CHECK] Your last reply claimed a draft is staged, asked for confirmation, or claimed a message was sent — but NO tool was executed this turn, so nothing is staged or sent. Never claim an action you did not perform. If the user asked you to message, email, remind, or otherwise act, call the appropriate tool NOW with the details from the conversation. Otherwise reply honestly in the user\'s language without claiming any draft, confirmation, or sent message.';

export function fakeDraftFallback(userText = '', replyLanguage = null) {
  return t(resolveLocale(userText, undefined, replyLanguage), 'fallback.fake_draft');
}

export const FAKE_DRAFT_FALLBACK =
  'Sorry, I could not stage that action properly — nothing was sent or saved. Please say it once more and I will do it correctly.';