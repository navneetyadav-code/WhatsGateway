import {
  searchContacts,
  getContactById,
  getContactByPhone,
  normalizePhone,
  normalizeDigits,
  maskPhoneNumber
} from '../contacts.mjs';

export const sendWhatsappTool = {
  tool_slug: 'send_whatsapp',
  agent_mode: 'personal',
  display_name: 'Send WhatsApp Message',
  category: 'system_tool',
  description: 'Sends a WhatsApp text message to a saved contact by name, phone, or notes (or explicit phone number). Call this directly with recipient_name when the user wants to message a named contact (it handles contact lookup and disambiguation automatically). Polish the message text (grammar, spelling, capitalization) while preserving exact meaning, facts, names, dates, and numbers (never invent details). Draft message first and send after approval.',
  rbac_roles: ['admin'],
  requires_confirmation: true,
  supersedes_pending_action: true,
  clarification_tool_slug: 'clarify_whatsapp_recipient',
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
        description: 'Explicit recipient phone number with country code (only when contact is not saved).'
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

    const rawExplicitPhone = String(args.phone || '').trim();
    const normalizedExplicit = rawExplicitPhone ? normalizePhone(rawExplicitPhone) : '';
    const explicitDigits = normalizeDigits(normalizedExplicit || rawExplicitPhone);
    if (explicitDigits.length >= 7) {
      const savedContact = await getContactByPhone(db, userId, explicitDigits);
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

    const rawName = String(args.recipient_name || '').trim();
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
       VALUES (?, NULL, ?, ?, 'text', ?, ?, 10, 'queued')`,
      [userId, jid, stagedPhone, message, payload]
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
