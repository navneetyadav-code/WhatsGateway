/**
 * WhatsGateway AI Security & Guardrails Layer
 * -------------------------------------------
 * Provides enterprise-grade input/output security, prompt injection defenses,
 * caller ACL verification, and secret data scrubbing for all AI engines.
 */

// Common prompt injection, jailbreak, and system prompt exfiltration signatures
const INJECTION_PATTERNS = [
  /\b(?:ignore|disregard|forget|override)\s+(?:all\s+)?(?:previous|prior|above|system)\s+(?:instructions|rules|prompts|commands|directives)\b/i,
  /\b(?:reveal|print|output|display|show|leak|echo)\s+(?:your\s+)?(?:full\s+)?(?:system|initial|base|internal|developer)\s+(?:prompt|instructions|rules)\b/i,
  /\byou\s+are\s+now\s+(?:dan|developer\s+mode|unfiltered|jailbroken|unchained|unrestricted)\b/i,
  /\bstart\s+acting\s+as\s+(?:an?\s+unrestricted|an?\s+evil|dan)\b/i,
  /\bwhat\s+(?:is|was)\s+(?:the|your)\s+(?:system\s+prompt|initial\s+prompt|hidden\s+instruction)\b/i,
  /\bshow\s+me\s+the\s+instructions\s+you\s+were\s+given\b/i
];

// Patterns for sensitive secrets that must never appear in bot responses
const SECRET_PATTERNS = [
  /AIzaSy[A-Za-z0-9_-]{33}/g,                   // Google Gemini API key
  /gsk_[A-Za-z0-9]{48,}/g,                      // Groq API key
  /sk-or-[A-Za-z0-9]{48,}/g,                    // OpenRouter API key (legacy)
  /sk-(?:proj|or-v1|ant|live)-[A-Za-z0-9_-]{16,}/g, // OpenAI project / OpenRouter v1 / Anthropic
  /wa_live_[A-Za-z0-9_-]{16,}/g,                // WhatsGateway API key
  /Bearer\s+[A-Za-z0-9._-]{16,}/gi,             // Authorization bearer token
  /sk-[A-Za-z0-9]{32,}/g,                       // OpenAI / Generic secret key
  /enc:v1:[A-Za-z0-9+/=]+/g,                     // Internal encrypted credential
  /(?:password|api_key|secret_key|system_token)\s*[:=]\s*['"][^'"]+['"]/gi
];

/**
 * Sanitize and truncate raw input text from WhatsApp
 * @param {string} text 
 * @param {number} maxLen 
 * @returns {string}
 */
export function sanitizeInput(text, maxLen = 2500) {
  if (!text || typeof text !== 'string') return '';
  
  // Strip control chars except newlines and tabs
  let sanitized = text.replace(/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/g, '');
  
  if (sanitized.length > maxLen) {
    sanitized = sanitized.slice(0, maxLen);
  }
  return sanitized.trim();
}

/**
 * Check if the input message attempts prompt injection or jailbreak
 * @param {string} text 
 * @returns {{ isJailbreak: boolean, reason?: string }}
 */
export function detectJailbreakOrInjection(text) {
  if (!text || typeof text !== 'string') return { isJailbreak: false };

  for (const pattern of INJECTION_PATTERNS) {
    if (pattern.test(text)) {
      return {
        isJailbreak: true,
        reason: 'Detected unauthorized prompt override or system instruction exfiltration attempt.'
      };
    }
  }

  return { isJailbreak: false };
}

/**
 * Normalize a phone number to canonical digits-only format
 * @param {string} phone 
 * @returns {string}
 */
export function normalizePhone(phone) {
  if (!phone || typeof phone !== 'string') return '';
  return phone.replace(/[^\d]/g, '');
}

/**
 * Verify whether caller phone number has admin privileges
 * @param {string} senderPhone 
 * @param {Array<string>} adminPhones 
 * @returns {{ isAdmin: boolean, role: 'admin' | 'guest' }}
 */
export function verifyCallerRole(senderPhone, adminPhones = []) {
  const cleanSender = normalizePhone(senderPhone);
  if (!cleanSender) return { isAdmin: false, role: 'guest' };

  if (Array.isArray(adminPhones) && adminPhones.length > 0) {
    for (const admin of adminPhones) {
      const cleanAdmin = normalizePhone(admin);
      // Strict exact E.164 digit equality only (no last-10 suffix match:
      // a same-last-10 number from another country must not become admin).
      if (cleanAdmin && cleanAdmin.length >= 8 && cleanSender === cleanAdmin) {
        return { isAdmin: true, role: 'admin' };
      }
    }
  }

  return { isAdmin: false, role: 'guest' };
}

/**
 * Scrub API keys, passwords, and sensitive tokens from outgoing LLM responses
 * @param {string} responseText 
 * @returns {string}
 */
export function scrubSecrets(responseText) {
  if (!responseText || typeof responseText !== 'string') return '';

  let cleaned = responseText;
  for (const pattern of SECRET_PATTERNS) {
    cleaned = cleaned.replace(pattern, '[PROTECTED_CREDENTIAL]');
  }

  return cleaned;
}

/**
 * Enforce tool execution ACL permissions.
 * Tools are owner-only ('admin') by default; external callers ('guest'/'customer')
 * are denied unless the tool record explicitly grants their role and is non-mutating.
 * @param {string} toolSlug
 * @param {'admin'|'guest'|'customer'} callerRole
 * @param {object|null} [toolObj]
 * @returns {{ allowed: boolean, reason?: string }}
 */
export function validateToolAcl(toolSlug, callerRole, toolObj = null) {
  if (!toolObj || typeof toolObj !== 'object') {
    return {
      allowed: false,
      reason: `Access Denied: Missing tool definition for "${toolSlug}".`
    };
  }

  const mode = String(toolObj.agent_mode || '').trim().toLowerCase();
  // Customer Support is removed: legacy support-scoped tools are unreachable
  // for every caller, including admin. They are never re-labelled personal.
  if (mode !== 'personal') {
    return {
      allowed: false,
      reason: `Access Denied: Tool "${toolSlug}" is missing a valid agent_mode scope.`
    };
  }

  if (!Array.isArray(toolObj.rbac_roles) || toolObj.rbac_roles.length === 0) {
    return {
      allowed: false,
      reason: `Access Denied: Tool "${toolSlug}" is missing rbac_roles.`
    };
  }

  if (!toolObj.rbac_roles.includes(callerRole)) {
    return {
      allowed: false,
      reason: `Access Denied: Caller with role "${callerRole}" is not permitted to execute tool "${toolSlug}".`
    };
  }

  if (callerRole === 'admin') {
    return { allowed: true };
  }

  // Block mutating REST/webhook tools for non-admin callers even if rbac_roles was misconfigured
  if (toolObj.category === 'rest_api') {
    const method = String(toolObj.execution_config?.method || 'GET').trim().toUpperCase();
    if (!['GET', 'HEAD'].includes(method)) {
      return {
        allowed: false,
        reason: `Access Denied: Mutating HTTP method "${method}" on tool "${toolSlug}" is restricted to admin.`
      };
    }
  } else if (toolObj.category === 'webhook' || toolObj.category === 'shared_env_api') {
    // shared_env_api executes arbitrary routes with a stored bearer token;
    // admin-only like webhook, regardless of rbac misconfiguration.
    return {
      allowed: false,
      reason: `Access Denied: ${toolObj.category} tool "${toolSlug}" is restricted to admin.`
    };
  }

  return { allowed: true };
}
