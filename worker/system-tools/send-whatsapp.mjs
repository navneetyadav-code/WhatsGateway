import {
  searchContacts,
  getContactById,
  getContactByPhone,
  normalizePhone,
  normalizeDigits,
  maskPhoneNumber
} from '../contacts.mjs';
import { BOT_SUPERIOR_PRIORITY } from '../queue-priority.mjs';

/**
 * Ambiguity guard (2026-12-15 live bug): with two contacts named Shivam the
 * bot staged a draft directly because the LLM supplied a phone number (or an
 * over-specific full name) remembered from earlier context, skipping the
 * multiple-match check. An ambiguous contact must be asked about EVERY time;
 * context memory must never silently resolve it. Only two things count as the
 * user disambiguating: typing the number themselves in this message, or
 * picking from the candidate list (ctx.recipientExplicitlySelected, set by
 * the clarification handler). A persisted "always this one" preference does
 * not exist yet, so asking again is the safe side.
 */
function effectiveNameQuery(rawName, userText) {
  const name = String(rawName || '').trim();
  const text = String(userText || '').toLowerCase();
  if (!name || !text) return name;
  if (text.includes(name.toLowerCase())) return name;
  // LLM added specificity the user never said ("Shivam" -> "Shivam Kumar"):
  // fall back to the part the user actually said.
  const first = name.split(/\s+/)[0];
  if (first && first.toLowerCase() !== name.toLowerCase() && text.includes(first.toLowerCase())) {
    return first;
  }
  return name;
}

function ambiguousResult(rawName, message, matches) {
  return {
    ambiguous: true,
    skip_followup_llm: true,
    raw_name: rawName,
    message_text: message,
    error: `Multiple contacts match "${rawName}". Please specify which contact you want to message.`,
    candidates: matches.map((c, idx) => ({
      index: idx + 1,
      contact_id: c.id,
      name: c.name,
      phone_digits: c.phone_digits,
      phone_masked: c.phone_masked,
      opt_in: c.opt_in
    }))
  };
}

