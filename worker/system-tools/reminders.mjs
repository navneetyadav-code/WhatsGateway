import {
  DEFAULT_TIMEZONE,
  DEFAULT_SNOOZE_MINUTES,
  parseRemindAt,
  resolveOriginRecipient,
  createReminder,
  cancelReminderByIdOrRef,
  snoozeReminder,
  formatDateTimeIST
} from '../reminders.mjs';

export const remindersTool = {
  tool_slug: 'reminders',
  agent_mode: 'personal',
  display_name: 'Reminders',
  category: 'system_tool',
  description: 'Creates, cancels, or snoozes personal WhatsApp reminders. Convert natural language (including Hinglish like "kal subah 9 baje", "2 ghante baad") into ISO-8601 format (default timezone Asia/Calcutta). If the time is vague (e.g. "shaam ko" without a specific hour), ask the user to clarify the exact time before calling this tool. Creating or cancelling a reminder stages a draft for confirmation.',
  rbac_roles: ['admin'],
  requires_confirmation: (args) => {
    const action = String(args?.action || 'create').trim().toLowerCase();
    return action === 'create' || action === 'cancel';
  },
  supersedes_pending_action: true,
  skip_followup_llm_on_stage: true,
  skip_followup_llm_on_confirm: true,
  confirmation_prompt: 'Please review this reminder. Reply "Yes" to confirm, or "Cancel" to discard.',
  semantic_keywords: 'remind reminder alarm schedule alert timer snooze cancel',
  timeout_ms: 10000,
  max_retries: 0,
  parameters_schema: {
    type: 'OBJECT',
    required: ['action'],
    properties: {
      action: {
        type: 'STRING',
        description: 'Action to perform: "create", "cancel", or "snooze".'
      },
      title: {
        type: 'STRING',
        description: 'Short clear reminder title (required for create).'
      },
      remind_at: {
        type: 'STRING',
        description: 'ISO-8601 datetime string in the future (e.g. "2026-12-15T18:30:00+05:30"). Required for create.'
      },
      timezone: {
        type: 'STRING',
        description: 'IANA timezone (defaults to "Asia/Calcutta").'
      },
      message: {
        type: 'STRING',
        description: 'Optional extra note or details for the reminder.'
      },
      reminder_id: {
        type: 'INTEGER',
        description: 'Reminder ID to cancel or snooze.'
      },
      reference: {
        type: 'STRING',
        description: 'Title keyword(s) of a pending reminder to cancel.'
      },
      snooze_minutes: {
        type: 'INTEGER',
        description: 'Minutes to snooze (default 10) when action="snooze".'
      }
    }
  },

  prepare: async (args = {}, ctx = {}) => {
    const userId = ctx?.userId;
    const db = ctx?.db;
    if (!userId || !db) {
      return { error: 'User and database context are required.' };
    }

    const action = String(args.action || 'create').trim().toLowerCase();
    const nowMs = Number.isFinite(ctx.nowMs) ? ctx.nowMs : Date.now();

    if (action === 'create') {
      const title = String(args.title || '').trim();
      if (!title) {
        return { error: 'Reminder title is required.' };
      }

      const tz = String(args.timezone || DEFAULT_TIMEZONE).trim() || DEFAULT_TIMEZONE;
      const parsed = parseRemindAt(args.remind_at, tz, nowMs);
      if (parsed.error) {
        return { error: parsed.error };
      }

      const origin = await resolveOriginRecipient(db, userId, ctx);
      if (origin.error) {
        return { error: origin.error };
      }
      if (!origin.recipientJid && !origin.recipientPhone) {
        return { error: 'Owner WhatsApp phone number is not configured.' };
      }

      const prepared = {
        action: 'create',
        title,
        message: args.message ? String(args.message).trim() : null,
        remind_at: args.remind_at,
        remind_at_utc: parsed.utcDatetime,
        timezone: parsed.timezone,
        recipient_phone: origin.recipientPhone,
        recipient_jid: origin.recipientJid
      };

      return {
        preparedArgs: prepared,
        previewSummary: `Set reminder: "${title}" for ${parsed.formattedIst}`,
        draftPreview: {
          title,
          remind_at_ist: parsed.formattedIst,
          timezone: parsed.timezone
        }
      };
    }

    if (action === 'cancel') {
      const reminderId = args.reminder_id ? Number(args.reminder_id) : null;
      const reference = String(args.reference || args.title || '').trim();
      if (!reminderId && !reference) {
        return { error: 'Please specify which reminder to cancel (ID or title keywords).' };
      }

      let row = null;
      if (reminderId) {
        const [rows] = await db.execute(
          `SELECT id, title, remind_at, timezone FROM ai_reminders
           WHERE id = ? AND user_id = ? AND status IN ('pending', 'snoozed') LIMIT 1`,
          [reminderId, userId]
        );
        row = rows?.[0] || null;
      } else {
        const [rows] = await db.execute(
          `SELECT id, title, remind_at, timezone FROM ai_reminders
           WHERE user_id = ? AND status IN ('pending', 'snoozed') AND LOWER(title) LIKE ?
           ORDER BY remind_at ASC LIMIT 1`,
          [userId, `%${reference.toLowerCase()}%`]
        );
        row = rows?.[0] || null;
      }

      if (!row) {
        return { error: reminderId ? `No active pending reminder found with ID #${reminderId}.` : `No active pending reminder found matching "${reference}".` };
      }

      const formattedIst = formatDateTimeIST(row.remind_at, row.timezone || DEFAULT_TIMEZONE);
      return {
        preparedArgs: {
          action: 'cancel',
          reminder_id: row.id,
          reference: row.title
        },
        previewSummary: `Cancel reminder #${row.id}: "${row.title}" (${formattedIst})`,
        draftPreview: {
          reminder_id: row.id,
          title: row.title,
          remind_at_ist: formattedIst
        }
      };
    }

    return { preparedArgs: args, previewSummary: `Reminder action: ${action}` };
  },

  execute: async (args = {}, ctx = {}) => {
    const userId = ctx?.userId;
    const db = ctx?.db;
    if (!userId || !db) {
      return { error: 'User and database context are required.' };
    }

    const action = String(args.action || 'create').trim().toLowerCase();
    const nowMs = Number.isFinite(ctx.nowMs) ? ctx.nowMs : Date.now();

    if (action === 'create') {
      const tz = String(args.timezone || DEFAULT_TIMEZONE).trim() || DEFAULT_TIMEZONE;
      const parsed = parseRemindAt(args.remind_at, tz, nowMs);
      if (parsed.error) {
        return { error: parsed.error };
      }

      const origin = (args.recipient_jid || args.recipient_phone)
        ? { recipientJid: args.recipient_jid || null, recipientPhone: args.recipient_phone || '' }
        : await resolveOriginRecipient(db, userId, ctx);
      if (origin.error) {
        return { error: origin.error };
      }
      const created = await createReminder(db, {
        userId,
        conversationId: ctx.conversationId || null,
        recipientPhone: origin.recipientPhone,
        recipientJid: origin.recipientJid,
        title: args.title,
        message: args.message || null,
        remindAtUtc: parsed.utcDatetime,
        timezone: parsed.timezone
      });
      if (created.error) {
        return { error: created.error };
      }

      return {
        success: true,
        reminder_id: created.id,
        title: created.title,
        remind_at_utc: created.remindAtUtc,
        remind_at_ist: parsed.formattedIst,
        timezone: created.timezone,
        message: `✅ *Reminder Set*\n"${created.title}"\n🗓️ ${parsed.formattedIst}`
      };
    }

    if (action === 'cancel') {
      const res = await cancelReminderByIdOrRef(db, userId, {
        reminderId: args.reminder_id || null,
        reference: args.reference || args.title || ''
      });
      if (res.error) return { error: res.error };
      return {
        success: true,
        reminder_id: res.reminderId,
        cancelled_count: res.cancelledCount,
        message: `🗑️ *Reminder Cancelled*\n"${res.title || `#${res.reminderId}`}" has been cancelled.`
      };
    }

    if (action === 'snooze') {
      const mins = Number(args.snooze_minutes || DEFAULT_SNOOZE_MINUTES);
      const res = await snoozeReminder(db, userId, {
        reminderId: args.reminder_id || null,
        minutes: mins,
        nowMs
      });
      if (res.error) return { error: res.error };
      return {
        success: true,
        reminder_id: res.reminderId,
        remind_at_ist: res.formattedIst,
        message: `😴 *Snoozed*\n"${res.title}" rescheduled for ${res.formattedIst}.`
      };
    }

    return { error: 'Unsupported reminders action. Use "create", "cancel", or "snooze".' };
  }
};
