/**
 * Deterministic Pending Clarification & Draft Help Handler
 * --------------------------------------------------------
 * Resolves ordinal/name/phone-suffix replies when multiple contacts matched a
 * send_whatsapp request, and handles "?" status reminders on pending drafts.
 */

import crypto from 'node:crypto';
import { formatDirectToolReply } from './llm-dispatcher.mjs';
import { getPendingActionExpiresAt, findRecentlyExpiredPendingAction } from './pending-actions.mjs';
import { sendWhatsappTool } from './system-tools/send-whatsapp.mjs';
import { UniversalToolsRegistry } from './tools-engine.mjs';
import { structuredConsole } from './structured-log.mjs';

export const CLARIFICATION_TOOL_SLUG = 'clarify_whatsapp_recipient';

const ORDINAL_MAP = new Map([
  ['1', 1], ['1st', 1], ['first', 1], ['first one', 1], ['the first one', 1], ['pehla', 1], ['pahla', 1], ['pehle', 1],
  ['2', 2], ['2nd', 2], ['second', 2], ['second one', 2], ['the second one', 2], ['dusra', 2], ['doosra', 2], ['dusre', 2],
  ['3', 3], ['3rd', 3], ['third', 3], ['third one', 3], ['the third one', 3], ['teesra', 3], ['tisra', 3],
  ['4', 4], ['4th', 4], ['fourth', 4], ['fourth one', 4], ['the fourth one', 4], ['chautha', 4],
  ['5', 5], ['5th', 5], ['fifth', 5], ['fifth one', 5], ['the fifth one', 5], ['panchwa', 5],
  ['6', 6], ['6th', 6], ['sixth', 6], ['sixth one', 6], ['the sixth one', 6],
  ['7', 7], ['7th', 7], ['seventh', 7], ['seventh one', 7], ['the seventh one', 7],
  ['8', 8], ['8th', 8], ['eighth', 8], ['eighth one', 8], ['the eighth one', 8],
  ['9', 9], ['9th', 9], ['ninth', 9], ['ninth one', 9], ['the ninth one', 9],
  ['10', 10], ['10th', 10], ['tenth', 10], ['tenth one', 10], ['the tenth one', 10],
]);

export function formatAmbiguousCandidatesMessage(rawName, candidates = [], header = null) {
  const lines = candidates.map((c, idx) => `${idx + 1}. ${c.name} (${c.phone_masked})`);
  const prefix =
    header ||
    `Multiple contacts match "${rawName || 'that name'}". Reply with the number or name:`;
  return `${prefix}\n${lines.join('\n')}`;
}

/**
 * Resolves a user's clarification reply against staged contact candidates.
 * Supports: "1", "the first one", "1st", "dusra", exact/unique name, or 4+ digit phone suffix.
 */
