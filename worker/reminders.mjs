import crypto from 'node:crypto';
import { BOT_SUPERIOR_PRIORITY } from './queue-priority.mjs';
import { getPendingActionExpiresAt } from './pending-actions.mjs';
import { sendWhatsappTool } from './system-tools/send-whatsapp.mjs';
import { formatAmbiguousCandidatesMessage } from './pending-clarification.mjs';
import { formatDirectToolReply } from './llm-dispatcher.mjs';

export const DEFAULT_TIMEZONE = 'Asia/Calcutta';
export const MISSED_EXPIRE_MS = 24 * 60 * 60 * 1000;
export const DELAYED_NOTE_MS = 5 * 60 * 1000;
export const STALE_CLAIM_MS = 2 * 60 * 1000;
export const DEFAULT_SNOOZE_MINUTES = 10;
export const MAX_SNOOZE_MINUTES = 7 * 24 * 60;

const IST_TIMEZONES = new Set(['Asia/Calcutta', 'Asia/Kolkata']);

/**
 * Validates whether a string is a supported IANA timezone.
 */
export function isValidTimezone(tz) {
  if (!tz || typeof tz !== 'string') return false;
  try {
    Intl.DateTimeFormat('en-US', { timeZone: tz.trim() });
    return true;
  } catch {
    return false;
  }
}

/**
 * Formats a UTC millisecond timestamp into MySQL/TiDB UTC DATETIME ('YYYY-MM-DD HH:MM:SS').
 */
export function toMysqlUtcDatetime(ms) {
  const d = new Date(ms);
  const pad = (n) => String(n).padStart(2, '0');
  return `${d.getUTCFullYear()}-${pad(d.getUTCMonth() + 1)}-${pad(d.getUTCDate())} ` +
    `${pad(d.getUTCHours())}:${pad(d.getUTCMinutes())}:${pad(d.getUTCSeconds())}`;
}

/**
 * Parses a MySQL/TiDB DATETIME value (Date or 'YYYY-MM-DD HH:MM:SS' UTC string) into UTC ms.
 */
export function fromMysqlUtcDatetime(val) {
  if (val instanceof Date) return val.getTime();
  if (typeof val === 'number') return val;
  const s = String(val || '').trim();
  if (!s) return NaN;
  if (/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(\.\d+)?$/.test(s)) {
    return Date.parse(s.replace(' ', 'T') + 'Z');
  }
  return Date.parse(s);
}

/**
 * Computes the UTC offset in milliseconds for an IANA timezone at a given UTC timestamp.
 */
function getTimezoneOffsetMs(utcMs, timeZone) {
  const dtf = new Intl.DateTimeFormat('en-US', {
    timeZone,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hour12: false
  });
  const parts = {};
  for (const p of dtf.formatToParts(new Date(utcMs))) {
    if (p.type !== 'literal') parts[p.type] = p.value;
  }
  const hour = parts.hour === '24' ? '00' : parts.hour;
  const asUtc = Date.UTC(
    Number(parts.year),
    Number(parts.month) - 1,
    Number(parts.day),
    Number(hour),
    Number(parts.minute),
    Number(parts.second)
  );
  return asUtc - utcMs;
}

/**
 * Parses an ISO-like datetime string into UTC ms.
 * - Explicit offset ('Z', '+05:30', '-04:00') is respected directly.
 * - Naive local datetime ('YYYY-MM-DDTHH:mm(:ss)') is interpreted in `timezone` (default Asia/Calcutta).
 * - Rejects invalid or past timestamps (<= nowMs).
 */
export function parseRemindAt(input, timezone = DEFAULT_TIMEZONE, nowMs = Date.now()) {
  const tz = String(timezone || DEFAULT_TIMEZONE).trim() || DEFAULT_TIMEZONE;
  if (!isValidTimezone(tz)) {
    return { error: `Invalid timezone "${tz}". Use an IANA timezone like "Asia/Calcutta".` };
  }

  const raw = String(input || '').trim();
  if (!raw) {
    return { error: 'Reminder date/time (remind_at) is required.' };
  }

  let utcMs = NaN;
  const hasExplicitOffset = /(?:Z|[+-]\d{2}:?\d{2})$/i.test(raw);
  if (hasExplicitOffset) {
    utcMs = Date.parse(raw);
  } else {
    const m = raw.match(/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2}))?)?$/);
    if (m) {
      const year = Number(m[1]);
      const month = Number(m[2]);
      const day = Number(m[3]);
      const hour = Number(m[4] ?? 9);
      const minute = Number(m[5] ?? 0);
      const second = Number(m[6] ?? 0);
      if (month < 1 || month > 12 || day < 1 || day > 31 || hour > 23 || minute > 59 || second > 59) {
        return { error: `Invalid date/time "${raw}".` };
      }
      const wallUtc = Date.UTC(year, month - 1, day, hour, minute, second);
      const offset1 = getTimezoneOffsetMs(wallUtc, tz);
      const approxUtc = wallUtc - offset1;
      const offset2 = getTimezoneOffsetMs(approxUtc, tz);
      utcMs = wallUtc - offset2;
    } else {
      utcMs = Date.parse(raw);
    }
  }

  if (!Number.isFinite(utcMs)) {
    return { error: `Could not parse reminder date/time "${raw}". Provide an ISO-8601 datetime.` };
  }

  if (utcMs <= nowMs) {
    return { error: `Reminder time (${formatDateTimeIST(utcMs, tz)}) must be in the future.` };
  }

  return {
    utcMs,
    utcDatetime: toMysqlUtcDatetime(utcMs),
    timezone: tz,
    formattedIst: formatDateTimeIST(utcMs, tz)
  };
}

const WEEKDAY_NAMES = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];
const WEEKDAY_ALIASES = new Map([
  ['sun', 0], ['sunday', 0],
  ['mon', 1], ['monday', 1],
  ['tue', 2], ['tues', 2], ['tuesday', 2],
  ['wed', 3], ['wednesday', 3],
  ['thu', 4], ['thur', 4], ['thurs', 4], ['thursday', 4],
  ['fri', 5], ['friday', 5],
  ['sat', 6], ['saturday', 6]
]);

/**
 * Normalizes and validates a repeat rule.
 * Supported: daily, weekdays, weekly, weekly:<sun..sat>, monthly, monthly:<1..31>, or null/none.
 * Returns normalized string, null (for none), or { error }.
 */
export function normalizeRepeatRule(rawRule) {
  if (rawRule === null || rawRule === undefined) return null;
  const raw = String(rawRule).trim().toLowerCase();
  if (!raw || raw === 'none' || raw === 'off' || raw === 'once') return null;

  if (raw === 'daily' || raw === 'everyday' || raw === 'every day' || raw === 'roz') {
    return 'daily';
  }
  if (raw === 'weekdays' || raw === 'weekday' || raw === 'mon-fri' || raw === 'workdays') {
    return 'weekdays';
  }
  if (raw === 'weekly' || raw === 'every week') {
    return 'weekly';
  }
  if (raw.startsWith('weekly:')) {
    const dayStr = raw.slice(7).trim();
    const idx = WEEKDAY_ALIASES.get(dayStr);
    if (idx === undefined) {
      return { error: `Invalid weekly repeat day "${dayStr}". Use mon..sun.` };
    }
    return `weekly:${WEEKDAY_NAMES[idx]}`;
  }
  if (raw === 'monthly' || raw === 'every month') {
    return 'monthly';
  }
  if (raw.startsWith('monthly:')) {
    const dom = Number(raw.slice(8).trim());
    if (!Number.isInteger(dom) || dom < 1 || dom > 31) {
      return { error: 'Monthly repeat day must be between 1 and 31.' };
    }
    return `monthly:${dom}`;
  }

  return { error: `Unsupported repeat rule "${rawRule}". Use "daily", "weekdays", "weekly", "weekly:mon".."weekly:sun", or "monthly".` };
}

