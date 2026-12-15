import {
  gmailModifyMessage,
  hasActiveGoogleGmailConnector,
  hasActiveGoogleGmailModifyConnector,
} from '../google-connector.mjs';
import { detectUserLanguage } from '../digest-i18n.mjs';

// Canonical actions only. Delete/trash deliberately absent: organizing a
// mail is reversible, deleting one from chat is not offered at all.
const ACTION_LABELS = {
  mark_read: { addLabelIds: [], removeLabelIds: ['UNREAD'], human: 'mark as read', humanHi: 'read mark' },
  mark_unread: { addLabelIds: ['UNREAD'], removeLabelIds: [], human: 'mark as unread', humanHi: 'unread mark' },
  archive: { addLabelIds: [], removeLabelIds: ['INBOX'], human: 'archive (remove from inbox)', humanHi: 'archive (inbox se hata)' },
  star: { addLabelIds: ['STARRED'], removeLabelIds: [], human: 'star', humanHi: 'star laga' },
  unstar: { addLabelIds: [], removeLabelIds: ['STARRED'], human: 'remove star', humanHi: 'star hata' },
  important: { addLabelIds: ['IMPORTANT'], removeLabelIds: [], human: 'mark important', humanHi: 'important mark' },
  label: { addLabelIds: [], removeLabelIds: [], human: 'apply label', humanHi: 'label laga' },
};

const ACTION_ALIASES = {
  read: 'mark_read', seen: 'mark_read', mark_seen: 'mark_read', mark_as_read: 'mark_read', mark_as_seen: 'mark_read',
  unread: 'mark_unread', mark_as_unread: 'mark_unread',
  remove_from_inbox: 'archive', hide: 'archive', archived: 'archive',
  starred: 'star', pin: 'star', unpin: 'unstar', remove_star: 'unstar',
  mark_important: 'important', imp: 'important',
  move_to_label: 'label', tag: 'label', folder: 'label', apply_label: 'label',
};

export function normalizeModifyAction(raw) {
  const key = String(raw || '').trim().toLowerCase().replace(/[\s-]+/g, '_');
  if (!key) return null;
  if (Object.prototype.hasOwnProperty.call(ACTION_LABELS, key)) return key;
  return ACTION_ALIASES[key] || null; // delete/trash/auto_send -> null, never allowed
}

function isHinglish(ctx = {}) {
  const lang = ctx.lang || detectUserLanguage(ctx.userText || '');
  return lang === 'hinglish' || lang === 'hi';
}

