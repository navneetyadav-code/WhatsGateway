/**
 * WhatsGateway Multi-Provider LLM Dispatcher
 * -------------------------------------------
 * Provides robust failover cascade across Gemini, Groq, and OpenRouter,
 * autonomous multi-turn tool execution loop, and output secret scrubbing.
 */

import { ChatMemoryEngine } from './chat-memory.mjs';
import { UniversalToolsRegistry } from './tools-engine.mjs';
import { scrubSecrets, detectJailbreakOrInjection } from './ai-security.mjs';

function sanitizeJsonSchemaForOpenAi(schema) {
  if (!schema || typeof schema !== 'object') {
    return { type: 'object', properties: {} };
  }
  const clean = Array.isArray(schema) ? [] : {};
  for (const [k, v] of Object.entries(schema)) {
    if (k === 'type' && typeof v === 'string') {
      const lower = v.toLowerCase();
      clean[k] = ['string', 'number', 'integer', 'boolean', 'array', 'object', 'null'].includes(lower) ? lower : 'string';
    } else if (v && typeof v === 'object') {
      clean[k] = sanitizeJsonSchemaForOpenAi(v);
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
    const userTools = toolsContext.scopedTools || await UniversalToolsRegistry.loadUserTools(toolsContext.userId, toolsContext.db);
    const callerRole = toolsContext.callerRole || 'guest';
    const declarations = UniversalToolsRegistry.compileDeclarationsForRole(userTools, callerRole);
    return { userTools, declarations };
  } catch (e) {
    console.error(`[LLM Dispatcher] Failed to compile ${providerLabel} tools:`, e.message);
    return { userTools: [], declarations: [] };
  }
}

/**
 * Withhold tool outputs that carry an instruction-override attempt instead of
 * feeding them back into the model context (indirect prompt injection).
 */
function redactInjectedToolResult(result) {
  try {
    const text = typeof result === 'string' ? result : JSON.stringify(result || {});
    if (detectJailbreakOrInjection(text).isJailbreak) {
      return { error: 'Tool output withheld: it contained an instruction-override attempt.' };
    }
  } catch (_) {}
  return result;
}

/**
 * Execute a single tool call after checking caller ACL.
 */
async function executeToolWithAcl(fnName, fnArgs, userTools, toolsContext) {
  const callerRole = toolsContext.callerRole || 'guest';
  // System tools are not catalog rows, so they carry their own fixed ACL:
  // confirming/cancelling a staged action is owner-only; inspecting recent
  // actions is read-only and conversation-scoped, so any caller may use it.
  const SYSTEM_TOOL_ROLES = {
    confirm_pending_action: ['admin'],
    cancel_pending_action: ['admin'],
    inspect_recent_actions: ['admin', 'customer', 'guest']
  };
  if (Object.prototype.hasOwnProperty.call(SYSTEM_TOOL_ROLES, fnName)) {
    if (!SYSTEM_TOOL_ROLES[fnName].includes(callerRole) && callerRole !== 'admin') {
      return { error: `Access Denied: Caller with role "${callerRole}" is not permitted to execute tool "${fnName}".` };
    }
    return await UniversalToolsRegistry.executeTool(fnName, fnArgs, userTools, toolsContext);
  }
  // Catalog tools: enforce the per-tool rbac_roles from ai_custom_tools.
  // (The old hardcoded guest allowlist in ai-security.mjs named four slugs
  // that exist nowhere in the repo, so it denied every guest/customer tool.)
  const tool = (userTools || []).find(t => t.tool_slug === fnName);
  if (!tool) {
    return { error: `Tool "${fnName}" is not registered or is disabled.` };
  }
  const allowedRoles = Array.isArray(tool.rbac_roles) ? tool.rbac_roles : ['admin'];
  if (!allowedRoles.includes(callerRole) && callerRole !== 'admin') {
    return { error: `Access Denied: Caller with role "${callerRole}" is not permitted to execute tool "${fnName}".` };
  }
  return await UniversalToolsRegistry.executeTool(fnName, fnArgs, userTools, toolsContext);
}

/**
 * Call Google Gemini API with Autonomous Multi-Turn Function Calling Support
 */
async function callGemini(apiKey, model, systemPrompt, userMessage, temperature = 0.4, maxTokens = 500, conversationHistory = [], toolsContext = null) {
  const modelName = (model && String(model).trim()) || process.env.DEFAULT_GEMINI_MODEL || 'gemini-3.5-flash';
  const contents = ChatMemoryEngine.buildGeminiContents(systemPrompt, conversationHistory, userMessage);
  const { userTools, declarations: toolDeclarations } = await loadToolDeclarations(toolsContext, 'Gemini');

  const maxTurns = 4;
  let turn = 0;

  const fallbackList = process.env.GEMINI_FALLBACK_MODELS
    ? process.env.GEMINI_FALLBACK_MODELS.split(',').map(m => m.trim()).filter(Boolean)
    : [];
  const candidateModels = Array.from(new Set([modelName, ...fallbackList]));

  while (turn < maxTurns) {
    turn++;
    const payload = {
      contents,
      generationConfig: {
        temperature: Number(temperature) || 0.4,
        maxOutputTokens: Math.min(Math.max(Number(maxTokens) || 500, 50), 8000)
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
    let lastErrText = '';
    while (attempts < candidateModels.length) {
      const activeModel = candidateModels[attempts];
      const activeUrl = `https://generativelanguage.googleapis.com/v1beta/models/${activeModel}:generateContent?key=${apiKey}`;

      try {
        response = await fetch(activeUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload),
          signal: AbortSignal.timeout(45000)
        });

        if (response.ok) break;

        const errText = await response.text();
        lastErrText = errText;
        console.warn(`[LLM Dispatcher] Gemini model ${activeModel} failed (status ${response.status}): ${errText.slice(0, 200)}. Cascading...`);
        attempts++;
      } catch (fetchErr) {
        lastErrText = fetchErr.message;
        console.warn(`[LLM Dispatcher] Gemini network error for ${activeModel}: ${fetchErr.message}. Cascading...`);
        attempts++;
      }
    }

    if (!response || !response.ok) {
      throw new Error(`Gemini API error across all models: ${lastErrText}`);
    }

    const data = await response.json();
    const candidate = data.candidates?.[0];
    if (!candidate || !candidate.content) {
      throw new Error('Gemini API returned no candidates or content');
    }

    const parts = candidate.content.parts || [];
    const functionCalls = parts.filter(p => p.functionCall);

    if (functionCalls.length > 0 && toolsContext) {
      const functionResponseParts = [];
      for (const call of functionCalls) {
        const fnName = call.functionCall.name;
        const fnArgs = call.functionCall.args || {};
        const structuredResponse = redactInjectedToolResult(await executeToolWithAcl(fnName, fnArgs, userTools, toolsContext));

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
      return scrubSecrets(text);
    }
  }

  throw new Error('Gemini function calling loop exceeded max turns without generating text');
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
  fallbackWithoutToolsOnRejection = false
}) {
  const messages = ChatMemoryEngine.buildOpenAiMessages(systemPrompt, conversationHistory, userMessage);
  const { userTools, declarations } = await loadToolDeclarations(toolsContext, providerLabel);
  const openAiTools = declarations.map(decl => ({
    type: 'function',
    function: {
      name: decl.name,
      description: decl.description || '',
      parameters: sanitizeJsonSchemaForOpenAi(decl.parameters)
    }
  }));

  const maxTurns = 4;
  let turn = 0;
  let allowTools = openAiTools.length > 0;

  while (turn < maxTurns) {
    turn++;
    const payload = {
      model: modelName,
      messages,
      temperature: Number(temperature) || 0.4,
      max_tokens: Math.min(Math.max(Number(maxTokens) || 500, 50), 8000)
    };

    if (allowTools && turn < maxTurns) {
      payload.tools = openAiTools;
      payload.tool_choice = 'auto';
    }

    const headers = { 'Content-Type': 'application/json' };
    if (apiKey && String(apiKey).trim()) {
      headers['Authorization'] = `Bearer ${String(apiKey).trim()}`;
    }

    let response = await fetch(url, {
      method: 'POST',
      headers,
      body: JSON.stringify(payload),
      signal: AbortSignal.timeout(45000)
    });

    if (fallbackWithoutToolsOnRejection && !response.ok && allowTools && turn === 1) {
      const errPeek = await response.text();
      if (/tool|function|parameter/i.test(errPeek)) {
        console.warn(`[${providerLabel}] Endpoint does not support tools (${response.status}), retrying without tools...`);
        allowTools = false;
        delete payload.tools;
        delete payload.tool_choice;
        response = await fetch(url, {
          method: 'POST',
          headers,
          body: JSON.stringify(payload),
          signal: AbortSignal.timeout(45000)
        });
      } else {
        throw new Error(`${providerLabel} error (${response.status}): ${errPeek}`);
      }
    }

    if (!response.ok) {
      const errText = await response.text();
      throw new Error(`${providerLabel} error (${response.status}): ${errText}`);
    }

    const data = await response.json();
    const choice = data.choices?.[0];
    if (!choice || !choice.message) {
      throw new Error(`${providerLabel} returned no valid message choices`);
    }

    const assistantMsg = choice.message;
    messages.push(assistantMsg);

    if (assistantMsg.tool_calls && assistantMsg.tool_calls.length > 0 && toolsContext) {
      for (const tCall of assistantMsg.tool_calls) {
        const fnName = tCall.function.name;
        let fnArgs = {};
        try {
          fnArgs = JSON.parse(tCall.function.arguments || '{}');
        } catch (_) {}

        const structuredResult = redactInjectedToolResult(await executeToolWithAcl(fnName, fnArgs, userTools, toolsContext));
        messages.push({
          role: 'tool',
          tool_call_id: tCall.id,
          name: fnName,
          content: JSON.stringify(structuredResult)
        });
      }
    } else {
      const text = (assistantMsg.content || '').trim();
      if (!text) {
        throw new Error(`${providerLabel} returned empty text`);
      }
      return scrubSecrets(text);
    }
  }

  throw new Error(`${providerLabel} function calling loop exceeded max turns`);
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
    fallbackWithoutToolsOnRejection: false
  });
}

