/**
 * Inbound AI Context Loader & Owner Pacing Guard
 * ----------------------------------------------
 * Parallelizes independent user_id-scoped DB reads for inbound WhatsApp AI turns
 * and enforces server-side mode+role verification for owner queue pacing bypass.
 */

import { BOT_SUPERIOR_PRIORITY } from './queue-priority.mjs';
import { cleanupPendingActions } from './pending-actions.mjs';
import { structuredConsole } from './structured-log.mjs';

export async function lookupCallerRole(db, userId, senderPhone) {
  const cleanPhone = String(senderPhone || '').replace(/\D/g, '');
  const last10 = cleanPhone.length >= 10 ? cleanPhone.slice(-10) : null;
  const suffixClause = last10 !== null
    ? ' OR (CHAR_LENGTH(normalized_phone) >= 10 AND RIGHT(normalized_phone, 10) = ?)'
    : '';
  const suffixParams = last10 !== null ? [last10] : [];
  const [custRows] = await db.execute(
    `SELECT id FROM contacts WHERE user_id = ? AND (phone = ? OR normalized_phone = ?${suffixClause}) LIMIT 1`,
    [userId, senderPhone, senderPhone, ...suffixParams]
  );
  return (custRows && custRows.length > 0) ? 'customer' : 'guest';
}

export async function loadInboundAiContext({
  db,
  userId,
  conversationId,
  senderPhone,
  consolidatedText,
  isPersonalMode,
  isAdminCaller,
  loadUserTools,
  loadUserFacts,
  getRelevantTrainingExamples,
  resolveCallerRole = null,
  toolsConfigRaw = undefined
}) {
  // Customer Support is removed: tool scoping is always personal. The
  // inbound handler only reaches this loader for an active personal agent;
  // a non-personal agent never auto-replies.
  const activeAgentMode = 'personal';

  const pendingActionPromise = (async () => {
    try {
      await cleanupPendingActions(db, userId, conversationId);
      const [actionRows] = await db.execute(
        `SELECT id, action_code, tool_slug, tool_arguments, preview_summary, status, created_at
         FROM ai_pending_actions
         WHERE user_id = ? AND conversation_id = ? AND status = 'pending' AND expires_at > NOW()
         ORDER BY id DESC LIMIT 1`,
        [userId, conversationId]
      );
      if (!actionRows || actionRows.length === 0) return null;
      const row = { ...actionRows[0], has_intervening_turn: false };
      if (row.created_at) {
        try {
          const [msgRows] = await db.execute(
            `SELECT id FROM chat_messages
             WHERE conversation_id = ? AND sender_type = 'bot'
               AND created_at > DATE_ADD(?, INTERVAL 3 SECOND)
             LIMIT 1`,
            [conversationId, row.created_at]
          );
          if (msgRows && msgRows.length > 0) {
            row.has_intervening_turn = true;
          }
        } catch {
          // non-fatal on mock DBs
        }
      }
      return row;
    } catch (actionErr) {
      structuredConsole.warn('[Server] Failed to query pending actions:', actionErr.message);
      return null;
    }
  })();

  const [
    pendingAction,
    allUserTools,
    userFacts,
    relevantTrainingExamples,
    callerRole
  ] = await Promise.all([
    pendingActionPromise,
    // Pass the already-loaded tools_config through so loadUserTools does
    // not re-SELECT ai_agent_settings for the same row this turn.
    loadUserTools(userId, db, activeAgentMode, toolsConfigRaw),
    loadUserFacts(db, userId, senderPhone, consolidatedText, { contactOnly: !isAdminCaller }),
    isAdminCaller
      ? getRelevantTrainingExamples(db, userId, consolidatedText, 2)
      : Promise.resolve([]),
    typeof resolveCallerRole === 'function'
      ? resolveCallerRole()
      : (isAdminCaller
          ? Promise.resolve('admin')
          : lookupCallerRole(db, userId, senderPhone))
  ]);

  return {
    activeAgentMode,
    pendingAction,
    allUserTools,
    userFacts,
    relevantTrainingExamples,
    callerRole
  };
}

export function strictAdminPhoneMatch(configured, incoming) {
  if (!configured || typeof configured !== 'string') return false;
  const adminDigits = configured.replace(/[^\d]/g, '');
  const targetDigits = String(incoming || '').replace(/[^\d]/g, '');
  return adminDigits.length >= 8 && targetDigits === adminDigits;
}

/**
 * Server-side guard for skipping SEND_DELAY_MS pacing.
 * Only BOT_SUPERIOR_PRIORITY (100, or legacy 10) AI assistant replies to the verified owner in Personal mode may skip pacing.
 * Never trusts caller-supplied priority or payload claims alone.
 */
export async function shouldSkipQueuePacing(db, message, payload, normalizedRecipient, isAdminPhoneMatchFn = strictAdminPhoneMatch) {
  if (!db || !message) return false;
  const prio = Number(message.priority);
  if (prio !== BOT_SUPERIOR_PRIORITY && prio !== 10) return false;
  if (message.api_key_id !== null && message.api_key_id !== undefined) return false;
  if (!payload || payload.source !== 'ai_assistant') return false;
  if (payload.campaign_id || payload.humanize) return false;

  const targetPhone = String(normalizedRecipient || '').replace(/\D/g, '');
  if (!targetPhone) return false;

  try {
    const [rows] = await db.execute(
      'SELECT agent_mode, tools_config FROM ai_agent_settings WHERE user_id = ? LIMIT 1',
      [message.user_id]
    );
    if (!rows || rows.length === 0) return false;
    const settings = rows[0];
    if (String(settings.agent_mode || '').toLowerCase() !== 'personal') return false;

    const rawConfig = settings.tools_config;
    const parsedConfig = typeof rawConfig === 'string'
      ? JSON.parse(rawConfig || '{}')
      : (rawConfig || {});
    const adminPhones = Array.isArray(parsedConfig?.admin_phones) ? parsedConfig.admin_phones : [];
    return adminPhones.some(p => isAdminPhoneMatchFn(p, targetPhone));
  } catch {
    return false;
  }
}

/**
 * Unwrap disappearing-message (ephemeralMessage) wrappers, depth-capped.
 * Wrapped audio/text otherwise misclassifies as empty text and voice notes
 * never reach transcription. View-once wrappers are deliberately NOT
 * unwrapped: transcribing/persisting those defeats sender expectation and
 * needs an explicit opt-in decision.
 */
export function unwrapEphemeralContent(message) {
  let content = message || {};
  for (let depth = 0; depth < 5 && content.ephemeralMessage?.message; depth++) {
    content = content.ephemeralMessage.message;
  }
  return content;
}
