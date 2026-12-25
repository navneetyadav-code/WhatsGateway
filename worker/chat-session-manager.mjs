/**
 * WhatsApp Chat Session & Ticket Lifecycle Manager
 * ------------------------------------------------
 * Manages unique inquiry tickets (SES-YYYYMMDD-XXXX).
 * When customer inquiry is resolved, the session archives.
 * When the customer sends a fresh inquiry, a brand new ticket session is created.
 */

import crypto from 'crypto';

/**
 * Generate human-friendly unique Session Ticket ID
 * Format: SES-YYYYMMDD-XXXXXX (e.g. SES-20261028-A4F91B)
 * @returns {string}
 */
export function generateSessionUuid() {
  const d = new Date();
  const yyyy = d.getFullYear();
  const mm = String(d.getMonth() + 1).padStart(2, '0');
  const dd = String(d.getDate()).padStart(2, '0');
  const rand = crypto.randomBytes(3).toString('hex').toUpperCase();
  return `SES-${yyyy}${mm}${dd}-${rand}`;
}

/**
 * Check if incoming text is an explicit wake-up / start command (/start or start)
 * @param {string} text
 * @returns {boolean}
 */
export function isWakeupTrigger(text) {
  if (!text || typeof text !== 'string') return false;
  const clean = text.trim().toLowerCase().replace(/[.!?]/g, '');
  return /^(\/start|start)$/.test(clean);
}

/**
 * Check if incoming text is an explicit topic reset command (/clear, /new, /reset, etc.)
 * @param {string} text
 * @returns {boolean}
 */
export function isTopicResetTrigger(text) {
  if (!text || typeof text !== 'string') return false;
  const clean = text.trim().toLowerCase().replace(/[.!?]/g, '');
  return /^(\/clear|clear|\/new|new|new topic|\/reset|reset|reset context|reset memory|clear memory|clear context)$/.test(clean);
}

/**
 * Resolve active session for incoming message or initialize fresh session
 * @param {Object} db - MySQL connection/pool
 * @param {number|string} userId
 * @param {string} senderPhone
 * @param {string} [senderName]
 * @param {string} [messagePreview]
 * @returns {Promise<{ conversationId: number, sessionUuid: string, isNewSession: boolean, status: string, crmStatus: string, crmReopened: boolean, crmReopenedFrom: string|null, botPaused: boolean, consecutiveBotReplies: number, wokeUp: boolean }>} 
 */
