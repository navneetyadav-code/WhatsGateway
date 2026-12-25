/**
 * Universal Dynamic Tools & Multi-Tenant Function Calling Engine
 * ----------------------------------------------------------------
 * Completely decoupled, open-source integration framework.
 * Supports:
 *  - Account-scoped custom REST APIs (Normal API)
 *  - Dual-environment APIs (Localhost vs. Live Shared Hosting)
 *  - Outbound Webhooks
 *  - Dynamic Gemini FunctionDeclaration synthesis & RBAC enforcement
 *  - Audit logging into ai_tool_invocations
 */

import crypto from 'crypto';
import { assertSafeWebhookUrl } from './ssrf-validator.mjs';
import { decryptExecutionConfigSecrets, decryptCredential } from './crypto-helper.mjs';
import { validateToolAcl } from './ai-security.mjs';
import { loadAvailableSystemTools, SYSTEM_TOOL_SLUGS, fetchUserToolsConfigRaw, isSystemToolEnabled } from './system-tools/index.mjs';
import { getPendingActionExpiresAt } from './pending-actions.mjs';
import { structuredConsole } from './structured-log.mjs';
import { createBoundedCache } from './bounded-cache.mjs';

/** User-configured tool timeouts are clamped to 1-30s; invalid -> fallback. */
export function clampToolTimeoutMs(value, fallback = 15000) {
  const ms = Number(value);
  if (!Number.isFinite(ms) || ms <= 0) return fallback;
  return Math.min(30000, Math.max(1000, ms));
}

export function withToolTimeout(promise, timeoutMs, toolName = 'tool') {
  const ms = clampToolTimeoutMs(timeoutMs);
  let timer = null;
  const timeoutPromise = new Promise((_, reject) => {
    timer = setTimeout(() => {
      reject(new Error(`Tool "${toolName}" timed out after ${ms}ms`));
    }, ms);
    if (typeof timer?.unref === 'function') timer.unref();
  });
  return Promise.race([promise, timeoutPromise]).finally(() => {
    if (timer) clearTimeout(timer);
  });
}

/**
 * Universal Leaf Truncator: Generically compresses and bounds any payload
 * without knowing the tool's parameter names or schema.
 */
export function sanitizePayloadForAudit(payload, maxChars = 300) {
  if (payload === null || payload === undefined) return payload;
  if (typeof payload === 'string') {
    const clean = payload.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
    return clean.length > maxChars ? clean.slice(0, maxChars) + '... [truncated]' : clean;
  }
  if (typeof payload === 'number' || typeof payload === 'boolean') {
    return payload;
  }
  if (Array.isArray(payload)) {
    return payload.slice(0, 8).map(item => sanitizePayloadForAudit(item, maxChars));
  }
  if (typeof payload === 'object') {
    const out = {};
    for (const [k, v] of Object.entries(payload)) {
      if (/password|token|secret|api_key|apikey/i.test(k)) {
        out[k] = '[redacted]';
      } else {
        out[k] = sanitizePayloadForAudit(v, maxChars);
      }
    }
    return out;
  }
  return String(payload);
}

// ---------------------------------------------------------------------------
// 2. DYNAMIC PARAMETER INTERPOLATION & HTTP EXECUTOR
// ---------------------------------------------------------------------------

/**
 * Replaces {variable} or {var1|var2} placeholders in strings or nested objects
 */
export function interpolateVariables(template, variables = {}, isUrl = false) {
  if (typeof template === 'string') {
    return template.replace(/\{([a-zA-Z0-9_|]+)\}/g, (match, expression) => {
      const keys = expression.split('|');
      for (const key of keys) {
        if (variables[key] !== undefined && variables[key] !== null && String(variables[key]).trim() !== '') {
          return isUrl ? encodeURIComponent(String(variables[key])) : String(variables[key]);
        }
      }
      return '';
    });
  }

  if (Array.isArray(template)) {
    return template.map(item => interpolateVariables(item, variables, isUrl));
  }

  if (template && typeof template === 'object') {
    const output = {};
    for (const [k, v] of Object.entries(template)) {
      output[k] = interpolateVariables(v, variables, isUrl);
    }
    return output;
  }

  return template;
}

/**
 * Executes a custom REST API (Normal API)
 */
const BROWSER_USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';

// Anti-bot / reverse-proxy AES challenge solver cache for production endpoints
// Bounded (Phase 5): at most 500 domains, 20h TTL matching cookie life.
const sharedCookieJar = createBoundedCache({ maxEntries: 500, ttlMs: 20 * 3600 * 1000 });

/**
 * Detects if a response body is an anti-bot challenge (InfinityFree / ByetHost aes.js)
 */
