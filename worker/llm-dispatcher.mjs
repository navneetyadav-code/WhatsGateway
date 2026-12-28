/**
 * WhatsGateway Multi-Provider LLM Dispatcher
 * -------------------------------------------
 * Provides robust failover cascade across Gemini, Groq, and OpenRouter,
 * autonomous multi-turn tool execution loop, and output secret scrubbing.
 */

import { ChatMemoryEngine } from './chat-memory.mjs';
import { UniversalToolsRegistry } from './tools-engine.mjs';
import { logBotActivity } from './activity-log.mjs';
import { fakeDraftVerdict, FAKE_DRAFT_CORRECTION, fakeDraftFallback } from './fake-draft-guard.mjs';
import { scrubSecrets, validateToolAcl } from './ai-security.mjs';
import { truncateToolOutput, userAiBudget } from './prompt-guard.mjs';
import { assertSafeWebhookUrl } from './ssrf-validator.mjs';
import {
  classifyProviderError,
  globalKeyCooldowns,
  recordProviderKeyUsage
} from './provider-keys.mjs';
import { structuredConsole } from './structured-log.mjs';

export function sanitizeJsonSchemaForOpenAi(schema, isOptionalProp = false) {
  if (!schema || typeof schema !== 'object') {
    return { type: 'object', properties: {} };
  }
  const requiredSet = Array.isArray(schema.required) ? new Set(schema.required) : null;
  const clean = Array.isArray(schema) ? [] : {};
  for (const [k, v] of Object.entries(schema)) {
    if (k === 'type' && typeof v === 'string') {
      const lower = v.toLowerCase();
      const mapped = ['string', 'number', 'integer', 'boolean', 'array', 'object', 'null'].includes(lower) ? lower : 'string';
      clean[k] = (isOptionalProp && ['string', 'number', 'integer', 'boolean'].includes(mapped))
        ? [mapped, 'null']
        : mapped;
    } else if (k === 'properties' && v && typeof v === 'object' && !Array.isArray(v)) {
      const props = {};
      for (const [propName, propSchema] of Object.entries(v)) {
        const optional = requiredSet ? !requiredSet.has(propName) : true;
        props[propName] = sanitizeJsonSchemaForOpenAi(propSchema, optional);
      }
      clean[k] = props;
    } else if (v && typeof v === 'object') {
      clean[k] = sanitizeJsonSchemaForOpenAi(v, false);
    } else {
      clean[k] = v;
    }
  }
  if (clean.type === 'array' && !clean.items) {
    clean.items = { type: 'string' };
  }
  if (clean.type === 'object' && !clean.properties) {
    clean.properties = {};
  }
  return clean;
}

/**
 * Load user tools and compile role-filtered declarations once per LLM call.
 */
async function loadToolDeclarations(toolsContext, providerLabel) {
  if (!toolsContext || !toolsContext.userId || !toolsContext.db) {
    return { userTools: [], declarations: [] };
  }
  try {
    const userTools = toolsContext.scopedTools || await UniversalToolsRegistry.loadUserTools(toolsContext.userId, toolsContext.db, toolsContext.agentMode || null);
    const callerRole = toolsContext.callerRole || 'guest';
    const declarations = UniversalToolsRegistry.compileDeclarationsForRole(userTools, callerRole);
    return { userTools, declarations };
  } catch (e) {
    structuredConsole.error(`[LLM Dispatcher] Failed to compile ${providerLabel} tools:`, e.message);
    return { userTools: [], declarations: [] };
  }
}

/**
 * Execute a single tool call after checking caller ACL.
 */
