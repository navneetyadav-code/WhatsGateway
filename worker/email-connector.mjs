/**
 * Unified Email Connector Execution & Priority Cascade
 * ----------------------------------------------------
 * Exposes a single `send_mail` tool to the AI agent whenever the user has
 * at least one active, working connector (SMTP or HTTP Email API) in
 * `user_smtp_credentials`, cascading in priority order and demoting failed
 * connectors to last priority.
 */

import nodemailer from 'nodemailer';
import { assertSafeHostTarget, assertSafeWebhookUrl } from './ssrf-validator.mjs';
import { decryptCredential, decryptExecutionConfigSecrets } from './crypto-helper.mjs';

export function buildSendMailToolDefinition() {
  return {
    tool_slug: 'send_mail',
    agent_mode: null,
    display_name: 'Send Email',
    category: 'email_connector',
    description: 'Drafts and sends an email using your configured email connectors (SMTP or Email API) in priority order. after delivering email draft if user says to send then send it after approval in one turn.',
    parameters_schema: {
      type: 'OBJECT',
      required: ['to', 'subject', 'body'],
      properties: {
        to: {
          type: 'STRING',
          description: 'Recipient email address (e.g., user@example.com).'
        },
        subject: {
          type: 'STRING',
          description: 'Email subject line.'
        },
        body: {
          type: 'STRING',
          description: 'Full plain-text email body.'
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
      `SELECT 1 FROM user_smtp_credentials
       WHERE user_id = ? AND is_active = 1 AND status = 'active'
       LIMIT 1`,
      [userId]
    );
    return Array.isArray(rows) && rows.length > 0;
  } catch (err) {
    console.warn('[EmailConnector] Failed to check active connectors:', err.message);
    return false;
  }
}

async function demoteConnectorPriority(db, userId, connectorId, status, errorMessage) {
  const cleanErr = String(errorMessage || 'Unknown error').slice(0, 500);
  try {
    const [maxRows] = await db.execute(
      'SELECT COALESCE(MAX(priority), 1) AS max_prio FROM user_smtp_credentials WHERE user_id = ?',
      [userId]
    );
    const maxPrio = Number(maxRows?.[0]?.max_prio || 1);
    const [curRows] = await db.execute(
      'SELECT priority FROM user_smtp_credentials WHERE id = ? AND user_id = ? LIMIT 1',
      [connectorId, userId]
    );
    const curPrio = Number(curRows?.[0]?.priority || 1);
    const newPrio = curPrio < maxPrio ? maxPrio + 1 : curPrio;

    await db.execute(
      `UPDATE user_smtp_credentials
       SET status = ?, last_error = ?, fail_count = fail_count + 1, priority = ?
       WHERE id = ? AND user_id = ?`,
      [status, cleanErr, newPrio, connectorId, userId]
    );
  } catch (err) {
    console.warn('[EmailConnector] Failed to demote connector priority:', err.message);
  }
}

async function sendViaHttpApi(row, emailVars, interpolateVariablesFn) {
  const rawConfig = typeof row.http_config === 'string'
    ? JSON.parse(row.http_config)
    : (row.http_config || {});
  const config = decryptExecutionConfigSecrets(rawConfig);
  const rawUrl = String(config?.url || '').trim();
  if (!rawUrl) {
    throw new Error('HTTP Email API URL is not configured.');
  }

  const finalUrl = interpolateVariablesFn(rawUrl, emailVars, true);
  await assertSafeWebhookUrl(finalUrl, { allowHttp: false, allowLoopback: false });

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
        html: emailVars.html
      };

  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), 15000);
  try {
    const res = await fetch(finalUrl, {
      method,
      headers,
      body: typeof payload === 'string' ? payload : JSON.stringify(payload),
      signal: controller.signal
    });
    const text = await res.text();
    if (!res.ok) {
      const errStatus = (res.status === 401 || res.status === 403) ? 'auth_failed' : 'connection_failed';
      const err = new Error(`HTTP ${res.status}: ${text.slice(0, 240)}`);
      err.connectorStatus = errStatus;
      throw err;
    }
    return { messageId: text.slice(0, 120) || 'http_ok' };
  } finally {
    clearTimeout(timer);
  }
}

async function sendViaSmtp(row, emailVars) {
  const host = String(row.host || '').trim();
  const port = Number(row.port || 587);
  const encryption = String(row.encryption || 'tls').toLowerCase();
  await assertSafeHostTarget(host, { allowLoopback: false });

  const password = decryptCredential(String(row.password || ''));
  const transporter = nodemailer.createTransport({
    host,
    port,
    secure: encryption === 'ssl' || port === 465,
    requireTLS: encryption === 'tls',
    ignoreTLS: encryption === 'none',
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
    err.connectorStatus = /auth|535|534|credentials|login/i.test(msg)
      ? 'auth_failed'
      : 'connection_failed';
    throw err;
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

  const errors = [];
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
      html: html || body.replace(/\n/g, '<br>'),
      cc,
      bcc
    };

    try {
      const sendRes = transport === 'http_api'
        ? await sendViaHttpApi(row, emailVars, interpolateVariablesFn)
        : await sendViaSmtp(row, emailVars);

      await db.execute(
        `UPDATE user_smtp_credentials
         SET last_used_at = NOW(), status = 'active', last_error = NULL, fail_count = 0
         WHERE id = ? AND user_id = ?`,
        [row.id, userId]
      );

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
      const failStatus = err.connectorStatus || 'connection_failed';
      errors.push(`${row.label} (${transport}): ${err.message}`);
      await demoteConnectorPriority(db, userId, row.id, failStatus, err.message);
    }
  }

  return {
    ok: false,
    error: `All active email connectors failed. ${errors.join(' | ')}`
  };
}
