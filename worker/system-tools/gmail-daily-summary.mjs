import { hasActiveGoogleGmailConnector } from '../google-connector.mjs';
import { DIGEST_MAX_EMAILS, runDailyEmailDigest } from '../email-digest.mjs';

export const gmailDailySummaryTool = {
  tool_slug: 'gmail_daily_summary',
  agent_mode: 'personal',
  display_name: 'Gmail Daily Summary',
  category: 'system_tool',
  description:
    'Generates a grouped daily digest of the owner\'s Gmail emails (e.g. "aaj ke mails ka summary do", "summarize today\'s emails"). For <= 10 emails, returns the grouped summary immediately; for larger batches, immediately replies with an acknowledgement and processes in the background, delivering grouped Important / Action Needed / Updates summaries (excluding spam/promo) directly to this WhatsApp chat.',
  rbac_roles: ['admin'],
  requires_confirmation: false,
  semantic_keywords: 'gmail email mail summary digest today aaj ke mails important updates',
  timeout_ms: 20000,
  max_retries: 0,
  parameters_schema: {
    type: 'OBJECT',
    properties: {
      query: {
        type: 'STRING',
        description: 'Optional Gmail search query (default "newer_than:1d").'
      },
      max_emails: {
        type: 'INTEGER',
        description: 'Maximum emails to scan (default 50, max 100).'
      },
      fresh: {
        type: 'BOOLEAN',
        description: 'Set true only if user explicitly asks for a fresh/refreshed summary.'
      }
    }
  },
  async isAvailable(ctx = {}) {
    return hasActiveGoogleGmailConnector(ctx.db, ctx.userId);
  },
  async execute(args = {}, ctx = {}) {
    return runDailyEmailDigest(ctx.db, ctx.userId, {
      query: args.query || 'newer_than:1d',
      maxEmails: args.max_emails ?? DIGEST_MAX_EMAILS,
      conversationId: ctx.conversationId || 0,
      callerJid: ctx.callerJid || null,
      callerPhone: ctx.callerPhone || null,
      ownerNotifyPhones: ctx.ownerNotifyPhones || null,
      aiSettings: ctx.aiSettings || null,
      fetchImpl: ctx.fetchImpl || fetch,
      summarizeEmailFn: ctx.summarizeEmailFn || null,
      sendReplyFn: ctx.sendReplyFn || null,
      triggerQueue: ctx.triggerQueue || null,
      nowMs: ctx.nowMs || Date.now(),
      waitForBackground: Boolean(ctx.waitForBackground),
      fresh: Boolean(args.fresh),
      userText: ctx.userText || '',
      lang: args.lang || ctx.lang || null,
    });
  }
};