async function executeToolWithAcl(fnName, fnArgs, userTools, toolsContext) {
  // Dedupe identical tool calls within one dispatch turn: a model (or
  // injected tool output) repeating the same mutating call must not
  // execute it twice. Confirm/cancel are exempt (state-changing by design).
  const dedupeKey = (fnName === 'confirm_pending_action' || fnName === 'cancel_pending_action')
    ? null
    : `${fnName}:${JSON.stringify(fnArgs || {})}`;
  if (dedupeKey && toolsContext) {
    if (!toolsContext.__toolCallCache) toolsContext.__toolCallCache = new Map();
    if (toolsContext.__toolCallCache.has(dedupeKey)) {
      return toolsContext.__toolCallCache.get(dedupeKey);
    }
  }
  const toolObj = Array.isArray(userTools) ? userTools.find(t => t.tool_slug === fnName) || null : null;
  const aclCheck = validateToolAcl(fnName, toolsContext.callerRole || 'guest', toolObj);
  if (!aclCheck.allowed) {
    return { error: aclCheck.reason };
  }
  const budget = userAiBudget.consumeToolCall(toolsContext?.userId);
  if (!budget.allowed) {
    return { error: 'Per-user tool call budget exceeded. Please try again shortly.' };
  }
  // Only mutating executions block cascade retry: a read-only lookup
  // (e.g. contacts search) followed by a provider timeout must still
  // fall through to the next provider, not die silently.
  const actionName = String(fnArgs?.action || '').trim().toLowerCase();
  const isReadOnlyCall = Boolean(toolObj?.read_only)
    || (Array.isArray(toolObj?.read_only_actions) && toolObj.read_only_actions.includes(actionName));
  if (toolsContext?.__turnTracker && !isReadOnlyCall) {
    toolsContext.__turnTracker.executedCount += 1;
  }
  const __toolStart = Date.now();
  const rawResult = await UniversalToolsRegistry.executeTool(fnName, fnArgs, userTools, toolsContext);
  logBotActivity({ userId: toolsContext?.userId ?? null, conversationId: toolsContext?.conversationId ?? null, eventType: 'tool_call', actor: 'bot', summary: String(fnName || '').slice(0, 200), durationMs: Date.now() - __toolStart, status: rawResult?.error ? 'error' : 'ok' });
  const fenced = truncateToolOutput(rawResult, 3000);
  if (fenced && typeof fenced === 'object') {
    Object.defineProperty(fenced, '__rawToolResult', {
      value: rawResult,
      enumerable: false
    });
  }
  const directConfirmationReply = formatDirectToolReply(rawResult);
  if (directConfirmationReply && fenced && typeof fenced === 'object') {
    Object.defineProperty(fenced, '__directConfirmationReply', {
      value: directConfirmationReply,
      enumerable: false
    });
    Object.defineProperty(fenced, '__directReplyKind', {
      value: directReplyKind(rawResult),
      enumerable: false
    });
  }
  if (dedupeKey && toolsContext?.__toolCallCache) {
    toolsContext.__toolCallCache.set(dedupeKey, fenced);
  }
  return fenced;
}

export function formatDirectToolReply(result) {
  if (!result || !result.skip_followup_llm) {
    return null;
  }
  if (result.ambiguous && Array.isArray(result.candidates) && result.candidates.length > 0) {
    const lines = result.candidates.map((c, idx) => `${idx + 1}. ${c.name} (${c.phone_masked})`);
    return scrubSecrets(
      `Multiple contacts match "${result.raw_name || 'that name'}". Reply with the number or name:\n${lines.join('\n')}`
    );
  }
  if (result.staged && result.requires_confirmation && result.action_code) {
    const summary = String(result.summary || '').trim();
    const draft = result.draft && typeof result.draft === 'object' ? result.draft : null;
    const prompt = String(
      result.prompt ||
      'Reply *Yes* / *Send* to confirm, or *Cancel* to discard.'
    ).trim();

    let bodyBlock = summary;
    if (draft && draft.to !== undefined && draft.subject !== undefined) {
      bodyBlock = `📧 *Email Draft*\n• *To:* ${draft.to}\n• *Subject:* ${draft.subject}\n\n${String(draft.body || '').slice(0, 1500)}`;
    } else if (draft && draft.recipient_name !== undefined && draft.message !== undefined) {
      const phoneLine = draft.phone_masked ? `\n• *Phone:* ${draft.phone_masked}` : '';
      const optOutLine = /opted out/i.test(summary) ? '\n⚠️ _Note: This contact has opted out._' : '';
      bodyBlock = `📱 *WhatsApp Draft*\n• *To:* ${draft.recipient_name}${phoneLine}${optOutLine}\n\n*Message:*\n${draft.message}`;
    }

    return scrubSecrets(`${bodyBlock}\n\n${prompt}`);
  }

  if (result.ok && result.queued) {
    const toLine = result.recipient_name
      ? `${result.recipient_name}${result.phone_masked ? ` (${result.phone_masked})` : ''}`
      : (result.phone_masked || 'Recipient');
    const msgBlock = result.message ? `\n• *Message:* ${result.message}` : '';
    return scrubSecrets(`⏳ *WhatsApp Queued*\n• *To:* ${toLine}${msgBlock}`);
  }

  if (result.ok && result.sent && result.to && result.subject) {
    return scrubSecrets(`✅ *Email Sent*\n• *To:* ${result.to}\n• *Subject:* ${result.subject}`);
  }

  if (result.success && result.message) {
    return scrubSecrets(String(result.message));
  }

  if (result.cancelled) {
    return scrubSecrets(`🗑️ *Cancelled*\n${String(result.message || 'Pending action discarded.')}`);
  }

  return null;
}