function isAntiBotChallenge(html) {
  if (typeof html !== 'string') return false;
  return (html.includes('toNumbers') || html.includes('aes.js') || html.includes('slowAES'))
    && /toNumbers\s*\(\s*["']([0-9a-fA-F]+)["']\s*\)/i.test(html);
}

/**
 * Solves the aes-128-cbc challenge without external browser dependency
 */
function solveAntiBotChallenge(html) {
  try {
    const mA = html.match(/(?:var\s+)?a\s*=\s*toNumbers\s*\(\s*["']([0-9a-fA-F]+)["']\s*\)/i);
    const mB = html.match(/(?:var\s+)?b\s*=\s*toNumbers\s*\(\s*["']([0-9a-fA-F]+)["']\s*\)/i);
    const mC = html.match(/(?:var\s+)?c\s*=\s*toNumbers\s*\(\s*["']([0-9a-fA-F]+)["']\s*\)/i);
    if (!mA || !mB || !mC) return null;

    const key = Buffer.from(mA[1], 'hex');
    const iv = Buffer.from(mB[1], 'hex');
    const ciphertext = Buffer.from(mC[1], 'hex');
    const decipher = crypto.createDecipheriv('aes-128-cbc', key, iv);
    decipher.setAutoPadding(false);
    const decrypted = Buffer.concat([decipher.update(ciphertext), decipher.final()]);
    return decrypted.toString('hex');
  } catch (err) {
    return null;
  }
}

/**
 * Cleanly injects or updates __test cookie in a headers dictionary without duplicate Cookie headers
 */
function injectOrReplaceTestCookie(existingHeaders, cookieValue) {
  const headers = { ...existingHeaders };
  let cookieKey = 'Cookie';
  for (const k of Object.keys(headers)) {
    if (k.toLowerCase() === 'cookie') {
      cookieKey = k;
      break;
    }
  }

  const currentCookie = headers[cookieKey] || '';
  if (/(__test=)[^;]*/.test(currentCookie)) {
    headers[cookieKey] = currentCookie.replace(/(__test=)[^;]*/, `$1${cookieValue}`);
  } else if (currentCookie.trim()) {
    headers[cookieKey] = `${currentCookie.trim().replace(/;$/, '')}; __test=${cookieValue}`;
  } else {
    headers[cookieKey] = `__test=${cookieValue}`;
  }
  return headers;
}

/**
 * Executes fetch with manual bounded redirect handling and SSRF re-validation on every hop.
 */
async function safeFetch(targetUrl, reqOptions = {}, { allowHttp = true, allowLoopback = false, maxRedirects = 3 } = {}) {
  let currentUrl = targetUrl;
  let currentOptions = {
    ...reqOptions,
    headers: { ...(reqOptions.headers || {}) },
    redirect: 'manual',
    // Never hang forever on a slow target: default 15s unless caller set one.
    signal: reqOptions.signal || AbortSignal.timeout(15000)
  };

  for (let hop = 0; hop <= maxRedirects; hop++) {
    await assertSafeWebhookUrl(currentUrl, { allowHttp, allowLoopback });
    const res = await fetch(currentUrl, currentOptions);

    if (![301, 302, 303, 307, 308].includes(res.status)) {
      return res;
    }

    if (hop >= maxRedirects) {
      throw new Error(`Maximum redirect limit (${maxRedirects}) exceeded.`);
    }

    const location = res.headers?.get?.('location');
    if (!location) {
      return res;
    }

    const prevParsed = new URL(currentUrl);
    const nextUrl = new URL(location, currentUrl).toString();
    const nextParsed = new URL(nextUrl);

    await assertSafeWebhookUrl(nextUrl, { allowHttp, allowLoopback });

    const nextHeaders = { ...(currentOptions.headers || {}) };
    if (prevParsed.origin !== nextParsed.origin) {
      for (const name of Object.keys(nextHeaders)) {
        if (!['accept', 'content-type', 'user-agent'].includes(name.toLowerCase())) {
          delete nextHeaders[name];
        }
      }
    }

    const preserveMethod = res.status === 307 || res.status === 308;
    const nextMethod = (!preserveMethod && res.status === 303)
      ? 'GET'
      : ((!preserveMethod && (currentOptions.method || 'GET').toUpperCase() === 'POST') ? 'GET' : currentOptions.method);

    currentUrl = nextUrl;
    currentOptions = {
      ...currentOptions,
      method: nextMethod,
      headers: nextHeaders,
      redirect: 'manual'
    };
    if (nextMethod === 'GET' || nextMethod === 'HEAD') {
      delete currentOptions.body;
    }
  }

  throw new Error(`Maximum redirect limit (${maxRedirects}) exceeded.`);
}

/**
 * Resolves, solves, activates and caches proxy cookies for free shared hosting
 */
async function resolveProxyCookie(targetUrl, forceRefresh = false, challengeHtml = null, allowLoopback = false) {
  try {
    await assertSafeWebhookUrl(targetUrl, { allowHttp: true, allowLoopback });
    const domain = new URL(targetUrl).hostname;
    if (!forceRefresh && !challengeHtml) {
      const cached = sharedCookieJar.get(domain);
      if (cached && Date.now() < cached.expires) {
        return cached.cookie;
      }
    }

    let html = challengeHtml;
    if (!html) {
      const testRes = await safeFetch(targetUrl, {
        headers: {
          'User-Agent': BROWSER_USER_AGENT,
          'Accept': 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'
        },
        signal: AbortSignal.timeout(7000)
      }, { allowHttp: true, allowLoopback });
      html = await testRes.text();
    }

    if (!isAntiBotChallenge(html)) {
      return null;
    }

    const cookieValue = solveAntiBotChallenge(html);
    if (!cookieValue) return null;

    const activateUrl = targetUrl.includes('?') ? `${targetUrl}&i=1` : `${targetUrl}?i=1`;
    await safeFetch(activateUrl, {
      headers: {
        'User-Agent': BROWSER_USER_AGENT,
        'Cookie': `__test=${cookieValue}`
      },
      signal: AbortSignal.timeout(5000)
    }, { allowHttp: true, allowLoopback }).catch(() => {});

    // Cache for 20 hours (ahead of host 24-hour daily salt rotation)
    sharedCookieJar.set(domain, {
      cookie: cookieValue,
      expires: Date.now() + 20 * 3600 * 1000
    });
    return cookieValue;
  } catch (err) {
    return null;
  }
}

/**
 * Shared HTTP fetch executor with automatic shared-hosting anti-bot challenge solving
 * and optional Apache FastCGI Authorization -> X-Api-Key fallback.
 */
async function fetchWithAntiBotRetry(finalUrl, reqOptions, { allowLoopback = false, rawAuth = '', retryFastCgiAuth = false } = {}) {
  let res = await safeFetch(finalUrl, reqOptions, { allowHttp: true, allowLoopback });
  let rawText = await res.text();

  if (isAntiBotChallenge(rawText)) {
    const solved = await resolveProxyCookie(finalUrl, true, rawText, allowLoopback);
    if (solved) {
      reqOptions.headers = injectOrReplaceTestCookie(reqOptions.headers, solved);
      if (rawAuth && !reqOptions.headers['X-Api-Key'] && !reqOptions.headers['x-api-key']) {
        const match = rawAuth.match(/Bearer\s+(.+)/i);
        if (match) {
          reqOptions.headers['X-Api-Key'] = match[1].trim();
        }
      }
      res = await safeFetch(finalUrl, reqOptions, { allowHttp: true, allowLoopback });
      rawText = await res.text();
    }
  }

  if (retryFastCgiAuth && (res.status === 401 || res.status === 403) && rawAuth && !reqOptions.headers['X-Api-Key'] && !reqOptions.headers['x-api-key']) {
    const match = rawAuth.match(/Bearer\s+(.+)/i);
    if (match) {
      reqOptions.headers['X-Api-Key'] = match[1].trim();
      const retryRes = await safeFetch(finalUrl, reqOptions, { allowHttp: true, allowLoopback });
      if (retryRes.ok) {
        res = retryRes;
        rawText = await retryRes.text();
      }
    }
  }

  return { res, rawText };
}

async function executeCustomRestApi(executionConfig, args = {}) {
  executionConfig = decryptExecutionConfigSecrets(executionConfig || {});
  const rawUrl = executionConfig.url || '';
  if (!rawUrl) {
    return { error: 'Target URL is missing in tool execution configuration.' };
  }

  // 1. Interpolate URL parameters
  const finalUrl = interpolateVariables(rawUrl, args, true);

  // Security guardrail: Validate protocol
  if (!/^https?:\/\//i.test(finalUrl)) {
    return { error: 'Invalid URL protocol. Only HTTP and HTTPS are permitted.' };
  }

  // Security guardrail: SSRF validation against private/loopback/cloud metadata IPs
  try {
    await assertSafeWebhookUrl(finalUrl, { allowHttp: true, allowLoopback: Boolean(executionConfig.__allow_test_mock) });
  } catch (ssrfErr) {
    return { error: `SSRF validation failed: ${ssrfErr.message}` };
  }

  const method = (executionConfig.method || 'GET').toUpperCase();
  let headers = {
    'Accept': 'application/json, text/plain, */*',
    'User-Agent': BROWSER_USER_AGENT,
    ...(executionConfig.headers || {})
  };

  // Mask autonomous bot agent with standard browser agent to prevent shared host 403 blocks
  for (const k of Object.keys(headers)) {
    if (k.toLowerCase() === 'user-agent' && headers[k].includes('WhatsGateway-Autonomous-Engine')) {
      headers[k] = BROWSER_USER_AGENT;
    }
  }

  const rawAuth = headers['Authorization'] || headers['authorization'] || '';

  // Pre-seed cached anti-bot cookie if available for this domain
  try {
    const domain = new URL(finalUrl).hostname;
    const cached = sharedCookieJar.get(domain);
    if (cached && Date.now() < cached.expires) {
      headers = injectOrReplaceTestCookie(headers, cached.cookie);
    }
  } catch {}

  const reqOptions = {
    method,
    headers,
    signal: AbortSignal.timeout(clampToolTimeoutMs(executionConfig.timeout_ms, 10000))
  };

  // 2. Attach body for write methods (JSON or x-www-form-urlencoded)
  if (['POST', 'PUT', 'PATCH'].includes(method)) {
    let contentType = headers['Content-Type'] || headers['content-type'] || '';
    if (!contentType) {
      contentType = 'application/json';
      headers['Content-Type'] = 'application/json';
    }

    const rawPayload = executionConfig.body_template
      ? interpolateVariables(executionConfig.body_template, args, false)
      : args;

    if (contentType.includes('application/x-www-form-urlencoded')) {
      if (typeof rawPayload === 'string') {
        reqOptions.body = rawPayload;
      } else if (rawPayload && typeof rawPayload === 'object') {
        const formParams = new URLSearchParams();
        for (const [k, v] of Object.entries(rawPayload)) {
          if (typeof v === 'boolean') {
            formParams.append(k, v ? '1' : '0');
          } else if (v !== undefined && v !== null) {
            const strVal = String(v).trim();
            if (strVal.toLowerCase() === 'true') formParams.append(k, '1');
            else if (strVal.toLowerCase() === 'false') formParams.append(k, '0');
            else formParams.append(k, strVal);
          }
        }
        reqOptions.body = formParams.toString();
      }
    } else {
      reqOptions.body = typeof rawPayload === 'string'
        ? rawPayload
        : JSON.stringify(rawPayload);
    }
  }

  try {
    let { res, rawText } = await fetchWithAntiBotRetry(finalUrl, reqOptions, {
      allowLoopback: Boolean(executionConfig.__allow_test_mock),
      rawAuth,
      retryFastCgiAuth: true
    });

    // Safety guard: If still an unresolved anti-bot challenge, do NOT treat as success
    if (isAntiBotChallenge(rawText)) {
      return {
        status: 403,
        success: false,
        error: 'Target host anti-bot challenge was not accepted. Ensure host allows automated API traffic.',
        details: { challenge: true }
      };
    }

    let responseData = null;
    try {
      responseData = JSON.parse(rawText);
    } catch {
      responseData = { raw_text: rawText.slice(0, 1000) };
    }

    if (!res.ok) {
      return {
        status: res.status,
        success: false,
        error: responseData?.error || `API returned HTTP ${res.status}`,
        details: responseData
      };
    }

    // Optional response path extraction (e.g. "current" or "data.items")
    if (executionConfig.response_path && responseData && typeof responseData === 'object') {
      const parts = executionConfig.response_path.split('.');
      let target = responseData;
      for (const p of parts) {
        if (target && target[p] !== undefined) {
          target = target[p];
        }
      }
      return { success: true, status: res.status, data: target };
    }

    return { success: true, status: res.status, data: responseData };
  } catch (err) {
    return {
      success: false,
      error: `API request failed: ${err.message}`
    };
  }
}

/**
 * Executes a Production Shared API (Config-driven Action Routes)
 */
async function executeSharedEnvApi(rawExecutionConfig, args = {}) {
  const executionConfig = decryptExecutionConfigSecrets(rawExecutionConfig || {});
  // Nested environment tokens are not covered by the helper; decrypt explicitly.
  for (const envName of ['production', 'live']) {
    const envCfg = executionConfig.environments?.[envName];
    if (envCfg?.bearer_token) envCfg.bearer_token = decryptCredential(envCfg.bearer_token);
  }
  if (executionConfig.bearer_token) {
    executionConfig.bearer_token = decryptCredential(executionConfig.bearer_token);
  }
  // Production-only resolution: direct base_url or production/live environment
  const baseUrl = executionConfig.base_url
    || executionConfig.environments?.production?.base_url
    || executionConfig.environments?.live?.base_url
    || '';
  const token = executionConfig.bearer_token
    || executionConfig.environments?.production?.bearer_token
    || executionConfig.environments?.live?.bearer_token
    || '';

  if (!baseUrl) {
    return { error: 'Production Base URL is not configured in tool execution settings.' };
  }

  // Determine endpoint, method, and payload from dynamic action_routes or fallback executionConfig
  const actionRoutes = executionConfig.action_routes || {};
  let route = null;

  if (args.action) {
    const act = String(args.action).toLowerCase().trim().replace(/[\s\-]/g, '_');
    if (actionRoutes[act]) {
      route = actionRoutes[act];
    } else {
      const aliasesMap = executionConfig.aliases || {};
      const targetAct = aliasesMap[act];
      if (targetAct && actionRoutes[targetAct]) {
        route = actionRoutes[targetAct];
      } else {
        for (const [rKey, rCfg] of Object.entries(actionRoutes)) {
          if (Array.isArray(rCfg.aliases) && rCfg.aliases.includes(act)) {
            route = rCfg;
            break;
          }
        }
      }
    }
  }

  let endpoint = '';
  let method = 'GET';
  let bodyPayload = null;

  if (route) {
    endpoint = interpolateVariables(route.endpoint || route.path || '', args, true);
    method = (route.method || 'GET').toUpperCase();

    // Dynamically interpolate and append query parameters if configured
    if (route.query_params && typeof route.query_params === 'object') {
      const qp = new URLSearchParams();
      for (const [paramKey, paramTpl] of Object.entries(route.query_params)) {
        const val = interpolateVariables(paramTpl, args, false);
        if (val && !val.startsWith('{')) {
          qp.append(paramKey, val);
        } else if (args[paramKey] !== undefined && args[paramKey] !== null && String(args[paramKey]).trim() !== '') {
          qp.append(paramKey, String(args[paramKey]));
        }
      }
      const queryString = qp.toString();
      if (queryString) {
        endpoint += (endpoint.includes('?') ? '&' : '?') + queryString;
      }
    }

    // Dynamic body payload for write methods
    if (['POST', 'PUT', 'PATCH'].includes(method)) {
      if (route.body_template && typeof route.body_template === 'object') {
        bodyPayload = interpolateVariables(route.body_template, args, false);
      } else {
        const { action: _act, ...restArgs } = args;
        bodyPayload = restArgs;
      }
    }
  } else if (args.action && Object.keys(actionRoutes).length > 0) {
    // Route allowlist configured: unconfigured actions must not become
    // arbitrary authenticated endpoint calls.
    return { error: `Unknown action "${args.action}". Configured actions: ${Object.keys(actionRoutes).join(', ')}` };
  } else {
    endpoint = executionConfig.endpoint
      ? interpolateVariables(executionConfig.endpoint, args, true)
      : (args.action && /^[a-z0-9_\/-]+$/i.test(String(args.action)) && !String(args.action).includes('..')
          ? `/${String(args.action).replace(/^\/+/, '')}` : '');
    method = (executionConfig.method || 'GET').toUpperCase();
    if (['POST', 'PUT', 'PATCH'].includes(method)) {
      const { action: _act, ...restArgs } = args;
      bodyPayload = restArgs;
    }
  }

  const finalUrl = `${baseUrl.replace(/\/+$/, '')}/${endpoint.replace(/^\/+/, '')}`;

  // Security guardrail: SSRF validation against private/loopback/cloud metadata IPs
  try {
    await assertSafeWebhookUrl(finalUrl, { allowHttp: true, allowLoopback: Boolean(executionConfig.__allow_test_mock) });
  } catch (ssrfErr) {
    return { error: `SSRF validation failed: ${ssrfErr.message}` };
  }

  const decryptedSharedConfig = decryptExecutionConfigSecrets(executionConfig || {});
  const headers = {
    'Accept': 'application/json',
    'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36',
    ...(decryptedSharedConfig.headers || {})
  };

  if (token) {
    headers['Authorization'] = `Bearer ${token}`;
    headers['X-API-KEY'] = token;
  }

  const reqOptions = {
    method,
    headers,
    signal: AbortSignal.timeout(clampToolTimeoutMs(executionConfig.timeout_ms, 12000))
  };

  if (['POST', 'PUT', 'PATCH'].includes(method)) {
    headers['Content-Type'] = 'application/json';
    reqOptions.body = JSON.stringify(bodyPayload || {});
  }

  try {
    const testCookie = await resolveProxyCookie(finalUrl, false, null, Boolean(executionConfig.__allow_test_mock));
    if (testCookie) {
      reqOptions.headers = injectOrReplaceTestCookie(reqOptions.headers, testCookie);
    }

    const { res, rawText } = await fetchWithAntiBotRetry(finalUrl, reqOptions, {
      allowLoopback: Boolean(executionConfig.__allow_test_mock)
    });
    let data = null;

    try {
      data = JSON.parse(rawText);
    } catch (e) {
      data = null;
    }

    if (!res.ok || !data) {
      return {
        status: res.status,
        success: false,
        error: data?.error || `Production API returned status ${res.status}: ${rawText.slice(0, 150)}`
      };
    }

    return {
      status: res.status,
      success: true,
      environment: 'production',
      data: data.data || data
    };
  } catch (err) {
    const isTimeout = err.name === 'TimeoutError' || (err.message && err.message.includes('timeout'));
    const isConnect = err.cause?.code === 'UND_ERR_CONNECT_TIMEOUT' || (err.cause?.message && err.cause.message.includes('Timeout'));
    const targetHost = (() => { try { return new URL(finalUrl).hostname; } catch (_) { return 'remote host'; } })();
    const detail = (isTimeout || isConnect) ? `Server connection timed out (host ${targetHost} is unreachable)` : (err.cause?.message || err.message);
    return {
      success: false,
      error: `Production API request failed: ${detail}`
    };
  }
}

/**
 * Executes an Outbound Webhook tool
 */
async function executeWebhookTool(rawExecutionConfig, args = {}) {
  const executionConfig = decryptExecutionConfigSecrets(rawExecutionConfig || {});
  const targetUrl = executionConfig.target_url || '';
  if (!targetUrl) {
    return { error: 'Webhook target URL is not configured.' };
  }

  // Security guardrail: SSRF validation against private/loopback/cloud metadata IPs
  try {
    await assertSafeWebhookUrl(targetUrl);
  } catch (ssrfErr) {
    return {
      dispatched: false,
      error: `SSRF validation failed: ${ssrfErr.message}`
    };
  }

  const headers = {
    'Content-Type': 'application/json',
    'User-Agent': 'WhatsGateway-Webhook-Dispatcher/3.0',
    ...(executionConfig.headers || {})
  };

  const payload = executionConfig.body_template 
    ? interpolateVariables(executionConfig.body_template, args)
    : { event: 'ai_tool_invocation', data: args, timestamp: new Date().toISOString() };

  try {
    const res = await safeFetch(targetUrl, {
      method: 'POST',
      headers,
      body: JSON.stringify(payload),
      signal: AbortSignal.timeout(clampToolTimeoutMs(executionConfig.timeout_ms, 5000))
    }, { allowHttp: false, allowLoopback: false });

    return {
      dispatched: res.ok,
      status: res.status,
      ...(res.ok ? {} : { error: `Webhook endpoint returned HTTP ${res.status}` }),
      message: `Webhook sent with status ${res.status}`
    };
  } catch (err) {
    return {
      dispatched: false,
      error: `Webhook delivery failed: ${err.message}`
    };
  }
}

// ---------------------------------------------------------------------------
// 3. UNIVERSAL TOOLS REGISTRY & GEMINI SCHEMA GENERATOR
// ---------------------------------------------------------------------------

function formatActionPreview(tool, args) {
  const name = tool.display_name || tool.tool_slug;
  const entries = Object.entries(args || {}).filter(([k]) => k !== 'skipConfirmation');
  if (entries.length === 0) return `${name}`;
  const details = entries.map(([k, v]) => `${k}: ${typeof v === 'object' ? JSON.stringify(v) : v}`).slice(0, 3).join(', ');
  return `${name} (${details})`;
}

export function normalizeToolAgentMode(mode) {
  // Customer Support is removed: normalization never returns 'support'.
  // Only an explicit personal context resolves to 'personal'; a legacy
  // 'support' or unknown context resolves to null (default-deny), so it can
  // never inherit personal/system tools. Legacy support-scoped tool rows
  // stay in the DB but are unreachable in every context.
  const m = String(mode || '').trim().toLowerCase();
  if (m === 'personal') return 'personal';
  return null;
}

export function isToolAllowedForMode(tool, agentMode) {
  if (!tool) return false;
  if (tool.category === 'builtin') {
    return false;
  }
  const mode = normalizeToolAgentMode(agentMode);
  const toolMode = normalizeToolAgentMode(tool.agent_mode);
  // Flaw 20: Default-deny when either context mode or tool.agent_mode is missing/invalid
  if (!mode || !toolMode) return false;
  return toolMode === mode;
}

export class UniversalToolsRegistry {
  /**
   * Loads all active personal tools for a given user from ai_custom_tools.
   * Any non-personal context (legacy 'support', unknown, or omitted) loads
   * nothing: default-deny, and legacy support-scoped rows are unreachable.
   */
  static async loadUserTools(userId, db, agentMode = null, toolsConfigRaw = undefined) {
    if (!userId || !db) return [];

    const mode = normalizeToolAgentMode(agentMode);
    if (!mode) return [];

    try {
      const sql = `SELECT tool_slug, agent_mode, display_name, category, description, parameters_schema, execution_config, rbac_roles, is_active,
                  requires_confirmation, confirmation_prompt, semantic_keywords, timeout_ms, max_retries
           FROM ai_custom_tools
           WHERE user_id = ? AND agent_mode = ? AND is_active = 1
           ORDER BY id ASC`;
      const params = [userId, mode];
      const [[rows], systemTools] = await Promise.all([
        db.execute(sql, params),
        loadAvailableSystemTools({ userId, db, agentMode: mode, toolsConfigRaw })
      ]);

      const loaded = rows.flatMap(r => { try {
        const execConfig = typeof r.execution_config === 'string'
          ? JSON.parse(r.execution_config)
          : (r.execution_config || {});
        if (execConfig && typeof execConfig === 'object') {
          delete execConfig.__allow_test_mock;
        }
        return [{
          tool_slug: r.tool_slug,
          agent_mode: r.agent_mode || 'personal',
          display_name: r.display_name,
          category: r.category,
          description: r.description,
          parameters_schema: typeof r.parameters_schema === 'string' ? JSON.parse(r.parameters_schema) : (r.parameters_schema || {}),
          execution_config: execConfig,
          rbac_roles: typeof r.rbac_roles === 'string' ? JSON.parse(r.rbac_roles) : (r.rbac_roles || ['admin']),
          is_active: Boolean(r.is_active),
          requires_confirmation: Boolean(r.requires_confirmation),
          confirmation_prompt: r.confirmation_prompt || null,
          semantic_keywords: r.semantic_keywords || '',
          timeout_ms: Number(r.timeout_ms) || 5000,
          max_retries: Number(r.max_retries) || 1
        }]; } catch (rowErr) {
          structuredConsole.error(`[UniversalToolsRegistry] Skipping malformed tool row ${r.tool_slug}:`, rowErr.message);
          return [];
        }
      });

      // In personal mode, when the built-in reminders system tool is active, suppress legacy
      // schedule_followup custom tools so owner reminder intents never double-stage drafts.
      const hasRemindersSystemTool = mode === 'personal' && systemTools.some(t => t.tool_slug === 'reminders');
      const filteredCustom = hasRemindersSystemTool
        ? loaded.filter(t => t.tool_slug !== 'schedule_followup')
        : loaded;

      // Merge custom DB tools with registered system tools before mode filtering.
      const dbSlugs = new Set(filteredCustom.map(t => t.tool_slug));
      const mergedTools = [
        ...filteredCustom,
        ...systemTools.filter(t => !dbSlugs.has(t.tool_slug))
      ];

      return mergedTools.filter(t => isToolAllowedForMode(t, mode));
    } catch (err) {
      structuredConsole.error('[UniversalToolsRegistry] Failed to load tools from database:', err.message);
      return [];
    }
  }

  /**
   * Compiles Gemini FunctionDeclaration schemas for tools allowed for caller's role
   */
  static compileDeclarationsForRole(tools = [], callerRole = 'guest') {
    const declarations = [];

    for (const tool of tools) {
      // Check RBAC permission
      const allowedRoles = Array.isArray(tool.rbac_roles) ? tool.rbac_roles : ['admin'];
      if (!allowedRoles.includes(callerRole) && callerRole !== 'admin') {
        continue;
      }

      // Ensure valid parameters object conforming to Gemini API spec
      let params = tool.parameters_schema;
      if (!params || typeof params !== 'object' || !params.type) {
        params = {
          type: 'OBJECT',
          properties: {},
          required: []
        };
      }

      declarations.push({
        name: tool.tool_slug,
        description: tool.description,
        parameters: params
      });
    }

    return declarations;
  }

  static stripNullishArgs(rawArgs) {
    if (!rawArgs || typeof rawArgs !== 'object' || Array.isArray(rawArgs)) {
      return rawArgs || {};
    }
    const cleaned = {};
    for (const [k, v] of Object.entries(rawArgs)) {
      if (v !== null && v !== undefined) {
        cleaned[k] = v;
      }
    }
    return cleaned;
  }

  /**
   * Dispatches and executes tool dynamically by slug
   */
  static async executeTool(toolName, rawArgs, tools = [], context = {}) {
    const args = UniversalToolsRegistry.stripNullishArgs(rawArgs);
    const startTime = Date.now();
    const callerRole = context.callerRole || 'guest';
    const userId = context.userId;
    if (!userId) {
      return { error: 'Authentication required: missing userId in tool execution context.' };
    }
    const db = context.db;

    // 0. Handle System Generic Action Confirmation Tools (admin-only)
    if (toolName === 'confirm_pending_action' || toolName === 'cancel_pending_action') {
      if (callerRole !== 'admin') {
        const denied = {
          denied: true,
          error: `Access Denied: Caller role "${callerRole}" is not permitted to execute "${toolName}".`
        };
        await UniversalToolsRegistry.logInvocation(db, userId, context.callerPhone, callerRole, toolName, args, denied, 0, 'denied');
        return denied;
      }
    }

    if (toolName === 'confirm_pending_action') {
      const actionCode = String(args?.action_code || '').trim();
      if (!actionCode) return { error: 'Missing action_code to confirm.' };
      const [rows] = await db.execute(
        `SELECT * FROM ai_pending_actions 
         WHERE user_id = ? AND action_code = ? AND status = 'pending' AND expires_at > NOW() 
         LIMIT 1`,
        [userId, actionCode]
      );
      if (!rows || rows.length === 0) {
        return { error: `Pending action "${actionCode}" was not found, has already been executed, or has expired.` };
      }
      const pending = rows[0];
      const [claimRes] = await db.execute(
        "UPDATE ai_pending_actions SET status = 'confirmed', updated_at = NOW() WHERE id = ? AND status = 'pending' AND expires_at > NOW()",
        [pending.id]
      );
      if (!claimRes || Number(claimRes.affectedRows || 0) !== 1) {
        return { error: `Pending action "${actionCode}" was already executed or expired.` };
      }
      const targetArgs = typeof pending.tool_arguments === 'string' ? JSON.parse(pending.tool_arguments) : (pending.tool_arguments || {});
      let execRes;
      try {
        execRes = await UniversalToolsRegistry.executeTool(pending.tool_slug, targetArgs, tools, { ...context, skipConfirmation: true });
      } catch (confirmExecErr) {
        // Flaw 13: Release claim if executeTool throws unexpectedly so draft is never stuck in 'confirmed'
        await db.execute(
          "UPDATE ai_pending_actions SET status = 'pending', updated_at = NOW() WHERE id = ? AND status = 'confirmed'",
          [pending.id]
        ).catch(() => {});
        return { error: `Confirmation execution failed: ${confirmExecErr.message}` };
      }
      // Release the claim on failure so the approved draft can be retried
      // (e.g. contact edited, tool toggled off, SMTP down at confirm time).
      // Never release when the action actually went through (queued/sent/ok),
      // to avoid duplicate execution on retry.
      const execFailed = execRes && typeof execRes === 'object' && (execRes.error || execRes.denied);
      const execWentThrough = execRes && typeof execRes === 'object' && (execRes.queued || execRes.sent || execRes.ok);
      if (execFailed && !execWentThrough) {
        await db.execute(
          "UPDATE ai_pending_actions SET status = 'pending', updated_at = NOW() WHERE id = ? AND status = 'confirmed'",
          [pending.id]
        );
      }
      const targetTool = tools.find(t => t.tool_slug === pending.tool_slug);
      if (targetTool?.skip_followup_llm_on_confirm && execRes && typeof execRes === 'object' && !execRes.error && !execRes.denied) {
        return { ...execRes, skip_followup_llm: true };
      }
      return execRes;
    }

    if (toolName === 'cancel_pending_action') {
      const actionCode = String(args?.action_code || '').trim();
      if (!actionCode) return { error: 'Missing action_code to cancel.' };
      const [cancelRes] = await db.execute(
        'UPDATE ai_pending_actions SET status = "cancelled", updated_at = NOW() WHERE user_id = ? AND action_code = ? AND status = "pending"',
        [userId, actionCode]
      );
      if (!cancelRes || Number(cancelRes.affectedRows || 0) !== 1) {
        return { error: `Pending action "${actionCode}" was not found, has already been executed, or has expired.` };
      }
      return { cancelled: true, skip_followup_llm: true, message: 'Pending action has been discarded safely.' };
    }

    // 1. Locate tool in catalog
    const tool = tools.find(t => t.tool_slug === toolName);

    if (!tool) {
      return { error: `Tool "${toolName}" is not registered or is disabled.` };
    }

    // 1b. Enforce personal-only mode isolation (default-deny when mode omitted or legacy support)
    if (!isToolAllowedForMode(tool, context.agentMode)) {
      const modeDenied = {
        denied: true,
        error: `Mode Isolation Denied: Tool "${toolName}" is not available in "${context.agentMode || 'unknown'}" mode.`
      };
      await UniversalToolsRegistry.logInvocation(db, userId, context.callerPhone, callerRole, toolName, args, modeDenied, 0, 'denied');
      return modeDenied;
    }

    // 2. Enforce Role-Based Access Control (fail closed via validateToolAcl)
    const acl = validateToolAcl(toolName, callerRole, tool);
    if (!acl.allowed) {
      const deniedResponse = {
        denied: true,
        error: acl.reason || `Permission Denied: Caller role "${callerRole}" is not permitted to execute tool "${toolName}".`
      };
      await UniversalToolsRegistry.logInvocation(db, userId, context.callerPhone, callerRole, toolName, args, deniedResponse, 0, 'denied');
      return deniedResponse;
    }

    // 2b. Enforce live system-tool enable/disable toggle (blocks staged pending actions if toggled off)
    if (tool.category === 'system_tool' || SYSTEM_TOOL_SLUGS.has(tool.tool_slug)) {
      let enabled = false;
      try {
        const rawToolsConfig = await fetchUserToolsConfigRaw({
          db,
          userId,
          toolsConfigRaw: context.toolsConfigRaw,
          toolsConfig: db ? undefined : context.toolsConfig
        });
        enabled = isSystemToolEnabled(tool.tool_slug, rawToolsConfig);
      } catch {
        enabled = false;
      }
      if (!enabled) {
        const disabledResponse = {
          denied: true,
          disabled: true,
          error: `Tool "${toolName}" is currently disabled in owner settings.`
        };
        await UniversalToolsRegistry.logInvocation(db, userId, context.callerPhone, callerRole, toolName, args, disabledResponse, 0, 'denied');
        return disabledResponse;
      }
    }

    // 3. Two-Phase Action Confirmation Interceptor:
    // If the tool is configured to require user approval (and is not reversible), stage into ai_pending_actions
    const isReversible = typeof tool.is_reversible === 'function'
      ? Boolean(tool.is_reversible(args))
      : Boolean(tool.is_reversible);
    const needsConfirmation = !isReversible && (
      typeof tool.requires_confirmation === 'function'
        ? Boolean(tool.requires_confirmation(args))
        : Boolean(tool.requires_confirmation)
    );
    let effectiveArgs = args;
    if (isReversible && !context.skipConfirmation && typeof tool.prepare === 'function') {
      try {
        const prep = await withToolTimeout(
          tool.prepare(args || {}, {
            userId,
            db,
            callerRole,
            callerPhone: context.callerPhone || null,
            callerJid: context.callerJid || null,
            ownerNotifyPhones: context.ownerNotifyPhones || null,
            agentMode: context.agentMode || null,
            conversationId: context.conversationId || 0,
            ...(context.aiSettings ? { aiSettings: context.aiSettings } : {}),
            ...(context.userText ? { userText: context.userText } : {}),
            ...(context.lang ? { lang: context.lang } : {}),
            ...(context.nowMs !== undefined ? { nowMs: context.nowMs } : {})
          }),
          clampToolTimeoutMs(tool.timeout_ms),
          `${toolName}.prepare`
        );
        if (prep?.error) {
          await UniversalToolsRegistry.logInvocation(db, userId, context.callerPhone, callerRole, toolName, args, prep, Date.now() - startTime, 'error');
          return prep;
        }
        if (prep?.preparedArgs) effectiveArgs = prep.preparedArgs;
      } catch (prepErr) {
        const errPayload = { error: `Tool "${toolName}" preparation failed: ${prepErr.message}` };
        await UniversalToolsRegistry.logInvocation(db, userId, context.callerPhone, callerRole, toolName, args, errPayload, Date.now() - startTime, 'error');
        return errPayload;
      }
    }
    if (needsConfirmation && !context.skipConfirmation) {
      // Flaw 12: Prevent multi-draft lie in the same turn (DB only holds one active pending action per conversation)
      if (context.__turnTracker && Number(context.__turnTracker.stagedCount || 0) >= 1) {
        return {
          staged: false,
          requires_confirmation: true,
          error: 'Another draft is already awaiting confirmation in this turn. Please confirm or cancel it first.'
        };
      }
      let stagedArgs = args || {};
      let summary = formatActionPreview(tool, stagedArgs);
      let draftPreview = undefined;
      if (typeof tool.prepare === 'function') {
        let prep;
        try {
          prep = await withToolTimeout(
            tool.prepare(stagedArgs, {
              userId,
              db,
              callerRole,
              callerPhone: context.callerPhone || null,
              callerJid: context.callerJid || null,
              ownerNotifyPhones: context.ownerNotifyPhones || null,
              agentMode: context.agentMode || null,
              conversationId: context.conversationId || 0,
              ...(context.aiSettings ? { aiSettings: context.aiSettings } : {}),
              ...(context.userText ? { userText: context.userText } : {}),
              ...(context.lang ? { lang: context.lang } : {}),
              ...(context.generateRuleFn ? { generateRuleFn: context.generateRuleFn } : {}),
              ...(context.understandFn ? { understandFn: context.understandFn } : {}),
              ...(context.nowMs !== undefined ? { nowMs: context.nowMs } : {})
            }),
            clampToolTimeoutMs(tool.timeout_ms),
            `${toolName}.prepare`
          );
        } catch (prepErr) {
          const errPayload = { error: `Tool "${toolName}" preparation failed: ${prepErr.message}` };
          await UniversalToolsRegistry.logInvocation(db, userId, context.callerPhone, callerRole, toolName, args, errPayload, Date.now() - startTime, 'error', prepErr.message);
          return errPayload;
        }
        if (prep?.ambiguous && Array.isArray(prep.candidates) && prep.candidates.length > 1) {
          const clarActionCode = `ACT-${crypto.randomBytes(3).toString('hex').toUpperCase()}`;
          const clarExpiresAt = getPendingActionExpiresAt();
          try {
            await db.execute(
              `UPDATE ai_pending_actions
               SET status = 'cancelled', updated_at = NOW()
               WHERE user_id = ? AND conversation_id = ? AND status = 'pending'`,
              [userId, context.conversationId || 0]
            );
            await db.execute(
              `INSERT INTO ai_pending_actions
               (user_id, conversation_id, action_code, tool_slug, tool_arguments, preview_summary, status, expires_at)
               VALUES (?, ?, ?, 'clarify_whatsapp_recipient', ?, ?, 'pending', ?)`,
              [
                userId,
                context.conversationId || 0,
                clarActionCode,
                JSON.stringify({
                  raw_name: prep.raw_name,
                  message: prep.message_text,
                  agent_mode: context.agentMode || null,
                  candidates: prep.candidates
                }),
                prep.error || `Select recipient for "${prep.raw_name}"`,
                clarExpiresAt
              ]
            );
          } catch (clarErr) {
            structuredConsole.warn('[UniversalToolsRegistry] Failed to stage contact clarification:', clarErr.message);
          }
          const ambiguousResult = {
            ambiguous: true,
            skip_followup_llm: true,
            raw_name: prep.raw_name,
            candidates: prep.candidates
          };
          await UniversalToolsRegistry.logInvocation(db, userId, context.callerPhone, callerRole, toolName, args, ambiguousResult, Date.now() - startTime, 'ambiguous');
          return ambiguousResult;
        }
        if (prep?.error) {
          await UniversalToolsRegistry.logInvocation(db, userId, context.callerPhone, callerRole, toolName, args, prep, Date.now() - startTime, 'error');
          return prep;
        }
        if (prep?.preparedArgs) stagedArgs = prep.preparedArgs;
        if (prep?.previewSummary) summary = prep.previewSummary;
        if (prep?.draftPreview !== undefined) draftPreview = prep.draftPreview;
      }

      const actionCode = `ACT-${crypto.randomBytes(3).toString('hex').toUpperCase()}`;
      const expiresAt = getPendingActionExpiresAt();
      try {
        if (tool.supersedes_pending_action) {
          // Flaw 11: Cancel all prior pending rows in this conversation (any tool_slug) so an old draft never resurfaces
          await db.execute(
            `UPDATE ai_pending_actions
             SET status = 'cancelled', updated_at = NOW()
             WHERE user_id = ? AND conversation_id = ? AND (tool_slug = ? OR status = 'pending') AND status = 'pending'`,
            [userId, context.conversationId || 0, tool.tool_slug]
          );
        } else {
          await db.execute(
            `UPDATE ai_pending_actions
             SET status = 'cancelled', updated_at = NOW()
             WHERE user_id = ? AND conversation_id = ? AND status = 'pending'`,
            [userId, context.conversationId || 0]
          );
        }
        await db.execute(
          `INSERT INTO ai_pending_actions 
           (user_id, conversation_id, action_code, tool_slug, tool_arguments, preview_summary, status, expires_at)
           VALUES (?, ?, ?, ?, ?, ?, 'pending', ?)`,
          [
            userId,
            context.conversationId || 0,
            actionCode,
            tool.tool_slug,
            JSON.stringify(stagedArgs),
            summary,
            expiresAt
          ]
        );
        const stageResult = {
          staged: true,
          requires_confirmation: true,
          action_code: actionCode,
          summary,
          ...(draftPreview !== undefined ? { draft: draftPreview } : {}),
          ...(tool.skip_followup_llm_on_stage ? { skip_followup_llm: true } : {}),
          prompt: tool.confirmation_prompt || `⚠️ This action requires your confirmation. Reply *"Confirm"* to execute, or *"Cancel"* to discard.`
        };
        if (context.__turnTracker) {
          context.__turnTracker.stagedCount = Number(context.__turnTracker.stagedCount || 0) + 1;
        }
        await UniversalToolsRegistry.logInvocation(db, userId, context.callerPhone, callerRole, toolName, args, stageResult, Date.now() - startTime, 'staged');
        return stageResult;
      } catch (stageErr) {
        structuredConsole.error('[UniversalToolsRegistry] Action staging failed (failing closed):', stageErr.message);
        return {
          staged: false,
          requires_confirmation: true,
          error: 'Failed to stage action for confirmation; execution aborted for safety.'
        };
      }
    }

    // 3. Execute via unified handler or custom DB tool category dispatch (with timeout_ms enforced)
    const toolTimeoutMs = clampToolTimeoutMs(tool.timeout_ms);
    let result;
    try {
      const execPromise = (async () => {
        if (typeof tool.execute === 'function') {
          return await tool.execute(effectiveArgs, {
            userId,
            db,
            callerRole,
            callerPhone: context.callerPhone,
            callerJid: context.callerJid || null,
            ownerNotifyPhones: context.ownerNotifyPhones || null,
            agentMode: context.agentMode || null,
            conversationId: context.conversationId || 0,
            interpolateVariables,
            triggerQueue: context.triggerQueue,
            sendWhatsAppCallback: context.sendWhatsAppCallback,
            ...(context.aiSettings ? { aiSettings: context.aiSettings } : {}),
            ...(context.summarizeEmailFn ? { summarizeEmailFn: context.summarizeEmailFn } : {}),
            ...(context.sendReplyFn ? { sendReplyFn: context.sendReplyFn } : {}),
            ...(context.waitForBackground !== undefined ? { waitForBackground: context.waitForBackground } : {}),
            ...(context.userText ? { userText: context.userText } : {}),
            ...(context.lang ? { lang: context.lang } : {}),
            ...(context.generateRuleFn ? { generateRuleFn: context.generateRuleFn } : {}),
            ...(context.understandFn ? { understandFn: context.understandFn } : {}),
            ...(context.nowMs !== undefined ? { nowMs: context.nowMs } : {})
          });
        } else if (tool.category === 'rest_api') {
          return await executeCustomRestApi(tool.execution_config, args);
        } else if (tool.category === 'shared_env_api') {
          return await executeSharedEnvApi(tool.execution_config, args);
        } else if (tool.category === 'webhook') {
          return await executeWebhookTool(tool.execution_config, args);
        }
        return { error: `Unsupported tool category: ${tool.category}` };
      })();
      result = await withToolTimeout(execPromise, toolTimeoutMs, toolName);
    } catch (execErr) {
      result = { error: `Execution exception: ${execErr.message}` };
    }

    const latency = Date.now() - startTime;
    const status = result?.error ? 'error' : 'success';

    // 4. Record audit log
    await UniversalToolsRegistry.logInvocation(db, userId, context.callerPhone, callerRole, toolName, args, result, latency, status);

    // 5. Persist into conversation action audit log (Tool-Agnostic with recursive leaf truncation)
    if (toolName !== 'inspect_recent_actions' && context.conversationId && db) {
      try {
        const cleanInput = sanitizePayloadForAudit(args);
        const cleanOutput = sanitizePayloadForAudit(result);
        await db.execute(
          `INSERT INTO ai_action_audit_log (user_id, conversation_id, session_uuid, tool_slug, input_payload, output_payload)
           VALUES (?, ?, ?, ?, ?, ?)`,
          [
            userId,
            context.conversationId,
            context.sessionUuid || null,
            toolName,
            JSON.stringify(cleanInput || {}),
            JSON.stringify(cleanOutput || {})
          ]
        );
      } catch (auditErr) {
        // Fallback silently if table not reachable
      }
    }

    return result;
  }

  /**
   * Internal audit logger into ai_tool_invocations
   */
  static async logInvocation(db, userId, callerPhone, callerRole, toolName, args, result, latencyMs, status) {
    if (!db || !userId) return;

    // Normalize granular lifecycle statuses ('staged', 'confirmed', 'ambiguous', 'error', 'denied')
    // to ai_tool_invocations.status ENUM('success', 'failed', 'blocked') to prevent Data truncated errors.
    const rawStatus = String(status || 'success').toLowerCase();
    const dbStatus = (rawStatus === 'blocked' || rawStatus === 'denied')
      ? 'blocked'
      : (rawStatus === 'failed' || rawStatus === 'error')
        ? 'failed'
        : 'success';

    try {
      await db.execute(
        `INSERT INTO ai_tool_invocations 
         (user_id, caller_phone, caller_role, tool_name, tool_arguments, tool_result, execution_time_ms, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)`,
        [
          userId,
          callerPhone || 'unknown',
          callerRole || 'guest',
          toolName,
          JSON.stringify(args || {}),
          JSON.stringify(result || {}).slice(0, 4000),
          latencyMs || 0,
          dbStatus
        ]
      );
    } catch (e) {
      structuredConsole.error('[UniversalToolsRegistry] Audit log insert failed:', e.message);
    }
  }
}

export {
  isAntiBotChallenge,
  solveAntiBotChallenge,
  injectOrReplaceTestCookie,
  resolveProxyCookie,
  sharedCookieJar,
  executeCustomRestApi,
  executeSharedEnvApi,
  BROWSER_USER_AGENT
};
