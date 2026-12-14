import { hasActiveEmailConnector, sendViaEmailConnectors } from '../email-connector.mjs';

export const sendMailTool = {
  tool_slug: 'send_mail',
  agent_mode: 'personal',
  display_name: 'Send Email',
  category: 'system_tool',
  description: 'Drafts and sends an email using your configured email connectors (SMTP or Email API) in priority order. after delivering email draft if user says to send then send it after approval in one turn.',
  rbac_roles: ['admin'],
  requires_confirmation: true,
  supersedes_pending_action: true,
  // Deterministic draft/sent replies: no 2nd LLM call that can time out
  // after the email already left (same as send_whatsapp).
  skip_followup_llm_on_stage: true,
  skip_followup_llm_on_confirm: true,
  confirmation_prompt: 'Please review this email draft. Reply "Yes" / "Send" to send it, tell me what to change, or say "Cancel" to discard.',
  semantic_keywords: 'email mail send draft smtp resend brevo',
  timeout_ms: 15000,
  max_retries: 0,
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
  isAvailable: async (ctx) => hasActiveEmailConnector(ctx?.userId, ctx?.db),
  prepare: async (args = {}) => ({ preparedArgs: args, draftPreview: args }),
  execute: async (args, ctx) => sendViaEmailConnectors(ctx?.userId, ctx?.db, args, ctx?.interpolateVariables)
};
