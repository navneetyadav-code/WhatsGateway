// Meta Cloud API -> Baileys message content builders (pure, unit-tested).

function headerContent(header) {
  if (!header || typeof header !== 'object') return undefined;
  const type = String(header.type || '').toLowerCase();
  if (type === 'text' && header.text) return { title: String(header.text) };
  if ((type === 'image' || type === 'video' || type === 'document') && header[type]?.link) {
    return { [type]: { url: String(header[type].link) } };
  }
  return undefined;
}

/** payload.interactive {kind: button|list|cta_url, body, footer, header, ...} */
export function buildInteractiveContent(interactive) {
  const body = String(interactive?.body || '');
  const footer = interactive?.footer ? String(interactive.footer) : undefined;
  const header = headerContent(interactive?.header);

  if (interactive?.kind === 'button') {
    return {
      replyButtons: {
        body,
        ...(footer ? { footer } : {}),
        ...(header ? { header } : {}),
        buttons: (interactive.buttons || []).slice(0, 3).map((b) => ({
          id: String(b.id),
          text: String(b.text).slice(0, 20),
        })),
      },
    };
  }
  if (interactive?.kind === 'list') {
    return {
      list: {
        body,
        ...(footer ? { footer } : {}),
        ...(header?.title ? { title: header.title } : {}),
        buttonText: String(interactive.button_text || 'Select').slice(0, 20),
        sections: (interactive.sections || []).map((s) => ({
          ...(s.title ? { title: String(s.title) } : {}),
          rows: (s.rows || []).map((r) => ({
            id: String(r.id),
            title: String(r.title).slice(0, 24),
            ...(r.description ? { description: String(r.description).slice(0, 72) } : {}),
          })),
        })),
      },
    };
  }
  if (interactive?.kind === 'cta_url') {
    return {
      interactive: {
        body,
        ...(footer ? { footer } : {}),
        ...(header ? { header } : {}),
        nativeFlow: {
          buttons: [{
            type: 'cta_url',
            text: String(interactive.display_text || 'Open').slice(0, 20),
            url: String(interactive.url),
          }],
        },
      },
    };
  }
  throw new Error(`Unsupported interactive kind: ${interactive?.kind}`);
}

export function buildLocationContent(location) {
  return {
    location: {
      degreesLatitude: Number(location.latitude),
      degreesLongitude: Number(location.longitude),
      ...(location.name ? { name: String(location.name) } : {}),
      ...(location.address ? { address: String(location.address) } : {}),
    },
  };
}

function vcardEscape(value) {
  return String(value ?? '').replace(/\\/g, '\\\\').replace(/\n/g, '\\n').replace(/,/g, '\\,').replace(/;/g, '\\;');
}

export function contactToVcard(contact) {
  const name = contact?.name || {};
  const formatted = name.formatted_name || [name.first_name, name.last_name].filter(Boolean).join(' ') || 'Contact';
  const lines = ['BEGIN:VCARD', 'VERSION:3.0', `FN:${vcardEscape(formatted)}`];
  if (name.first_name || name.last_name) {
    lines.push(`N:${vcardEscape(name.last_name || '')};${vcardEscape(name.first_name || '')};;;`);
  }
  if (contact?.org?.company) lines.push(`ORG:${vcardEscape(contact.org.company)}`);
  if (contact?.org?.title) lines.push(`TITLE:${vcardEscape(contact.org.title)}`);
  for (const phone of contact?.phones || []) {
    const number = String(phone.phone || '').replace(/[^\d+]/g, '');
    if (!number) continue;
    const waid = number.replace(/\D/g, '');
    const type = String(phone.type || 'CELL').toUpperCase();
    lines.push(`TEL;type=${type};waid=${waid}:${number.startsWith('+') ? number : '+' + waid}`);
  }
  for (const email of contact?.emails || []) {
    if (email.email) lines.push(`EMAIL;type=${String(email.type || 'HOME').toUpperCase()}:${vcardEscape(email.email)}`);
  }
  for (const url of contact?.urls || []) {
    if (url.url) lines.push(`URL:${vcardEscape(url.url)}`);
  }
  if (contact?.birthday) lines.push(`BDAY:${vcardEscape(contact.birthday)}`);
  lines.push('END:VCARD');
  return { displayName: formatted, vcard: lines.join('\n') };
}

export function buildContactsContent(contacts) {
  const list = (contacts || []).map(contactToVcard);
  return {
    contacts: {
      displayName: list[0]?.displayName,
      contacts: list,
    },
  };
}

export function buildReactionContent(reaction, recipientJid) {
  return {
    react: {
      key: {
        remoteJid: recipientJid,
        fromMe: false,
        id: String(reaction.message_id),
      },
      text: String(reaction.emoji ?? ''),
    },
  };
}

/**
 * Build Baileys content for a Meta payload, or return null when the payload
 * is a plain text/attachment send handled by the existing dispatch.
 */
export function buildMetaContent(payload, recipientJid) {
  if (payload?.interactive) return buildInteractiveContent(payload.interactive);
  if (payload?.location) return buildLocationContent(payload.location);
  if (payload?.contacts) return buildContactsContent(payload.contacts);
  if (payload?.reaction) return buildReactionContent(payload.reaction, recipientJid);
  return null;
}