export function formatAfterToolFallbackReply(toolResult) {
  const raw = toolResult?.__rawToolResult || toolResult;
  if (!raw || typeof raw !== 'object') {
    return '⚠️ Tool did not confirm completion; please check and try again.';
  }
  const direct = formatDirectToolReply({ ...raw, skip_followup_llm: true });
  if (direct) return direct;
  if (raw.error) {
    return scrubSecrets(`⚠️ ${String(raw.error)}`);
  }
  if (raw.message) {
    return scrubSecrets(String(raw.message));
  }
  if (raw.staged && raw.summary) {
    const prompt = String(raw.prompt || 'Reply *Yes* to confirm, or *Cancel* to discard.').trim();
    return scrubSecrets(`${String(raw.summary).trim()}\n\n${prompt}`);
  }
  // Data-bearing read results must reach the user even when the follow-up
  // LLM turn failed; a bare "Done." after a recall/search is a lost answer.
  if (Array.isArray(raw.facts)) {
    if (raw.facts.length === 0) {
      return '🧠 Nothing saved in memory matches that yet.';
    }
    const lines = raw.facts.slice(0, 10).map(f => {
      const label = String(f.memory_key || '').replace(/_/g, ' ').trim();
      return label ? `• *${label}:* ${f.memory_value}` : `• ${f.memory_value}`;
    });
    return scrubSecrets(`🧠 ${lines.join('\n')}`);
  }
  if (Array.isArray(raw.contacts)) {
    if (raw.contacts.length === 0) return 'No matching contacts found.';
    const lines = raw.contacts.slice(0, 20).map((c, i) =>
      `${i + 1}. ${c.name}${c.phone_masked ? ` (${c.phone_masked})` : ''}`);
    return scrubSecrets(lines.join('\n'));
  }
  if (raw.contact && typeof raw.contact === 'object') {
    const c = raw.contact;
    return scrubSecrets(`${c.name}${c.phone_masked ? ` (${c.phone_masked})` : ''}${c.notes ? `\n${c.notes}` : ''}`);
  }
  if (Array.isArray(raw.messages)) {
    if (raw.messages.length === 0) return '📧 No matching emails found.';
    const lines = raw.messages.slice(0, 10).map((m, i) =>
      `${i + 1}. *${m.subject || '(no subject)'}* — ${m.from || ''}${m.snippet ? `\n${m.snippet}` : ''}`);
    return scrubSecrets(lines.join('\n'));
  }
  if (raw.deleted && raw.key) {
    return scrubSecrets(`🗑️ Deleted saved memory: ${String(raw.key).replace(/_/g, ' ')}`);
  }
  if (raw.success && raw.key && raw.value) {
    return scrubSecrets(`🧠 Saved: ${String(raw.key).replace(/_/g, ' ')} — ${raw.value}`);
  }
  if (raw.ok === true || raw.success === true || raw.sent === true || raw.queued === true) {
    return '✅ Done.';
  }
  return '⚠️ Tool did not confirm completion; please check and try again.';
}

export function formatAfterToolFallbackReplyList(toolResults) {
  if (!Array.isArray(toolResults) || toolResults.length === 0) {
    return formatAfterToolFallbackReply(null);
  }
  const parts = [];
  const seen = new Set();
  for (const res of toolResults) {
    const formatted = formatAfterToolFallbackReply(res);
    if (formatted && !seen.has(formatted)) {
      seen.add(formatted);
      parts.push(formatted);
    }
  }
  return parts.length > 0 ? parts.join('\n\n') : formatAfterToolFallbackReply(null);
}

export { formatDirectToolReply as formatStagedConfirmationReply };

/**
 * When every tool call in a turn produced a direct (skip-followup) reply,
 * combine them deterministically. Previously only a single call returned
 * directly; with several calls the follow-up LLM had to re-present every
 * staged draft and could silently drop one (multi-intent live bug).
 * Returns null when any call lacks a direct reply (LLM follow-up needed).
 */
export function combineDirectToolReplies(replies) {
  if (!Array.isArray(replies) || replies.length === 0) return null;
  if (replies.some(r => !r || typeof r !== 'string')) return null;
  if (replies.length === 1) return replies[0];
  return replies.map((r, i) => `(${i + 1}/${replies.length})\n${r}`).join('\n\n');
}

/**
 * 'awaiting' direct replies (staged draft, ambiguity pick) own the turn:
 * the user must answer Yes/Cancel or pick a candidate next.
 * 'completed' direct replies (reminder set, sent, queued, cancelled) are
 * final text for that request only — other requests in the same message
 * still need handling (Round 17 live fail: reminder + joke + number in one
 * message, only the reminder was answered).
 */
export function directReplyKind(result) {
  if (!result || typeof result !== 'object') return null;
  if ((result.staged && result.requires_confirmation) || result.ambiguous) return 'awaiting';
  return 'completed';
}

export const COMPLETENESS_CHECK =
  'COMPLETENESS CHECK: The tool result above is already final and will be shown to the user verbatim — do not repeat, rephrase, or re-confirm it, and do not call the same tool again for it. Re-read the user\'s original message: if it contained any OTHER request that has not been handled yet, handle it now (call tools if needed) and reply with ONLY the remaining part(s), in the user\'s language. If every request is already covered, reply with exactly: NONE';

/** Merge a completeness-continuation reply under the verbatim direct reply. */
export function mergeCompletenessReply(directReply, extraText) {
  const extra = String(extraText || '').trim();
  if (!extra || /^none\.?$/i.test(extra)) return directReply;
  if (directReply.includes(extra)) return directReply;
  return `${directReply}\n\n${extra}`;
}

