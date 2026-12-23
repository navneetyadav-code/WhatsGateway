import crypto from 'node:crypto';

// Meta WhatsApp Cloud API webhook shape builders (pure, unit-tested).
// Mirrors meta_webhook_payload() in src/lib/MetaApi.php.

export function metaWamid(providerId) {
  const id = String(providerId || '').trim();
  if (!id) return 'wamid.' + crypto.randomBytes(24).toString('base64');
  if (id.startsWith('wamid.')) return id;
  return 'wamid.' + Buffer.from(id).toString('base64');
}

export function metaPhoneNumberId(userId) {
  return String(100000000000000 + Number(userId || 0));
}

export function metaWabaId(userId) {
  return String(200000000000000 + Number(userId || 0));
}

const digits = (v) => String(v || '').replace(/\D/g, '');

/**
 * event: message.received|message.sent|message.delivered|message.read|message.failed
 * payload: gateway payload as emitted by worker call sites
 * meta: { user_id, display_phone_number }
 * Returns Meta payload object or null for unmappable events.
 */
export function buildMetaWebhookPayload(event, payload, meta) {
  const value = {
    messaging_product: 'whatsapp',
    metadata: {
      display_phone_number: String(meta?.display_phone_number || ''),
      phone_number_id: metaPhoneNumberId(meta?.user_id),
    },
  };

  if (event === 'message.received') {
    const msg = payload?.message || {};
    const from = digits(msg.from);
    const type = String(msg.type || 'text');
    const message = {
      from,
      id: metaWamid(msg.id),
      timestamp: String(Math.floor(Number(msg.timestamp || Date.now() / 1000))),
    };

    if (['image', 'video', 'audio', 'document', 'sticker'].includes(type)) {
      const media = msg.media || {};
      if (media.id) {
        message.type = type;
        message[type] = {
          id: String(media.id),
          ...(media.mimetype ? { mime_type: String(media.mimetype) } : {}),
          ...(media.sha256 ? { sha256: String(media.sha256) } : {}),
          ...(msg.caption ? { caption: String(msg.caption) } : {}),
          ...(media.fileName ? { filename: String(media.fileName) } : {}),
          ...(type === 'audio' ? { voice: Boolean(media.ptt) } : {}),
        };
      } else {
        message.type = 'text';
        message.text = { body: String(msg.caption || msg.text || `[${type}]`) };
      }
    } else if (type === 'location') {
      const media = msg.media || {};
      message.type = 'location';
      message.location = {
        latitude: media.latitude,
        longitude: media.longitude,
        ...(media.name ? { name: String(media.name) } : {}),
        ...(media.address ? { address: String(media.address) } : {}),
      };
    } else if (type === 'contact') {
      message.type = 'contacts';
      message.contacts = [{ name: { formatted_name: String(msg.text || 'Contact') } }];
    } else if (type === 'reaction') {
      message.type = 'reaction';
      message.reaction = {
        message_id: metaWamid(msg.media?.target_id),
        emoji: String(msg.text || ''),
      };
    } else if (type === 'button_reply') {
      message.type = 'interactive';
      message.interactive = {
        type: 'button_reply',
        button_reply: { id: String(msg.reply_id || msg.text || ''), title: String(msg.text || '') },
      };
    } else if (type === 'list_reply') {
      message.type = 'interactive';
      message.interactive = {
        type: 'list_reply',
        list_reply: {
          id: String(msg.reply_id || msg.text || ''),
          title: String(msg.text || ''),
          description: String(msg.reply_description || ''),
        },
      };
    } else {
      message.type = 'text';
      message.text = { body: String(msg.text || '') };
    }

    if (msg.quoted_id) {
      message.context = { from, id: metaWamid(msg.quoted_id) };
    }

    value.contacts = [{ profile: { name: String(msg.sender_name || '') }, wa_id: from }];
    value.messages = [message];
  } else if (['message.sent', 'message.delivered', 'message.read', 'message.failed'].includes(event)) {
    const statusMap = {
      'message.sent': 'sent',
      'message.delivered': 'delivered',
      'message.read': 'read',
      'message.failed': 'failed',
    };
    const tsRaw = payload?.delivered_at || payload?.read_at || payload?.occurred_at;
    const ts = tsRaw ? String(Math.floor(new Date(tsRaw).getTime() / 1000)) : String(Math.floor(Date.now() / 1000));
    const recipient = digits(payload?.to);
    const status = {
      id: metaWamid(payload?.provider_message_id),
      status: statusMap[event],
      timestamp: ts,
      recipient_id: recipient,
      conversation: {
        id: `wg_conv_${Number(meta?.user_id || 0)}_${recipient}`,
        origin: { type: 'utility' },
      },
      pricing: { billable: false, pricing_model: 'CBP', category: 'utility' },
    };
    if (event === 'message.failed') {
      status.errors = [{
        code: 131000,
        title: 'Message failed to send',
        message: String(payload?.error || 'Unknown error'),
        error_data: { details: String(payload?.error || '') },
      }];
    }
    value.statuses = [status];
  } else {
    return null;
  }

  return {
    object: 'whatsapp_business_account',
    entry: [{
      id: metaWabaId(meta?.user_id),
      changes: [{ field: 'messages', value }],
    }],
  };
}

/** Meta signature header value: sha256=HMAC-SHA256(secret, raw body). */
export function metaWebhookSignature(secret, rawBody) {
  return 'sha256=' + crypto.createHmac('sha256', String(secret)).update(String(rawBody)).digest('hex');
}