export async function resolveActiveSession(db, userId, senderPhone, senderName = null, messagePreview = '') {
  const [rows] = await db.execute(
    'SELECT id, session_uuid, status, bot_paused, consecutive_bot_replies, crm_status FROM chat_conversations WHERE user_id = ? AND phone = ? LIMIT 1',
    [userId, senderPhone]
  );

  let conv = rows && rows.length > 0 ? rows[0] : null;
  let sessionUuid = conv?.session_uuid;
  let isNewSession = false;

  if (!conv) {
    // 1. First time customer ever messages: create new conversation & session
    sessionUuid = generateSessionUuid();
    isNewSession = true;

    const [res] = await db.execute(
      `INSERT INTO chat_conversations 
       (user_id, phone, session_uuid, contact_name, last_message, last_message_at, last_inbound_at, unread_count, status, closed_at, consecutive_bot_replies, is_auto_closed)
       VALUES (?, ?, ?, ?, ?, NOW(), NOW(), 1, 'open', NULL, 0, 0)`,
      [userId, senderPhone, sessionUuid, senderName, messagePreview.slice(0, 200)]
    );

    return {
      conversationId: res.insertId,
      sessionUuid,
      isNewSession: true,
      status: 'open',
      crmStatus: 'open',
      crmReopened: false,
      crmReopenedFrom: null,
      botPaused: false,
      consecutiveBotReplies: 0,
      wokeUp: isWakeupTrigger(messagePreview)
    };
  }

  const prevCrmStatus = String(conv.crm_status || 'open').toLowerCase();
  const crmReopenedFrom = (prevCrmStatus === 'pending' || prevCrmStatus === 'resolved') ? prevCrmStatus : null;
  const logCrmAutoReopen = async () => {
    if (!crmReopenedFrom) return;
    try {
      await db.execute(
        `INSERT INTO crm_conversation_history
         (user_id, conversation_id, event_type, from_value, to_value, actor_user_id, actor_type)
         VALUES (?, ?, 'status', ?, 'open', NULL, 'inbound')`,
        [userId, conv.id, crmReopenedFrom]
      );
    } catch (histErr) {
      // Non-fatal: conversation is already reopened; never drop inbound message
      console.warn('[chat-session-manager] Failed to log CRM auto-reopen history:', histErr?.message || histErr);
    }
  };

  // 2. Existing conversation exists: check if closed or active
  if (conv.status === 'closed') {
    const isWakeup = isWakeupTrigger(messagePreview);
    // Auto-reopen closed conversations on any incoming message with fresh session
    // Only remain silent if human agent explicitly paused the bot (bot_paused = 1)
    sessionUuid = generateSessionUuid();
    isNewSession = true;

    await db.execute(
      `UPDATE chat_conversations
       SET session_uuid = ?,
           contact_name = COALESCE(?, contact_name),
           last_message = ?,
           last_message_at = NOW(),
           last_inbound_at = NOW(),
           unread_count = unread_count + 1,
           status = 'open',
           crm_status_changed_at = IF(crm_status <> 'open', NOW(), crm_status_changed_at),
           crm_status = 'open',
           closed_at = NULL,
           consecutive_bot_replies = 0,
           is_auto_closed = 0,
           resolution_remark = NULL
       WHERE id = ? AND user_id = ?`,
      [sessionUuid, senderName, messagePreview.slice(0, 200), conv.id, userId]
    );
    if (isWakeup && conv.bot_paused) {
      await db.execute('UPDATE chat_conversations SET bot_paused = 0 WHERE id = ? AND user_id = ?', [conv.id, userId]);
    }
    await logCrmAutoReopen();

    return {
      conversationId: conv.id,
      sessionUuid,
      isNewSession: true,
      status: 'open',
      crmStatus: 'open',
      crmReopened: crmReopenedFrom !== null,
      crmReopenedFrom,
      botPaused: Boolean(conv.bot_paused) && !isWakeup, // preserve human pause; only /start clears
      consecutiveBotReplies: 0, // UPDATE above resets the counter
      wokeUp: isWakeup
    };
  }

  // 3. Conversation is active (open)
  if (!sessionUuid) {
    sessionUuid = generateSessionUuid();
  }

  const isWakeup = isWakeupTrigger(messagePreview);

  await db.execute(
    `UPDATE chat_conversations
     SET session_uuid = COALESCE(session_uuid, ?),
         contact_name = COALESCE(?, contact_name),
         last_message = ?,
         last_message_at = NOW(),
         last_inbound_at = NOW(),
         unread_count = unread_count + 1,
         crm_status_changed_at = IF(crm_status <> 'open', NOW(), crm_status_changed_at),
         crm_status = 'open',
         bot_paused = IF(? = 1, 0, bot_paused),
         consecutive_bot_replies = 0
     WHERE id = ? AND user_id = ?`,
    [sessionUuid, senderName, messagePreview.slice(0, 200), isWakeup ? 1 : 0, conv.id, userId]
  );
  await logCrmAutoReopen();

  return {
    conversationId: conv.id,
    sessionUuid,
    isNewSession: false,
    status: conv.status,
    crmStatus: 'open',
    crmReopened: crmReopenedFrom !== null,
    crmReopenedFrom,
    botPaused: isWakeup ? false : Boolean(Number(conv.bot_paused)),
    consecutiveBotReplies: 0, // UPDATE above resets the counter on every inbound message
    wokeUp: isWakeup
  };
}

/**
 * Close conversation session with resolution remark
 * @param {Object} db
 * @param {number|string} conversationId
 * @param {string} remark
 * @param {boolean} [isAuto=true]
 */
export async function closeSession(db, conversationId, remark, isAuto = true) {
  await db.execute(
    `UPDATE chat_conversations
     SET status = 'closed',
         closed_at = NOW(),
         resolution_remark = ?,
         is_auto_closed = ?,
         consecutive_bot_replies = 0
     WHERE id = ?`,
    [remark.slice(0, 500), isAuto ? 1 : 0, conversationId]
  );
}
