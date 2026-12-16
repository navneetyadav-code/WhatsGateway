import { hasActiveGoogleGmailConnector } from '../google-connector.mjs';
import { detectUserLanguage } from '../digest-i18n.mjs';
import {
  DIGEST_MAX_EMAILS,
  getDigestFollowupReply,
  getDigestStatusReply,
  openDigestEmailReply,
  runDailyEmailDigest,
} from '../email-digest.mjs';

export const gmailDailySummaryTool = {
  tool_slug: 'gmail_daily_summary',
  agent_mode: 'personal',
  display_name: 'Gmail Daily Summary',
  category: 'system_tool',
  description:
    'Handles daily Gmail summary & digest queries: "summary"/"fresh_summary" (cached/fresh digest), "status" (digest progress), "show_category" (updates/personal/important/spam_promo/github/all), "open_email" (full email by number or keyword), "count_unread"/"count_reply_pending"/"count_spam", "sender_summary", and "show_more".',
  rbac_roles: ['admin'],
  requires_confirmation: false,
  semantic_keywords: 'gmail email mail summary digest today aaj ke mails important updates spam newsletters github unread status open padho',
  timeout_ms: 20000,
  max_retries: 0,
  parameters_schema: {
    type: 'OBJECT',
    properties: {
      action: {
        type: 'STRING',
        description: 'Action: "summary" (default), "fresh_summary", "status", "show_category", "open_email", "count_unread", "count_reply_pending", "count_spam", "sender_summary", or "show_more".'
      },
      category: {
        type: 'STRING',
        description: 'For action="show_category": "updates", "personal", "important", "spam_promo", "github", or "all".'
      },
      item_number: {
        type: 'INTEGER',
        description: 'For open_email: exact printed number beside the email (not list position).'
      },
      keyword: {
        type: 'STRING',
        description: 'For action="open_email": sender or subject keyword when number is not given.'
      },
      sender_query: {
        type: 'STRING',
        description: 'For action="sender_summary": sender name or keyword to filter today\'s summary.'
      },
      query: {
        type: 'STRING',
        description: 'Optional Gmail search query (default "newer_than:1d").'
      },
      max_emails: {
        type: 'INTEGER',
        description: 'Maximum emails to scan (default 50, max 100).'
      },
      lang: {
        type: 'STRING',
        description: 'User language code from their message (en, hinglish, hi, es, ...). Always set from the user message language.'
      },
      ack_text: {
        type: 'STRING',
        description: 'Short wait/ack text in the user language and tone.'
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
    const action = String(args.action || (args.fresh ? 'fresh_summary' : 'summary')).trim().toLowerCase();
    const lang = args.lang || ctx.lang || detectUserLanguage(ctx.userText || '');
    const nowMs = ctx.nowMs || Date.now();
    const fetchImpl = ctx.fetchImpl || fetch;

    if (action === 'status') {
      const message = await getDigestStatusReply({ db: ctx.db, userId: ctx.userId, lang, nowMs });
      return { success: true, skip_followup_llm: true, message };
    }
    if (action === 'open_email' || action === 'show_more') {
      const message = await openDigestEmailReply({
        db: ctx.db,
        userId: ctx.userId,
        itemNumber: args.item_number ?? null,
        keyword: args.keyword || null,
        showMore: action === 'show_more',
        fetchImpl,
        nowMs,
      });
      return { success: true, skip_followup_llm: true, message };
    }
    if (action === 'show_category' || action === 'count_unread' || action === 'count_reply_pending' || action === 'count_spam' || action === 'sender_summary') {
      const cat = String(args.category || '').trim().toLowerCase();
      const catIntentMap = {
        updates: 'category_updates',
        personal: 'category_personal',
        important: 'category_important',
        spam_promo: 'category_spam',
        spam: 'category_spam',
        newsletters: 'category_spam',
        github: 'category_github',
        all: 'full_summary',
      };
      const intent = action === 'show_category'
        ? (catIntentMap[cat] || 'full_summary')
        : action;
      const message = await getDigestFollowupReply({
        db: ctx.db,
        userId: ctx.userId,
        intent,
        senderKeyword: args.sender_query || args.keyword || '',
        lang,
        nowMs,
      });
      return { success: true, skip_followup_llm: true, message };
    }

    return runDailyEmailDigest(ctx.db, ctx.userId, {
      query: args.query || 'newer_than:1d',
      maxEmails: args.max_emails ?? DIGEST_MAX_EMAILS,
      conversationId: ctx.conversationId || 0,
      callerJid: ctx.callerJid || null,
      callerPhone: ctx.callerPhone || null,
      ownerNotifyPhones: ctx.ownerNotifyPhones || null,
      aiSettings: ctx.aiSettings || null,
      fetchImpl,
      summarizeEmailFn: ctx.summarizeEmailFn || null,
      sendReplyFn: ctx.sendReplyFn || null,
      triggerQueue: ctx.triggerQueue || null,
      nowMs,
      waitForBackground: Boolean(ctx.waitForBackground),
      fresh: Boolean(args.fresh || action === 'fresh_summary'),
      userText: ctx.userText || '',
      lang,
      ackText: args.ack_text || null,
    });
  }
};
