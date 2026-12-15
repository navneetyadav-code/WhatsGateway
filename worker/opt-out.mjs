/**
 * Inbound Opt-Out / Opt-In Command Processor & Admin Exemption
 * ------------------------------------------------------------
 * Only exact `/stop` and `/start` (case-insensitive) toggle `recipient_suppressions`.
 * Plain words like "cancel", "stop", "start", "unsubscribe" have no suppression effect.
 * Owner/admin numbers (session.phone, users.phone, tools_config.admin_phones) are
 * never suppressed and are automatically self-healed if a stale suppression row exists.
 */

export const OPT_OUT_COMMANDS = ['/stop'];
export const OPT_IN_COMMANDS = ['/start'];

export const OPT_OUT_CONFIRMATION_TEXT =
  'You have been opted out. You will not receive further messages. Send /start anytime to enable messages again.';

export const OPT_IN_CONFIRMATION_TEXT =
  'Messages enabled again. Send /stop anytime to opt out.';

export const ADMIN_OPT_OUT_DENIED_TEXT =
  'Admin/owner numbers cannot be opted out.';

export function normalizePhoneDigits(value) {
  return String(value || '').replace(/[^\d]/g, '');
}

/**
 * Parses `tools_config.admin_phones` using the same shape supported across the codebase
 * (JSON string or object, array or comma-separated string).
 */
export function parseAdminPhones(toolsConfig) {
  let cfg = toolsConfig;
  if (typeof cfg === 'string') {
    try {
      cfg = JSON.parse(cfg || '{}');
    } catch {
      return [];
    }
  }
  const raw = cfg?.admin_phones;
  if (Array.isArray(raw)) {
    return raw.map((s) => normalizePhoneDigits(s)).filter(Boolean);
  }
  if (typeof raw === 'string' && raw.trim()) {
    return raw.split(',').map((s) => normalizePhoneDigits(s)).filter(Boolean);
  }
  return [];
}

/**
 * Matches two phone numbers by normalized digits, including 10-digit vs country-code variants
 * (e.g., 5550100123 vs +15550100123).
 */
export function isPhoneMatch(configured, incoming) {
  const a = normalizePhoneDigits(configured);
  const b = normalizePhoneDigits(incoming);
  if (a.length < 8 || b.length < 8) return false;
  if (a === b) return true;
  if (a.length === 10 && b.length > 10 && b.endsWith(a)) return true;
  if (b.length === 10 && a.length > 10 && a.endsWith(b)) return true;
  return false;
}

/**
 * Determines whether `senderPhone` belongs to the account owner or a configured admin.
 * Checks: session.phone, users.phone, ai_agent_settings.tools_config.admin_phones,
 * and optional ADMIN_WHITELIST_PHONES for userId === 1.
 */
export async function isOwnerOrAdminNumber({
  db,
  userId,
  sessionPhone,
  senderPhone,
  envAdminPhones = [],
}) {
  const senderDigits = normalizePhoneDigits(senderPhone);
  if (!senderDigits) return false;

  if (isPhoneMatch(sessionPhone, senderDigits)) {
    return true;
  }

  for (const envPhone of envAdminPhones) {
    if (isPhoneMatch(envPhone, senderDigits)) {
      return true;
    }
  }

  try {
    const [uRows] = await db.execute('SELECT phone FROM users WHERE id = ? LIMIT 1', [userId]);
    if (uRows?.[0]?.phone && isPhoneMatch(uRows[0].phone, senderDigits)) {
      return true;
    }
  } catch {
    // Non-fatal DB lookup failure
  }

  try {
    const [aiRows] = await db.execute(
      'SELECT tools_config FROM ai_agent_settings WHERE user_id = ? LIMIT 1',
      [userId]
    );
    const adminPhones = parseAdminPhones(aiRows?.[0]?.tools_config);
    if (adminPhones.some((p) => isPhoneMatch(p, senderDigits))) {
      return true;
    }
  } catch {
    // Non-fatal DB lookup failure
  }

  return false;
}

/**
 * Checks via a single indexed lookup whether a suppression row exists for this sender.
 */
export async function hasSuppressionRow({ db, userId, senderPhone }) {
  const senderDigits = normalizePhoneDigits(senderPhone);
  if (!senderDigits) return false;
  try {
    const [rows] = await db.execute(
      'SELECT 1 FROM recipient_suppressions WHERE user_id = ? AND (normalized_phone = ? OR phone = ?) LIMIT 1',
      [userId, senderDigits, senderPhone]
    );
    return Boolean(rows && rows.length > 0);
  } catch {
    return false;
  }
}

/**
 * Self-heals an owner/admin number that was previously suppressed in `recipient_suppressions`.
 */
export async function selfHealAdminSuppression({ db, logger, userId, senderPhone }) {
  const senderDigits = normalizePhoneDigits(senderPhone);
  if (!senderDigits) return false;

  try {
    const [delRes] = await db.execute(
      'DELETE FROM recipient_suppressions WHERE user_id = ? AND (normalized_phone = ? OR phone = ?)',
      [userId, senderDigits, senderPhone]
    );
    const healed = Number(delRes?.affectedRows || 0) > 0;
    if (healed) {
      await db.execute(
        'UPDATE contacts SET opt_in = 1 WHERE user_id = ? AND (phone = ? OR normalized_phone = ?)',
        [userId, senderPhone, senderDigits]
      );
      logger?.info?.({ userId, phone: senderDigits }, 'Self-healed stale suppression row for owner/admin number');
    }
    return healed;
  } catch (err) {
    logger?.warn?.({ err: err.message, userId }, 'Failed to self-heal admin suppression');
    return false;
  }
}

