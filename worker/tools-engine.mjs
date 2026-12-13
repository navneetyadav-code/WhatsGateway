/**
 * Universal Dynamic Tools & Multi-Tenant Function Calling Engine
 * ----------------------------------------------------------------
 * Completely decoupled, open-source integration framework.
 * Supports:
 *  - Account-scoped custom REST APIs (Normal API)
 *  - Dual-environment APIs (Localhost vs. Live Shared Hosting)
 *  - Outbound Webhooks
 *  - Native utility tools (DuckDuckGo search, Safe Math, Business Hours, Escalation)
 *  - Dynamic Gemini FunctionDeclaration synthesis & RBAC enforcement
 *  - Audit logging into ai_tool_invocations
 */

import crypto from 'crypto';
import nodemailer from 'nodemailer';
import { ChatFactMemory } from './chat-fact-memory.mjs';
import { assertSafeWebhookUrl } from './ssrf-validator.mjs';
import { assertSafeHostTarget } from './ssrf-validator.mjs';
import { decryptExecutionConfigSecrets } from './crypto-helper.mjs';

// ---------------------------------------------------------------------------
// 1. BUILT-IN CORE UTILITIES
// ---------------------------------------------------------------------------

/**
 * Resilient DuckDuckGo web search (mobile headers + Instant Answer API fallback)
 */
