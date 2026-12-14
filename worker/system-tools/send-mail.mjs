import { hasActiveEmailConnector, sendViaEmailConnectors } from '../email-connector.mjs';

/**
 * Deterministically derives a concise email subject from the body when the model omits it.
 */
export function deriveEmailSubject(body, explicitSubject = '') {
  const cleanExplicit = String(explicitSubject || '').trim();
  if (cleanExplicit) return cleanExplicit;

  const cleanBody = String(body || '')
    .replace(/\r\n/g, '\n')
    .trim();
  if (!cleanBody) return 'Message from Assistant';

  // Pick the first meaningful non-salutation line, then its first sentence
  const lines = cleanBody.split('\n').map((l) => l.replace(/^[-*•#>\s]+/, '').trim()).filter(Boolean);
  const isPureSalutation = (line) =>
    /^(?:hi|hello|hey|dear|greetings|respected)\b[^.!?]{0,40}[,:]?$/i.test(line);
  const meaningfulLine = lines.find((line) => !isPureSalutation(line)) || lines[0] || '';
  const firstSentence = meaningfulLine.split(/(?<=[.!?])\s+/)[0] || meaningfulLine;
  const stripped = firstSentence.replace(/[.!?\s]+$/, '').trim();
  if (!stripped) return 'Message from Assistant';

  if (stripped.length <= 72) return stripped;
  const sliced = stripped.slice(0, 69);
  const lastSpace = sliced.lastIndexOf(' ');
  const cut = lastSpace >= 30 ? sliced.slice(0, lastSpace) : sliced;
  return `${cut.trim()}...`;
}

export const sendMailTool = {
  tool_slug: 'send_mail',
  agent_mode: 'personal',
  display_name: 'Send Email',
  category: 'system_tool',
  description:
    'Drafts and sends an email using your configured email connectors (SMTP or Email API) in priority order. Always generate a concise, relevant subject yourself — NEVER ask the user for a subject line. Polish the email body into clear, correct professional English while preserving exact meaning, facts, names, dates, and numbers (never invent details). After delivering the draft, send it if the user approves.',
  rbac_roles: ['admin'],
  requires_confirmation: true,
  supersedes_pending_action: true,
  // Deterministic draft/sent replies: no 2nd LLM call that can time out
  // after the email already left (same as send_whatsapp).
  skip_followup_llm_on_stage: true,
  skip_followup_llm_on_confirm: true,
  confirmation_prompt:
    'Please review this email draft. Reply "Yes" / "Send" to send it, tell me what to change, or say "Cancel" to discard.',
  semantic_keywords: 'email mail send draft smtp resend brevo',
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
        description:
          'Concise email subject line. Always generate this automatically from the user request/body; never ask the user for a subject.'
      },
      body: {
        type: 'STRING',
        description:
          'Full plain-text email body, polished into clear, correct professional English while preserving exact meaning, facts, names, dates, and numbers (do not invent details).'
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
  isAvailable: async (ctx) => hasActiveEmailConnector(ctx?.userId, ctx?.db),
  prepare: async (args = {}) => {
    const to = String(args.to || '').trim();
    const body = String(args.body || '').trim();
    if (!to) {
      return { error: 'Recipient email address (to) is required.' };
    }
    if (!body) {
      return { error: 'Email body is required.' };
    }
    const subject = deriveEmailSubject(body, args.subject);
    const prepared = { ...args, to, subject, body };
    return { preparedArgs: prepared, draftPreview: prepared };
  },
  execute: async (args = {}, ctx) => {
    const body = String(args.body || '').trim();
    const subject = deriveEmailSubject(body, args.subject);
    return sendViaEmailConnectors(ctx?.userId, ctx?.db, { ...args, subject }, ctx?.interpolateVariables);
  }
};
