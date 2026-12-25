/**
 * Unified Email Connector Execution & Priority Cascade
 * ----------------------------------------------------
 * Exposes a single `send_mail` tool (scoped to Personal mode) whenever the user
 * has at least one active, working connector (SMTP or HTTP Email API) in
 * `user_smtp_credentials`, cascading only on pre-delivery connector failures.
 */

import nodemailer from 'nodemailer';
import { assertSafeHostTarget, assertSafeWebhookUrl } from './ssrf-validator.mjs';
import { decryptCredential, decryptExecutionConfigSecrets } from './crypto-helper.mjs';
import { structuredConsole } from './structured-log.mjs';

function escapeHtml(text) {
  return String(text || '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

export function buildSendMailToolDefinition() {
  return {
    tool_slug: 'send_mail',
    agent_mode: 'personal',
    display_name: 'Send Email',
    category: 'email_connector',
    description: 'Drafts and sends an email using your configured email connectors (SMTP or Email API) in priority order. Always generate a concise, relevant subject yourself — NEVER ask the user for a subject line. Polish the email body into clear, correct professional English while preserving exact meaning, facts, names, dates, and numbers (never invent details).',
    parameters_schema: {
      type: 'OBJECT',
      required: ['to', 'body'],
      properties: {
        to: {
          type: 'STRING',
          description: 'Recipient email address (e.g., user@example.com).'
        },
        subject: {
          type: 'STRING',
          description: 'Concise email subject line. Always generate this automatically from the user request/body; never ask the user for a subject.'
        },
        body: {
          type: 'STRING',
          description: 'Full plain-text email body, polished into clear, correct professional English while preserving exact meaning, facts, names, dates, and numbers (do not invent details).'
        },
        html: {
          type: 'STRING',
          description: 'Optional HTML email body.'
        },
        cc: {
          type: 'STRING',
          description: 'Optional CC email address(es), comma-separated.'
        },
        bcc: {
          type: 'STRING',
          description: 'Optional BCC email address(es), comma-separated.'
        }
      }
    },
    rbac_roles: ['admin'],
    is_active: true,
    requires_confirmation: true,
    confirmation_prompt: 'Please review this email draft. Reply "Yes" / "Send" to send it, tell me what to change, or say "Cancel" to discard.',
    semantic_keywords: 'email mail send draft smtp resend brevo',
    timeout_ms: 15000,
    max_retries: 0
  };
}

export async function hasActiveEmailConnector(userId, db) {
  if (!userId || !db) return false;
  try {
    const [rows] = await db.execute(
      `SELECT COUNT(*) AS cnt FROM user_smtp_credentials
       WHERE user_id = ? AND is_active = 1 AND status = 'active'`,
      [userId]
    );
    return Number(rows?.[0]?.cnt || 0) > 0;
  } catch (err) {
    structuredConsole.warn('[EmailConnector] Failed to check active connectors:', err.message);
    return false;
  }
}

async function demoteConnectorPriority(db, userId, connectorId, status, errorMessage) {
  const cleanErr = String(errorMessage || 'Unknown error').slice(0, 500);
  try {
    // One statement instead of SELECT MAX + SELECT current + UPDATE: the
    // demotion still happens immediately per failed attempt (status must
    // exclude the connector from the next send), with the same resulting
    // priority — max+1 when below the user's current max, otherwise the
    // current priority, treating a stored 0 as 1 in both places. The
    // derived-table subqueries read the pre-update max over all of the
    // user's connectors, exactly as the separate SELECT did.
    const effectiveMax = `(SELECT CASE WHEN COALESCE(MAX(priority), 1) = 0 THEN 1
                                    ELSE COALESCE(MAX(priority), 1) END
                           FROM (SELECT priority FROM user_smtp_credentials WHERE user_id = ?) AS _max_src)`;
    await db.execute(
      `UPDATE user_smtp_credentials
       SET status = ?, last_error = ?, fail_count = fail_count + 1,
           priority = CASE
             WHEN (CASE WHEN priority = 0 THEN 1 ELSE priority END) < ${effectiveMax}
             THEN ${effectiveMax} + 1
             ELSE (CASE WHEN priority = 0 THEN 1 ELSE priority END)
           END
       WHERE id = ? AND user_id = ?`,
      [status, cleanErr, userId, userId, connectorId, userId]
    );
  } catch (err) {
    structuredConsole.warn('[EmailConnector] Failed to demote connector priority:', err.message);
  }
}

function makeConnectorError(message, { failureKind, connectorStatus = 'connection_failed', canCascade = false, publicMessage }) {
  const err = new Error(message);
  err.failureKind = failureKind;
  err.connectorStatus = connectorStatus;
  err.canCascade = canCascade;
  err.publicMessage = publicMessage;
  return err;
}

async function sendViaHttpApi(row, emailVars, interpolateVariablesFn) {
  const rawConfig = typeof row.http_config === 'string'
    ? JSON.parse(row.http_config)
    : (row.http_config || {});
  const config = decryptExecutionConfigSecrets(rawConfig);
  const rawUrl = String(config?.url || '').trim();
  if (!rawUrl) {
    throw makeConnectorError('HTTP Email API URL is not configured.', {
      failureKind: 'connector_error',
      connectorStatus: 'connection_failed',
      canCascade: true,
      publicMessage: 'Email connector endpoint is not configured.'
    });
  }

  const finalUrl = interpolateVariablesFn(rawUrl, emailVars, true);
  try {
    await assertSafeWebhookUrl(finalUrl, { allowHttp: false, allowLoopback: false });
  } catch (ssrfErr) {
    throw makeConnectorError(ssrfErr.message, {
      failureKind: 'connector_error',
      connectorStatus: 'connection_failed',
      canCascade: true,
      publicMessage: 'Email connector endpoint failed security validation.'
    });
  }

  const headers = { 'Content-Type': 'application/json', Accept: 'application/json' };
  if (config?.headers && typeof config.headers === 'object') {
    for (const [k, v] of Object.entries(config.headers)) {
      headers[k] = String(interpolateVariablesFn(String(v), emailVars, false));
    }
  }

  const method = String(config?.method || 'POST').toUpperCase();
  const payload = config?.body_template !== undefined && config?.body_template !== null
    ? interpolateVariablesFn(config.body_template, emailVars, false)
    : {
        from: emailVars.from,
        to: emailVars.to,
        subject: emailVars.subject,
        text: emailVars.text,
        html: emailVars.html,
        cc: emailVars.cc,
        bcc: emailVars.bcc
      };

  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), 15000);
  try {
    const res = await fetch(finalUrl, {
      method,
      headers,
      body: typeof payload === 'string' ? payload : JSON.stringify(payload),
      signal: controller.signal,
      redirect: 'manual'
    });
    if (res.status >= 300 && res.status < 400) {
      throw makeConnectorError(`HTTP ${res.status}: redirect refused`, {
        failureKind: 'connector_error',
        canCascade: true,
        publicMessage: 'Email endpoint redirected; refusing to follow.'
      });
    }
    const text = await res.text();
    if (!res.ok) {
      if (res.status === 400 || res.status === 422) {
        throw makeConnectorError(`HTTP ${res.status}: ${text.slice(0, 240)}`, {
          failureKind: 'recipient_error',
          canCascade: false,
          publicMessage: 'Email delivery rejected: invalid recipient or message payload.'
        });
      }
      if (res.status === 401 || res.status === 403) {
        throw makeConnectorError(`HTTP ${res.status}: ${text.slice(0, 240)}`, {
          failureKind: 'connector_error',
          connectorStatus: 'auth_failed',
          canCascade: true,
          publicMessage: 'Email connector authentication failed.'
        });
      }
      if (res.status === 404 || res.status === 429) {
        throw makeConnectorError(`HTTP ${res.status}: ${text.slice(0, 240)}`, {
          failureKind: 'connector_error',
          connectorStatus: 'connection_failed',
          canCascade: true,
          publicMessage: 'Email connector is unavailable or rate-limited.'
        });
      }
      throw makeConnectorError(`HTTP ${res.status}: ${text.slice(0, 240)}`, {
        failureKind: 'ambiguous_timeout',
        canCascade: false,
        publicMessage: 'Email provider returned a server error; check your provider logs before retrying.'
      });
    }
    return { messageId: text.slice(0, 120) || 'http_ok' };
  } catch (err) {
    if (err.failureKind) throw err;
    if (err.name === 'AbortError') {
      throw makeConnectorError('HTTP request timed out after 15000ms.', {
        failureKind: 'ambiguous_timeout',
        canCascade: false,
        publicMessage: 'Email delivery timed out; check your provider logs before retrying to avoid duplicates.'
      });
    }
    throw makeConnectorError(err.message || 'Network error', {
      failureKind: 'connector_error',
      connectorStatus: 'connection_failed',
      canCascade: true,
      publicMessage: 'Could not reach the email connector.'
    });
  } finally {
    clearTimeout(timer);
  }
}

