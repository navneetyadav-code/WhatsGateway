import { gmailSendMessage, hasActiveGoogleGmailSendConnector } from '../google-connector.mjs';
import { deriveEmailSubject } from './send-mail.mjs';

export const gmailSendTool = {
  tool_slug: 'gmail_send',
  agent_mode: 'personal',
  display_name: 'Send via Gmail',
  category: 'system_tool',
  description:
    'Drafts and sends an email directly from the owner\'s connected Gmail account. Always generate a concise, relevant subject yourself — NEVER ask the user for a subject line. Polish the email body into clear, correct professional English while preserving exact meaning, facts, names, dates, and numbers (never invent details). Stages a draft for confirmation before sending.',
  rbac_roles: ['admin'],
  requires_confirmation: true,
  supersedes_pending_action: true,
  skip_followup_llm_on_stage: true,
  skip_followup_llm_on_confirm: true,
  confirmation_prompt:
    'Please review this Gmail draft. Reply "Yes" / "Send" to send it, tell me what to change, or say "Cancel" to discard.',
  semantic_keywords: 'gmail email mail send draft reply',
  timeout_ms: 15000,
  max_retries: 0,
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
        description: 'Full email body text, polished into clear, correct English while preserving exact meaning, facts, names, dates, and numbers.'
      }
    }
  },
  async isAvailable(ctx = {}) {
    return hasActiveGoogleGmailSendConnector(ctx.db, ctx.userId);
  },
  async prepare(args = {}, ctx = {}) {
    const to = String(args.to || '').replace(/[\r\n]+/g, ' ').trim();
    const body = String(args.body || '').trim();
    const subject = deriveEmailSubject(body, args.subject);

    if (!to || !/^[^\s@<>]+@[^\s@<>]+\.[^\s@<>]+$/.test(to)) {
      return { error: 'A valid recipient email address is required.' };
    }
    if (!body) {
      return { error: 'Email body is required.' };
    }

    const connected = await hasActiveGoogleGmailSendConnector(ctx.db, ctx.userId);
    if (!connected) {
      return { error: 'Google Gmail send permission is not connected. Please connect or reconnect Google on the Connectors page.' };
    }

    const bodyPreview = body.length > 280 ? `${body.slice(0, 277)}...` : body;
    return {
      preparedArgs: { to, subject, body },
      previewSummary: `Send Gmail to ${to}\nSubject: "${subject}"\nMessage: "${bodyPreview}"`,
      draftPreview: {
        to,
        subject,
        body: bodyPreview,
      }
    };
  },
  async execute(args = {}, ctx = {}) {
    const db = ctx.db;
    const userId = ctx.userId;
    if (!db || !userId) {
      return { error: 'Database and user context are required.' };
    }
    const subject = deriveEmailSubject(args.body, args.subject);
    return gmailSendMessage(db, userId, {
      to: args.to,
      subject,
      body: args.body,
      fetchImpl: ctx.fetchImpl || fetch,
      nowMs: ctx.nowMs || Date.now(),
    });
  }
};