async function callCustomApi(apiKey, model, endpoint, systemPrompt, userMessage, temperature = 0.4, maxTokens = 500, conversationHistory = [], toolsContext = null) {
  let baseEndpoint = (endpoint && String(endpoint).trim()) || process.env.DEFAULT_CUSTOM_ENDPOINT || 'https://api.openai.com/v1';
  baseEndpoint = baseEndpoint.replace(/\/+$/, '');
  const url = baseEndpoint.endsWith('/chat/completions') ? baseEndpoint : `${baseEndpoint}/chat/completions`;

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
    fallbackWithoutToolsOnRejection: true
  });
}

/**
 * Multi-Provider Cascade Dispatcher
 */
export async function dispatchLlmCascade(settings, systemPrompt, customerMessage, conversationHistory = [], toolsContext = null) {
  const priority = settings.provider_priority || 'gemini';
  const providers = [];

  if (priority === 'gemini') {
    providers.push('gemini', 'groq', 'custom');
  } else if (priority === 'groq') {
    providers.push('groq', 'gemini', 'custom');
  } else {
    providers.push('custom', 'gemini', 'groq');
  }

  let lastError = null;
  for (const prov of providers) {
    try {
      if (prov === 'gemini' && settings.gemini_api_key) {
        return await callGemini(
          settings.gemini_api_key,
          settings.gemini_model,
          systemPrompt,
          customerMessage,
          settings.temperature,
          settings.max_tokens,
          conversationHistory,
          toolsContext
        );
      }
      if (prov === 'groq' && settings.groq_api_key) {
        return await callGroq(
          settings.groq_api_key,
          settings.groq_model,
          systemPrompt,
          customerMessage,
          settings.temperature,
          settings.max_tokens,
          conversationHistory,
          toolsContext
        );
      }
      const customKey = settings.custom_api_key || settings.openrouter_api_key;
      if (prov === 'custom' && customKey) {
        return await callCustomApi(
          customKey,
          settings.custom_model || settings.openrouter_model,
          settings.custom_endpoint,
          systemPrompt,
          customerMessage,
          settings.temperature,
          settings.max_tokens,
          conversationHistory,
          toolsContext
        );
      }
    } catch (err) {
      const errDetail = err.cause?.message ? `${err.message} (${err.cause.message})` : err.message;
      console.warn(`[LLM Dispatcher] Provider '${prov}' failed: ${errDetail}. Cascading to next provider...`);
      lastError = err;
    }
  }

  if (lastError) {
    throw lastError;
  }
  return null;
}