function daysInMonth(year, month1Based) {
  return new Date(Date.UTC(year, month1Based, 0)).getUTCDate();
}

function getWallClockParts(utcMs, timeZone = DEFAULT_TIMEZONE) {
  const tz = isValidTimezone(timeZone) ? timeZone : DEFAULT_TIMEZONE;
  const dtf = new Intl.DateTimeFormat('en-US', {
    timeZone: tz,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    weekday: 'short',
    hour12: false
  });
  const parts = {};
  for (const p of dtf.formatToParts(new Date(utcMs))) {
    if (p.type !== 'literal') parts[p.type] = p.value;
  }
  const hour = parts.hour === '24' ? 0 : Number(parts.hour);
  const weekdayIdx = WEEKDAY_ALIASES.get(String(parts.weekday || '').toLowerCase()) ?? 0;
  return {
    year: Number(parts.year),
    month: Number(parts.month),
    day: Number(parts.day),
    hour,
    minute: Number(parts.minute),
    second: Number(parts.second),
    weekday: weekdayIdx
  };
}

function wallClockToUtcMs({ year, month, day, hour, minute, second }, timeZone = DEFAULT_TIMEZONE) {
  const tz = isValidTimezone(timeZone) ? timeZone : DEFAULT_TIMEZONE;
  const wallUtc = Date.UTC(year, month - 1, day, hour, minute, second);
  const offset1 = getTimezoneOffsetMs(wallUtc, tz);
  const approxUtc = wallUtc - offset1;
  const offset2 = getTimezoneOffsetMs(approxUtc, tz);
  return wallUtc - offset2;
}

/**
 * Computes the next strictly-future occurrence (> nowMs) for a repeating reminder,
 * preserving local wall-clock time in `timezone` and handling month-end/leap/year boundaries.
 */
export function computeNextOccurrenceUtc(currentRemindAt, repeatRule, timezone = DEFAULT_TIMEZONE, nowMs = Date.now()) {
  const normalized = normalizeRepeatRule(repeatRule);
  if (!normalized || typeof normalized === 'object') return null;

  const baseMs = fromMysqlUtcDatetime(currentRemindAt);
  if (!Number.isFinite(baseMs)) return null;

  const tz = isValidTimezone(timezone) ? timezone : DEFAULT_TIMEZONE;
  const baseParts = getWallClockParts(baseMs, tz);
  let { year, month, day } = baseParts;
  const { hour, minute, second } = baseParts;

  const targetMonthlyDom = normalized.startsWith('monthly:')
    ? Number(normalized.slice(8))
    : baseParts.day;
  const targetWeeklyDay = normalized.startsWith('weekly:')
    ? WEEKDAY_ALIASES.get(normalized.slice(7))
    : null;

  const addDaysToWall = (deltaDays) => {
    const d = new Date(Date.UTC(year, month - 1, day + deltaDays));
    year = d.getUTCFullYear();
    month = d.getUTCMonth() + 1;
    day = d.getUTCDate();
  };

  for (let i = 0; i < 2000; i++) {
    if (normalized === 'daily') {
      addDaysToWall(1);
    } else if (normalized === 'weekdays') {
      addDaysToWall(1);
      const wd = new Date(Date.UTC(year, month - 1, day)).getUTCDay();
      if (wd === 0 || wd === 6) continue;
    } else if (normalized === 'weekly') {
      addDaysToWall(7);
    } else if (normalized.startsWith('weekly:')) {
      addDaysToWall(1);
      const wd = new Date(Date.UTC(year, month - 1, day)).getUTCDay();
      if (wd !== targetWeeklyDay) continue;
    } else if (normalized === 'monthly' || normalized.startsWith('monthly:')) {
      month += 1;
      if (month > 12) {
        month = 1;
        year += 1;
      }
      day = Math.min(targetMonthlyDom, daysInMonth(year, month));
    }

    const candidateMs = wallClockToUtcMs({ year, month, day, hour, minute, second }, tz);
    if (candidateMs > nowMs) {
      return {
        utcMs: candidateMs,
        utcDatetime: toMysqlUtcDatetime(candidateMs),
        formattedIst: formatDateTimeIST(candidateMs, tz)
      };
    }
  }

  return null;
}

/**
 * Formats a UTC ms timestamp or Date into a human-readable IST (or specified timezone) string.
 */
export function formatDateTimeIST(msOrDate, timezone = DEFAULT_TIMEZONE) {
  const ms = fromMysqlUtcDatetime(msOrDate);
  if (!Number.isFinite(ms)) return String(msOrDate || '');
  const tz = isValidTimezone(timezone) ? timezone : DEFAULT_TIMEZONE;
  const formatted = new Intl.DateTimeFormat('en-IN', {
    timeZone: tz,
    weekday: 'short',
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: 'numeric',
    minute: '2-digit',
    hour12: true
  }).format(new Date(ms));

  if (IST_TIMEZONES.has(tz)) {
    return `${formatted} IST`;
  }
  return `${formatted} (${tz})`;
}

/**
 * Normalizes digits-only phone and validates minimum length.
 */
export function normalizePhoneDigits(phone) {
  const digits = String(phone || '').replace(/[^\d]/g, '');
  return digits.length >= 8 ? digits : '';
}

/**
 * Resolves the owner's WhatsApp phone digits from context or users table.
 */
export async function resolveOwnerPhone(db, userId, ctx = {}) {
  const fromCaller = normalizePhoneDigits(ctx.callerPhone);
  // Real E.164 phone numbers are <= 13 digits; 14+ digit values are typically WhatsApp LIDs.
  if (fromCaller && fromCaller.length <= 13) return fromCaller;

  if (Array.isArray(ctx.ownerNotifyPhones)) {
    for (const p of ctx.ownerNotifyPhones) {
      const digits = normalizePhoneDigits(p);
      if (digits && digits.length <= 13) return digits;
    }
  }

  if (db && userId) {
    const [rows] = await db.execute('SELECT phone FROM users WHERE id = ? LIMIT 1', [userId]);
    if (rows && rows[0]?.phone) {
      const digits = normalizePhoneDigits(rows[0].phone);
      if (digits) return digits;
    }
  }
  return fromCaller || '';
}

/**
 * Resolves the originating sender recipient ({ recipientJid, recipientPhone }) for a new reminder.
 * - Preserves @lid JIDs without fabricating a phone number.
 * - Preserves the exact originating phone/@s.whatsapp.net JID when present.
 * - Falls back to ownerNotifyPhones / users.phone only when no originating sender is available.
 */
