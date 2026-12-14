/**
 * Deterministic Pending Clarification & Draft Help Handler
 * --------------------------------------------------------
 * Resolves ordinal/name/phone-suffix replies when multiple contacts matched a
 * send_whatsapp request, and handles "?" status reminders on pending drafts.
 */

import { formatAmbiguousCandidatesMessage, formatDirectToolReply } from './llm-dispatcher.mjs';
import { sendWhatsappTool } from './system-tools/send-whatsapp.mjs';
import { UniversalToolsRegistry } from './tools-engine.mjs';

export const CLARIFICATION_TOOL_SLUG = 'clarify_whatsapp_recipient';
export { formatAmbiguousCandidatesMessage };

const ORDINAL_MAP = new Map([
  ['1', 1], ['1st', 1], ['1st one', 1], ['first', 1], ['the first', 1], ['first one', 1], ['the first one', 1], ['pehla', 1], ['pahla', 1], ['pehle', 1], ['pehla wala', 1], ['pahla wala', 1],
  ['2', 2], ['2nd', 2], ['2nd one', 2], ['second', 2], ['the second', 2], ['second one', 2], ['the second one', 2], ['dusra', 2], ['doosra', 2], ['dusre', 2], ['dusra wala', 2], ['doosra wala', 2],
  ['3', 3], ['3rd', 3], ['3rd one', 3], ['third', 3], ['the third', 3], ['third one', 3], ['the third one', 3], ['teesra', 3], ['tisra', 3], ['teesra wala', 3], ['tisra wala', 3],
  ['4', 4], ['4th', 4], ['4th one', 4], ['fourth', 4], ['the fourth', 4], ['fourth one', 4], ['the fourth one', 4], ['chautha', 4], ['chautha wala', 4],
  ['5', 5], ['5th', 5], ['5th one', 5], ['fifth', 5], ['the fifth', 5], ['fifth one', 5], ['the fifth one', 5], ['panchwa', 5],
  ['6', 6], ['6th', 6], ['6th one', 6], ['sixth', 6], ['the sixth', 6], ['sixth one', 6], ['the sixth one', 6],
  ['7', 7], ['7th', 7], ['7th one', 7], ['seventh', 7], ['the seventh', 7], ['seventh one', 7], ['the seventh one', 7],
  ['8', 8], ['8th', 8], ['8th one', 8], ['eighth', 8], ['the eighth', 8], ['eighth one', 8], ['the eighth one', 8],
  ['9', 9], ['9th', 9], ['9th one', 9], ['ninth', 9], ['the ninth', 9], ['ninth one', 9], ['the ninth one', 9],
  ['10', 10], ['10th', 10], ['10th one', 10], ['tenth', 10], ['the tenth', 10], ['tenth one', 10], ['the tenth one', 10],
]);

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
    .replace(/^(?:option|number|no\.?|choose|select|pick)\s+/i, '')
    .replace(/\s+(?:please|pls)$/i, '')
    .trim();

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
 * Handles pending contact clarification replies and "?" status reminders deterministically.
 * Returns `{ handled: boolean, replyText?: string }`.
 */
export async function handlePendingClarificationOrHelp({
  db,
  userId,
  conversationId,
  activeAgentMode,
  callerRole = null,
  allUserTools = null,
  pendingAction,
  consolidatedText,
}) {
  if (!pendingAction || pendingAction.status !== 'pending') {
    return { handled: false };
  }

  if (callerRole && callerRole !== 'admin') {
    return { handled: false };
  }

  if (pendingAction.expires_at) {
    const expMs = new Date(pendingAction.expires_at).getTime();
    if (Number.isFinite(expMs) && expMs <= Date.now()) {
      return { handled: false };
    }
  }

  const trimmed = String(consolidatedText || '').trim();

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

    // Fail-closed mode isolation: only handle clarification in the exact agent_mode that staged it
    const stagedMode = String(args.agent_mode || '').trim().toLowerCase();
    const currentMode = String(activeAgentMode || '').trim().toLowerCase();
    if (!stagedMode || !currentMode || stagedMode !== currentMode) {
      return { handled: false };
    }

    const candidates = Array.isArray(args.candidates) ? args.candidates : [];
    const lower = trimmed.toLowerCase().replace(/[.!?]+$/g, '');

    if (/^(cancel|no|discard|abort|stop|mat bhejo)$/i.test(lower)) {
      await db.execute(
        'UPDATE ai_pending_actions SET status = "cancelled", updated_at = NOW() WHERE id = ? AND user_id = ? AND status = "pending"',
        [pendingAction.id, userId]
      );
      return {
        handled: true,
        replyText: '🗑️ *Cancelled*\nPending contact selection discarded.',
      };
    }

    const chosen = resolveCandidateReply(trimmed, candidates);
    if (!chosen) {
      return {
        handled: true,
        replyText: formatAmbiguousCandidatesMessage(
          args.raw_name,
          candidates,
          'Please reply with the number (1-' + candidates.length + '), contact name, or "Cancel":'
        ),
      };
    }

    // Atomically claim the clarification row before staging the bound draft
    const [claimRes] = await db.execute(
      'UPDATE ai_pending_actions SET status = "executed", updated_at = NOW() WHERE id = ? AND user_id = ? AND status = "pending"',
      [pendingAction.id, userId]
    );
    if (claimRes && Number(claimRes.affectedRows ?? 1) === 0) {
      return { handled: false };
    }

    const targetSlug = args.target_tool_slug || sendWhatsappTool.tool_slug;
    const toolCatalog = Array.isArray(allUserTools) ? allUserTools : [sendWhatsappTool];
    const stageResult = await UniversalToolsRegistry.executeTool(
      targetSlug,
      {
        phone: chosen.phone_digits,
        recipient_name: chosen.name,
        message: args.message || '',
      },
      toolCatalog,
      {
        userId,
        db,
        callerRole: callerRole || 'admin',
        agentMode: activeAgentMode,
        conversationId,
      }
    );

    if (stageResult?.error) {
      return { handled: true, replyText: stageResult.error };
    }

    return {
      handled: true,
      replyText: formatDirectToolReply(stageResult),
    };
  }

  // 2. Pending draft receiving "?" gets a short status reminder instead of silence
  if (trimmed === '?') {
    if (Array.isArray(allUserTools) && !allUserTools.some((t) => t.tool_slug === pendingAction.tool_slug)) {
      return { handled: false };
    }
    const summary = String(pendingAction.preview_summary || 'A draft is awaiting your confirmation.').trim();
    return {
      handled: true,
      replyText: `⏳ *Pending Draft*\n${summary}\n\nReply *Yes* / *Send* to confirm, or *Cancel* to discard.`,
    };
  }

  return { handled: false };
}