export function hasMultiIntentSignal(userMessage) {
  const msg = String(userMessage || '').trim();
  if (!msg) return false;
  // Multi-line requests with at least two substantive lines
  const nonEmptyLines = msg.split(/\r?\n/).map(l => l.trim()).filter(l => l.length > 2);
  if (nonEmptyLines.length >= 2) return true;
  // Multiple sentences
  if (/[.!?]\s+\S{3,}/.test(msg)) return true;
  // Explicit multi-action conjunctions in English / Hinglish
  if (/\b(?:and\s+also|and\s+then|and|also|plus|then|aur|saath\s+hi|uske\s+baad|phir|fir)\b/i.test(msg)) {
    // Avoid false positive on short confirmations like "ok and thanks"
    const words = msg.split(/\s+/).filter(Boolean);
    if (words.length >= 5) return true;
  }
  return false;
}

/**
 * Decide whether a combined direct reply needs one completeness
 * continuation turn before it reaches the user (only on multi-intent signal).
 */
export function needsCompletenessCheck(combinedReply, kinds, alreadyChecked, userMessage = '') {
  if (!combinedReply || alreadyChecked) return false;
  if (!Array.isArray(kinds) || kinds.length === 0 || kinds.some(k => k !== 'completed')) return false;
  // Long formatted digests/summaries own the turn; re-checking them risks
  // mangling and they are effectively always single-request.
  if (combinedReply.length > 600) return false;
  return hasMultiIntentSignal(userMessage);
}

/**
 * Call Google Gemini API with Autonomous Multi-Turn Function Calling Support
 */
