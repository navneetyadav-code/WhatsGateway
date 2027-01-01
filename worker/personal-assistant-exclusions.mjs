// Personal-assistant exclusions are intentionally separate from global consent.
// Phone identifiers are full international numbers, never suffix matches.
const PHONE = /^[1-9]\d{7,14}$/;
const PN_JID = /^([1-9]\d{7,14})(?::\d+)?@s\.whatsapp\.net$/;
const LID_JID = /^(\d+)(?::\d+)?@lid$/;

export function assistantRecipientIdentity(remoteJid, resolvedPhone, alternateJid = '') {
  const jid = String(remoteJid || '');
  if (jid.endsWith('@g.us') || jid.endsWith('@broadcast') || jid.endsWith('@newsletter')) {
    return { direct: false, phone: null };
  }

  const resolved = String(resolvedPhone || '');
  const lid = LID_JID.exec(jid);
  const alternate = PN_JID.exec(String(alternateJid || ''));
  if (lid) {
    // A Baileys alternate PN is authoritative; its LID digits are NOT a phone.
    if (alternate) return { direct: true, phone: alternate[1] };
    return { direct: true, phone: PHONE.test(resolved) && resolved !== lid[1] ? resolved : null };
  }
  // A PN JID already contains the international number. A generic resolver
  // may prepend a local country code to a valid 10-digit international PN.
  const pn = PN_JID.exec(jid);
  if (pn) return { direct: true, phone: pn[1] };
  return { direct: true, phone: PHONE.test(resolved) ? resolved : (PHONE.test(jid) ? jid : null) };
}

/**
 * Read live state. If a direct WhatsApp identity cannot be resolved and an
 * exclusion exists, fail closed rather than risk replying to an excluded LID.
 * No cache: owner changes take effect without restarting the worker.
 * Database errors are intentionally propagated so callers cannot bypass policy.
 */
export async function isPersonalAssistantExcluded(db, userId, remoteJid, resolvedPhone, alternateJid = '') {
  const { direct, phone } = assistantRecipientIdentity(remoteJid, resolvedPhone, alternateJid);
  if (!direct) return false;

  const [rows] = await db.execute(
    `SELECT 1 AS excluded FROM personal_assistant_exclusions e
      JOIN users u ON u.id = e.user_id
      LEFT JOIN ai_agent_settings s ON s.user_id = e.user_id
      WHERE e.user_id = ?
        AND u.workspace_mode = 'personal'
        AND COALESCE(s.agent_mode, 'personal') = 'personal'
        AND (e.phone = ? OR ? IS NULL)
      LIMIT 1`,
    [userId, phone, phone]
  );
  return Number(rows?.[0]?.excluded) === 1;
}

/** Only gateway-generated automated replies, never manual/API/campaign sends. */
export function isAssistantReply(message, payload) {
  return message.api_key_id == null && !payload?.campaign_id &&
    (payload?.source === 'ai_assistant' || payload?.source === 'opt_out_confirmation');
}