export const sendWhatsappTool = {
  tool_slug: 'send_whatsapp',
  agent_mode: 'personal',
  display_name: 'Send WhatsApp Message',
  category: 'system_tool',
  description: 'Sends a WhatsApp text message to a saved contact by name, phone, or notes (or explicit phone number). Polish the message text (grammar, spelling, capitalization) while preserving exact meaning, facts, names, dates, and numbers (never invent or censor the owner\'s intended meaning, even for casual/slang banter to their own contact). Draft message first and send after owner approval.',
  rbac_roles: ['admin'],
  requires_confirmation: true,
  supersedes_pending_action: true,
  skip_followup_llm_on_stage: true,
  skip_followup_llm_on_confirm: true,
  confirmation_prompt: 'Please review this WhatsApp message draft. Reply "Yes" / "Send" to send it, or "Cancel" to discard.',
  semantic_keywords: 'whatsapp message send contact text chat',
  timeout_ms: 10000,
  max_retries: 0,
  parameters_schema: {
    type: 'OBJECT',
    required: ['message'],
    properties: {
      recipient_name: {
        type: 'STRING',
        description: 'Saved contact name, phone digits, or note keyword to search for (e.g., "Rahul").'
      },
      phone: {
        type: 'STRING',
        description: 'Explicit recipient phone number with country code (only when contact is not saved, or the owner typed the number in this message). Never fill this from memory/context for a saved contact — pass recipient_name exactly as the owner said it so ambiguity can be checked.'
      },
      message: {
        type: 'STRING',
        description: 'Polished WhatsApp message text to send (fix grammar, spelling, and capitalization while preserving exact meaning, facts, names, dates, and numbers; never invent details).'
      }
    }
  },

  prepare: async (args = {}, ctx = {}) => {
    const userId = ctx?.userId;
    const db = ctx?.db;
    const message = String(args.message || '').trim();
    if (!userId || !db) {
      return { error: 'User and database context are required.' };
    }
    if (!message) {
      return { error: 'Message text is required.' };
    }

    const rawExplicitPhone = String(args.phone || args.recipient_phone || '').trim();
    const normalizedExplicit = rawExplicitPhone ? normalizePhone(rawExplicitPhone) : '';
    const explicitDigits = normalizeDigits(normalizedExplicit || rawExplicitPhone);
    if (explicitDigits.length >= 7) {
      const savedContact = await getContactByPhone(db, userId, explicitDigits);
      if (savedContact && !ctx.recipientExplicitlySelected) {
        const userDigits = normalizeDigits(ctx.userText || '');
        const last10 = explicitDigits.slice(-10);
        const userTypedPhone = userDigits.includes(explicitDigits)
          || (last10.length === 10 && userDigits.includes(last10));
        if (!userTypedPhone) {
          // No name supplied at all: the user identified nobody, so check
          // ambiguity at first-name level, not the saved full name.
          const query = effectiveNameQuery(
            args.recipient_name || savedContact.name.split(/\s+/)[0],
            ctx.userText
          );
          const matches = await searchContacts(db, userId, query, 10);
          const byQuery = matches.filter((c) => c.name.toLowerCase().includes(query.toLowerCase()));
          const exactDuplicates = matches.filter(
            (c) => c.name.toLowerCase() === savedContact.name.toLowerCase()
          );
          const candidates = byQuery.length > 1 ? byQuery : exactDuplicates;
          if (candidates.length > 1) {
            return ambiguousResult(query, message, candidates);
          }
        }
      }
      const masked = savedContact ? savedContact.phone_masked : maskPhoneNumber(explicitDigits);
      const displayName = String(args.recipient_name || (savedContact ? savedContact.name : masked)).trim();
      const optOutWarning = (savedContact && savedContact.opt_in === 0)
        ? '[WARNING: This contact has opted out (opt_in = 0)] '
        : '';
      const prepared = {
        ...(savedContact ? { contact_id: savedContact.id, opt_in: savedContact.opt_in } : {}),
        phone: savedContact ? savedContact.phone_digits : explicitDigits,
        recipient_name: displayName,
        masked_phone: masked,
        message
      };
      return {
        preparedArgs: prepared,
        previewSummary: `${optOutWarning}Send WhatsApp to ${displayName} (${masked}): "${message}"`,
        draftPreview: {
          recipient_name: displayName,
          phone_masked: masked,
          message
        }
      };
    }

    const rawName = effectiveNameQuery(args.recipient_name, ctx.userText);
    if (!rawName) {
      return { error: 'Please provide a contact name or phone number.' };
    }

    const matches = await searchContacts(db, userId, rawName, 10);

    if (!matches || matches.length === 0) {
      return {
        error: `No saved contact found matching "${rawName}". Please provide their phone number.`
      };
    }

    if (matches.length > 1) {
      return ambiguousResult(rawName, message, matches);
    }

    const match = matches[0];
    const resolvedPhone = match.phone_digits;
    if (resolvedPhone.length < 7) {
      return {
        error: `Saved contact "${match.name}" does not have a valid phone number. Please provide their phone number.`
      };
    }

    const optOutWarning = match.opt_in === 0
      ? '[WARNING: This contact has opted out (opt_in = 0)] '
      : '';

    return {
      preparedArgs: {
        contact_id: match.id,
        phone: resolvedPhone,
        recipient_name: match.name,
        masked_phone: match.phone_masked,
        opt_in: match.opt_in,
        message
      },
      previewSummary: `${optOutWarning}Send WhatsApp to ${match.name} (${match.phone_masked}): "${message}"`,
      draftPreview: {
        recipient_name: match.name,
        phone_masked: match.phone_masked,
        message
      }
    };
  },

  execute: async (args = {}, ctx = {}) => {
    const userId = ctx?.userId;
    const db = ctx?.db;
    const stagedPhone = normalizeDigits(args.phone || '');
    const message = String(args.message || '').trim();
    let recipientName = String(args.recipient_name || maskPhoneNumber(stagedPhone)).trim();

    if (!userId || !db) {
      return { error: 'User and database context are required.' };
    }
    if (stagedPhone.length < 7 || !message) {
      return { error: 'Bound recipient phone number and message text are required.' };
    }

    // Re-resolve contact_id at execution time so deleted or changed contacts fail closed
    if (args.contact_id !== undefined && args.contact_id !== null) {
      const freshContact = await getContactById(db, userId, args.contact_id);
      if (!freshContact) {
        return {
          error: 'Contact no longer exists or was deleted after staging. Aborting send.'
        };
      }
      if (freshContact.opt_in === 0 && Number(args.opt_in ?? 1) !== 0) {
        return {
          error: `Contact "${freshContact.name}" opted out after staging. Please re-stage the message to approve with the opt-out warning.`
        };
      }
      if (freshContact.phone_digits !== stagedPhone) {
        return {
          error: `Contact phone number for "${freshContact.name}" changed after staging. Please re-stage the message.`
        };
      }
      recipientName = freshContact.name || recipientName;
    }

    const jid = `${stagedPhone}@s.whatsapp.net`;
    if (typeof ctx.sendWhatsAppCallback === 'function') {
      await ctx.sendWhatsAppCallback(stagedPhone, message, recipientName);
      return {
        ok: true,
        sent: true,
        recipient_name: recipientName,
        phone_masked: maskPhoneNumber(stagedPhone),
        message
      };
    }

    const payload = JSON.stringify({
      source: 'ai_send_whatsapp_tool',
      type: 'text',
      recipient_name: recipientName
    });
    const [insertRes] = await db.execute(
      `INSERT INTO message_queue (user_id, api_key_id, recipient, normalized_recipient, message_type, body, payload, priority, status)
       VALUES (?, NULL, ?, ?, 'text', ?, ?, ?, 'queued')`,
      [userId, jid, stagedPhone, message, payload, BOT_SUPERIOR_PRIORITY]
    );
    const queueId = insertRes?.insertId ?? null;
    if (typeof ctx.triggerQueue === 'function') {
      ctx.triggerQueue(String(userId));
    }

    return {
      ok: true,
      queued: true,
      queue_id: queueId,
      recipient_name: recipientName,
      phone_masked: maskPhoneNumber(stagedPhone),
      message
    };
  }
};