async function sendViaSmtp(row, emailVars) {
  const host = String(row.host || '').trim();
  const port = Number(row.port || 587);
  const encryption = String(row.encryption || 'tls').toLowerCase();

  if (encryption === 'none') {
    throw makeConnectorError('Plaintext SMTP (encryption=none) is disabled.', {
      failureKind: 'connector_error',
      connectorStatus: 'connection_failed',
      canCascade: true,
      publicMessage: 'Plaintext SMTP is disabled; configure TLS or SSL.'
    });
  }

  try {
    await assertSafeHostTarget(host, { allowLoopback: false });
  } catch (ssrfErr) {
    throw makeConnectorError(ssrfErr.message, {
      failureKind: 'connector_error',
      connectorStatus: 'connection_failed',
      canCascade: true,
      publicMessage: 'SMTP host failed security validation.'
    });
  }

  const password = decryptCredential(String(row.password || ''));
  const transporter = nodemailer.createTransport({
    host,
    port,
    secure: port === 465 || encryption === 'ssl',
    requireTLS: port !== 465,
    tls: {
      rejectUnauthorized: true
    },
    auth: {
      user: String(row.username || ''),
      pass: password
    },
    connectionTimeout: 12000,
    greetingTimeout: 10000,
    socketTimeout: 15000
  });

  try {
    const info = await transporter.sendMail({
      from: emailVars.from,
      to: emailVars.to,
      cc: emailVars.cc || undefined,
      bcc: emailVars.bcc || undefined,
      subject: emailVars.subject,
      text: emailVars.text,
      html: emailVars.html || undefined
    });
    return { messageId: info?.messageId || 'smtp_ok' };
  } catch (err) {
    const msg = String(err?.message || '');
    const code = Number(err?.responseCode || 0);
    if (code >= 550 && code <= 554 && !/auth|535|534/i.test(msg)) {
      throw makeConnectorError(msg, {
        failureKind: 'recipient_error',
        canCascade: false,
        publicMessage: 'Email delivery rejected by recipient mail server.'
      });
    }
    if (/ETIMEDOUT|ESOCKET/i.test(String(err?.code || '')) && String(err?.command || '').toUpperCase() === 'DATA') {
      throw makeConnectorError(msg, {
        failureKind: 'ambiguous_timeout',
        canCascade: false,
        publicMessage: 'Email delivery timed out during transmission; check your sent folder before retrying.'
      });
    }
    const isAuth = err?.code === 'EAUTH' || /auth|535|534|credentials|login/i.test(msg);
    throw makeConnectorError(msg, {
      failureKind: 'connector_error',
      connectorStatus: isAuth ? 'auth_failed' : 'connection_failed',
      canCascade: true,
      publicMessage: isAuth ? 'SMTP authentication failed.' : 'SMTP connection failed.'
    });
  }
}