/**
 * Processes inbound `/stop` and `/start` commands.
 * Returns `{ handled: boolean, action: 'opt_out' | 'opt_in' | 'admin_exempt' | 'none' }`.
 */
export async function processInboundOptCommand({
  db,
  logger,
  userId,
  remoteJid,
  senderPhone,
  rawText,
  isOwnNumber,
  sendConfirmation,
}) {
  const normalizedCmd = String(rawText || '').trim().toLowerCase();
  const isOptOut = OPT_OUT_COMMANDS.includes(normalizedCmd);
  const isOptIn = OPT_IN_COMMANDS.includes(normalizedCmd);

  if (!isOptOut && !isOptIn) {
    return { handled: false, action: 'none' };
  }

  if (isOwnNumber) {
    if (isOptOut) {
      if (typeof sendConfirmation === 'function') {
        await sendConfirmation(ADMIN_OPT_OUT_DENIED_TEXT, { allowSuppressed: true });
      }
      return { handled: true, action: 'admin_exempt' };
    }
    return { handled: false, action: 'none' };
  }

  const senderDigits = normalizePhoneDigits(senderPhone);
  if (isOptOut) {
    if (senderDigits) {
      await db.execute(
        `INSERT INTO recipient_suppressions (user_id, phone, normalized_phone, reason, source)
         VALUES (?, ?, ?, 'opt_out', 'inbound_stop')
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), source = VALUES(source)`,
        [userId, senderDigits, senderDigits]
      );
      await db.execute(
        'UPDATE contacts SET opt_in = 0 WHERE user_id = ? AND (phone = ? OR normalized_phone = ?)',
        [userId, senderDigits, senderDigits]
      );
      await db.execute(
        `UPDATE message_queue
         SET status = 'cancelled', error_message = 'Recipient opted out via inbound keyword'
         WHERE user_id = ? AND status = 'queued' AND (recipient = ? OR normalized_recipient = ?)`,
        [userId, senderDigits, senderDigits]
      );
      if (typeof sendConfirmation === 'function') {
        await sendConfirmation(OPT_OUT_CONFIRMATION_TEXT, { allowSuppressed: true });
      }
    }
    return { handled: true, action: 'opt_out' };
  }

  // isOptIn === true
  let wasSuppressed = false;
  if (senderDigits) {
    const [delRes] = await db.execute(
      'DELETE FROM recipient_suppressions WHERE user_id = ? AND (normalized_phone = ? OR phone = ?)',
      [userId, senderDigits, senderDigits]
    );
    wasSuppressed = Number(delRes?.affectedRows || 0) > 0;
    await db.execute(
      'UPDATE contacts SET opt_in = 1 WHERE user_id = ? AND (phone = ? OR normalized_phone = ?)',
      [userId, senderDigits, senderDigits]
    );
    logger?.info?.({ userId, phone: senderDigits, wasSuppressed }, 'Processed inbound opt-in command');
  }

  if (wasSuppressed) {
    if (typeof sendConfirmation === 'function') {
      await sendConfirmation(OPT_IN_CONFIRMATION_TEXT, { allowSuppressed: false });
    }
    return { handled: true, action: 'opt_in' };
  }

  // Non-suppressed user sending /start: allow normal wakeup/chat flow
  return { handled: false, action: 'none' };
}

/**
 * High-level inbound gate:
 * - For `/stop` and `/start`: runs full owner/admin verification, self-heals if admin, and processes command.
 * - For normal non-keyword messages: runs only a single indexed `recipient_suppressions` lookup, and
 *   only if a suppression row exists does it verify owner/admin status and self-heal.
 */
export async function handleInboundOptAndSelfHeal({
  db,
  logger,
  userId,
  sessionPhone,
  remoteJid,
  senderPhone,
  rawText,
  envAdminPhones = [],
  sendConfirmation,
}) {
  const normalizedCmd = String(rawText || '').trim().toLowerCase();
  const isOptCommand =
    OPT_OUT_COMMANDS.includes(normalizedCmd) || OPT_IN_COMMANDS.includes(normalizedCmd);

  if (!isOptCommand) {
    const suppressed = await hasSuppressionRow({ db, userId, senderPhone });
    if (suppressed) {
      const isOwnNumber = await isOwnerOrAdminNumber({
        db,
        userId,
        sessionPhone,
        senderPhone,
        envAdminPhones,
      });
      if (isOwnNumber) {
        await selfHealAdminSuppression({ db, logger, userId, senderPhone });
      }
    }
    return { handled: false, action: 'none' };
  }

  const isOwnNumber = await isOwnerOrAdminNumber({
    db,
    userId,
    sessionPhone,
    senderPhone,
    envAdminPhones,
  });
  if (isOwnNumber) {
    await selfHealAdminSuppression({ db, logger, userId, senderPhone });
  }

  return await processInboundOptCommand({
    db,
    logger,
    userId,
    remoteJid,
    senderPhone,
    rawText: normalizedCmd,
    isOwnNumber,
    sendConfirmation,
  });
}