export async function resolveOriginRecipient(db, userId, ctx = {}) {
  const rawJid = String(ctx.callerJid || '').trim();
  const callerDigits = normalizePhoneDigits(ctx.callerPhone);
  const validCallerPhone = (callerDigits && callerDigits.length <= 13) ? callerDigits : '';

  if (rawJid) {
    if (rawJid.endsWith('@g.us')) {
      return { error: 'Reminders cannot be targeted to group chats.' };
    }
    if (rawJid.endsWith('@lid')) {
      return {
        recipientJid: rawJid,
        recipientPhone: validCallerPhone
      };
    }
    const jidPhone = normalizePhoneDigits(rawJid.replace(/@.*$/, ''));
    const phone = validCallerPhone || (jidPhone.length <= 13 ? jidPhone : '');
    const normalizedJid = rawJid.includes('@') ? rawJid : (phone ? `${phone}@s.whatsapp.net` : '');
    if (normalizedJid) {
      return {
        recipientJid: normalizedJid,
        recipientPhone: phone
      };
    }
  }

  if (validCallerPhone) {
    return {
      recipientJid: `${validCallerPhone}@s.whatsapp.net`,
      recipientPhone: validCallerPhone
    };
  }

  const fallbackPhone = await resolveOwnerPhone(db, userId, ctx);
  if (fallbackPhone) {
    return {
      recipientJid: `${fallbackPhone}@s.whatsapp.net`,
      recipientPhone: fallbackPhone
    };
  }
  return { recipientJid: '', recipientPhone: '' };
}

/**
 * Creates a pending reminder in the database.
 */
export async function createReminder(db, {
  userId,
  conversationId = null,
  recipientPhone = '',
  recipientJid = null,
  title,
  message = null,
  remindAtUtc,
  timezone = DEFAULT_TIMEZONE,
  repeatRule = null,
  actionType = null,
  actionPayload = null
}) {
  const cleanTitle = String(title || '').trim().slice(0, 255);
  if (!cleanTitle) {
    return { error: 'Reminder title is required.' };
  }
  const phone = normalizePhoneDigits(recipientPhone);
  const jid = recipientJid ? String(recipientJid).trim() : (phone ? `${phone}@s.whatsapp.net` : null);
  if (!jid && !phone) {
    return { error: 'Originating WhatsApp recipient is required to deliver reminders.' };
  }

  const serializedActionPayload = actionPayload
    ? (typeof actionPayload === 'string' ? actionPayload : JSON.stringify(actionPayload))
    : null;

  const [res] = await db.execute(
    `INSERT INTO ai_reminders
     (user_id, conversation_id, recipient_phone, recipient_jid, title, message, remind_at, timezone, repeat_rule, action_type, action_payload, status)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')`,
    [
      userId,
      conversationId || null,
      phone,
      jid,
      cleanTitle,
      message ? String(message).trim() : null,
      remindAtUtc,
      timezone || DEFAULT_TIMEZONE,
      repeatRule ? String(repeatRule).trim().slice(0, 64) : null,
      actionType ? String(actionType).trim().slice(0, 32) : null,
      serializedActionPayload
    ]
  );

  return {
    id: res.insertId,
    title: cleanTitle,
    remindAtUtc,
    timezone: timezone || DEFAULT_TIMEZONE,
    recipientJid: jid,
    recipientPhone: phone,
    actionType: actionType || null
  };
}

/**
 * Builds SQL origin filter clause & params so list/cancel/reschedule stay isolated
 * to the originating chat (recipient_jid / recipient_phone).
 */
export function buildOriginFilter({ recipientJid = '', recipientPhone = '' } = {}) {
  const jid = String(recipientJid || '').trim();
  const phone = normalizePhoneDigits(recipientPhone);
  if (jid && phone && phone.length <= 13) {
    return {
      clause: 'AND (recipient_jid = ? OR (recipient_jid IS NULL AND recipient_phone = ?))',
      params: [jid, phone]
    };
  }
  if (jid) {
    return { clause: 'AND recipient_jid = ?', params: [jid] };
  }
  if (phone && phone.length <= 13) {
    return { clause: 'AND recipient_phone = ?', params: [phone] };
  }
  return { clause: '', params: [] };
}

/**
 * Lists active (pending/snoozed) reminders for the user & originating chat, ordered by remind_at ASC.
 */
export async function listActiveReminders(db, userId, ctx = {}) {
  if (!db || !userId) return { error: 'User and database context are required.' };
  const origin = await resolveOriginRecipient(db, userId, ctx);
  if (origin.error) return { error: origin.error };

  const { clause, params: originParams } = buildOriginFilter(origin);
  const [rows] = await db.execute(
    `SELECT id, title, message, remind_at, timezone, repeat_rule, status, recipient_jid, recipient_phone
     FROM ai_reminders
     WHERE user_id = ? AND status IN ('pending', 'snoozed') ${clause}
     ORDER BY remind_at ASC, id ASC
     LIMIT 25`,
    [userId, ...originParams]
  );

  const reminders = (rows || []).map((r, idx) => ({
    number: idx + 1,
    id: r.id,
    title: r.title,
    message: r.message || null,
    remind_at: r.remind_at,
    timezone: r.timezone || DEFAULT_TIMEZONE,
    repeat_rule: r.repeat_rule || null,
    formattedIst: formatDateTimeIST(r.remind_at, r.timezone || DEFAULT_TIMEZONE),
    status: r.status
  }));

  return { reminders };
}

/**
 * Formats a numbered list of active reminders in IST for WhatsApp.
 */
export function formatRemindersListText(reminders = []) {
  if (!Array.isArray(reminders) || reminders.length === 0) {
    return '📭 *No Active Reminders*\nYou have no pending reminders in this chat.';
  }
  const lines = reminders.map(r => {
    const rep = r.repeat_rule ? ` _(${r.repeat_rule})_` : '';
    return `${r.number}. *${r.title}* — ${r.formattedIst}${rep}`;
  });
  return `📋 *Your Reminders*\n${lines.join('\n')}\n\nReply *"cancel 1"* to cancel, or ask to reschedule any number.`;
}

/**
 * Cancels an active reminder by its 1-based number in the user's originating-chat list.
 */
export async function cancelReminderByNumber(db, userId, number, ctx = {}) {
  const num = Number(number);
  if (!Number.isInteger(num) || num < 1) {
    return { error: 'Please provide a valid reminder number (1 or higher).' };
  }

  const listRes = await listActiveReminders(db, userId, ctx);
  if (listRes.error) return { error: listRes.error };
  const reminders = listRes.reminders || [];
  if (reminders.length === 0) {
    return { error: 'You have no active reminders to cancel.' };
  }

  const target = reminders.find(r => r.number === num);
  if (!target) {
    return { error: `Reminder #${num} not found. You have ${reminders.length} active reminder(s).` };
  }

  const [upd] = await db.execute(
    `UPDATE ai_reminders
     SET status = 'cancelled', claim_token = NULL
     WHERE id = ? AND user_id = ? AND status IN ('pending', 'snoozed')`,
    [target.id, userId]
  );
  if (!upd || upd.affectedRows === 0) {
    return { error: `Reminder #${num} ("${target.title}") was already processed.` };
  }

  return {
    cancelled: true,
    cancelledCount: 1,
    number: num,
    reminderId: target.id,
    title: target.title,
    formattedIst: target.formattedIst
  };
}

/**
 * Parses a relative time offset in English/Hinglish (e.g. "10 min baad", "aadha ghanta aage",
 * "1 ghanta pehle", "+10m", "-1h"). Returns signed integer minutes or null.
 */