async function callGemini(apiKey, model, systemPrompt, userMessage, temperature = 0.4, maxTokens = 500, conversationHistory = [], toolsContext = null) {
  const fetchImpl = toolsContext?.fetchImpl || fetch;
  const turnTracker = { executedCount: 0 };
  const scopedCtx = toolsContext ? { ...toolsContext, __turnTracker: turnTracker } : null;
  const modelName = (model && String(model).trim()) || process.env.DEFAULT_GEMINI_MODEL || 'gemini-3.5-flash';
  const maxHistoryBudget = Math.max(1500, 24000 - String(systemPrompt || '').length - String(userMessage || '').length);
  const budgetedHistory = ChatMemoryEngine.trimHistoryToBudget(conversationHistory, maxHistoryBudget);
  const contents = ChatMemoryEngine.buildGeminiContents(systemPrompt, budgetedHistory, userMessage);
  const { userTools, declarations: toolDeclarations } = await loadToolDeclarations(scopedCtx, 'Gemini');

  const maxTurns = 4;
  let turn = 0;

  const fallbackList = process.env.GEMINI_FALLBACK_MODELS
    ? process.env.GEMINI_FALLBACK_MODELS.split(',').map(m => m.trim()).filter(Boolean)
    : [];
  const candidateModels = Array.from(new Set([modelName, ...fallbackList]));

  let lastToolResult = null;
  const allToolResults = [];
  let fakeDraftRetried = false;
  let directPrefix = null;
  let completenessChecked = false;
  try {
    while (turn < maxTurns) {
    turn++;
    const payload = {
      contents,
      generationConfig: {
        temperature: Number(temperature) || 0.4,
        maxOutputTokens: Math.max(Number(maxTokens) || 1200, 1000),
        ...(toolsContext?.responseJson && toolDeclarations.length === 0 ? { responseMimeType: 'application/json' } : {})
      }
    };

    if (systemPrompt && systemPrompt.trim()) {
      payload.systemInstruction = {
        parts: [{ text: systemPrompt.trim() }]
      };
    }

    if (toolDeclarations.length > 0 && turn < maxTurns) {
      payload.tools = [{ functionDeclarations: toolDeclarations }];
      payload.tool_config = { function_calling_config: { mode: 'AUTO' } };
    }

    let response;
    let attempts = 0;
    let lastErr = null;
    while (attempts < candidateModels.length) {
      const activeModel = candidateModels[attempts];
      const activeUrl = `https://generativelanguage.googleapis.com/v1beta/models/${activeModel}:generateContent?key=${apiKey}`;

      try {
        const remainingMs = toolsContext?.__deadlineAt ? Math.max(1000, toolsContext.__deadlineAt - Date.now()) : 45000;
        response = await fetchImpl(activeUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload),
          signal: AbortSignal.timeout(Math.min(45000, remainingMs))
        });

        if (response.ok) break;

        const errText = await response.text();
        lastErr = new Error(`Gemini API error status ${response.status}: ${errText.slice(0, 200)}`);
        lastErr.status = response.status;
        lastErr.retryAfter = response.headers?.get?.('retry-after') || null;
        structuredConsole.warn(`[LLM Dispatcher] Gemini model ${activeModel} failed (status ${response.status}): ${errText.slice(0, 200)}. Cascading...`);
        attempts++;
      } catch (fetchErr) {
        lastErr = fetchErr;
        structuredConsole.warn(`[LLM Dispatcher] Gemini network error for ${activeModel}: ${fetchErr.message}. Cascading...`);
        attempts++;
      }
    }

    if (!response || !response.ok) {
      throw lastErr || new Error('Gemini API error across all models');
    }

    const data = await response.json();
    const candidate = data.candidates?.[0];
    if (!candidate || !candidate.content) {
      throw new Error('Gemini API returned no candidates or content');
    }

    const parts = candidate.content.parts || [];
    const functionCalls = parts.filter(p => p.functionCall);

    if (functionCalls.length > 0 && scopedCtx) {
      const functionResponseParts = [];
      const directReplies = [];
      const directKinds = [];
      for (const call of functionCalls) {
        const fnName = call.functionCall.name;
        const fnArgs = call.functionCall.args || {};
        const structuredResponse = await executeToolWithAcl(fnName, fnArgs, userTools, scopedCtx);
        lastToolResult = structuredResponse;
        allToolResults.push(structuredResponse);
        directReplies.push(structuredResponse?.__directConfirmationReply || null);
        directKinds.push(structuredResponse?.__directReplyKind || null);

        const respPart = {
          functionResponse: {
            name: fnName,
            response: structuredResponse
          }
        };
        if (call.functionCall.id || call.id) {
          respPart.functionResponse.id = call.functionCall.id || call.id;
        }
        functionResponseParts.push(respPart);
      }

      const combinedDirectReply = combineDirectToolReplies(directReplies);
      if (combinedDirectReply) {
        if (needsCompletenessCheck(combinedDirectReply, directKinds, completenessChecked, userMessage) && turn < maxTurns) {
          completenessChecked = true;
          directPrefix = directPrefix ? mergeCompletenessReply(directPrefix, combinedDirectReply) : combinedDirectReply;
          contents.push(candidate.content);
          contents.push({
            role: 'user',
            parts: [...functionResponseParts, { text: COMPLETENESS_CHECK }]
          });
          continue;
        }
        return directPrefix ? mergeCompletenessReply(directPrefix, combinedDirectReply) : combinedDirectReply;
      }

      contents.push(candidate.content);
      contents.push({
        role: 'user',
        parts: functionResponseParts
      });
    } else {
      const textParts = parts.filter(p => p.text).map(p => p.text) || [];
      const text = textParts.join('\n').trim();
      if (!text) {
        throw new Error('Gemini API returned empty text');
      }
      const verdict = fakeDraftVerdict(text, {
        executedMutatingTools: turnTracker.executedCount,
        hasPendingAction: !!toolsContext?.hasPendingAction,
        toolsAvailable: toolDeclarations.length > 0,
        alreadyRetried: fakeDraftRetried
      });
      if (verdict.action === 'retry' && turn < maxTurns) {
        fakeDraftRetried = true;
        structuredConsole.warn(`[LLM Dispatcher] Fake-draft guard (${verdict.claim.reason}): no tool executed, forcing corrective retry.`);
        contents.push(candidate.content);
        contents.push({ role: 'user', parts: [{ text: FAKE_DRAFT_CORRECTION }] });
        continue;
      }
      if (verdict.action !== 'pass') {
        structuredConsole.warn(`[LLM Dispatcher] Fake-draft guard (${verdict.claim.reason}): replacing unbacked claim with honest fallback.`);
        return directPrefix || fakeDraftFallback(userMessage, toolsContext?.replyLanguage);
      }
      const cleanText = scrubSecrets(text);
      const isTruncated = String(candidate.finishReason || '').toUpperCase() === 'MAX_TOKENS';
      const finalOut = isTruncated
        ? `${cleanText}\n\n_(Reply truncated at length limit — send "continue" if you need more.)_`
        : cleanText;
      return directPrefix ? mergeCompletenessReply(directPrefix, finalOut) : finalOut;
    }
  }

  throw new Error('Gemini function calling loop exceeded max turns without generating text');
  } catch (err) {
    if (turnTracker.executedCount > 0) {
      err.afterToolExecution = true;
      err.lastToolResult = lastToolResult;
      err.allToolResults = allToolResults;
    }
    throw err;
  }
}

/**
 * Compute remaining character budget for conversation history while accounting for
 * system prompt, native tool declarations, current user message, and output reserve.
 */
export function computeHistoryCharBudget({
  systemPrompt = '',
  userMessage = '',
  openAiTools = [],
  maxTokens = 1200,
  totalCharBudget = 26000,
} = {}) {
  const systemChars = String(systemPrompt || '').length;
  const userChars = String(userMessage || '').length;
  const toolsChars = Array.isArray(openAiTools) && openAiTools.length > 0
    ? JSON.stringify(openAiTools).length
    : 0;
  const outputReserveChars = Math.max(Number(maxTokens) || 1200, 1000) * 4;
  return Math.max(0, totalCharBudget - systemChars - userChars - toolsChars - outputReserveChars);
}

/**
 * Shared OpenAI-compatible Chat Completions caller with autonomous tool calling
 * (used by both Groq and Custom/OpenRouter providers).
 */
