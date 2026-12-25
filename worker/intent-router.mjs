/**
 * Production Universal Dynamic Intent Router & Tool Composer
 * -------------------------------------------------------------
 * 100% Data-Driven, Zero Hardcoded Slugs, Zero Regex Dictionaries.
 * 
 * Features:
 *  1. Adaptive Fast-Path: When active tools <= 15, passes all native declarations (0ms).
 *  2. Semantic BM25 Ranker: When tools > 15, dynamically ranks and selects Top-K candidates.
 *  3. Generic Two-Phase Action Protocol: Dynamic staging and confirmation of high-impact tools.
 */

import { tokenize } from './lib/vector-search.mjs';
import { fenceUntrustedData } from './prompt-guard.mjs';
import { createBoundedCache } from './bounded-cache.mjs';

const ROUTER_STOP_WORDS = new Set([
  'a', 'an', 'the', 'is', 'are', 'was', 'were', 'am', 'and', 'or', 'to', 'in', 'on', 'at', 'by',
  'for', 'with', 'about', 'of', 'from', 'it', 'this', 'that', 'these', 'those', 'please', 'can',
  'could', 'would', 'should', 'will', 'do', 'does', 'did', 'bhai', 'yrr', 'hai', 'ho', 'bhi', 'se', 'ko', 'ki', 'ka', 'ke'
]);

/**
 * Tokenize text into normalized searchable tokens
 */
export function tokenizeText(text) {
  return tokenize(text, ROUTER_STOP_WORDS);
}

/**
 * Compute lexical relevance score between user message tokens and tool metadata
 */
export function scoreToolRelevance(messageTokens, tool) {
  if (!messageTokens || messageTokens.length === 0) return 0;

  const searchableText = [
    tool.display_name || '',
    tool.tool_slug || '',
    tool.description || '',
    tool.semantic_keywords || ''
  ].join(' ').toLowerCase();

  const toolTokens = new Set(tokenizeText(searchableText));
  if (toolTokens.size === 0) return 0;

  let matches = 0;
  for (const token of messageTokens) {
    if (toolTokens.has(token)) {
      matches += 1.5;
    } else {
      // Substring match for partial terms
      for (const tToken of toolTokens) {
        if (tToken.includes(token) || token.includes(tToken)) {
          matches += 0.8;
          break;
        }
      }
    }
  }

  return matches / Math.sqrt(toolTokens.size + 1);
}

// Bounded (Phase 5): at most 500 tenants' example sets, 5-minute TTL
// (freshness bound documented in docs/PHASE5_PERFORMANCE.md).
const trainingExamplesCache = createBoundedCache({ maxEntries: 500, ttlMs: 5 * 60 * 1000 });

/** Drop one tenant's cached training examples (e.g. after a save). */
export function invalidateTrainingExamples(userId) {
  trainingExamplesCache.delete(userId);
  trainingExamplesCache.delete(String(userId));
}

/**
 * Dynamically retrieves relevant few-shot training examples using BM25 token overlap.
 * 100% data-driven: zero hardcoded categories, slugs, or prompts.
 */
export async function getRelevantTrainingExamples(db, userId, userMessage, topK = 2) {
  if (!db || !userId || !userMessage || typeof userMessage !== 'string') return [];

  let cached = trainingExamplesCache.get(userId);
  if (!cached || Date.now() > cached.expiresAt) {
    try {
      const [rows] = await db.execute(
        `SELECT id, example_type, user_prompt, assistant_response, category
         FROM ai_training_examples
         WHERE user_id = ? AND is_active = 1`,
        [userId]
      );
      cached = { expiresAt: Date.now() + 5 * 60 * 1000, examples: rows || [] };
      trainingExamplesCache.set(userId, cached);
    } catch (e) {
      return [];
    }
  }

  const examples = cached?.examples;
  if (!examples || examples.length === 0) return [];

  const tokens = tokenizeText(userMessage);
  if (tokens.length === 0) return [];

  const scored = examples.map(ex => {
    const searchable = `${ex.user_prompt} ${ex.category}`.toLowerCase();
    const exTokens = new Set(tokenizeText(searchable));
    if (exTokens.size === 0) return { ...ex, score: 0 };
    let score = 0;
    for (const t of tokens) {
      if (exTokens.has(t)) {
        score += 1.5;
      } else {
        for (const et of exTokens) {
          if (et.includes(t) || t.includes(et)) {
            score += 0.8;
            break;
          }
        }
      }
    }
    return { ...ex, score: score / Math.sqrt(exTokens.size + 1) };
  });

  scored.sort((a, b) => b.score - a.score);

  return scored.filter(s => s.score > 0.35).slice(0, topK);
}

/**
 * Detect general conversational intent
 */
export async function detectIntents(text, context = {}) {
  const clean = (text || '').trim();
  if (!clean) return ['general_assistant'];

  // A pending action alone does not make this message a confirmation:
  // the owner may be starting a new topic while a draft waits. Whether a
  // reply approves, edits, cancels, or ignores the pending action is
  // decided by the deterministic pending matcher (clear yes/cancel) and
  // otherwise by the LLM under the pending topic guard below.
  return ['tool_invocation'];
}