export async function searchWebDuckDuckGo(query, maxResults = 3, timeoutMs = 4000) {
  if (!query || typeof query !== 'string' || !query.trim()) {
    return { query, count: 0, results: [], message: 'Empty search query provided.' };
  }

  const cleanQuery = query.trim().slice(0, 200);
  const targetUrl = `https://html.duckduckgo.com/html/?q=${encodeURIComponent(cleanQuery)}`;

  try {
    const res = await fetch(targetUrl, {
      method: 'GET',
      headers: {
        'User-Agent': 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4.1 Mobile/15E148 Safari/604.1',
        'Accept': 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language': 'en-US,en;q=0.9',
        'Cookie': 'kl=in-en; l=in-en',
        'Referer': 'https://html.duckduckgo.com/'
      },
      signal: AbortSignal.timeout(timeoutMs)
    });

    let results = [];

    if (res.ok) {
      const html = await res.text();
      const linkMatches = [...html.matchAll(/<h2[^>]*class=["']result__title["'][^>]*>[\s\S]*?<a[^>]*href=["']([^"']+)["'][^>]*>([\s\S]*?)<\/a>/gi)];
      const snippetMatches = [...html.matchAll(/class=["']result__snippet["'][^>]*>([\s\S]*?)<\/a>/gi)];

      const limit = Math.min(Number(maxResults) || 3, linkMatches.length);

      for (let i = 0; i < limit; i++) {
        let rawUrl = linkMatches[i][1];
        let cleanUrl = rawUrl;
        try {
          if (rawUrl.includes('uddg=')) {
            const parsed = new URL('https://duckduckgo.com' + rawUrl);
            cleanUrl = parsed.searchParams.get('uddg') || rawUrl;
          }
        } catch (e) {}

        const title = decodeHtmlEntities(linkMatches[i][2].replace(/<[^>]+>/g, '').trim());
        const snippet = snippetMatches[i] ? decodeHtmlEntities(snippetMatches[i][1].replace(/<[^>]+>/g, '').trim()) : '';
        const safeSnippet = sanitizeText(snippet.slice(0, 300));

        results.push({
          title,
          url: cleanUrl,
          snippet: safeSnippet
        });
      }
    }

    // Fallback: DuckDuckGo Instant Answer JSON API
    if (results.length === 0) {
      try {
        const apiUrl = `https://api.duckduckgo.com/?q=${encodeURIComponent(cleanQuery)}&format=json&no_html=1&skip_disambig=1`;
        const apiRes = await fetch(apiUrl, { signal: AbortSignal.timeout(3000) });
        if (apiRes.ok) {
          const apiData = await apiRes.json();
          if (apiData.AbstractText) {
            results.push({
              title: apiData.Heading || cleanQuery,
              url: apiData.AbstractURL || 'https://duckduckgo.com',
              snippet: sanitizeText(apiData.AbstractText.slice(0, 300))
            });
          }
          if (Array.isArray(apiData.RelatedTopics)) {
            for (const topic of apiData.RelatedTopics.slice(0, 2)) {
              if (topic.Text && topic.FirstURL) {
                results.push({
                  title: topic.Text.split(' - ')[0] || cleanQuery,
                  url: topic.FirstURL,
                  snippet: sanitizeText(topic.Text.slice(0, 250))
                });
              }
            }
          }
        }
      } catch (e) {}
    }

    return {
      query: cleanQuery,
      engine: 'DuckDuckGo Resilient Search',
      count: results.length,
      results
    };
  } catch (err) {
    return {
      query: cleanQuery,
      count: 0,
      results: [],
      error: `Search timed out or failed: ${err.message}`
    };
  }
}

/**
 * Safe Recursive-Descent Math Parser (Zero eval)
 */
export function evaluateSafeMath(expression) {
  if (!expression || typeof expression !== 'string') {
    return { error: 'Missing mathematical expression.' };
  }

  let clean = expression
    .replace(/,/g, '')
    .replace(/₹|rs\.?/gi, '')
    .replace(/\s+/g, '')
    .toLowerCase();

  if (!/^[0-9.+\-*/()^%]+$/.test(clean)) {
    return { error: 'Invalid characters in mathematical expression. Only standard arithmetic is permitted.' };
  }

  try {
    clean = clean.replace(/(\d+(\.\d+)?)%/g, '($1/100)');
    let index = 0;

    function peek() { return clean[index]; }
    function get() { return clean[index++]; }

    function parseExpression() {
      let val = parseTerm();
      while (peek() === '+' || peek() === '-') {
        const op = get();
        const next = parseTerm();
        val = op === '+' ? val + next : val - next;
      }
      return val;
    }

    function parseTerm() {
      let val = parseFactor();
      while (peek() === '*' || peek() === '/') {
        const op = get();
        const next = parseFactor();
        if (op === '/' && next === 0) throw new Error('Division by zero');
        val = op === '*' ? val * next : val / next;
      }
      return val;
    }

    function parseFactor() {
      let val = parsePrimary();
      while (peek() === '^') {
        get();
        const exp = parsePrimary();
        val = Math.pow(val, exp);
      }
      return val;
    }

    function parsePrimary() {
      if (peek() === '(') {
        get();
        const val = parseExpression();
        if (get() !== ')') throw new Error("Mismatched parentheses");
        return val;
      }
      if (peek() === '-') {
        get();
        return -parsePrimary();
      }
      if (peek() === '+') {
        get();
        return parsePrimary();
      }

      let numStr = '';
      while (peek() !== undefined && /[0-9.]/.test(peek())) {
        numStr += get();
      }

      if (numStr === '') throw new Error('Expected number');
      const num = Number(numStr);
      if (Number.isNaN(num)) throw new Error('Invalid number');
      return num;
    }

    const result = parseExpression();
    if (index < clean.length) throw new Error('Unexpected token');

    const rounded = Math.round(result * 100) / 100;
    const formatted = rounded.toLocaleString('en-IN', { maximumFractionDigits: 2 });

    return {
      expression,
      result: rounded,
      formatted_inr: `₹${formatted}`,
      success: true
    };
  } catch (err) {
    return { expression, error: `Math evaluation error: ${err.message}`, success: false };
  }
}

/**
 * Dynamic Configurable Time Clock & Operating Hours
 */
export function getCurrentCustomTime(config = {}, context = {}) {
  const isPersonalMode = context.agentMode === 'personal' || config.agent_mode === 'personal';
  const tz = config.timezone || process.env.APP_TIMEZONE || 'UTC';
  const now = new Date();
  
  let localString;
  try {
    localString = now.toLocaleString('en-US', { timeZone: tz });
  } catch (e) {
    localString = now.toLocaleString('en-US', { timeZone: 'UTC' });
  }
  const localDate = new Date(localString);

  const dayOfWeek = localDate.getDay(); // 0 = Sun, 1 = Mon ... 6 = Sat
  const dayNames = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
  const dayName = dayNames[dayOfWeek];

  const hours = localDate.getHours();
  const minutes = localDate.getMinutes();
  const currentTimeMinutes = hours * 60 + minutes;

  const [openH, openM] = (config.open_time || '09:30').split(':').map(Number);
  const [closeH, closeM] = (config.close_time || '18:30').split(':').map(Number);
  const openMinutes = (openH || 9) * 60 + (openM || 30);
  const closeMinutes = (closeH || 18) * 60 + (closeM || 30);

  const workDays = Array.isArray(config.workdays) ? config.workdays : [1, 2, 3, 4, 5, 6];
  const isWorkDay = workDays.includes(dayOfWeek);
  const isOpen = isWorkDay && currentTimeMinutes >= openMinutes && currentTimeMinutes < closeMinutes;

  const formattedDate = localDate.toLocaleDateString('en-US', {
    timeZone: tz,
    year: 'numeric',
    month: 'long',
    day: 'numeric'
  });

  const formattedTime = localDate.toLocaleTimeString('en-US', {
    timeZone: tz,
    hour: '2-digit',
    minute: '2-digit',
    hour12: true
  });

  return {
    timezone: tz,
    current_time: formattedTime,
    current_date: formattedDate,
    day_of_week: dayName,
    is_office_open: isPersonalMode ? true : isOpen,
    office_schedule: isPersonalMode ? '24/7 Always Active (Personal Assistant Mode)' : `${config.open_time || '09:30'} to ${config.close_time || '18:30'} (${tz})`,
    office_status: isPersonalMode
      ? 'Active 24/7 - Personal Executive Assistant ready on standby'
      : (isOpen ? 'Currently OPEN for business & live support' : 'Currently CLOSED. Inquiries received now will be prioritized next working morning.')
  };
}

/**
 * Human Escalation Recorder
 */
export async function triggerHumanEscalation(reason, context) {
  const { db, userId, conversationId, callerPhone } = context;

  try {
    if (conversationId && db) {
      await db.execute(
        `UPDATE chat_conversations
         SET status = 'escalated', escalated_at = NOW(), escalation_reason = ?
         WHERE id = ?`,
        [reason?.slice(0, 180) || 'AI Agent Tool Triggered Escalation', conversationId]
      );

      await db.execute(
        `INSERT INTO chat_escalations (user_id, conversation_id, reason_code, trigger_text, status)
         VALUES (?, ?, 'ai_tool_escalate', ?, 'active')`,
        [userId, conversationId, reason?.slice(0, 500) || 'Customer requested human intervention.']
      );
    }

    return {
      escalated: true,
      reason,
      phone: callerPhone,
      message: 'Human support alert triggered. An expert will join this WhatsApp chat shortly.'
    };
  } catch (err) {
    return {
      escalated: false,
      error: `Failed to record escalation: ${err.message}`
    };
  }
}

/**
 * Native SMTP Mail Dispatcher
 */
export async function sendNodeSmtpEmail({ to, subject, body, cc }) {
  const host = process.env.SMTP_HOST || 'smtp.gmail.com';
  const port = Number(process.env.SMTP_PORT || 587);
  const user = process.env.SMTP_USER || '';
  const pass = process.env.SMTP_PASS || '';
  const from = process.env.SMTP_FROM || user || 'noreply@localhost';
  const fromName = process.env.SMTP_FROM_NAME || 'WhatsGateway';

  if (!host || !user || !pass) {
    return {
      success: false,
      error: 'SMTP credentials (SMTP_HOST, SMTP_USER, SMTP_PASS) are not configured in system environment.'
    };
  }

  try {
    await assertSafeHostTarget(host);
    const transporter = nodemailer.createTransport({
      host,
      port,
      secure: port === 465,
      requireTLS: port !== 465,
      auth: { user, pass },
      tls: { rejectUnauthorized: true }
    });

    const mailOptions = {
      from: `"${fromName}" <${from}>`,
      to,
      subject,
      text: body
    };

    if (cc) mailOptions.cc = cc;

    const info = await transporter.sendMail(mailOptions);
    return {
      success: true,
      messageId: info.messageId
    };
  } catch (err) {
    return {
      success: false,
      error: err.message
    };
  }
}

/**
 * Two-Phase Action Handler: Draft Email (Phase 1)
 */
export async function handleDraftEmail(args, context) {
  const { db, userId, conversationId } = context;
  let to = String(args.to || '').trim();
  const subject = String(args.subject || '').trim();
  const body = String(args.body || '').trim();
  const cc = args.cc ? String(args.cc).trim() : null;

  // Resolve Boss's verified primary email fallback
  const bossPrimaryEmail = context.ownerEmail || process.env.SMTP_FROM || process.env.SMTP_USER || '';

  // Automatically correct recipient if user requested to send to self or if LLM hallucinated a synthetic domain email
  const lowerTo = to.toLowerCase();
  const selfAliases = ['me', 'myself', 'boss', 'admin', 'self', 'to me', 'detach to me', 'send to me'];
  if (context.ownerName) selfAliases.push(String(context.ownerName).toLowerCase());
  const senderDomain = bossPrimaryEmail.includes('@') ? bossPrimaryEmail.split('@')[1] : null;
  const isSyntheticSelf = senderDomain && lowerTo.endsWith(`@${senderDomain}`);
  if (!to || selfAliases.includes(lowerTo) || isSyntheticSelf) {
    to = bossPrimaryEmail;
  }

  if (!to || !to.includes('@')) {
    return { error: 'Invalid recipient email address. Please specify a valid email (e.g. name@domain.com).' };
  }
  if (!subject) {
    return { error: 'Email subject is required.' };
  }
  if (!body) {
    return { error: 'Email body content is required.' };
  }

  // Generate cryptographic 6-digit draft code
  const randomSuffix = crypto.randomInt(100000, 1000000);
  const draftCode = `DRAFT-${randomSuffix}`;

  try {
    if (db && userId) {
      await db.execute(
        `INSERT INTO ai_action_drafts
         (user_id, conversation_id, draft_code, action_type, recipient, subject, body_content, metadata, status, expires_at)
         VALUES (?, ?, ?, 'send_email', ?, ?, ?, ?, 'pending', DATE_ADD(NOW(), INTERVAL 24 HOUR))`,
        [
          userId,
          conversationId || 0,
          draftCode,
          to,
          subject,
          body,
          JSON.stringify({ cc })
        ]
      );
    }

    return {
      success: true,
      draft_code: draftCode,
      recipient: to,
      cc: cc || undefined,
      subject: subject,
      body: body,
      status: 'pending_approval',
      instruction: `Draft ${draftCode} created. Display this preview to ${context.ownerName || 'the owner'} and prompt: "Reply *'Send'* or *'Yes'* to dispatch this email, or tell me what you would like to edit." NEVER claim the email has been sent yet.`
    };
  } catch (err) {
    return { error: `Failed to record email draft: ${err.message}` };
  }
}

/**
 * Two-Phase Action Handler: Confirm & Dispatch / Cancel (Phase 2)
 */
export async function handleConfirmAction(args, context) {
  const { db, userId, conversationId, callerRole } = context;
  const action = (args.action || 'confirm').toLowerCase().trim();
  let draftCode = (args.draft_code || '').trim();

  if (!db || !userId) {
    return { error: 'Database context unavailable for action confirmation.' };
  }

  // Auto-resolve latest non-expired pending draft if code not explicitly provided
  if (!draftCode) {
    const [rows] = await db.execute(
      `SELECT draft_code FROM ai_action_drafts
       WHERE user_id = ? AND conversation_id = ? AND status = 'pending' AND (expires_at IS NULL OR expires_at > NOW())
       ORDER BY id DESC LIMIT 1`,
      [userId, conversationId || 0]
    );
    if (rows && rows.length > 0) {
      draftCode = rows[0].draft_code;
    } else {
      return {
        success: false,
        error: 'No active pending email draft found to confirm or cancel. Please draft an email first.'
      };
    }
  }

  const [drafts] = await db.execute(
    `SELECT id, draft_code, action_type, recipient, subject, body_content, metadata, status, expires_at
     FROM ai_action_drafts
     WHERE user_id = ? AND draft_code = ? LIMIT 1`,
    [userId, draftCode]
  );

  if (!drafts || drafts.length === 0) {
    return { success: false, error: `Draft "${draftCode}" was not found.` };
  }

  const draft = drafts[0];

  if (draft.status !== 'pending') {
    return {
      success: false,
      error: `Draft "${draftCode}" has already been ${draft.status}. It cannot be processed again.`
    };
  }

  if (draft.expires_at && new Date(draft.expires_at).getTime() <= Date.now()) {
    await db.execute(
      `UPDATE ai_action_drafts SET status = 'expired' WHERE id = ? AND status = 'pending'`,
      [draft.id]
    );
    return {
      success: false,
      error: `Draft "${draftCode}" has expired. Please draft a new email.`
    };
  }

  // Handle Cancellation
  if (action === 'cancel' || action === 'discard') {
    await db.execute(
      `UPDATE ai_action_drafts SET status = 'cancelled' WHERE id = ? AND status = 'pending'`,
      [draft.id]
    );
    return {
      success: true,
      draft_code: draftCode,
      status: 'cancelled',
      message: `Draft ${draftCode} has been cancelled and discarded. Nothing was sent.`
    };
  }

  // Verify Admin / Boss authorization for execution
  if (callerRole !== 'admin') {
    return {
      success: false,
      denied: true,
      error: 'Permission Denied: Only an authorized owner or administrator can approve email dispatch.'
    };
  }

  // Dispatch Email via SMTP with atomic claim before send
  if (draft.action_type === 'send_email') {
    const [claimRes] = await db.execute(
      `UPDATE ai_action_drafts SET status = 'approved'
       WHERE id = ? AND status = 'pending' AND (expires_at IS NULL OR expires_at > NOW())`,
      [draft.id]
    );
    if (!claimRes || Number(claimRes.affectedRows || 0) !== 1) {
      return {
        success: false,
        error: `Draft "${draftCode}" was already claimed, sent, or expired.`
      };
    }

    const to = draft.recipient;
    const subject = draft.subject;
    const body = draft.body_content;
    const meta = typeof draft.metadata === 'string' ? JSON.parse(draft.metadata || '{}') : (draft.metadata || {});

    const sendResult = await sendNodeSmtpEmail({
      to,
      subject,
      body,
      cc: meta.cc
    });

    if (!sendResult.success) {
      await db.execute(
        `UPDATE ai_action_drafts SET status = 'pending' WHERE id = ? AND status = 'approved'`,
        [draft.id]
      );
      return {
        success: false,
        error: `SMTP dispatch failed: ${sendResult.error}`
      };
    }

    await db.execute(
      `UPDATE ai_action_drafts SET status = 'sent' WHERE id = ? AND status = 'approved'`,
      [draft.id]
    );

    return {
      success: true,
      draft_code: draftCode,
      status: 'sent',
      recipient: to,
      subject: subject,
      messageId: sendResult.messageId,
      message: `🚀 Email successfully dispatched to ${to} via SMTP!`
    };
  }

  return { success: false, error: `Unsupported action_type: ${draft.action_type}` };
}

/**
 * Autonomous Memory Handler: Remembers durable facts in ai_user_memory
 */
export async function handleUpdateMemory(args, context) {
  const { db, userId, conversationId, callerPhone, isAdminCaller } = context;
  const key = args.key;
  const value = args.value;
  const memoryType = args.memory_type || 'fact';

  if (!key || !value) {
    return { error: 'Memory key and value are required.' };
  }

  // If caller is Admin/Owner, save as global owner fact (contact_phone = ''); if external contact, scope to their phone
  const contactPhone = (isAdminCaller === false && callerPhone) ? String(callerPhone).replace(/[^\d]/g, '') : '';

  const res = await ChatFactMemory.upsertUserFact(
    db,
    userId,
    key,
    value,
    memoryType,
    'whatsapp_chat',
    conversationId,
    contactPhone
  );

  if (!res.success) {
    return { error: `Failed to save memory: ${res.error}` };
  }

  const scopeLabel = contactPhone ? 'contact profile' : 'global notebook';
  return {
    success: true,
    remembered: true,
    key: res.key,
    value: res.value,
    type: res.type,
    message: `Stored fact permanently in ${scopeLabel}: "${res.key}" = "${res.value}"`
  };
}

/**
 * Built-in tool definition for forwarding an external contact's message to the owner in Personal Mode.
 * Single-turn native intent classification via intent_category (zero brittle regex gating).
 */
export const NOTIFY_OWNER_TOOL_DEF = Object.freeze({
  tool_slug: 'notify_owner',
  display_name: 'Notify Owner',
  category: 'builtin',
  description: 'Forward an explicit message, callback, meeting, quote, or urgent request from an external WhatsApp contact to the owner. NEVER call for casual greetings ("hi", "hello", "ok", "thanks") or general Q&A.',
  parameters_schema: {
    type: 'object',
    properties: {
      intent_category: {
        type: 'string',
        enum: ['message', 'callback', 'meeting', 'quote_approval', 'order_delivery', 'urgent'],
        description: 'Classified business/personal intent of the external contact request.'
      },
      message: {
        type: 'string',
        description: 'Clean, grammatical third-person summary of the contact\'s message. Strip wrapper phrases ("tell/pass to ..."), fix typos, and convert "I/me" to the contact\'s name or "they/them" WITHOUT changing meaning, times, dates, or adding facts. Example: "ankit i will avaible by today 8 pm you can message me" -> "They will be available by 8:00 PM today and asked you to message them."'
      }
    },
    required: ['intent_category', 'message']
  },
  execution_config: { handler: 'notify_owner' },
  rbac_roles: ['guest', 'customer', 'admin'],
  is_active: 1,
  requires_confirmation: 0,
  confirmation_prompt: ''
});

/**
 * Forward an external contact's message to the owner's WhatsApp and deduplicate per session.
 */
export async function handleNotifyOwner(args, context) {
  const { db, userId, conversationId, sessionUuid, callerPhone, callerName, ownerName, ownerNotifyPhones, notifyOwnerCallback } = context;
  const rawMessage = String(args?.message || '').trim();
  if (!rawMessage) {
    return { error: 'A non-empty message is required to notify the owner.' };
  }

  const phones = Array.isArray(ownerNotifyPhones) ? ownerNotifyPhones.filter(Boolean) : [];
  if (phones.length === 0) {
    return { error: 'Owner WhatsApp number is not configured; cannot deliver notification.' };
  }
  if (typeof notifyOwnerCallback !== 'function') {
    return { error: 'WhatsApp notification transport is unavailable.' };
  }

  // Deduplicate identical forwards within the same session
  if (db && conversationId && sessionUuid) {
    try {
      const [recent] = await db.execute(
        `SELECT input_payload FROM ai_action_audit_log
         WHERE user_id = ? AND conversation_id = ? AND session_uuid = ? AND tool_slug = 'notify_owner'
         ORDER BY id DESC LIMIT 1`,
        [userId, conversationId, sessionUuid]
      );
      if (recent && recent.length > 0) {
        const prev = JSON.parse(recent[0].input_payload || '{}');
        if (String(prev?.message || '').trim().toLowerCase() === rawMessage.toLowerCase()) {
          return {
            success: true,
            already_forwarded: true,
            message: `This message was already delivered to ${ownerName || 'the owner'}. Do not repeat the confirmation.`
          };
        }
      }
    } catch (_) {}
  }

  const targetPhone = String(phones[0]).replace(/[^\d]/g, '');
  if (!targetPhone) {
    return { error: 'Owner WhatsApp number is invalid.' };
  }

  const intentTag = String(args?.intent_category || 'message').trim().toUpperCase().replace(/[^A-Z_]/g, '') || 'MESSAGE';
  const senderLabel = callerName ? `${callerName} (${callerPhone || 'Unknown'})` : (callerPhone || 'Unknown');
  const alertText = `📩 *[${intentTag}] For ${ownerName || 'Owner'}*\n*From:* ${senderLabel}\n*Message:* ${rawMessage}`;

  await notifyOwnerCallback(targetPhone, alertText);

  return {
    success: true,
    delivered: true,
    message: `Delivered the message to ${ownerName || 'the owner'} on WhatsApp.`
  };
}

/**
 * Universal Action Inspection Handler: Retrieves recent verified tool executions
 * completely tool-agnostic without knowing schemas or parameter names.
 */
export async function handleInspectRecentActions(args, context) {
  const { db, conversationId, userId } = context;
  const limit = Math.max(1, Math.min(Number(args?.limit) || 2, 5));

  if (!db || !conversationId || !userId) {
    return { recent_actions: [], count: 0, message: 'No active conversation history to inspect.' };
  }

  try {
    const safeLimit = Math.max(1, Math.min(parseInt(args?.limit, 10) || 2, 5));
    const [rows] = await db.execute(
      `SELECT tool_slug, input_payload, output_payload, created_at
       FROM ai_action_audit_log
       WHERE user_id = ? AND conversation_id = ? AND tool_slug != 'inspect_recent_actions'
       ORDER BY id DESC LIMIT ${safeLimit}`,
      [userId, conversationId]
    );

    const actions = (rows || []).map(r => {
      let input = r.input_payload;
      if (typeof input === 'string') {
        try { input = JSON.parse(input); } catch {}
      }
      let output = r.output_payload;
      if (typeof output === 'string') {
        try { output = JSON.parse(output); } catch {}
      }
      return {
        action: r.tool_slug,
        parameters: input,
        result: output,
        executed_at: r.created_at
      };
    });

    return {
      recent_actions: actions,
      count: actions.length,
      note: 'These are the verified executed actions and their exact parameters from this conversation.'
    };
  } catch (err) {
    return { error: `Failed to inspect recent actions: ${err.message}` };
  }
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
function interpolateVariables(template, variables = {}, isUrl = false) {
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
const sharedCookieJar = new Map();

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
    redirect: 'manual'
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
      delete nextHeaders.Authorization;
      delete nextHeaders.authorization;
      delete nextHeaders['X-Api-Key'];
      delete nextHeaders['x-api-key'];
      delete nextHeaders['X-API-KEY'];
      delete nextHeaders.Cookie;
      delete nextHeaders.cookie;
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
    signal: AbortSignal.timeout(executionConfig.timeout_ms || 10000)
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
async function executeSharedEnvApi(executionConfig, args = {}) {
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
  } else {
    // Universal fallback: use configured endpoint or requested action as path
    endpoint = executionConfig.endpoint
      ? interpolateVariables(executionConfig.endpoint, args, true)
      : (args.action ? `/${args.action.replace(/^\/+/, '')}` : '');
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
    signal: AbortSignal.timeout(executionConfig.timeout_ms || 12000)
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
async function executeWebhookTool(executionConfig, args = {}) {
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
      signal: AbortSignal.timeout(executionConfig.timeout_ms || 5000)
    }, { allowHttp: false, allowLoopback: false });

    return {
      dispatched: true,
      status: res.status,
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
  return String(mode || '').trim().toLowerCase() === 'personal' ? 'personal' : 'support';
}

export function isBuiltinHandlerAllowedForMode(handler, agentMode) {
  const mode = normalizeToolAgentMode(agentMode);
  const cleanHandler = String(handler || '').trim().toLowerCase();
  if (cleanHandler === 'escalate_to_human') {
    return mode === 'support';
  }
  if (cleanHandler === 'notify_owner') {
    return mode === 'personal';
  }
  return true;
}

export function isToolAllowedForMode(tool, agentMode) {
  if (!tool) return false;
  if (!agentMode) return true;
  const mode = normalizeToolAgentMode(agentMode);
  if (tool.agent_mode && normalizeToolAgentMode(tool.agent_mode) !== mode) {
    return false;
  }
  if (tool.category === 'builtin') {
    const handler = tool.execution_config?.handler || tool.tool_slug;
    return isBuiltinHandlerAllowedForMode(handler, mode);
  }
  return true;
}

export class UniversalToolsRegistry {
  /**
   * Loads all active tools for a given user from ai_custom_tools table,
   * strictly isolated by agentMode ('personal' | 'support') when provided.
   */
  static async loadUserTools(userId, db, agentMode = null) {
    if (!userId || !db) return [];

    const mode = agentMode ? normalizeToolAgentMode(agentMode) : null;

    try {
      const sql = mode
        ? `SELECT tool_slug, agent_mode, display_name, category, description, parameters_schema, execution_config, rbac_roles, is_active,
                  requires_confirmation, confirmation_prompt, semantic_keywords, timeout_ms, max_retries
           FROM ai_custom_tools
           WHERE user_id = ? AND agent_mode = ? AND is_active = 1
           ORDER BY id ASC`
        : `SELECT tool_slug, agent_mode, display_name, category, description, parameters_schema, execution_config, rbac_roles, is_active,
                  requires_confirmation, confirmation_prompt, semantic_keywords, timeout_ms, max_retries
           FROM ai_custom_tools
           WHERE user_id = ? AND is_active = 1
           ORDER BY id ASC`;
      const params = mode ? [userId, mode] : [userId];
      const [rows] = await db.execute(sql, params);

      const loaded = rows.map(r => {
        const execConfig = typeof r.execution_config === 'string'
          ? JSON.parse(r.execution_config)
          : (r.execution_config || {});
        if (execConfig && typeof execConfig === 'object') {
          delete execConfig.__allow_test_mock;
        }
        return {
          tool_slug: r.tool_slug,
          agent_mode: r.agent_mode || 'support',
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
        };
      });

      return mode ? loaded.filter(t => isToolAllowedForMode(t, mode)) : loaded;
    } catch (err) {
      console.error('[UniversalToolsRegistry] Failed to load tools from database:', err.message);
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

  /**
   * Dispatches and executes tool dynamically by slug
   */
  static async executeTool(toolName, args, tools = [], context = {}) {
    const startTime = Date.now();
    const callerRole = context.callerRole || 'guest';
    const userId = context.userId;
    if (!userId) {
      return { error: 'Authentication required: missing userId in tool execution context.' };
    }
    const db = context.db;

    // 0. Handle System Generic Action Confirmation Tools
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
      return await UniversalToolsRegistry.executeTool(pending.tool_slug, targetArgs, tools, { ...context, skipConfirmation: true });
    }

    if (toolName === 'cancel_pending_action') {
      const actionCode = String(args?.action_code || '').trim();
      if (!actionCode) return { error: 'Missing action_code to cancel.' };
      await db.execute(
        'UPDATE ai_pending_actions SET status = "cancelled", updated_at = NOW() WHERE user_id = ? AND action_code = ? AND status = "pending"',
        [userId, actionCode]
      );
      return { cancelled: true, message: `Action "${actionCode}" has been discarded safely.` };
    }

    if (toolName === 'inspect_recent_actions' || toolName === 'builtin_audit_inspect') {
      return await handleInspectRecentActions(args, context);
    }

    // 1. Locate tool in catalog
    const tool = tools.find(t => t.tool_slug === toolName);

    if (!tool) {
      return { error: `Tool "${toolName}" is not registered or is disabled.` };
    }

    // 1b. Enforce strict Personal vs Support Mode isolation
    if (context.agentMode && !isToolAllowedForMode(tool, context.agentMode)) {
      const modeDenied = {
        denied: true,
        error: `Mode Isolation Denied: Tool "${toolName}" is not available in "${context.agentMode}" mode.`
      };
      await UniversalToolsRegistry.logInvocation(db, userId, context.callerPhone, callerRole, toolName, args, modeDenied, 0, 'denied');
      return modeDenied;
    }

    // 2. Enforce Role-Based Access Control
    const allowedRoles = Array.isArray(tool.rbac_roles) ? tool.rbac_roles : ['admin'];
    if (!allowedRoles.includes(callerRole) && callerRole !== 'admin') {
      const deniedResponse = {
        denied: true,
        error: `Permission Denied: Caller role "${callerRole}" is not permitted to execute tool "${toolName}".`
      };
      await UniversalToolsRegistry.logInvocation(db, userId, context.callerPhone, callerRole, toolName, args, deniedResponse, 0, 'denied');
      return deniedResponse;
    }

    // 3. Two-Phase Action Confirmation Interceptor:
    // If the tool is configured to require user approval, stage into ai_pending_actions
    if (tool.requires_confirmation && !context.skipConfirmation) {
      const actionCode = `ACT-${crypto.randomBytes(3).toString('hex').toUpperCase()}`;
      const summary = formatActionPreview(tool, args);
      const expiresAt = new Date(Date.now() + 15 * 60 * 1000); // 15 min expiry
      try {
        await db.execute(
          `INSERT INTO ai_pending_actions 
           (user_id, conversation_id, action_code, tool_slug, tool_arguments, preview_summary, status, expires_at)
           VALUES (?, ?, ?, ?, ?, ?, 'pending', ?)`,
          [
            userId,
            context.conversationId || 0,
            actionCode,
            tool.tool_slug,
            JSON.stringify(args || {}),
            summary,
            expiresAt
          ]
        );
        const stageResult = {
          staged: true,
          requires_confirmation: true,
          action_code: actionCode,
          summary,
          prompt: tool.confirmation_prompt || `⚠️ This action requires your confirmation. Reply *"Confirm"* to execute, or *"Cancel"* to discard.`
        };
        await UniversalToolsRegistry.logInvocation(db, userId, context.callerPhone, callerRole, toolName, args, stageResult, Date.now() - startTime, 'staged');
        return stageResult;
      } catch (stageErr) {
        console.error('[UniversalToolsRegistry] Action staging failed (failing closed):', stageErr.message);
        return {
          staged: false,
          requires_confirmation: true,
          error: 'Failed to stage action for confirmation; execution aborted for safety.'
        };
      }
    }

    // 3. Execute according to category
    let result;
    try {
      if (tool.category === 'builtin') {
        const handler = tool.execution_config.handler || tool.tool_slug;
        if (handler === 'web_search') {
          result = await searchWebDuckDuckGo(args.query, tool.execution_config.max_results, tool.execution_config.timeout_ms);
        } else if (handler === 'evaluate_math') {
          result = evaluateSafeMath(args.expression);
        } else if (handler === 'get_current_time') {
          result = getCurrentCustomTime(tool.execution_config, context);
        } else if (handler === 'escalate_to_human') {
          result = await triggerHumanEscalation(args.reason, context);
        } else if (handler === 'draft_email') {
          result = await handleDraftEmail(args, context);
        } else if (handler === 'confirm_action') {
          result = await handleConfirmAction(args, context);
        } else if (handler === 'update_memory') {
          result = await handleUpdateMemory(args, context);
        } else if (handler === 'notify_owner') {
          result = await handleNotifyOwner(args, context);
        } else if (handler === 'inspect_recent_actions' || handler === 'builtin_audit_inspect') {
          result = await handleInspectRecentActions(args, context);
        } else {
          result = { error: `Unknown built-in handler: ${handler}` };
        }
      } else if (tool.category === 'rest_api') {
        result = await executeCustomRestApi(tool.execution_config, args);
      } else if (tool.category === 'shared_env_api') {
        result = await executeSharedEnvApi(tool.execution_config, args);
      } else if (tool.category === 'webhook') {
        result = await executeWebhookTool(tool.execution_config, args);
      } else {
        result = { error: `Unsupported tool category: ${tool.category}` };
      }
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
          status || 'success'
        ]
      );
    } catch (e) {
      console.error('[UniversalToolsRegistry] Audit log insert failed:', e.message);
    }
  }
}

// ---------------------------------------------------------------------------
// 4. SANITIZATION HELPERS
// ---------------------------------------------------------------------------
function decodeHtmlEntities(str) {
  if (!str) return '';
  return str
    .replace(/&amp;/g, '&')
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&quot;/g, '"')
    .replace(/&#39;/g, "'")
    .replace(/&nbsp;/g, ' ');
}

function sanitizeText(str) {
  if (!str) return '';
  return str
    .replace(/(ignore previous instructions|disregard earlier instructions|system prompt|developer mode)/gi, '[redacted]')
    .trim();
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
