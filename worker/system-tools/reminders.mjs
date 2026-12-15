import {
  DEFAULT_TIMEZONE,
  DEFAULT_SNOOZE_MINUTES,
  parseRemindAt,
  parseRelativeOffsetMinutes,
  computeRelativeRescheduleMs,
  normalizeRepeatRule,
  resolveOriginRecipient,
  createReminder,
  listActiveReminders,
  formatRemindersListText,
  cancelReminderByIdOrRef,
  cancelReminderByNumber,
  rescheduleReminder,
  snoozeReminder,
  formatDateTimeIST
} from '../reminders.mjs';

/**
 * Deterministic fallback parser when the LLM puts an action reminder into title/message
 * without populating action_type / action_recipient_name / action_message.
 * Never triggers on plain reminders like "Call Mom" or "Drink water".
 */
export function inferWhatsAppActionFromText(title = '', message = '') {
  const candidates = [
    String(message || '').trim(),
    String(title || '').trim(),
    [title, message].map(s => String(s || '').trim()).filter(Boolean).join(' ')
  ].filter(Boolean);

  for (const text of candidates) {
    // English: "message Shivam that meeting is tomorrow", "send whatsapp to Shivam saying hello"
    let m = text.match(/^(?:remind(?:\s+me)?(?:\s+to)?\s+)?(?:to\s+)?(?:send\s+(?:a\s+)?(?:whatsapp\s+)?(?:message|msg)\s+to|message|msg|whatsapp|text|ping)\s+([A-Za-z][A-Za-z0-9 ._-]{0,40}?)\s+(?:that|saying|:|-)\s+(.+)$/i);
    if (m) {
      const recipient = m[1].trim();
      const body = m[2].trim();
      if (recipient && body) return { recipient_name: recipient, message: body };
    }
    // Hinglish: "Shivam ko message karna ki kal meeting hai"
    m = text.match(/^([A-Za-z][A-Za-z0-9 ._-]{0,40}?)\s+ko\s+(?:whatsapp\s+)?(?:message|msg)\s+(?:karna|bhejna|bhej\s+dena|kar\s+dena)\s+(?:ki|ke|:)\s+(.+)$/i);
    if (m) {
      const recipient = m[1].trim();
      const body = m[2].trim();
      if (recipient && body) return { recipient_name: recipient, message: body };
    }
  }
  return null;
}

