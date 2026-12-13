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

const trainingExamplesCache = new Map();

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

  if (context.pendingAction) {
    return ['action_confirmation'];
  }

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
  const targetMode = context?.agentMode
    ? (String(context.agentMode).toLowerCase() === 'personal' ? 'personal' : 'support')
    : (isPersonalMode ? 'personal' : 'support');

  const activeTools = Array.isArray(allTools)
    ? allTools.filter(t => {
        if (!t || t.is_active === 0 || t.is_active === false) return false;
        if (t.category === 'builtin') return false;
        if (t.agent_mode && String(t.agent_mode).toLowerCase() !== targetMode) return false;
        return true;
      })
    : [];

  let candidateTools = activeTools;

  // Semantic Ranking Fast-Path threshold
  const MAX_DIRECT_TOOLS = 15;
  if (activeTools.length > MAX_DIRECT_TOOLS && context.userMessage) {
    const tokens = tokenizeText(context.userMessage);
    const scored = activeTools.map(tool => ({
      tool,
      score: scoreToolRelevance(tokens, tool)
    }));

    // Sort descending by relevance score
    scored.sort((a, b) => b.score - a.score);

    // Pick top 6 or any tool with score > 0.5
    candidateTools = scored
      .filter((s, idx) => idx < 6 || s.score > 0.5)
      .map(s => s.tool);
  }

  const isOwnerCaller = !context?.callerRole || context.callerRole === 'admin';

  // Universal Two-Phase State Injection: Only for owner/admin callers
  if (isOwnerCaller && context?.pendingAction) {
    const pa = context.pendingAction;
    candidateTools = [SYSTEM_CONFIRM_TOOL, SYSTEM_CANCEL_TOOL, ...candidateTools];
    if (pa.tool_slug === 'send_mail' && pa.tool_arguments) {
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
  }

  return {
    activeIntents: intents || ['general_assistant'],
    filteredTools: candidateTools,
    skillDirectives
  };
}