export function resolveCandidateReply(text, candidates = []) {
  if (!text || !Array.isArray(candidates) || candidates.length === 0) return null;

  const cleaned = String(text)
    .trim()
    .toLowerCase()
    .replace(/^[#.\s]+|[.!?\s]+$/g, '')
    .replace(/^option\s+/i, '');

  if (ORDINAL_MAP.has(cleaned)) {
    const idx = ORDINAL_MAP.get(cleaned) - 1;
    return candidates[idx] || null;
  }

  // Exact numeric index
  if (/^\d{1,2}$/.test(cleaned)) {
    const idx = Number(cleaned) - 1;
    return candidates[idx] || null;
  }

  // Phone suffix (4+ digits)
  const digits = cleaned.replace(/\D/g, '');
  if (digits.length >= 4) {
    const digitMatches = candidates.filter((c) =>
      String(c.phone_digits || '').endsWith(digits)
    );
    if (digitMatches.length === 1) {
      return digitMatches[0];
    }
  }

  // Exact case-insensitive name match
  const exactMatches = candidates.filter(
    (c) => String(c.name || '').trim().toLowerCase() === cleaned
  );
  if (exactMatches.length === 1) {
    return exactMatches[0];
  }

  // Unique substring match
  if (cleaned.length >= 2) {
    const subMatches = candidates.filter((c) =>
      String(c.name || '').trim().toLowerCase().includes(cleaned)
    );
    if (subMatches.length === 1) {
      return subMatches[0];
    }
  }

  return null;
}

/**
 * Deterministic confirmation / cancellation reply matchers for staged pending actions.
 *
 * Safety rule (2026-12-15 live bug): a negation must NEVER confirm. The old
 * exact-phrase matchers missed combined phrases like "nahi rehne do", which
 * fell through to the LLM and got confirmed. classifyPendingReply therefore
 * checks cancellation first, treats negation + a cancel core as cancel, and
 * refuses to classify any negation-bearing reply as confirm. Replies it
 * cannot classify return null and go to the LLM path, whose pending-action
 * directive carries the same negation guard.
 */
const PENDING_NEGATION_TOKENS = new Set([
  'nahi', 'nhi', 'nahin', 'mat', 'no', 'nope', 'never', '\u0928\u0939\u0940\u0902', '\u092e\u0924',
]);

const PENDING_CANCEL_CORE =
  '(?:cancel|discard|abort|stop|rehne do|rehndo|rehnedo|chhod do|chod do|chhodo|chodo|band karo|band kar do|mat bhejo|mat bhej|mat bhejna|mat karo|mat kar|\u0930\u0939\u0928\u0947 \u0926\u094b|\u091b\u094b\u0921\u093c \u0926\u094b|\u092c\u0902\u0926 \u0915\u0930\u094b|\u0915\u0948\u0902\u0938\u0932)';

function normalizePendingReply(text) {
  return String(text || '')
    .trim()
    .toLowerCase()
    .replace(/['\u2019]/g, '')
    .replace(/[.,!?;:]+/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

/**
 * Classifies a short reply to a staged pending action.
 * Returns 'confirm', 'cancel', or null (undecided: edit / new topic / long text).
 */
export function classifyPendingReply(text) {
  const lower = normalizePendingReply(text);
  if (!lower) return null;
  const words = lower.split(' ');
  if (words.length > 8) return null;

  // Negated cancel ("cancel mat karo", "mat cancel karo") is neither.
  if (/\b(?:cancel|discard|stop) mat\b/.test(lower) || /\bmat (?:cancel|discard|stop)\b/.test(lower)) {
    return null;
  }

  // Bare negation.
  if (/^(?:nahi|nhi|nahin|no|nope|n|na|\u0928\u0939\u0940\u0902)$/.test(lower)) return 'cancel';

  // Negation + refusal verb: "nahi chahiye", "nahi karna", "nahi bhejna".
  if (/^(?:nahi|nhi|nahin|\u0928\u0939\u0940\u0902) (?:chahiye|karna|bhejna|bhej|kar|karo)$/.test(lower)) {
    return 'cancel';
  }

  // Optional filler/negation + cancel core + optional tail:
  // "nahi rehne do", "rehne do yaar", "cancel kar do", "arre mat bhejo".
  const cancelPattern = new RegExp(
    '^(?:nahi|nhi|nahin|no|nope|na|arre|are|yaar|bhai|please|pls|\u0928\u0939\u0940\u0902)? ?' +
      PENDING_CANCEL_CORE +
      '(?: kar do| karo| kar| do| yaar| bhai| please| pls)*$'
  );
  if (cancelPattern.test(lower)) return 'cancel';

  const hasNegation = words.some((w) => PENDING_NEGATION_TOKENS.has(w));
  if (hasNegation) {
    // Negation with a cancel core anywhere in a short reply cancels;
    // any other negation (e.g. an edit: "nahi dusra wala bhejo") is
    // undecided here and must never be treated as confirmation.
    return new RegExp(PENDING_CANCEL_CORE).test(lower) ? 'cancel' : null;
  }

  // Affirmation, optionally combined: "haan", "ok bhej do", "yes send",
  // "theek hai", "bhej do na" (trailing "na" is pleading, not negation).
  if (
    /^(?:haan|ha|han|yes|yep|yeah|yup|y|ok|okay|sure|ji|theek hai|thik hai)? ?(?:haan|ha|bhej do|kar do|send it|send|do it|confirm|proceed|go ahead|theek hai|thik hai|looks good)?(?: na)?$/.test(lower) &&
    lower !== 'na'
  ) {
    return 'confirm';
  }

  return null;
}

export function isPendingConfirmReply(text) {
  return classifyPendingReply(text) === 'confirm';
}

export function isPendingCancelReply(text) {
  return classifyPendingReply(text) === 'cancel';
}

export function isBareAcknowledgement(text) {
  const lower = normalizePendingReply(text);
  return /^(?:ok|okay|k|kk|theek hai|thik hai|sure|ji|y|alright|got it|cool|fine)$/.test(lower);
}

/**
 * Handles pending contact clarification replies, "?" status reminders, and
 * deterministic Yes/Cancel confirmation for any staged ai_pending_actions draft (zero LLM calls).
 * Returns `{ handled: boolean, replyText?: string }`.
 */
export async function handlePendingClarificationOrHelp({
  db,
  userId,
  conversationId,
  activeAgentMode,
  pendingAction,
  consolidatedText,
  tools = null,
  toolsContext = null,
}) {
  const trimmed = String(consolidatedText || '').trim();

  if (!pendingAction || pendingAction.status !== 'pending') {
    if (trimmed && (isPendingConfirmReply(trimmed) || isPendingCancelReply(trimmed))) {
      const expired = await findRecentlyExpiredPendingAction(db, userId, conversationId);
      if (expired) {
        return {
          handled: true,
          replyText: '⏳ Your previous pending draft expired after 15 minutes. Please ask again if you still want to proceed.',
        };
      }
    }
    return { handled: false };
  }

  // 1. Pending contact clarification ("The first one", "1", "dusra", name, phone suffix, or cancel)
  if (pendingAction.tool_slug === CLARIFICATION_TOOL_SLUG) {
    let args = {};
    try {
      args = typeof pendingAction.tool_arguments === 'string'
        ? JSON.parse(pendingAction.tool_arguments || '{}')
        : (pendingAction.tool_arguments || {});
    } catch {
      args = {};
    }

    // Mode isolation: only handle clarification in the same agent_mode that staged it
    if (args.agent_mode && activeAgentMode && args.agent_mode !== activeAgentMode) {
      return { handled: false };
    }

    const candidates = Array.isArray(args.candidates) ? args.candidates : [];
    const lower = trimmed.toLowerCase().replace(/[.!?]+$/g, '');

    if (isPendingCancelReply(trimmed)) {
      await db.execute(
        "UPDATE ai_pending_actions SET status = 'cancelled', updated_at = NOW() WHERE id = ? AND user_id = ?",
        [pendingAction.id, userId]
      );
      return {
        handled: true,
        replyText: '🗑️ *Cancelled*\nPending contact selection discarded.',
      };
    }

    const chosen = resolveCandidateReply(trimmed, candidates);
    if (!chosen) {
      // Topic-hijack guard (2026-12-15 live bug): an unresolved reply is
      // either a new, unrelated request or a vague pick. Trapping it here
      // with a re-prompt hijacked every new topic while a clarification was
      // pending. Fall through to the LLM instead: the pending directive
      // carries the candidate list, so it can ask which one (in the user's
      // language) or handle the new topic and leave the selection pending.
      return { handled: false };
    }

    try {
      const chosenPhone = String(chosen.phone_digits || chosen.phone || '').trim();
      const prep = await sendWhatsappTool.prepare(
        {
          phone: chosenPhone,
          recipient_name: chosen.name,
          message: args.message || '',
        },
        {
          userId,
          db,
          agentMode: activeAgentMode,
          conversationId,
          // The user just picked this candidate from the list; that explicit
          // choice is the one case allowed to bypass the ambiguity guard.
          recipientExplicitlySelected: true,
        }
      );

      if (prep?.error) {
        return { handled: true, replyText: prep.error };
      }

      // Mark clarification confirmed (valid in ai_pending_actions.status ENUM)
      await db.execute(
        "UPDATE ai_pending_actions SET status = 'confirmed', updated_at = NOW() WHERE id = ? AND user_id = ?",
        [pendingAction.id, userId]
      );

      const actionCode = `ACT-${crypto.randomBytes(3).toString('hex').toUpperCase()}`;
      const expiresAt = getPendingActionExpiresAt();
      await db.execute(
        `UPDATE ai_pending_actions
         SET status = 'cancelled', updated_at = NOW()
         WHERE user_id = ? AND conversation_id = ? AND status = 'pending'`,
        [userId, conversationId]
      );
      await db.execute(
        `INSERT INTO ai_pending_actions
         (user_id, conversation_id, action_code, tool_slug, tool_arguments, preview_summary, status, expires_at)
         VALUES (?, ?, ?, 'send_whatsapp', ?, ?, 'pending', ?)`,
        [
          userId,
          conversationId,
          actionCode,
          JSON.stringify(prep.preparedArgs),
          prep.previewSummary,
          expiresAt,
        ]
      );

      const stageResult = {
        staged: true,
        requires_confirmation: true,
        action_code: actionCode,
        summary: prep.previewSummary,
        draft: prep.draftPreview,
        skip_followup_llm: true,
        prompt: sendWhatsappTool.confirmation_prompt,
      };

      const directReply = formatDirectToolReply(stageResult);
      return {
        handled: true,
        replyText: directReply || `${prep.previewSummary}\n\n${sendWhatsappTool.confirmation_prompt}`,
      };
    } catch (err) {
      structuredConsole.warn('[PendingClarification] Failed to stage selected contact:', err.message);
      return {
        handled: true,
        replyText: formatAmbiguousCandidatesMessage(
          args.raw_name,
          candidates,
          'Could not prepare that selection. Please reply with the number (1-' + candidates.length + '), contact name, or "Cancel":'
        ),
      };
    }
  }

  // 2. Pending draft receiving "?" gets a short status reminder instead of silence
  if (trimmed === '?') {
    const summary = String(pendingAction.preview_summary || 'A draft is awaiting your confirmation.').trim();
    return {
      handled: true,
      replyText: `⏳ *Pending Draft*\n${summary}\n\nReply *Yes* / *Send* to confirm, or *Cancel* to discard.`,
    };
  }

  // 3. Deterministic Yes/Cancel on any staged pending action (zero LLM calls, immune to provider failure)
  if (pendingAction.action_code && Array.isArray(tools) && toolsContext) {
    const execCtx = {
      ...toolsContext,
      db,
      userId,
      conversationId,
      agentMode: activeAgentMode || toolsContext.agentMode || null,
    };

    if (isPendingConfirmReply(trimmed)) {
      // Flaw 14: If the conversation moved on to another topic after this draft was staged,
      // do not let a bare "ok" / "theek hai" bypass the topic guard and fire an old draft.
      if (pendingAction.has_intervening_turn && isBareAcknowledgement(trimmed)) {
        return { handled: false };
      }
      const execRes = await UniversalToolsRegistry.executeTool(
        'confirm_pending_action',
        { action_code: pendingAction.action_code },
        tools,
        execCtx
      );
      if (execRes?.error) {
        return { handled: true, replyText: String(execRes.error) };
      }
      const formatted = formatDirectToolReply({ ...execRes, skip_followup_llm: true });
      return {
        handled: true,
        replyText: formatted || String(execRes?.message || '✅ Confirmed and executed.'),
      };
    }

    if (isPendingCancelReply(trimmed)) {
      const execRes = await UniversalToolsRegistry.executeTool(
        'cancel_pending_action',
        { action_code: pendingAction.action_code },
        tools,
        execCtx
      );
      if (execRes?.error) {
        return { handled: true, replyText: String(execRes.error) };
      }
      const formatted = formatDirectToolReply({ ...execRes, skip_followup_llm: true });
      return {
        handled: true,
        replyText: formatted || '🗑️ *Cancelled*\nPending action has been discarded safely.',
      };
    }
  }

  return { handled: false };
}