async function callOpenAiCompatible({
  providerLabel,
  url,
  apiKey,
  modelName,
  systemPrompt,
  userMessage,
  temperature = 0.4,
  maxTokens = 500,
  conversationHistory = [],
  toolsContext = null,
  fallbackWithoutToolsOnRejection = false,
  fetchImpl = fetch
}) {
  const turnTracker = { executedCount: 0 };
  const scopedCtx = toolsContext ? { ...toolsContext, __turnTracker: turnTracker } : null;
  const { userTools, declarations } = await loadToolDeclarations(scopedCtx, providerLabel);
  const openAiTools = declarations.map(decl => ({
    type: 'function',
    function: {
      name: decl.name,
      description: decl.description || '',
      parameters: sanitizeJsonSchemaForOpenAi(decl.parameters)
    }
  }));
  const maxHistoryBudget = computeHistoryCharBudget({
    systemPrompt,
    userMessage,
    openAiTools,
    maxTokens,
  });
  const budgetedHistory = ChatMemoryEngine.trimHistoryToBudget(conversationHistory, maxHistoryBudget);
  const messages = ChatMemoryEngine.buildOpenAiMessages(systemPrompt, budgetedHistory, userMessage);

  const maxTurns = 4;
  let turn = 0;
  let allowTools = openAiTools.length > 0;

  let lastToolResult = null;
  const allToolResults = [];
  let fakeDraftRetried = false;
  let directPrefix = null;
  let completenessChecked = false;
  try {
    while (turn < maxTurns) {
    turn++;
    const payload = {
      model: modelName,
      messages,
      temperature: Number(temperature) || 0.4,
      max_tokens: Math.max(Number(maxTokens) || 1200, 1000),
      ...(toolsContext?.responseJson && openAiTools.length === 0 ? { response_format: { type: 'json_object' } } : {})
    };

    if (allowTools && turn < maxTurns) {
      payload.tools = openAiTools;
      payload.tool_choice = 'auto';
    }

    const headers = { 'Content-Type': 'application/json' };
    if (apiKey && String(apiKey).trim()) {
      headers['Authorization'] = `Bearer ${String(apiKey).trim()}`;
    }

    const remainingMs = toolsContext?.__deadlineAt ? Math.max(1000, toolsContext.__deadlineAt - Date.now()) : 45000;
    let response = await fetchImpl(url, {
      method: 'POST',
      headers,
      body: JSON.stringify(payload),
      redirect: 'manual',
      signal: AbortSignal.timeout(Math.min(45000, remainingMs))
    });

    if (response.status >= 300 && response.status < 400) {
      throw new Error(`${providerLabel} error (${response.status}): redirects are not allowed for AI endpoints`);
    }

    if (fallbackWithoutToolsOnRejection && !response.ok && allowTools && turn === 1) {
      const errPeek = await response.text();
      if (/tool|function|parameter/i.test(errPeek)) {
        structuredConsole.warn(`[${providerLabel}] Endpoint does not support tools (${response.status}), retrying without tools...`);
        allowTools = false;
        delete payload.tools;
        delete payload.tool_choice;
        response = await fetchImpl(url, {
          method: 'POST',
          headers,
          body: JSON.stringify(payload),
          redirect: 'manual',
          signal: AbortSignal.timeout(45000)
        });
        if (response.status >= 300 && response.status < 400) {
          throw new Error(`${providerLabel} error (${response.status}): redirects are not allowed for AI endpoints`);
        }
      } else {
        const httpErr = new Error(`${providerLabel} error (${response.status}): ${errPeek}`);
        httpErr.status = response.status;
        httpErr.retryAfter = response.headers?.get?.('retry-after') || null;
        throw httpErr;
      }
    }

    if (!response.ok) {
      const errText = await response.text();
      const httpErr = new Error(`${providerLabel} error (${response.status}): ${errText}`);
      httpErr.status = response.status;
      httpErr.retryAfter = response.headers?.get?.('retry-after') || null;
      throw httpErr;
    }

    const data = await response.json();
    const choice = data.choices?.[0];
    if (!choice || !choice.message) {
      throw new Error(`${providerLabel} returned no valid message choices`);
    }

    const assistantMsg = choice.message;
    messages.push(assistantMsg);

    if (assistantMsg.tool_calls && assistantMsg.tool_calls.length > 0 && scopedCtx) {
      const directReplies = [];
      const directKinds = [];
      for (const tCall of assistantMsg.tool_calls) {
        const fnName = tCall.function.name;
        let fnArgs = {};
        let parseFailed = false;
        try {
          fnArgs = JSON.parse(tCall.function.arguments || '{}');
        } catch (_) {
          parseFailed = true;
        }

        const structuredResult = parseFailed
          ? { error: 'Invalid JSON in tool arguments; please retry with valid JSON.' }
          : await executeToolWithAcl(fnName, fnArgs, userTools, scopedCtx);
        lastToolResult = structuredResult;
        allToolResults.push(structuredResult);
        directReplies.push(structuredResult?.__directConfirmationReply || null);
        directKinds.push(structuredResult?.__directReplyKind || null);
        messages.push({
          role: 'tool',
          tool_call_id: tCall.id,
          name: fnName,
          content: JSON.stringify(structuredResult)
        });
      }
      const combinedDirectReply = combineDirectToolReplies(directReplies);
      if (combinedDirectReply) {
        if (needsCompletenessCheck(combinedDirectReply, directKinds, completenessChecked, userMessage) && turn < maxTurns) {
          completenessChecked = true;
          directPrefix = directPrefix ? mergeCompletenessReply(directPrefix, combinedDirectReply) : combinedDirectReply;
          messages.push({ role: 'user', content: COMPLETENESS_CHECK });
          continue;
        }
        return directPrefix ? mergeCompletenessReply(directPrefix, combinedDirectReply) : combinedDirectReply;
      }
    } else {
      const text = (assistantMsg.content || '').trim();
      if (!text) {
        throw new Error(`${providerLabel} returned empty text`);
      }
      const verdict = fakeDraftVerdict(text, {
        executedMutatingTools: turnTracker.executedCount,
        hasPendingAction: !!toolsContext?.hasPendingAction,
        toolsAvailable: allowTools && openAiTools.length > 0,
        alreadyRetried: fakeDraftRetried
      });
      if (verdict.action === 'retry' && turn < maxTurns) {
        fakeDraftRetried = true;
        structuredConsole.warn(`[LLM Dispatcher] Fake-draft guard (${verdict.claim.reason}): no tool executed, forcing corrective retry.`);
        messages.push({ role: 'user', content: FAKE_DRAFT_CORRECTION });
        continue;
      }
      if (verdict.action !== 'pass') {
        structuredConsole.warn(`[LLM Dispatcher] Fake-draft guard (${verdict.claim.reason}): replacing unbacked claim with honest fallback.`);
        return directPrefix || fakeDraftFallback(userMessage, toolsContext?.replyLanguage);
      }
      const cleanText = scrubSecrets(text);
      const isTruncated = String(data.choices?.[0]?.finish_reason || '').toLowerCase() === 'length';
      const finalOut = isTruncated
        ? `${cleanText}\n\n_(Reply truncated at length limit — send "continue" if you need more.)_`
        : cleanText;
      return directPrefix ? mergeCompletenessReply(directPrefix, finalOut) : finalOut;
    }
  }

  throw new Error(`${providerLabel} function calling loop exceeded max turns`);
  } catch (err) {
    if (turnTracker.executedCount > 0) {
      err.afterToolExecution = true;
      err.lastToolResult = lastToolResult;
      err.allToolResults = allToolResults;
    }
    throw err;
  }
}