export async function sendViaEmailConnectors(userId, db, args = {}, interpolateVariablesFn) {
  const to = String(args.to || '').trim();
  const subject = String(args.subject || '').trim();
  const body = String(args.body || '').trim();
  const html = args.html ? String(args.html) : '';
  const cc = args.cc ? String(args.cc).trim() : '';
  const bcc = args.bcc ? String(args.bcc).trim() : '';

  if (!to || !subject || !body) {
    return { error: 'Missing required email fields: to, subject, and body are required.' };
  }
  if (/[\r\n\0]/.test(to) || /[\r\n\0]/.test(subject) || /[\r\n\0]/.test(cc) || /[\r\n\0]/.test(bcc)) {
    return { error: 'Invalid control characters in email headers.' };
  }

  const [connectors] = await db.execute(
    `SELECT * FROM user_smtp_credentials
     WHERE user_id = ? AND is_active = 1 AND status = 'active'
     ORDER BY priority ASC, id ASC`,
    [userId]
  );

  if (!connectors || connectors.length === 0) {
    return { error: 'No active and working email connector is configured in AI & Email.' };
  }

  let lastPublicError = 'All active email connectors failed.';
  for (const row of connectors) {
    const transport = String(row.transport || 'smtp').toLowerCase() === 'http_api' ? 'http_api' : 'smtp';
    const fromEmail = String(row.from_email || '').trim();
    const fromName = String(row.from_name || 'AI Assistant').replace(/[\r\n\0"]/g, '').trim();
    const fromHeader = fromName ? `"${fromName}" <${fromEmail}>` : fromEmail;

    const emailVars = {
      from: fromHeader,
      from_email: fromEmail,
      from_name: fromName,
      to,
      subject,
      text: body,
      html: html || escapeHtml(body).replace(/\n/g, '<br>'),
      cc,
      bcc
    };

    try {
      const sendRes = transport === 'http_api'
        ? await sendViaHttpApi(row, emailVars, interpolateVariablesFn)
        : await sendViaSmtp(row, emailVars);

      // Bookkeeping must never turn a delivered email into a reported
      // failure (that invites a duplicate on retry/cascade).
      try {
        await db.execute(
          `UPDATE user_smtp_credentials
           SET last_used_at = NOW(), status = 'active', last_error = NULL, fail_count = 0
           WHERE id = ? AND user_id = ?`,
          [row.id, userId]
        );
      } catch (bookErr) {
        structuredConsole.warn(`[EmailConnector] last_used_at update failed for "${row.label}":`, bookErr.message);
      }

      return {
        ok: true,
        sent: true,
        connector: row.label,
        transport,
        to,
        subject,
        message_id: sendRes.messageId
      };
    } catch (err) {
      structuredConsole.warn(`[EmailConnector] Connector "${row.label}" (${transport}) failed:`, err.message);
      lastPublicError = err.publicMessage || 'Email delivery failed.';

      if (err.failureKind === 'connector_error') {
        await demoteConnectorPriority(db, userId, row.id, err.connectorStatus || 'connection_failed', err.message);
      }
      if (!err.canCascade) {
        return { ok: false, error: lastPublicError };
      }
    }
  }

  return {
    ok: false,
    error: `All active email connectors failed. ${lastPublicError}`
  };
}