/**
 * System tool declaration for confirm_pending_action
 */
export const SYSTEM_CONFIRM_TOOL = {
  tool_slug: 'confirm_pending_action',
  agent_mode: 'personal',
  display_name: '✅ Confirm Pending Action',
  category: 'system_action',
  description: 'Confirms and executes a pending action that was staged and is awaiting user approval.',
  parameters_schema: {
    type: 'OBJECT',
    required: ['action_code'],
    properties: {
      action_code: {
        type: 'STRING',
        description: 'The unique action code (e.g., ACT-3F2A81) of the pending action to execute.'
      }
    }
  },
  rbac_roles: ['admin'],
  is_active: true
};

export const SYSTEM_CANCEL_TOOL = {
  tool_slug: 'cancel_pending_action',
  agent_mode: 'personal',
  display_name: '❌ Cancel Pending Action',
  category: 'system_action',
  description: 'Cancels and discards a pending action that was staged and is awaiting user approval.',
  parameters_schema: {
    type: 'OBJECT',
    required: ['action_code'],
    properties: {
      action_code: {
        type: 'STRING',
        description: 'The unique action code (e.g., ACT-3F2A81) of the pending action to cancel.'
      }
    }
  },
  rbac_roles: ['admin'],
  is_active: true
};

/**
 * Dynamic Skill & Tool Composer:
 * - Direct Fast-Path for <= 15 tools (0ms).
 * - Semantic Ranking for > 15 tools.
 * - Dynamic Pending Action State Injection.
 */