export function parseRelativeOffsetMinutes(text) {
  const raw = String(text || '').trim().toLowerCase().replace(/[.!?]+$/g, '').trim();
  if (!raw) return null;

  // Shorthand like "+10m", "-1h", "+30min"
  const shortMatch = raw.match(/^([+-])\s*(\d+)\s*(m|min|mins|minute|minutes|h|hr|hrs|hour|hours)$/i);
  if (shortMatch) {
    const sign = shortMatch[1] === '-' ? -1 : 1;
    const val = Number(shortMatch[2]);
    if (!Number.isFinite(val) || val <= 0) return null;
    const mins = shortMatch[3].startsWith('h') ? val * 60 : val;
    return sign * mins;
  }

  const isBackward = /\b(pehle|pahle|before|earlier|back|prepone)\b/i.test(raw);
  const isForward = /\b(baad|bad|aage|later|after|ahead|postpone|delay)\b/i.test(raw);
  if (!isBackward && !isForward) return null;
  const sign = isBackward ? -1 : 1;

  if (/\b(aadha|adha|half(?:\s+an)?)\s*(?:ghanta|ghante|hour|hours|hr)\b/i.test(raw)) {
    return sign * 30;
  }

  const numMatch = raw.match(/(\d+)\s*(m|min|mins|minute|minutes|minat|h|hr|hrs|hour|hours|ghanta|ghante)\b/i);
  if (!numMatch) return null;
  const val = Number(numMatch[1]);
  if (!Number.isFinite(val) || val <= 0) return null;
  const unit = numMatch[2].toLowerCase();
  const isHour = unit.startsWith('h') || unit.startsWith('ghant');
  return sign * (isHour ? val * 60 : val);
}

/**
 * Parses a relative reschedule chat command (e.g. "Isko 10 min baad kr do",
 * "2 ko aadha ghanta aage kar do", "1 ghanta pehle kar do").
 * Explicitly ignores creation phrases like "remind me in 10 minutes".
 */