export const remindersTool = {
  tool_slug: 'reminders',
  agent_mode: 'personal',
  display_name: 'Reminders',
  category: 'system_tool',
  description: 'Creates, lists, reschedules, cancels, stops repeat, or snoozes personal WhatsApp reminders. Convert natural language (including Hinglish like "kal subah 9 baje", "roz subah 9 baje", "har Monday", "mahine ki 1 tarikh", "mere reminders dikhao", "2 wala cancel karo", "time badal do") into structured actions, ISO-8601 datetimes (default timezone Asia/Calcutta), and repeat_rule ("daily", "weekdays", "weekly", "weekly:mon".."weekly:sun", "monthly"). For action-linked reminders to message someone later (e.g. "message Shivam that meeting is tomorrow" -> action_type="send_whatsapp", action_recipient_name="Shivam", action_message="Meeting is tomorrow"; or "Shivam ko message karna ki kal meeting hai" -> action_type="send_whatsapp", action_recipient_name="Shivam", action_message="Kal meeting hai"), ALWAYS populate action_type, action_recipient_name/action_phone, and action_message so a WhatsApp draft is staged at fire time. Creating, cancelling, stopping repeat, or rescheduling stages a draft for confirmation.',
  rbac_roles: ['admin'],
  read_only_actions: ['list'],
  requires_confirmation: (args) => {
    const action = String(args?.action || 'create').trim().toLowerCase();
    if (action === 'create') return Boolean(args?.action_type);
    return action === 'cancel' || action === 'stop_repeat';
  },
  supersedes_pending_action: true,
  skip_followup_llm_on_stage: true,
  skip_followup_llm_on_confirm: true,
  confirmation_prompt: 'Please review this reminder. Reply "Yes" to confirm, or "Cancel" to discard.',
  semantic_keywords: 'remind reminder alarm schedule alert timer snooze cancel list reschedule repeat daily weekly monthly weekdays',
  timeout_ms: 10000,
  max_retries: 0,
  parameters_schema: {
    type: 'OBJECT',
    required: ['action'],
    properties: {
      action: {
        type: 'STRING',
        description: 'Action to perform: "create", "list", "reschedule", "cancel", "stop_repeat", or "snooze".'
      },
      title: {
        type: 'STRING',
        description: 'Short clear reminder title (required for create).'
      },
      remind_at: {
        type: 'STRING',
        description: 'ISO-8601 datetime string in the future (e.g. "2026-12-15T18:30:00+05:30"). Required for create, and for reschedule unless relative_minutes is provided.'
      },
      relative_minutes: {
        type: 'INTEGER',
        description: 'Optional relative shift in minutes for reschedule (e.g. 10 for "10 min baad", 30 for "aadha ghanta aage", -60 for "1 ghanta pehle").'
      },
      timezone: {
        type: 'STRING',
        description: 'IANA timezone (defaults to "Asia/Calcutta").'
      },
      message: {
        type: 'STRING',
        description: 'Optional extra note or details for the reminder.'
      },
      repeat_rule: {
        type: 'STRING',
        description: 'Optional repeat rule: "daily", "weekdays", "weekly", "weekly:mon".."weekly:sun", "monthly", or "none" to stop repeating.'
      },
      action_type: {
        type: 'STRING',
        description: 'Optional fire-time action: "send_whatsapp" (stages a WhatsApp draft for owner approval at fire time; never auto-sends).'
      },
      action_recipient_name: {
        type: 'STRING',
        description: 'Contact name for action_type="send_whatsapp".'
      },
      action_phone: {
        type: 'STRING',
        description: 'Explicit phone number for action_type="send_whatsapp" when contact is not saved.'
      },
      action_message: {
        type: 'STRING',
        description: 'Message text to stage when action_type="send_whatsapp".'
      },
      reminder_number: {
        type: 'INTEGER',
        description: '1-based reminder number from the numbered reminders list (for cancel or reschedule).'
      },
      reminder_id: {
        type: 'INTEGER',
        description: 'Reminder ID to cancel, reschedule, or snooze.'
      },
      reference: {
        type: 'STRING',
        description: 'Title keyword(s) of a pending reminder to cancel or reschedule.'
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

      const normalizedRepeat = normalizeRepeatRule(args.repeat_rule);
      if (normalizedRepeat && typeof normalizedRepeat === 'object' && normalizedRepeat.error) {
        return { error: normalizedRepeat.error };
      }

      let actionType = null;
      let actionPayload = null;
      const rawActionType = String(args.action_type || '').trim().toLowerCase();
      if (rawActionType || args.action_message || args.action_recipient_name || args.action_phone) {
        if (rawActionType && rawActionType !== 'send_whatsapp') {
          return { error: 'Only WhatsApp message actions are supported for action-linked reminders.' };
        }
        const aMsg = String(args.action_message || '').trim();
        const aName = String(args.action_recipient_name || '').trim();
        const aPhone = String(args.action_phone || '').trim();
        if (!aMsg) {
          return { error: 'Please include the message text you want to send for this reminder.' };
        }
        if (!aName && !aPhone) {
          return { error: 'Please specify the recipient name or phone number for this reminder.' };
        }
        actionType = 'send_whatsapp';
        actionPayload = {
          ...(aName ? { recipient_name: aName } : {}),
          ...(aPhone ? { phone: aPhone } : {}),
          message: aMsg
        };
      } else {
        const inferred = inferWhatsAppActionFromText(title, args.message || '');
        if (inferred) {
          actionType = 'send_whatsapp';
          actionPayload = inferred;
        }
      }

      const prepared = {
        action: 'create',
        title,
        message: args.message ? String(args.message).trim() : null,
        remind_at: args.remind_at,
        remind_at_utc: parsed.utcDatetime,
        timezone: parsed.timezone,
        repeat_rule: normalizedRepeat,
        action_type: actionType,
        action_payload: actionPayload,
        recipient_phone: origin.recipientPhone,
        recipient_jid: origin.recipientJid
      };

      const repeatSuffix = normalizedRepeat ? ` (Repeat: ${normalizedRepeat})` : '';
      const actionSuffix = actionType
        ? `\n📱 Action at fire: stage WhatsApp draft to ${actionPayload.recipient_name || actionPayload.phone}: "${actionPayload.message}"`
        : '';
      return {
        preparedArgs: prepared,
        previewSummary: `Set reminder: "${title}" for ${parsed.formattedIst}${repeatSuffix}${actionSuffix}`,
        draftPreview: {
          title,
          remind_at_ist: parsed.formattedIst,
          timezone: parsed.timezone,
          ...(normalizedRepeat ? { repeat_rule: normalizedRepeat } : {}),
          ...(actionType ? { action_type: actionType, action_payload: actionPayload } : {})
        }
      };
    }

    if (action === 'cancel') {
      const reminderNumber = args.reminder_number ? Number(args.reminder_number) : null;
      const reminderId = args.reminder_id ? Number(args.reminder_id) : null;
      const reference = String(args.reference || args.title || '').trim();
      if (!reminderNumber && !reminderId && !reference) {
        return { error: 'Please specify which reminder to cancel (number, ID, or title keywords).' };
      }

      let row = null;
      if (reminderNumber) {
        const listRes = await listActiveReminders(db, userId, ctx);
        if (listRes.error) return { error: listRes.error };
        const found = (listRes.reminders || []).find(r => r.number === reminderNumber);
        if (!found) {
          return { error: `Reminder #${reminderNumber} not found. You have ${(listRes.reminders || []).length} active reminder(s).` };
        }
        row = found;
      } else if (reminderId) {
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

      const formattedIst = row.formattedIst || formatDateTimeIST(row.remind_at, row.timezone || DEFAULT_TIMEZONE);
      return {
        preparedArgs: {
          action: 'cancel',
          reminder_id: row.id,
          ...(reminderNumber ? { reminder_number: reminderNumber } : {}),
          reference: row.title
        },
        previewSummary: `Cancel reminder${reminderNumber ? ` #${reminderNumber}` : ` #${row.id}`}: "${row.title}" (${formattedIst})`,
        draftPreview: {
          reminder_id: row.id,
          title: row.title,
          remind_at_ist: formattedIst
        }
      };
    }

    if (action === 'reschedule') {
      const reminderNumber = args.reminder_number ? Number(args.reminder_number) : null;
      const reminderId = args.reminder_id ? Number(args.reminder_id) : null;
      const reference = String(args.reference || args.title || '').trim();
      if (!reminderNumber && !reminderId && !reference) {
        return { error: 'Please specify which reminder to reschedule (number, ID, or title).' };
      }

      const tz = String(args.timezone || DEFAULT_TIMEZONE).trim() || DEFAULT_TIMEZONE;
      const listRes = await listActiveReminders(db, userId, ctx);
      if (listRes.error) return { error: listRes.error };
      const reminders = listRes.reminders || [];

      let target = null;
      if (reminderNumber) {
        target = reminders.find(r => r.number === reminderNumber) || null;
      } else if (reminderId) {
        target = reminders.find(r => r.id === reminderId) || null;
      } else {
        target = reminders.find(r => r.title.toLowerCase().includes(reference.toLowerCase())) || null;
      }

      if (!target) {
        return { error: reminderNumber ? `Reminder #${reminderNumber} not found.` : 'No matching active reminder found to reschedule.' };
      }

      const relMins = (args.relative_minutes !== undefined && args.relative_minutes !== null && args.relative_minutes !== '')
        ? Number(args.relative_minutes)
        : parseRelativeOffsetMinutes(args.remind_at);
      const parsed = (relMins !== null && Number.isFinite(relMins))
        ? computeRelativeRescheduleMs({ ...target, timezone: tz }, relMins, nowMs)
        : parseRemindAt(args.remind_at, tz, nowMs);
      if (parsed.error) return { error: parsed.error };

      return {
        preparedArgs: {
          action: 'reschedule',
          reminder_id: target.id,
          ...(reminderNumber ? { reminder_number: reminderNumber } : {}),
          remind_at: new Date(parsed.utcMs).toISOString(),
          timezone: parsed.timezone,
          ...(args.repeat_rule !== undefined ? { repeat_rule: args.repeat_rule } : {})
        },
        previewSummary: `Reschedule reminder "${target.title}" to ${parsed.formattedIst}`,
        draftPreview: {
          reminder_id: target.id,
          title: target.title,
          remind_at_ist: parsed.formattedIst
        }
      };
    }

    if (action === 'stop_repeat') {
      const reminderNumber = args.reminder_number ? Number(args.reminder_number) : null;
      const reminderId = args.reminder_id ? Number(args.reminder_id) : null;
      const reference = String(args.reference || args.title || '').trim();
      if (!reminderNumber && !reminderId && !reference) {
        return { error: 'Please specify which repeating reminder series to stop.' };
      }
      const listRes = await listActiveReminders(db, userId, ctx);
      if (listRes.error) return { error: listRes.error };
      const reminders = listRes.reminders || [];
      let target = null;
      if (reminderNumber) target = reminders.find(r => r.number === reminderNumber) || null;
      else if (reminderId) target = reminders.find(r => r.id === reminderId) || null;
      else target = reminders.find(r => r.title.toLowerCase().includes(reference.toLowerCase())) || null;
      if (!target) {
        return { error: 'No matching active repeating reminder found.' };
      }
      return {
        preparedArgs: {
          action: 'stop_repeat',
          reminder_id: target.id
        },
        previewSummary: `Stop repeating series for "${target.title}" (${target.formattedIst})`,
        draftPreview: {
          reminder_id: target.id,
          title: target.title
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
      const normalizedRepeat = normalizeRepeatRule(args.repeat_rule);
      if (normalizedRepeat && typeof normalizedRepeat === 'object' && normalizedRepeat.error) {
        return { error: normalizedRepeat.error };
      }
      const created = await createReminder(db, {
        userId,
        conversationId: ctx.conversationId || null,
        recipientPhone: origin.recipientPhone,
        recipientJid: origin.recipientJid,
        title: args.title,
        message: args.message || null,
        remindAtUtc: parsed.utcDatetime,
        timezone: parsed.timezone,
        repeatRule: normalizedRepeat,
        actionType: args.action_type || null,
        actionPayload: args.action_payload || null
      });
      if (created.error) {
        return { error: created.error };
      }

      const repLine = normalizedRepeat ? `\n🔁 Repeat: ${normalizedRepeat}` : '';
      const actLine = args.action_type === 'send_whatsapp' ? '\n📱 Action: will stage WhatsApp draft for your approval at fire time' : '';
      return {
        success: true,
        reminder_id: created.id,
        title: created.title,
        remind_at_utc: created.remindAtUtc,
        remind_at_ist: parsed.formattedIst,
        timezone: created.timezone,
        repeat_rule: normalizedRepeat,
        action_type: created.actionType || null,
        message: `✅ *Reminder Set*\n"${created.title}"\n🗓️ ${parsed.formattedIst}${repLine}${actLine}`
      };
    }

    if (action === 'list') {
      const res = await listActiveReminders(db, userId, ctx);
      if (res.error) return { error: res.error };
      return {
        success: true,
        count: res.reminders.length,
        reminders: res.reminders,
        message: formatRemindersListText(res.reminders)
      };
    }

    if (action === 'reschedule') {
      const res = await rescheduleReminder(db, userId, {
        reminderId: args.reminder_id || null,
        number: args.reminder_number || null,
        remindAt: args.remind_at || null,
        relativeMinutes: args.relative_minutes ?? null,
        timezone: args.timezone || DEFAULT_TIMEZONE,
        repeatRule: args.repeat_rule,
        nowMs,
        ctx
      });
      if (res.error) return { error: res.error };
      return {
        success: true,
        reminder_id: res.reminderId,
        title: res.title,
        remind_at_ist: res.formattedIst,
        message: `🗓️ *Reminder Rescheduled*\n"${res.title}" moved to ${res.formattedIst}.`
      };
    }

    if (action === 'stop_repeat') {
      const res = await cancelReminderByIdOrRef(db, userId, {
        reminderId: args.reminder_id || null,
        reference: args.reference || args.title || '',
        ctx
      });
      if (res.error) return { error: res.error };
      return {
        success: true,
        reminder_id: res.reminderId,
        message: `🛑 *Repeating Series Stopped*\n"${res.title || `#${res.reminderId}`}" has been cancelled.`
      };
    }

    if (action === 'cancel') {
      if (args.reminder_number && !args.reminder_id) {
        const res = await cancelReminderByNumber(db, userId, args.reminder_number, ctx);
        if (res.error) return { error: res.error };
        return {
          success: true,
          reminder_id: res.reminderId,
          cancelled_count: res.cancelledCount,
          message: `🗑️ *Reminder #${res.number} Cancelled*\n"${res.title}" (${res.formattedIst}) has been cancelled.`
        };
      }
      const res = await cancelReminderByIdOrRef(db, userId, {
        reminderId: args.reminder_id || null,
        reference: args.reference || args.title || '',
        ctx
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

    return { error: 'Unsupported reminder request. You can create, list, reschedule, cancel, or snooze a reminder.' };
  }
};