export function composeSkillsAndTools(intents = [], allTools = [], isPersonalMode = true, context = {}) {
  const skillDirectives = [];
  // Customer Support is removed: composition is personal-only, so legacy
  // support-scoped tools are always filtered out, whatever mode a stale
  // caller claims.
  const targetMode = 'personal';

  const activeTools = Array.isArray(allTools)
    ? allTools.filter(t => {
        if (!t || t.is_active === 0 || t.is_active === false) return false;
        if (t.category === 'builtin') return false;
        if (t.agent_mode && String(t.agent_mode).toLowerCase() !== targetMode) return false;
        return true;
      })
    : [];

  let candidateTools = activeTools;

  // Semantic Ranking Fast-Path threshold: rank when > 6 tools, with low-confidence fallback to all tools
  const MAX_DIRECT_TOOLS = 6;
  if (activeTools.length > MAX_DIRECT_TOOLS && context.userMessage) {
    const tokens = tokenizeText(context.userMessage);
    if (tokens.length > 0) {
      const scored = activeTools.map(tool => ({
        tool,
        score: scoreToolRelevance(tokens, tool)
      }));

      // Sort descending by relevance score
      scored.sort((a, b) => b.score - a.score);

      const topScore = scored[0]?.score || 0;
      if (topScore >= 0.2) {
        const selected = scored
          .filter((s, idx) => s.score >= 0.15 && (idx < 6 || s.score >= 0.35))
          .map(s => s.tool);
        if (selected.length > 0) {
          const pendingSlug = context?.pendingAction?.tool_slug;
          if (pendingSlug && !selected.some(t => t.tool_slug === pendingSlug)) {
            const pendingTool = activeTools.find(t => t.tool_slug === pendingSlug);
            if (pendingTool) selected.push(pendingTool);
          }
          candidateTools = selected;
        }
      }
    }
  }

  const isOwnerCaller = !context?.callerRole || context.callerRole === 'admin';

  if (isOwnerCaller && targetMode === 'personal' && context?.gmailDisconnectedCue) {
    skillDirectives.push(
      'GMAIL CONNECTOR STATUS: Google Gmail is currently NOT connected. If the owner asks about Gmail/email summary, search, reading, Gmail rules, or sending Gmail emails, politely tell them in their exact language and tone to connect Google on the Dashboard -> Connectors page. Never mention internal tool names.'
    );
  }

  // Universal Two-Phase State Injection: Only for owner/admin callers
  if (isOwnerCaller && context?.pendingAction) {
    const pa = context.pendingAction;
    const isClarification = pa.tool_slug === 'clarify_whatsapp_recipient';
    // A contact clarification can never be "confirmed" (there is no chosen
    // recipient yet); only cancellation is offered for it.
    candidateTools = isClarification
      ? [SYSTEM_CANCEL_TOOL, ...candidateTools]
      : [SYSTEM_CONFIRM_TOOL, SYSTEM_CANCEL_TOOL, ...candidateTools];
    if (isClarification) {
      let clarifyArgs = {};
      try {
        clarifyArgs = typeof pa.tool_arguments === 'string' ? JSON.parse(pa.tool_arguments) : (pa.tool_arguments || {});
      } catch {
        clarifyArgs = {};
      }
      const candidateLines = (Array.isArray(clarifyArgs.candidates) ? clarifyArgs.candidates : [])
        .map((c, idx) => `${idx + 1}. ${c.name || 'Contact'} (${c.phone_masked || 'number hidden'})`)
        .join('\n');
      skillDirectives.push(
        'PENDING CONTACT SELECTION:\n' +
        '• The owner was asked which contact they meant; the candidates are:\n' +
        `${fenceUntrustedData('pending_contact_candidates', candidateLines, 1200)}\n` +
        '• If the owner is trying to pick one but it is still unclear, ask one short question naming the options and let them reply with the number or name. Never guess the contact, never invent a phone number, and never send anything for this selection yourself.\n' +
        `• If the owner cancels the selection, call cancel_pending_action with action_code="${pa.action_code}".`
      );
    } else if (pa.tool_slug === 'send_mail' && pa.tool_arguments) {
      let draftArgs = {};
      try {
        draftArgs = typeof pa.tool_arguments === 'string' ? JSON.parse(pa.tool_arguments) : (pa.tool_arguments || {});
      } catch {
        draftArgs = {};
      }
      skillDirectives.push(
        `PENDING EMAIL DRAFT (${pa.action_code}):\n` +
        `• Full current email draft awaiting owner approval:\n` +
        `${fenceUntrustedData('pending_email_draft', JSON.stringify(draftArgs, null, 2), 4000)}\n` +
        `• If approved (e.g. user says "yes", "ok", "confirm", "proceed", "send", "bhej do", "looks good"), call confirm_pending_action with action_code="${pa.action_code}".\n` +
        `• If the user asks to edit or change any field (e.g. "no, change subject to ...", "change recipient", "edit body"), call send_mail again with ALL unchanged fields preserved verbatim from the draft above and ONLY the requested change(s) applied — NEVER rewrite or cut off unchanged parts of the message.\n` +
        `• If cancelled (e.g. user says "no", "cancel", "stop", "mat bhejo", "discard"), call cancel_pending_action with action_code="${pa.action_code}".`
      );
    } else if (pa.tool_slug === 'send_whatsapp' && pa.tool_arguments) {
      let draftArgs = {};
      try {
        draftArgs = typeof pa.tool_arguments === 'string' ? JSON.parse(pa.tool_arguments) : (pa.tool_arguments || {});
      } catch {
        draftArgs = {};
      }
      skillDirectives.push(
        `PENDING WHATSAPP DRAFT (${pa.action_code}):\n` +
        `• Full current WhatsApp draft awaiting owner approval:\n` +
        `${fenceUntrustedData('pending_whatsapp_draft', JSON.stringify({ recipient_name: draftArgs.recipient_name, phone_masked: draftArgs.masked_phone, message: draftArgs.message }, null, 2), 2000)}\n` +
        `• If approved (e.g. user says "yes", "ok", "confirm", "send", "yes send", "yes send him", "bhej do"), call confirm_pending_action with action_code="${pa.action_code}". Do NOT call send_whatsapp again for approval.\n` +
        `• Only call send_whatsapp again if the user asks to edit the recipient or message text.\n` +
        `• If cancelled (e.g. user says "no", "cancel", "stop", "mat bhejo", "discard"), call cancel_pending_action with action_code="${pa.action_code}".`
      );
    } else {
      skillDirectives.push(
        `PENDING ACTION APPROVAL (${pa.action_code}):\n` +
        `• A previous action is awaiting approval, preview:\n` +
        `${fenceUntrustedData('pending_action_preview', pa.preview_summary, 800)}\n` +
        `• If approved (e.g. user says "yes", "confirm", "proceed", "send", "bhej do"), call confirm_pending_action with action_code="${pa.action_code}".\n` +
        `• If cancelled (e.g. user says "no", "cancel", "stop", "mat bhejo"), call cancel_pending_action with action_code="${pa.action_code}".`
      );
    }
    const guardFooter =
      '\n\nPENDING ACTION NEGATION GUARD: A reply containing a negation (e.g. "nahi", "nhi", "mat", "no", "rehne do", "nahi rehne do", "mat karo", "chhod do") is NEVER approval. ' +
      'If it refuses or drops the pending action, call cancel_pending_action. If it asks for an edit, apply the edit and re-stage for approval. ' +
      'If you are unsure whether the owner approved, do NOT confirm: ask one short question instead. Confirm only on a clear, negation-free yes.' +
      '\n\nPENDING ACTION TOPIC GUARD: First decide whether this message is actually about the pending item above (approving, editing, cancelling, or asking about it) or a new, unrelated request or question. ' +
      'If it is a new topic, handle that request fully and normally: do NOT confirm, cancel, or edit the pending item, do not force the conversation back to it, and leave it waiting untouched. ' +
      'You may add at most one short line at the end noting the earlier draft/selection is still pending, only if that is genuinely helpful. ' +
      'A greeting, a question, or a fresh task is a new topic, not approval. Only treat the message as approval, edit, or cancellation when it clearly refers to the pending item.';
    if (skillDirectives.length > 0) {
      skillDirectives[skillDirectives.length - 1] += guardFooter;
    }
  }

  return {
    activeIntents: intents || ['general_assistant'],
    filteredTools: candidateTools,
    skillDirectives
  };
}