export const gmailModifyTool = {
  tool_slug: 'gmail_modify',
  agent_mode: 'personal',
  display_name: 'Organize Gmail Message',
  category: 'system_tool',
  description:
    'Organizes ONE existing Gmail message after confirmation: mark read/unread, archive, star/unstar, mark important, or apply a label. Use when the owner refers to a numbered mail from the last summary (e.g. "25 wala read mark karo", "archive mail 3", "3 number wale ko star kar do", "us promo ko inbox se hata do", "5 wale pe Khana label laga do") or gives a message_id from search. item_number is the number from the last summary — never invent a number; if the owner did not give one, ask which mail. Interpret Hinglish/slang yourself and emit the canonical action: "padha hua dikha/seen kar" = mark_read, "bina padha dikha" = mark_unread, "inbox se hata/chhupa/uda de" = archive, "pin/star laga" = star, "zaroori nishan" = important, "folder/label me daal" = label with label_name. This stages a draft for Yes/Cancel confirmation and never deletes or trashes mail; if asked to delete, say delete is not available and offer archive instead.',
  rbac_roles: ['admin'],
  requires_confirmation: true,
  is_reversible: (args) => {
    const act = normalizeModifyAction(args?.action);
    return Boolean(act && act !== 'delete' && act !== 'trash');
  },
  supersedes_pending_action: true,
  skip_followup_llm_on_stage: true,
  skip_followup_llm_on_confirm: true,
  confirmation_prompt: 'Please review this email action. Reply "Yes" to confirm, or "Cancel" to discard.',
  semantic_keywords: 'gmail email mark read unread archive star important label organize inbox',
  timeout_ms: 20000,
  max_retries: 0,
  parameters_schema: {
    type: 'OBJECT',
    required: ['action'],
    properties: {
      action: {
        type: 'STRING',
        description: 'Action: "mark_read", "mark_unread", "archive", "star", "unstar", "important", or "label". Delete is never available.',
      },
      item_number: {
        type: 'INTEGER',
        description: 'Number of the mail in the last summary (e.g. 25 for "25 wala read mark karo").',
      },
      message_id: {
        type: 'STRING',
        description: 'Gmail message id from a previous search, when no summary number is available.',
      },
      label_name: {
        type: 'STRING',
        description: 'Label name to apply (only for action "label").',
      },
    },
  },
  async isAvailable(ctx = {}) {
    return hasActiveGoogleGmailConnector(ctx.db, ctx.userId);
  },
  async prepare(args = {}, ctx = {}) {
    const db = ctx.db;
    const userId = ctx.userId;
    if (!db || !userId) return { error: 'Database and user context are required.' };
    const hi = isHinglish(ctx);

    const action = normalizeModifyAction(args.action);
    if (!action) {
      return {
        error: hi
          ? 'Mail par ye action available nahi hai. Main read/unread mark, archive, star, important ya label laga sakta hoon — delete nahi hota. Archive kar doon?'
          : 'That email action is not available. I can mark read/unread, archive, star, mark important, or apply a label — deleting is not offered. Shall I archive it instead?',
      };
    }
    const labelName = action === 'label' ? String(args.label_name || '').trim() : '';
    if (action === 'label' && !labelName) {
      return { error: hi ? 'Kaunsa label naam lagana hai?' : 'Which label name should I apply?' };
    }

    const hasModify = await hasActiveGoogleGmailModifyConnector(db, userId);
    if (!hasModify) {
      return {
        error: hi
          ? 'Mail organize karne ki permission abhi connected nahi hai. Connectors page se Google Reconnect kar dijiye, phir ye action chalega.'
          : 'Gmail modify permission is not connected yet. Please open the Connectors page and Reconnect Google so mark-read/archive actions can work.',
      };
    }

    let messageId = String(args.message_id || '').trim();
    let itemNumber = args.item_number ? Number(args.item_number) : null;
    let sender = '';
    let subject = '';

    if (itemNumber) {
      let rows = [];
      try {
        [rows] = await db.execute(
          `SELECT item_number, gmail_message_id, sender, subject
           FROM ai_email_digest_items
           WHERE user_id = ? AND item_number = ?
           LIMIT 1`,
          [userId, itemNumber]
        );
      } catch {
        rows = [];
      }
      const row = rows?.[0];
      if (!row) {
        let range = '';
        try {
          const [all] = await db.execute(
            'SELECT MIN(item_number) AS lo, MAX(item_number) AS hi FROM ai_email_digest_items WHERE user_id = ?',
            [userId]
          );
          if (all?.[0]?.hi) range = hi
            ? ` Last summary me ${all[0].lo} se ${all[0].hi} tak ke number hain.`
            : ` The last summary has numbers ${all[0].lo} to ${all[0].hi}.`;
        } catch { /* range is best-effort */ }
        return {
          error: hi
            ? `Last summary me mail #${itemNumber} nahi mila.${range} Pehle summary mangwa kar sahi number bata dijiye.`
            : `Mail #${itemNumber} was not found in the last summary.${range} Please ask for a fresh summary and give the right number.`,
        };
      }
      // Resolve now and carry the exact message_id into confirm, so a
      // refreshed digest between draft and Yes cannot redirect the action.
      messageId = String(row.gmail_message_id || '').trim();
      sender = String(row.sender || '').trim();
      subject = String(row.subject || '').trim();
    }

    if (!messageId) {
      return {
        error: hi
          ? 'Kaunsi mail par ye action karna hai? Last summary ka number bata dijiye, jaise "25 wala".'
          : 'Which mail should I act on? Please give its number from the last summary, for example "number 25".',
      };
    }

    const act = ACTION_LABELS[action];
    const actText = action === 'label'
      ? (hi ? `"${labelName}" label laga` : `apply label "${labelName}"`)
      : (hi ? act.humanHi : act.human);
    const mailLine = itemNumber
      ? `Mail #${itemNumber}${sender ? ` — ${sender}` : ''}${subject ? ` — ${subject}` : ''}`
      : `Mail${subject ? ` — ${subject}` : ''}`;

    return {
      preparedArgs: {
        action,
        message_id: messageId,
        ...(itemNumber ? { item_number: itemNumber } : {}),
        ...(labelName ? { label_name: labelName } : {}),
        ...(sender ? { sender } : {}),
        ...(subject ? { subject } : {}),
      },
      previewSummary: hi
        ? `${mailLine}\nAction: ${actText} karna hai`
        : `${mailLine}\nAction: ${actText}`,
      draftPreview: { action, item_number: itemNumber, sender, subject },
    };
  },
  async execute(args = {}, ctx = {}) {
    const db = ctx.db;
    const userId = ctx.userId;
    if (!db || !userId) return { error: 'Database and user context are required.' };
    const hi = isHinglish(ctx);

    const action = normalizeModifyAction(args.action);
    if (!action) {
      return { error: 'That email action is not available. Deleting mail is never offered.' };
    }
    const labelName = action === 'label' ? String(args.label_name || '').trim() : '';
    if (action === 'label' && !labelName) {
      return { error: hi ? 'Kaunsa label naam lagana hai?' : 'Which label name should I apply?' };
    }

    const act = ACTION_LABELS[action];
    const res = await gmailModifyMessage(db, userId, {
      messageId: args.message_id,
      addLabelIds: act.addLabelIds,
      removeLabelIds: act.removeLabelIds,
      labelName: labelName || null,
      fetchImpl: ctx.fetchImpl || fetch,
      nowMs: ctx.nowMs || Date.now(),
    });
    if (res.error) return { error: res.error };

    const mailRef = args.item_number
      ? `Mail #${args.item_number}${args.sender ? ` (${args.sender})` : ''}`
      : 'Mail';
    const doneText = action === 'label'
      ? (hi ? `"${labelName}" label lag gaya` : `label "${labelName}" applied`)
      : (hi ? `${act.humanHi} ho gaya` : `${act.human} done`);
    return {
      success: true,
      action,
      message_id: res.message_id,
      message: `✅ ${mailRef}: ${doneText}.`,
    };
  },
};