async function callGroq(apiKey, model, systemPrompt, userMessage, temperature = 0.4, maxTokens = 500, conversationHistory = [], toolsContext = null) {
  return await callOpenAiCompatible({
    providerLabel: 'Groq API',
    url: 'https://api.groq.com/openai/v1/chat/completions',
    apiKey,
    modelName: model || process.env.DEFAULT_GROQ_MODEL || 'openai/gpt-oss-120b',
    systemPrompt,
    userMessage,
    temperature,
    maxTokens,
    conversationHistory,
    toolsContext,
    fallbackWithoutToolsOnRejection: false,
    fetchImpl: toolsContext?.fetchImpl || fetch
  });
}

export async function callCustomApi(apiKey, model, endpoint, systemPrompt, userMessage, temperature = 0.4, maxTokens = 500, conversationHistory = [], toolsContext = null, fetchImpl = fetch) {
  let baseEndpoint = (endpoint && String(endpoint).trim()) || process.env.DEFAULT_CUSTOM_ENDPOINT || 'https://api.openai.com/v1';
  baseEndpoint = baseEndpoint.replace(/\/+$/, '');
  const url = baseEndpoint.endsWith('/chat/completions') ? baseEndpoint : `${baseEndpoint}/chat/completions`;

  await assertSafeWebhookUrl(url, { allowHttp: false, allowLoopback: false });

  return await callOpenAiCompatible({
    providerLabel: 'Custom API',
    url,
    apiKey,
    modelName: model || process.env.DEFAULT_CUSTOM_MODEL || 'gpt-4o',
    systemPrompt,
    userMessage,
    temperature,
    maxTokens,
    conversationHistory,
    toolsContext,
    fallbackWithoutToolsOnRejection: true,
    fetchImpl
  });
}

function resolveProviderKeyEntries(settings, prov) {
  const configured = settings?.provider_keys?.[prov];
  if (Array.isArray(configured) && configured.length > 0) {
    return configured;
  }
  if (prov === 'gemini' && settings?.gemini_api_key) {
    return [{ id: null, provider: 'gemini', label: 'Primary', priority: 1, apiKey: settings.gemini_api_key, model: settings.gemini_model || null }];
  }
  if (prov === 'groq' && settings?.groq_api_key) {
    return [{ id: null, provider: 'groq', label: 'Primary', priority: 1, apiKey: settings.groq_api_key, model: settings.groq_model || null }];
  }
  const customKey = settings?.custom_api_key || settings?.openrouter_api_key;
  if (prov === 'custom' && customKey) {
    return [{
      id: null,
      provider: 'custom',
      label: 'Primary',
      priority: 1,
      apiKey: customKey,
      model: settings.custom_model || settings.openrouter_model || null,
      endpoint: settings.custom_endpoint || null,
    }];
  }
  return [];
}