export function parseRelativeRescheduleCommand(text) {
  const raw = String(text || '').trim();
  if (!raw) return null;
  if (/\bremind(?:\s+me)?\b|\byaad\s+dil/i.test(raw)) return null;

  const hasRescheduleCue = /\b(isko|isey|is\s+ko|this|it|time|badal|shift|move|reschedule|prepone|postpone|kar\s*do|kr\s*do|krdo|kardo|kar\s*de|kr\s*de)\b/i.test(raw)
    || /^[+-]\s*\d+\s*[mh]/i.test(raw);
  if (!hasRescheduleCue) return null;

  const offsetMinutes = parseRelativeOffsetMinutes(raw);
  if (offsetMinutes === null) return null;

  const numMatch = raw.match(/^(?:reminder\s+)?#?(\d+)\s*(?:ko|number|wala|waale)?\b/i)
    || raw.match(/\breminder\s+#?(\d+)\b/i);
  const targetNumber = numMatch ? Number(numMatch[1]) : null;

  return {
    targetNumber: (Number.isInteger(targetNumber) && targetNumber >= 1) ? targetNumber : null,
    offsetMinutes
  };
}

/**
 * Computes the new UTC timestamp when shifting a reminder by `offsetMinutes`.
 * - For active pending reminders with remind_at in the future: shifts relative to original remind_at.
 * - For already-fired ('sent'), 'snoozed', or past remind_at: shifts relative to `nowMs`.
 * - Rejects results in the past (<= nowMs) with a clear English/Hinglish message.
 */
export function computeRelativeRescheduleMs(target, offsetMinutes, nowMs = Date.now()) {
  const tz = target?.timezone || DEFAULT_TIMEZONE;
  const originalMs = fromMysqlUtcDatetime(target?.remind_at);
  const baseMs = (target?.status === 'pending' && Number.isFinite(originalMs) && originalMs > nowMs)
    ? originalMs
    : nowMs;
  const newMs = baseMs + Number(offsetMinutes) * 60_000;
  if (!Number.isFinite(newMs) || newMs <= nowMs) {
    return {
      error: `Naya time (${formatDateTimeIST(newMs, tz)}) past mein ja raha hai — please future ka time dein (jaise "10 min baad").`
    };
  }
  return {
    utcMs: newMs,
    utcDatetime: toMysqlUtcDatetime(newMs),
    timezone: tz,
    formattedIst: formatDateTimeIST(newMs, tz)
  };
}

/**
 * Reschedules an active reminder by ID (or number + origin) to a new future time.
 */
export async function rescheduleReminder(db, userId, {
  reminderId = null,
  number = null,
  remindAt = null,
  relativeMinutes = null,
  timezone = DEFAULT_TIMEZONE,
  repeatRule = undefined,
  nowMs = Date.now(),
  ctx = {}
} = {}) {
  if (!db || !userId) return { error: 'User and database context are required.' };

  let normalizedRepeat = undefined;
  if (repeatRule !== undefined) {
    normalizedRepeat = normalizeRepeatRule(repeatRule);
    if (normalizedRepeat && typeof normalizedRepeat === 'object' && normalizedRepeat.error) {
      return { error: normalizedRepeat.error };
    }
  }

  const origin = await resolveOriginRecipient(db, userId, ctx);
  if (origin.error) return { error: origin.error };
  const { clause, params: originParams } = buildOriginFilter(origin);

  let target = null;
  if (reminderId) {
    const [rows] = await db.execute(
      `SELECT id, title, remind_at, timezone, status, repeat_rule, action_type, action_payload
       FROM ai_reminders
       WHERE id = ? AND user_id = ? AND status IN ('pending', 'snoozed', 'sent') ${clause}
       LIMIT 1`,
      [Number(reminderId), userId, ...originParams]
    );
    target = rows?.[0] || null;
    if (!target) {
      return { error: `No active reminder found with ID #${reminderId}.` };
    }
  } else if (number !== null && number !== undefined) {
    const num = Number(number);
    if (!Number.isInteger(num) || num < 1) {
      return { error: 'Please provide a valid reminder number (1 or higher).' };
    }
    const listRes = await listActiveReminders(db, userId, ctx);
    if (listRes.error) return { error: listRes.error };
    target = (listRes.reminders || []).find(r => r.number === num) || null;
    if (!target) {
      return { error: `Reminder #${num} not found.` };
    }
  } else {
    return { error: 'Please specify which reminder to reschedule (number or ID).' };
  }

  // If a repeating reminder already fired ('sent') and spawned its next 'pending' occurrence,
  // update that active occurrence in place so rescheduling never resurrects a duplicate series.
  if (target.status === 'sent' && target.repeat_rule) {
    const [activeSeriesRows] = await db.execute(
      `SELECT id, title, remind_at, timezone, status, repeat_rule, action_type, action_payload
       FROM ai_reminders
       WHERE user_id = ? AND title = ? AND repeat_rule = ? AND status IN ('pending', 'snoozed') ${clause}
       ORDER BY id DESC LIMIT 1`,
      [userId, target.title, target.repeat_rule, ...originParams]
    );
    if (activeSeriesRows?.[0]) {
      target = activeSeriesRows[0];
    }
  }

  const tz = String(timezone || target.timezone || DEFAULT_TIMEZONE).trim() || DEFAULT_TIMEZONE;
  const relMins = Number.isFinite(Number(relativeMinutes)) && relativeMinutes !== null && relativeMinutes !== ''
    ? Number(relativeMinutes)
    : parseRelativeOffsetMinutes(remindAt);

  let parsed;
  if (relMins !== null) {
    parsed = computeRelativeRescheduleMs({ ...target, timezone: tz }, relMins, nowMs);
  } else {
    parsed = parseRemindAt(remindAt, tz, nowMs);
  }
  if (parsed.error) return { error: parsed.error };

  const repeatSql = normalizedRepeat !== undefined ? ', repeat_rule = ?' : '';
  const repeatParams = normalizedRepeat !== undefined ? [normalizedRepeat] : [];
  const [upd] = await db.execute(
    `UPDATE ai_reminders
     SET remind_at = ?, timezone = ?, status = 'pending', claim_token = NULL, claimed_at = NULL, sent_at = NULL${repeatSql}
     WHERE id = ? AND user_id = ? AND status IN ('pending', 'snoozed', 'sent') ${clause}`,
    [parsed.utcDatetime, parsed.timezone, ...repeatParams, target.id, userId, ...originParams]
  );
  if (!upd || upd.affectedRows === 0) {
    return { error: `Reminder "${target.title}" could not be rescheduled (already processed).` };
  }

  return {
    rescheduled: true,
    reminderId: target.id,
    title: target.title,
    remindAtUtc: parsed.utcDatetime,
    formattedIst: parsed.formattedIst,
    repeatRule: normalizedRepeat !== undefined ? normalizedRepeat : (target.repeat_rule || null),
    actionType: target.action_type || null
  };
}

/**
 * Cancels a pending/snoozed reminder by explicit ID or title reference (scoped to user_id & origin).
 */
export async function cancelReminderByIdOrRef(db, userId, { reminderId = null, reference = '', ctx = {} } = {}) {
  if (!db || !userId) return { error: 'User and database context are required.' };

  if (reminderId) {
    const [res] = await db.execute(
      `UPDATE ai_reminders
       SET status = 'cancelled', claim_token = NULL
       WHERE id = ? AND user_id = ? AND status IN ('pending', 'snoozed')`,
      [Number(reminderId), userId]
    );
    if (!res || res.affectedRows === 0) {
      return { error: `No active pending reminder found with ID #${reminderId}.` };
    }
    return { cancelled: true, cancelledCount: res.affectedRows, reminderId: Number(reminderId) };
  }

  const ref = String(reference || '').trim();
  if (!ref) {
    return { error: 'Please specify which reminder to cancel (ID or title keywords).' };
  }

  const origin = await resolveOriginRecipient(db, userId, ctx);
  if (origin.error) return { error: origin.error };
  const { clause, params: originParams } = buildOriginFilter(origin);

  const [matches] = await db.execute(
    `SELECT id, title, remind_at, timezone
     FROM ai_reminders
     WHERE user_id = ? AND status IN ('pending', 'snoozed') ${clause} AND LOWER(title) LIKE ?
     ORDER BY remind_at ASC
     LIMIT 5`,
    [userId, ...originParams, `%${ref.toLowerCase()}%`]
  );

  if (!matches || matches.length === 0) {
    return { error: `No active pending reminder found matching "${ref}".` };
  }

  const target = matches[0];
  const [upd] = await db.execute(
    `UPDATE ai_reminders
     SET status = 'cancelled', claim_token = NULL
     WHERE id = ? AND user_id = ? AND status IN ('pending', 'snoozed')`,
    [target.id, userId]
  );

  if (!upd || upd.affectedRows === 0) {
    return { error: `Reminder "${target.title}" could not be cancelled (already processed).` };
  }

  return {
    cancelled: true,
    cancelledCount: 1,
    reminderId: target.id,
    title: target.title,
    formattedIst: formatDateTimeIST(target.remind_at, target.timezone || DEFAULT_TIMEZONE)
  };
}

/**
 * Snoozes a reminder by `minutes` from `nowMs`, resetting status to 'pending' and sent_at to NULL.
 */
export async function snoozeReminder(db, userId, { reminderId = null, minutes = DEFAULT_SNOOZE_MINUTES, nowMs = Date.now() } = {}) {
  if (!db || !userId) return { error: 'User and database context are required.' };

  const mins = Math.max(1, Math.min(MAX_SNOOZE_MINUTES, Number(minutes) || DEFAULT_SNOOZE_MINUTES));
  let target = null;

  if (reminderId) {
    const [rows] = await db.execute(
      `SELECT id, title, timezone, status
       FROM ai_reminders
       WHERE id = ? AND user_id = ? AND status IN ('sent', 'pending', 'snoozed')
       LIMIT 1`,
      [Number(reminderId), userId]
    );
    target = rows?.[0] || null;
  } else {
    const sixHoursAgoUtc = toMysqlUtcDatetime(nowMs - 6 * 60 * 60 * 1000);
    const [rows] = await db.execute(
      `SELECT id, title, timezone, status
       FROM ai_reminders
       WHERE user_id = ? AND status = 'sent' AND sent_at >= ?
       ORDER BY sent_at DESC, id DESC
       LIMIT 1`,
      [userId, sixHoursAgoUtc]
    );
    target = rows?.[0] || null;
  }

  if (!target) {
    return { error: 'No recent reminder found to snooze.' };
  }

  const nextMs = nowMs + mins * 60 * 1000;
  const nextUtc = toMysqlUtcDatetime(nextMs);
  const tz = target.timezone || DEFAULT_TIMEZONE;

  const [upd] = await db.execute(
    `UPDATE ai_reminders
     SET status = 'pending',
         remind_at = ?,
         sent_at = NULL,
         claim_token = NULL,
         claimed_at = NULL,
         repeat_rule = NULL,
         snooze_count = snooze_count + 1
     WHERE id = ? AND user_id = ?`,
    [nextUtc, target.id, userId]
  );

  if (!upd || upd.affectedRows === 0) {
    return { error: 'Failed to snooze reminder.' };
  }

  return {
    snoozed: true,
    reminderId: target.id,
    title: target.title,
    minutes: mins,
    remindAtUtc: nextUtc,
    formattedIst: formatDateTimeIST(nextMs, tz)
  };
}

/**
 * Stages a send_whatsapp draft (or contact clarification) in ai_pending_actions when an
 * action-linked reminder fires. NEVER auto-sends to the contact; 100% LLM-free.
 */
export async function stageActionReminderOnFire(db, row, nowMs = Date.now()) {
  const baseHeader = (() => {
    const scheduledMs = fromMysqlUtcDatetime(row.remind_at);
    const tz = row.timezone || DEFAULT_TIMEZONE;
    const isDelayed = Number.isFinite(scheduledMs) && (nowMs - scheduledMs) > DELAYED_NOTE_MS;
    const lines = [
      isDelayed ? '⏰ *Reminder (Delayed)*' : '⏰ *Reminder*',
      `*${row.title}*`
    ];
    if (isDelayed) {
      lines.push(`_Scheduled for ${formatDateTimeIST(scheduledMs, tz)}_`);
    }
    return lines.join('\n');
  })();

  let payload = {};
  try {
    payload = typeof row.action_payload === 'string'
      ? JSON.parse(row.action_payload || '{}')
      : (row.action_payload || {});
  } catch {
    payload = {};
  }

  if (row.action_type !== 'send_whatsapp') {
    return formatFiredReminderText(row, nowMs);
  }

  const convId = row.conversation_id || 0;
  const prep = await sendWhatsappTool.prepare(payload, {
    userId: row.user_id,
    db,
    agentMode: 'personal',
    callerRole: 'admin',
    conversationId: convId
  });

  if (prep?.ambiguous && Array.isArray(prep.candidates) && prep.candidates.length > 1) {
    const clarCode = `ACT-${crypto.randomBytes(3).toString('hex').toUpperCase()}`;
    const expiresAt = getPendingActionExpiresAt(nowMs);
    await db.execute(
      `UPDATE ai_pending_actions
       SET status = 'cancelled', updated_at = NOW()
       WHERE user_id = ? AND conversation_id = ? AND status = 'pending'`,
      [row.user_id, convId]
    );
    await db.execute(
      `INSERT INTO ai_pending_actions
       (user_id, conversation_id, action_code, tool_slug, tool_arguments, preview_summary, status, expires_at)
       VALUES (?, ?, ?, 'clarify_whatsapp_recipient', ?, ?, 'pending', ?)`,
      [
        row.user_id,
        convId,
        clarCode,
        JSON.stringify({
          raw_name: prep.raw_name,
          message: prep.message_text,
          agent_mode: 'personal',
          candidates: prep.candidates
        }),
        prep.error || `Select recipient for "${prep.raw_name}"`,
        expiresAt
      ]
    );
    return `${baseHeader}\n\n${formatAmbiguousCandidatesMessage(prep.raw_name, prep.candidates)}`;
  }

  if (prep?.error || !prep?.preparedArgs) {
    return `${baseHeader}\n\n⚠️ Could not stage WhatsApp draft: ${prep?.error || 'Invalid action payload.'}`;
  }

  const actionCode = `ACT-${crypto.randomBytes(3).toString('hex').toUpperCase()}`;
  const expiresAt = getPendingActionExpiresAt(nowMs);
  await db.execute(
    `UPDATE ai_pending_actions
     SET status = 'cancelled', updated_at = NOW()
     WHERE user_id = ? AND conversation_id = ? AND status = 'pending'`,
    [row.user_id, convId]
  );
  await db.execute(
    `INSERT INTO ai_pending_actions
     (user_id, conversation_id, action_code, tool_slug, tool_arguments, preview_summary, status, expires_at)
     VALUES (?, ?, ?, 'send_whatsapp', ?, ?, 'pending', ?)`,
    [
      row.user_id,
      convId,
      actionCode,
      JSON.stringify(prep.preparedArgs),
      prep.previewSummary,
      expiresAt
    ]
  );

  const draftText = formatDirectToolReply({
    staged: true,
    requires_confirmation: true,
    action_code: actionCode,
    summary: prep.previewSummary,
    draft: prep.draftPreview,
    skip_followup_llm: true,
    prompt: sendWhatsappTool.confirmation_prompt
  });

  return `${baseHeader}\n\n${draftText || `${prep.previewSummary}\n\n${sendWhatsappTool.confirmation_prompt}`}`;
}

/**
 * Formats the outbound WhatsApp text for a fired reminder.
 */
export function formatFiredReminderText(reminder, nowMs = Date.now()) {
  const scheduledMs = fromMysqlUtcDatetime(reminder.remind_at);
  const tz = reminder.timezone || DEFAULT_TIMEZONE;
  const delayedByMs = Number.isFinite(scheduledMs) ? (nowMs - scheduledMs) : 0;
  const isDelayed = delayedByMs > DELAYED_NOTE_MS;

  const lines = [
    isDelayed ? '⏰ *Reminder (Delayed)*' : '⏰ *Reminder*',
    `*${reminder.title}*`
  ];
  if (reminder.message && String(reminder.message).trim() && String(reminder.message).trim() !== reminder.title) {
    lines.push(String(reminder.message).trim());
  }
  if (isDelayed) {
    lines.push(`_Scheduled for ${formatDateTimeIST(scheduledMs, tz)}_`);
  }
  lines.push('');
  lines.push('Reply *"snooze 10m"* to snooze or *"cancel"* to dismiss.');
  return lines.join('\n');
}

/**
 * Polls due reminders, claims each atomically, enqueues priority-10 WhatsApp delivery,
 * and marks sent exactly once. Recovers stale 'processing' claims on restart.
 */
export async function processDueReminders({
  db,
  triggerQueue = () => {},
  nowMs = Date.now(),
  logger = console,
  instanceId = null
} = {}) {
  if (!db) return { claimed: 0, sent: 0, expired: 0, recovered: 0 };

  const nowUtc = toMysqlUtcDatetime(nowMs);
  const staleBeforeUtc = toMysqlUtcDatetime(nowMs - STALE_CLAIM_MS);

  // 1. Restart / crash recovery: reclaim stale 'processing' rows that never completed send
  let recovered = 0;
  try {
    const [recRes] = await db.execute(
      `UPDATE ai_reminders
       SET status = 'pending', claim_token = NULL, claimed_at = NULL
       WHERE status = 'processing' AND sent_at IS NULL AND claimed_at < ?`,
      [staleBeforeUtc]
    );
    recovered = Number(recRes?.affectedRows || 0);
  } catch (err) {
    logger.warn?.({ err: err.message }, '[Reminders] Failed stale claim recovery');
  }

  // 2. Fetch candidate due reminders
  const [dueRows] = await db.execute(
    `SELECT * FROM ai_reminders
     WHERE status = 'pending' AND remind_at <= ?
     ORDER BY remind_at ASC
     LIMIT 20`,
    [nowUtc]
  );

  if (!dueRows || dueRows.length === 0) {
    return { claimed: 0, sent: 0, expired: 0, recovered };
  }

  let claimed = 0;
  let sent = 0;
  let expired = 0;
  const triggeredUsers = new Set();

  for (const row of dueRows) {
    const claimToken = `${instanceId || 'worker'}-${crypto.randomUUID()}`;
    const [claimRes] = await db.execute(
      `UPDATE ai_reminders
       SET status = 'processing', claim_token = ?, claimed_at = ?
       WHERE id = ? AND status = 'pending' AND sent_at IS NULL`,
      [claimToken, nowUtc, row.id]
    );

    if (!claimRes || claimRes.affectedRows !== 1) {
      continue;
    }
    claimed++;

    const scheduledMs = fromMysqlUtcDatetime(row.remind_at);
    if (Number.isFinite(scheduledMs) && (nowMs - scheduledMs) > MISSED_EXPIRE_MS) {
      await db.execute(
        `UPDATE ai_reminders
         SET status = 'expired', claim_token = NULL, error_message = ?
         WHERE id = ? AND claim_token = ?`,
        ['Missed by more than 24 hours during downtime', row.id, claimToken]
      );
      if (row.repeat_rule) {
        const nextOcc = computeNextOccurrenceUtc(row.remind_at, row.repeat_rule, row.timezone || DEFAULT_TIMEZONE, nowMs);
        if (nextOcc) {
          await createReminder(db, {
            userId: row.user_id,
            conversationId: row.conversation_id || null,
            recipientPhone: row.recipient_phone || '',
            recipientJid: row.recipient_jid || null,
            title: row.title,
            message: row.message || null,
            remindAtUtc: nextOcc.utcDatetime,
            timezone: row.timezone || DEFAULT_TIMEZONE,
            repeatRule: row.repeat_rule,
            actionType: row.action_type || null,
            actionPayload: row.action_payload || null
          });
        }
      }
      expired++;
      continue;
    }

    const storedJid = String(row.recipient_jid || '').trim();
    const storedPhone = normalizePhoneDigits(row.recipient_phone);
    let recipientJid = '';
    let normalizedRecipient = '';

    if (storedJid) {
      recipientJid = storedJid;
      normalizedRecipient = (storedPhone && storedPhone.length <= 13)
        ? storedPhone
        : storedJid.replace(/@.*$/, '');
    } else if (storedPhone && storedPhone.length <= 13) {
      recipientJid = `${storedPhone}@s.whatsapp.net`;
      normalizedRecipient = storedPhone;
    } else {
      // Fallback only for legacy rows with no stored originating recipient
      const fallbackPhone = await resolveOwnerPhone(db, row.user_id);
      if (fallbackPhone) {
        recipientJid = `${fallbackPhone}@s.whatsapp.net`;
        normalizedRecipient = fallbackPhone;
      }
    }

    if (!recipientJid) {
      await db.execute(
        `UPDATE ai_reminders
         SET status = 'failed', claim_token = NULL, error_message = ?
         WHERE id = ? AND claim_token = ?`,
        ['No WhatsApp recipient configured', row.id, claimToken]
      );
      continue;
    }

    const body = row.action_type
      ? await stageActionReminderOnFire(db, row, nowMs)
      : formatFiredReminderText(row, nowMs);
    const payload = JSON.stringify({
      source: 'reminder',
      reminder_id: row.id,
      conversation_id: row.conversation_id || null,
      type: 'text'
    });

    // Flaw 22: Atomically enqueue WhatsApp message and mark reminder 'sent' in a single transaction when supported
    let sentUpd;
    const conn = typeof db.getConnection === 'function' ? await db.getConnection() : null;
    if (conn && typeof conn.beginTransaction === 'function') {
      try {
        await conn.beginTransaction();
        await conn.execute(
          `INSERT INTO message_queue
           (user_id, api_key_id, recipient, normalized_recipient, message_type, body, payload, priority, status, available_at)
           VALUES (?, NULL, ?, ?, 'text', ?, ?, ?, 'queued', NOW())`,
          [row.user_id, recipientJid, normalizedRecipient, body, payload, BOT_SUPERIOR_PRIORITY]
        );
        [sentUpd] = await conn.execute(
          `UPDATE ai_reminders
           SET status = 'sent', sent_at = ?, claim_token = NULL
           WHERE id = ? AND claim_token = ? AND status = 'processing'`,
          [nowUtc, row.id, claimToken]
        );
        if (!sentUpd || sentUpd.affectedRows !== 1) {
          await conn.rollback();
          continue;
        }
        await conn.commit();
      } catch (txErr) {
        await conn.rollback().catch(() => {});
        throw txErr;
      } finally {
        if (typeof conn.release === 'function') conn.release();
      }
    } else {
      await db.execute(
        `INSERT INTO message_queue
         (user_id, api_key_id, recipient, normalized_recipient, message_type, body, payload, priority, status, available_at)
         VALUES (?, NULL, ?, ?, 'text', ?, ?, ?, 'queued', NOW())`,
        [row.user_id, recipientJid, normalizedRecipient, body, payload, BOT_SUPERIOR_PRIORITY]
      );
      [sentUpd] = await db.execute(
        `UPDATE ai_reminders
         SET status = 'sent', sent_at = ?, claim_token = NULL
         WHERE id = ? AND claim_token = ? AND status = 'processing'`,
        [nowUtc, row.id, claimToken]
      );
    }

    if (sentUpd && sentUpd.affectedRows === 1 && row.repeat_rule) {
      const nextOcc = computeNextOccurrenceUtc(row.remind_at, row.repeat_rule, row.timezone || DEFAULT_TIMEZONE, nowMs);
      if (nextOcc) {
        await createReminder(db, {
          userId: row.user_id,
          conversationId: row.conversation_id || null,
          recipientPhone: row.recipient_phone || '',
          recipientJid: row.recipient_jid || null,
          title: row.title,
          message: row.message || null,
          remindAtUtc: nextOcc.utcDatetime,
          timezone: row.timezone || DEFAULT_TIMEZONE,
          repeatRule: row.repeat_rule,
          actionType: row.action_type || null,
          actionPayload: row.action_payload || null
        });
      }
    }

    sent++;
    triggeredUsers.add(String(row.user_id));
  }

  for (const uid of triggeredUsers) {
    try {
      triggerQueue(uid);
    } catch (_) {}
  }

  return { claimed, sent, expired, recovered };
}

/**
 * Parses a snooze duration string like "10m", "15 min", "1h", "2 hours", or bare "snooze".
 * Returns minutes or null if not a snooze command.
 */
export function parseSnoozeCommand(text) {
  const trimmed = String(text || '').trim().toLowerCase().replace(/[.!?]+$/g, '');
  if (trimmed === 'snooze') return DEFAULT_SNOOZE_MINUTES;
  const m = trimmed.match(/^snooze\s+(\d+)\s*(m|min|mins|minute|minutes|h|hr|hrs|hour|hours)?$/i);
  if (!m) return null;
  const value = Number(m[1]);
  if (!Number.isFinite(value) || value <= 0) return null;
  const unit = (m[2] || 'm').toLowerCase();
  return unit.startsWith('h') ? value * 60 : value;
}

/**
 * Matches deterministic list-reminders commands in English & Hinglish.
 */
export function isListRemindersCommand(text) {
  const lower = String(text || '').trim().toLowerCase().replace(/[.!?]+$/g, '').trim();
  return /^(list( my)? reminders?|show( my)? reminders?|my reminders?|reminders list|reminder list|mere reminders?( dikhao| batao)?|reminders? dikhao)$/i.test(lower);
}

/**
 * Parses deterministic cancel-by-number commands in English & Hinglish (e.g. "cancel 2", "cancel #2", "2 wala cancel karo").
 * Returns 1-based integer or null.
 */
export function parseCancelNumberCommand(text) {
  const lower = String(text || '').trim().toLowerCase().replace(/[.!?]+$/g, '').trim();
  let m = lower.match(/^(?:cancel|delete|remove)\s+(?:reminder\s+)?#?(\d+)$/i);
  if (!m) {
    m = lower.match(/^(?:reminder\s+)?#?(\d+)\s+(?:wala\s+|number\s+)?(?:cancel|delete|remove)(?:\s+karo|\s+krdo|\s+kar\s+do)?$/i);
  }
  if (!m) return null;
  const num = Number(m[1]);
  return Number.isInteger(num) && num >= 1 ? num : null;
}

/**
 * Deterministic chat command handler for replying "snooze 10m", "cancel", "list my reminders",
 * or "cancel 2" in Personal mode.
 * Enforces Personal mode + Admin caller isolation and yields to any active pendingAction.
 */
export async function handleReminderChatCommand({
  db,
  userId,
  conversationId = 0,
  activeAgentMode,
  isAdminCaller,
  pendingAction,
  consolidatedText,
  callerJid = null,
  callerPhone = null,
  nowMs = Date.now()
} = {}) {
  if (!db || !userId || activeAgentMode !== 'personal' || !isAdminCaller) {
    return { handled: false };
  }
  if (pendingAction && pendingAction.status === 'pending') {
    return { handled: false };
  }

  const trimmed = String(consolidatedText || '').trim();
  if (!trimmed) return { handled: false };

  const originCtx = { callerJid, callerPhone };

  const relCmd = parseRelativeRescheduleCommand(trimmed);
  if (relCmd) {
    let target = null;
    if (relCmd.targetNumber !== null) {
      const listRes = await listActiveReminders(db, userId, originCtx);
      if (listRes.error) return { handled: true, replyText: `⚠️ ${listRes.error}` };
      target = (listRes.reminders || []).find(r => r.number === relCmd.targetNumber) || null;
      if (!target) {
        return { handled: true, replyText: `⚠️ Reminder #${relCmd.targetNumber} not found in this chat.` };
      }
    } else {
      const origin = await resolveOriginRecipient(db, userId, originCtx);
      if (origin.error) return { handled: true, replyText: `⚠️ ${origin.error}` };
      const { clause, params: originParams } = buildOriginFilter(origin);
      const [activeRows] = await db.execute(
        `SELECT id, title, remind_at, timezone, status
         FROM ai_reminders
         WHERE user_id = ? AND status IN ('pending', 'snoozed') ${clause}
         ORDER BY id DESC LIMIT 1`,
        [userId, ...originParams]
      );
      target = activeRows?.[0] || null;
      if (!target) {
        const sixHoursAgoUtc = toMysqlUtcDatetime(nowMs - 6 * 60 * 60 * 1000);
        const [sentRows] = await db.execute(
          `SELECT id, title, remind_at, timezone, status
           FROM ai_reminders
           WHERE user_id = ? AND status = 'sent' AND sent_at >= ? ${clause}
           ORDER BY sent_at DESC, id DESC LIMIT 1`,
          [userId, sixHoursAgoUtc, ...originParams]
        );
        target = sentRows?.[0] || null;
      }
      if (!target) {
        return { handled: true, replyText: '⚠️ No active or recent reminder found in this chat to reschedule.' };
      }
    }

    const computed = computeRelativeRescheduleMs(target, relCmd.offsetMinutes, nowMs);
    if (computed.error) {
      return { handled: true, replyText: `⚠️ ${computed.error}` };
    }

    const convId = conversationId || 0;
    const actionCode = `ACT-${crypto.randomBytes(3).toString('hex').toUpperCase()}`;
    const expiresAt = getPendingActionExpiresAt(nowMs);
    const previewSummary = `Reschedule reminder "${target.title}" to ${computed.formattedIst}`;
    const stagedArgs = {
      action: 'reschedule',
      reminder_id: target.id,
      remind_at: new Date(computed.utcMs).toISOString(),
      timezone: computed.timezone
    };

    await db.execute(
      `UPDATE ai_pending_actions
       SET status = 'cancelled', updated_at = NOW()
       WHERE user_id = ? AND conversation_id = ? AND status = 'pending'`,
      [userId, convId]
    );
    await db.execute(
      `INSERT INTO ai_pending_actions
       (user_id, conversation_id, action_code, tool_slug, tool_arguments, preview_summary, status, expires_at)
       VALUES (?, ?, ?, 'reminders', ?, ?, 'pending', ?)`,
      [userId, convId, actionCode, JSON.stringify(stagedArgs), previewSummary, expiresAt]
    );

    const directReply = formatDirectToolReply({
      staged: true,
      requires_confirmation: true,
      action_code: actionCode,
      summary: previewSummary,
      draft: { reminder_id: target.id, title: target.title, remind_at_ist: computed.formattedIst },
      skip_followup_llm: true,
      prompt: 'Please review this reminder. Reply "Yes" to confirm, or "Cancel" to discard.'
    });
    return {
      handled: true,
      replyText: directReply || `${previewSummary}\n\nPlease review this reminder. Reply "Yes" to confirm, or "Cancel" to discard.`
    };
  }

  if (isListRemindersCommand(trimmed)) {
    const res = await listActiveReminders(db, userId, originCtx);
    if (res.error) return { handled: true, replyText: res.error };
    return {
      handled: true,
      replyText: formatRemindersListText(res.reminders)
    };
  }

  const cancelNum = parseCancelNumberCommand(trimmed);
  if (cancelNum !== null) {
    const res = await cancelReminderByNumber(db, userId, cancelNum, originCtx);
    if (res.error) return { handled: true, replyText: `⚠️ ${res.error}` };
    return {
      handled: true,
      replyText: `🗑️ *Reminder #${res.number} Cancelled*\n"${res.title}" (${res.formattedIst}) has been cancelled.`
    };
  }

  const snoozeMinutes = parseSnoozeCommand(trimmed);
  if (snoozeMinutes !== null) {
    const res = await snoozeReminder(db, userId, { minutes: snoozeMinutes, nowMs });
    if (res.error) {
      return { handled: false };
    }
    return {
      handled: true,
      replyText: `😴 *Snoozed*\n"${res.title}" rescheduled for ${res.formattedIst}.`
    };
  }

  const lower = trimmed.toLowerCase().replace(/[.!?]+$/g, '');
  if (/^(cancel|dismiss|stop reminder|cancel reminder)$/i.test(lower)) {
    const thirtyMinsAgoUtc = toMysqlUtcDatetime(nowMs - 30 * 60 * 1000);
    const [recentSent] = await db.execute(
      `SELECT id, title FROM ai_reminders
       WHERE user_id = ? AND status = 'sent' AND sent_at >= ?
       ORDER BY sent_at DESC, id DESC LIMIT 1`,
      [userId, thirtyMinsAgoUtc]
    );
    if (recentSent && recentSent.length > 0) {
      const target = recentSent[0];
      await db.execute(
        `UPDATE ai_reminders SET status = 'cancelled', claim_token = NULL WHERE id = ? AND user_id = ?`,
        [target.id, userId]
      );
      return {
        handled: true,
        replyText: `🗑️ *Reminder Dismissed*\n"${target.title}" has been dismissed.`
      };
    }
  }

  return { handled: false };
}

/**
 * Starts the background reminder polling loop in the worker.
 */
export function startReminderScheduler({
  db,
  triggerUserQueue = () => {},
  logger = console,
  pollMs = 15000
} = {}) {
  let running = false;
  const instanceId = `w-${process.pid}`;

  const tick = async () => {
    if (running) return;
    running = true;
    try {
      const stats = await processDueReminders({
        db,
        triggerQueue: triggerUserQueue,
        logger,
        instanceId
      });
      if (stats.sent > 0 || stats.recovered > 0 || stats.expired > 0) {
        logger.info?.(stats, '[Reminders] Scheduler tick processed reminders');
      }
    } catch (err) {
      logger.error?.({ err: err.message }, '[Reminders] Scheduler tick error');
    } finally {
      running = false;
    }
  };

  const startupTimer = setTimeout(tick, 2000);
  const interval = setInterval(tick, pollMs);
  logger.info?.({ pollMs, instanceId }, '[Reminders] Scheduler started');

  return {
    tick,
    stop: () => {
      clearTimeout(startupTimer);
      clearInterval(interval);
    }
  };
}
