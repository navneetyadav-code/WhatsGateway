function maskPhoneNumber(phone) {
  const digits = String(phone || '').replace(/[^\d]/g, '');
  if (digits.length <= 4) return '****';
  if (digits.length <= 6) return `${digits.slice(0, 1)}***${digits.slice(-2)}`;
  return `${digits.slice(0, 2)}${'*'.repeat(digits.length - 6)}${digits.slice(-4)}`;
}

function normalizeDigits(phone) {
  return String(phone || '').replace(/[^\d]/g, '');
}

export const sendWhatsappTool = {
  tool_slug: 'send_whatsapp',
  agent_mode: 'personal',
  display_name: 'Send WhatsApp Message',
  category: 'system_tool',
  description: 'Sends a WhatsApp text message to a saved contact by name (or explicit phone number). Resolves the contact first and requires owner confirmation before sending.',
  rbac_roles: ['admin'],
  requires_confirmation: true,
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
        description: 'Saved contact name to search for (e.g., "Rahul").'
      },
      phone: {
        type: 'STRING',
        description: 'Explicit recipient phone number with country code (only when contact is not saved).'
      },
      message: {
        type: 'STRING',
        description: 'Exact WhatsApp message text to send.'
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

    const explicitDigits = normalizeDigits(args.phone || '');
    if (explicitDigits.length >= 7) {
      const masked = maskPhoneNumber(explicitDigits);
      const displayName = String(args.recipient_name || masked).trim();
      return {
        preparedArgs: {
          phone: explicitDigits,
          recipient_name: displayName,
          masked_phone: masked,
          message
        },
        previewSummary: `Send WhatsApp to ${displayName} (${masked}): "${message}"`
      };
    }

    const rawName = String(args.recipient_name || '').trim();
    if (!rawName) {
      return { error: 'Please provide a contact name or phone number.' };
    }

    const [rows] = await db.execute(
      `SELECT id, name, phone, normalized_phone
       FROM contacts
       WHERE user_id = ? AND LOWER(name) LIKE ?
       ORDER BY name ASC
       LIMIT 10`,
      [userId, `%${rawName.toLowerCase()}%`]
    );

    if (!rows || rows.length === 0) {
      return {
        error: `No saved contact found matching "${rawName}". Please provide their phone number.`
      };
    }

    if (rows.length > 1) {
      return {
        ambiguous: true,
        error: `Multiple contacts match "${rawName}". Please specify which contact you want to message.`,
        candidates: rows.map(r => ({
          name: r.name,
          phone_masked: maskPhoneNumber(r.normalized_phone || r.phone)
        }))
      };
    }

    const match = rows[0];
    const resolvedPhone = normalizeDigits(match.normalized_phone || match.phone);
    if (resolvedPhone.length < 7) {
      return {
        error: `Saved contact "${match.name}" does not have a valid phone number. Please provide their phone number.`
      };
    }

    const masked = maskPhoneNumber(resolvedPhone);
    return {
      preparedArgs: {
        phone: resolvedPhone,
        recipient_name: match.name,
        masked_phone: masked,
        message
      },
      previewSummary: `Send WhatsApp to ${match.name} (${masked}): "${message}"`
    };
  },

  execute: async (args = {}, ctx = {}) => {
    const userId = ctx?.userId;
    const db = ctx?.db;
    const phone = normalizeDigits(args.phone || '');
    const message = String(args.message || '').trim();
    const recipientName = String(args.recipient_name || maskPhoneNumber(phone)).trim();

    if (!userId || !db) {
      return { error: 'User and database context are required.' };
    }
    if (phone.length < 7 || !message) {
      return { error: 'Bound recipient phone number and message text are required.' };
    }

    const jid = `${phone}@s.whatsapp.net`;
    if (typeof ctx.sendWhatsAppCallback === 'function') {
      await ctx.sendWhatsAppCallback(phone, message, recipientName);
    } else {
      const payload = JSON.stringify({
        source: 'ai_send_whatsapp_tool',
        type: 'text',
        recipient_name: recipientName
      });
      await db.execute(
        `INSERT INTO message_queue (user_id, api_key_id, recipient, normalized_recipient, message_type, body, payload, priority, status)
         VALUES (?, NULL, ?, ?, 'text', ?, ?, 10, 'queued')`,
        [userId, jid, phone, message, payload]
      );
      if (typeof ctx.triggerQueue === 'function') {
        ctx.triggerQueue(String(userId));
      }
    }

    return {
      ok: true,
      sent: true,
      recipient_name: recipientName,
      phone_masked: maskPhoneNumber(phone),
      message
    };
  }
};