/**
 * Multi-Provider Cascade Dispatcher with Per-Provider Key Rotation & Cooldown
 */
export async function dispatchLlmCascade(settings, systemPrompt, customerMessage, conversationHistory = [], toolsContext = null) {
  if (toolsContext?.userId) {
    const aiBudget = userAiBudget.consumeAiCall(toolsContext.userId);
    if (!aiBudget.allowed) {
      throw new Error('Per-user AI hourly call budget exceeded.');
    }
  }
  const priority = settings.provider_priority || 'gemini';
  const providers = [];

  if (priority === 'gemini') {
    providers.push('gemini', 'groq', 'custom');
  } else if (priority === 'groq') {
    providers.push('groq', 'gemini', 'custom');
  } else {
    providers.push('custom', 'gemini', 'groq');
  }

  const cooldownTracker = toolsContext?.keyCooldownTracker || globalKeyCooldowns;
  const turnDeadlineMs = Math.max(10, Number(toolsContext?.turnDeadlineMs) || 65000);
  const deadlineAt = Date.now() + turnDeadlineMs;
  const deadlineCtx = toolsContext ? { ...toolsContext, __deadlineAt: deadlineAt } : { __deadlineAt: deadlineAt };
  let lastError = null;

  for (const prov of providers) {
    if (Date.now() >= deadlineAt) {
      lastError = lastError || new Error(`LLM turn deadline (${turnDeadlineMs}ms) exceeded`);
      break;
    }
    const rawEntries = resolveProviderKeyEntries(settings, prov);
    const entries = typeof cooldownTracker.orderKeysBalanced === 'function'
      ? cooldownTracker.orderKeysBalanced(rawEntries, prov)
      : rawEntries;
    if (entries.length === 0) continue;

    for (const keyEntry of entries) {
      if (Date.now() >= deadlineAt) {
        lastError = lastError || new Error(`LLM turn deadline (${turnDeadlineMs}ms) exceeded`);
        break;
      }
      if (cooldownTracker.isCooledDown(keyEntry)) {
        structuredConsole.info(`[LLM Dispatcher] Skipping cooled-down ${prov} key (${keyEntry.label || 'Key'}, priority=${keyEntry.priority ?? '?'})`);
        continue;
      }

      try {
        let reply;
        if (prov === 'gemini') {
          reply = await callGemini(
            keyEntry.apiKey,
            keyEntry.model || settings.gemini_model,
            systemPrompt,
            customerMessage,
            settings.temperature,
            settings.max_tokens,
            conversationHistory,
            deadlineCtx
          );
        } else if (prov === 'groq') {
          reply = await callGroq(
            keyEntry.apiKey,
            keyEntry.model || settings.groq_model,
            systemPrompt,
            customerMessage,
            settings.temperature,
            settings.max_tokens,
            conversationHistory,
            deadlineCtx
          );
        } else {
          reply = await callCustomApi(
            keyEntry.apiKey,
            keyEntry.model || settings.custom_model || settings.openrouter_model,
            keyEntry.endpoint || settings.custom_endpoint,
            systemPrompt,
            customerMessage,
            settings.temperature,
            settings.max_tokens,
            conversationHistory,
            deadlineCtx,
            toolsContext?.fetchImpl || fetch
          );
        }

        cooldownTracker.clear(keyEntry);
        await recordProviderKeyUsage({ db: toolsContext?.db, keyEntry, ok: true });
        return reply;
      } catch (err) {
        const errDetail = err.cause?.message ? `${err.message} (${err.cause.message})` : err.message;
        if (err?.afterToolExecution) {
          structuredConsole.warn(`[LLM Dispatcher] Provider '${prov}' failed after tool execution (${errDetail}); returning deterministic tool result instead of fallback error.`);
          const results = Array.isArray(err.allToolResults) && err.allToolResults.length > 0
            ? err.allToolResults
            : [err.lastToolResult];
          return formatAfterToolFallbackReplyList(results);
        }

        const errClass = classifyProviderError(err);
        lastError = err;

        if (errClass.isRequestError) {
          structuredConsole.warn(`[LLM Dispatcher] Provider '${prov}' returned 400 request error (${errDetail}); skipping remaining keys for '${prov}'.`);
          break;
        }

        const cooldownMs = cooldownTracker.markFailed(keyEntry, err);
        await recordProviderKeyUsage({ db: toolsContext?.db, keyEntry, ok: false, err });
        structuredConsole.warn(
          `[LLM Dispatcher] Provider '${prov}' key (${keyEntry.label || 'Key'}, priority=${keyEntry.priority ?? '?'}) failed (${errDetail}); cooled down for ${Math.round(cooldownMs / 1000)}s and rotating...`
        );
      }
    }
  }

  if (lastError) {
    throw lastError;
  }
  return null;
}
