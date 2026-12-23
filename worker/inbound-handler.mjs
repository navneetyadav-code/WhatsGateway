import crypto from 'crypto';
import { downloadMediaMessage } from '@whiskeysockets/baileys';
import {
  detectFrustrationAndEscalation,
  retrieveRelevantKnowledge,
  buildPromptWithRag,
  generateAiReply,
  sanitizeInput,
  detectJailbreakOrInjection
} from './ai-agent.mjs';
import { globalDebouncer, resolveDebounceOptions } from './chat-debouncer.mjs';
import { loadInboundAiContext, unwrapEphemeralContent } from './inbound-context.mjs';
import { globalGreetingCache } from './chat-greeting-cache.mjs';
import { generateSessionUuid, resolveActiveSession, closeSession, isWakeupTrigger, isTopicResetTrigger } from './chat-session-manager.mjs';
import { ChatMemoryEngine } from './chat-memory.mjs';
import { ChatFactMemory } from './chat-fact-memory.mjs';
import { ChatPresenceManager } from './chat-presence.mjs';
import { ChatResolutionEngine } from './chat-resolution.mjs';
import { detectIntents, composeSkillsAndTools, getRelevantTrainingExamples } from './intent-router.mjs';
import { UniversalToolsRegistry } from './tools-engine.mjs';
import { isSystemToolEnabled, GMAIL_TOOL_SLUGS } from './system-tools/index.mjs';
import { decryptCredential } from './crypto-helper.mjs';
import { normalizeVoiceConfig, transcribeAudio } from './voice-transcriber.mjs';
import {
  OPT_OUT_COMMANDS,
  OPT_IN_COMMANDS,
  handleInboundOptAndSelfHeal
} from './opt-out.mjs';
import { handlePendingClarificationOrHelp } from './pending-clarification.mjs';
import { handleDisconnectedConnectorChatCue, hasActiveGoogleGmailConnector } from './google-connector.mjs';
import { runDeterministicCommands } from './deterministic-commands.mjs';
import { BOT_SUPERIOR_PRIORITY, CAMPAIGN_NORMAL_PRIORITY } from './queue-priority.mjs';
import { logBotActivity } from './activity-log.mjs';
import { isEnumTruncationError } from './status-update.mjs';
import { getProviderFailureFallbackText, recordFailedAiRequest } from './provider-fallback.mjs';
import { buildOrderedProviderKeys } from './provider-keys.mjs';

export function normalizeInboundMessage(userId, msg, session = {}, resolvedSenderPhone = null) {
  const remoteJid = String(msg.key?.remoteJid || '');
  const messageId = String(msg.key?.id || '');
  const isGroup = remoteJid.endsWith('@g.us');
  const senderNumber = resolvedSenderPhone || remoteJid.replace(/@.*$/, '');
  const participant = msg.key?.participant || null;
  const senderName = msg.pushName || null;
  const timestamp = Number(msg.messageTimestamp) || Math.floor(Date.now() / 1000);
  const eventId = messageId
    ? `evt_${crypto.createHash('sha256').update(`${userId}:${messageId}`).digest('hex').slice(0, 24)}`
    : `evt_${crypto.randomUUID()}`;

  let messageType = 'text';
  let body = '';
  let caption = null;
  let mediaInfo = null;
  let replyId = null;
  let replyDescription = null;

  const content = unwrapEphemeralContent(msg.message);

  if (content.conversation) {
    messageType = 'text';
    body = content.conversation;
  } else if (content.extendedTextMessage) {
    messageType = 'text';
    body = content.extendedTextMessage.text || '';
  } else if (content.imageMessage) {
    messageType = 'image';
    caption = content.imageMessage.caption || null;
    body = caption || '';
    mediaInfo = {
      mimetype: content.imageMessage.mimetype || 'image/jpeg',
      fileLength: Number(content.imageMessage.fileLength) || null
    };
  } else if (content.videoMessage) {
    messageType = 'video';
    caption = content.videoMessage.caption || null;
    body = caption || '';
    mediaInfo = {
      mimetype: content.videoMessage.mimetype || 'video/mp4',
      seconds: content.videoMessage.seconds || null,
      fileLength: Number(content.videoMessage.fileLength) || null
    };
  } else if (content.audioMessage) {
    messageType = 'audio';
    mediaInfo = {
      mimetype: content.audioMessage.mimetype || 'audio/ogg',
      seconds: content.audioMessage.seconds || null,
      ptt: Boolean(content.audioMessage.ptt)
    };
  } else if (content.documentMessage) {
    messageType = 'document';
    caption = content.documentMessage.caption || null;
    body = caption || '';
    mediaInfo = {
      fileName: content.documentMessage.fileName || 'document',
      mimetype: content.documentMessage.mimetype || 'application/octet-stream',
      fileLength: Number(content.documentMessage.fileLength) || null
    };
  } else if (content.stickerMessage) {
    messageType = 'sticker';
    mediaInfo = {
      mimetype: content.stickerMessage.mimetype || 'image/webp'
    };
  } else if (content.contactMessage || content.contactsArrayMessage) {
    messageType = 'contact';
    body = content.contactMessage?.displayName || 'Contact';
  } else if (content.locationMessage || content.liveLocationMessage) {
    messageType = 'location';
    const loc = content.locationMessage || content.liveLocationMessage;
    mediaInfo = {
      latitude: loc.degreesLatitude,
      longitude: loc.degreesLongitude,
      name: loc.name || null,
      address: loc.address || null
    };
  } else if (content.reactionMessage) {
    messageType = 'reaction';
    body = content.reactionMessage.text || '';
    mediaInfo = {
      target_id: content.reactionMessage.key?.id || null
    };
  } else if (content.buttonsResponseMessage) {
    messageType = 'button_reply';
    replyId = content.buttonsResponseMessage.selectedButtonId || null;
    body = content.buttonsResponseMessage.selectedDisplayText || replyId || '';
  } else if (content.templateButtonReplyMessage) {
    // Reply to a native-flow quick-reply (replyButtons) message.
    messageType = 'button_reply';
    replyId = content.templateButtonReplyMessage.selectedId || null;
    body = content.templateButtonReplyMessage.selectedDisplayText || replyId || '';
  } else if (content.listResponseMessage) {
    messageType = 'list_reply';
    replyId = content.listResponseMessage.singleSelectReply?.selectedRowId || null;
    replyDescription = content.listResponseMessage.description || null;
    body = content.listResponseMessage.title || replyId || '';
  } else if (content.interactiveResponseMessage) {
    const nativeFlow = content.interactiveResponseMessage.nativeFlowResponseMessage;
    let params = {};
    try { params = JSON.parse(nativeFlow?.paramsJson || '{}'); } catch (_) {}
    if (nativeFlow?.name === 'single_select' || params.id) {
      messageType = 'list_reply';
      replyId = params.id || null;
      body = params.title || replyId || '';
      replyDescription = params.description || null;
    } else {
      messageType = 'button_reply';
      replyId = params.id || null;
      body = params.display_text || params.title || replyId || '';
    }
  }

  const quotedId = content.extendedTextMessage?.contextInfo?.stanzaId
    || content.imageMessage?.contextInfo?.stanzaId
    || content.videoMessage?.contextInfo?.stanzaId
    || content.documentMessage?.contextInfo?.stanzaId
    || content.buttonsResponseMessage?.contextInfo?.stanzaId
    || content.templateButtonReplyMessage?.contextInfo?.stanzaId
    || content.listResponseMessage?.contextInfo?.stanzaId
    || content.interactiveResponseMessage?.contextInfo?.stanzaId
    || null;

  const payload = {
    id: messageId,
    from: senderNumber,
    from_jid: remoteJid,
    is_group: isGroup,
    participant: participant,
    sender_name: senderName,
    type: messageType,
    text: body,
    caption: caption,
    media: mediaInfo,
    reply_id: replyId,
    reply_description: replyDescription,
    quoted_id: quotedId,
    timestamp: timestamp
  };

  return {
    eventId,
    userId: Number(userId),
    remoteJid,
    messageId,
    messageType,
    senderName,
    body,
    timestamp,
    payload
  };
}

export function createInboundHandlers(deps) {
  const {
    db,
    logger,
    enqueueWebhookEvent,
    storeBaileysMessage,
    resolveJidToPhone,
    triggerUserQueue,
    chatbotReplyTracker,
    providerFallbackTracker,
  } = deps;

  async function queueBotReply(userId, remoteJid, senderPhone, body, convId, sessionUuid, senderName = 'AI Assistant', options = {}) {
    const textBody = String(body || '').trim();
    if (!textBody) return null;
    logBotActivity({ userId, conversationId: convId || null, eventType: 'bot_reply', actor: 'bot', summary: textBody.slice(0, 200) });

    const [chatInsert] = await db.execute(
      `INSERT INTO chat_messages (user_id, conversation_id, session_uuid, sender_type, sender_name, message_type, body, status)
       VALUES (?, ?, ?, 'bot', ?, 'text', ?, 'sent')`,
      [userId, convId || null, sessionUuid || null, senderName, textBody]
    );
    const chatMessageId = chatInsert.insertId;

    if (convId) {
      const consecutiveUpdate = options.incrementConsecutive
        ? ', consecutive_bot_replies = consecutive_bot_replies + 1'
        : (options.setConsecutiveOne ? ', consecutive_bot_replies = 1' : '');
      await db.execute(
        `UPDATE chat_conversations
         SET last_message = ?,
             last_message_at = NOW()${consecutiveUpdate}
         WHERE id = ?`,
        [textBody.slice(0, 200), convId]
      );
    }

    const queuePayload = JSON.stringify({
      source: options.allowSuppressedConfirmation ? 'opt_out_confirmation' : 'ai_assistant',
      conversation_id: convId || null,
      session_uuid: sessionUuid || null,
      chat_message_id: chatMessageId,
      type: 'text',
      ...(options.allowSuppressedConfirmation ? { allow_suppressed_confirmation: true } : {})
    });

    const normalizedPhone = senderPhone || String(remoteJid).replace(/@.*$/, '');
    const [queueInsert] = await db.execute(
      `INSERT INTO message_queue (user_id, api_key_id, recipient, normalized_recipient, message_type, body, payload, priority, status)
       VALUES (?, NULL, ?, ?, 'text', ?, ?, ?, 'queued')`,
      [userId, remoteJid, normalizedPhone, textBody, queuePayload, BOT_SUPERIOR_PRIORITY]
    );

    triggerUserQueue(String(userId));
    logger.info({ userId, convId, chatMessageId, queueId: queueInsert.insertId }, `Queued autonomous bot reply (priority ${BOT_SUPERIOR_PRIORITY})`);
    return { chatMessageId, queueId: queueInsert.insertId };
  }

  async function handleMessageStatusUpdate(userId, providerMessageId, newStatus, timestamp = null) {
    if (!providerMessageId) return;
    const occurredAt = timestamp ? new Date(Number(timestamp) * 1000).toISOString() : new Date().toISOString();

    try {
      const [res] = await db.execute(
        'UPDATE chat_messages SET status = ? WHERE wa_message_id = ? AND user_id = ?',
        [newStatus, providerMessageId, userId]
      );
      if (res.affectedRows === 0) {
        const [qRows] = await db.execute(
          'SELECT payload FROM message_queue WHERE provider_message_id = ? AND user_id = ? LIMIT 1',
          [providerMessageId, userId]
        );
        if (qRows && qRows[0]?.payload) {
          const p = typeof qRows[0].payload === 'string' ? JSON.parse(qRows[0].payload) : qRows[0].payload;
          if (p?.chat_message_id) {
            await db.execute(
              'UPDATE chat_messages SET status = ?, wa_message_id = ? WHERE id = ? AND user_id = ?',
              [newStatus, providerMessageId, p.chat_message_id, userId]
            );
          }
        }
      }
    } catch (err) {
      // Non-fatal
    }

    const [rows] = await db.execute(
      'SELECT id, user_id, recipient, normalized_recipient, status, delivered_at, read_at FROM message_queue WHERE provider_message_id = ? AND user_id = ? LIMIT 1',
      [providerMessageId, userId]
    );
    const msg = rows[0];
    if (!msg) {
      return;
    }

    if (msg.status === 'read') {
      return;
    }
    if (msg.status === 'delivered' && newStatus === 'delivered') {
      return;
    }

    if (newStatus === 'delivered') {
      if (msg.delivered_at) return;
      let res;
      try {
        [res] = await db.execute(
          `UPDATE message_queue
           SET status = 'delivered',
               delivered_at = COALESCE(delivered_at, NOW())
           WHERE id = ? AND status IN ('queued', 'processing', 'sent')`,
          [msg.id]
        );
      } catch (err) {
        if (!isEnumTruncationError(err)) throw err;
        [res] = await db.execute(
          `UPDATE message_queue
           SET delivered_at = COALESCE(delivered_at, NOW())
           WHERE id = ? AND delivered_at IS NULL AND status IN ('queued', 'processing', 'sent')`,
          [msg.id]
        );
      }

      if (res.affectedRows > 0) {
        try {
          await db.execute(
            `UPDATE message_logs
             SET status = 'delivered'
             WHERE user_id = ? AND recipient = ? AND status IN ('queued', 'sent')
             ORDER BY id DESC LIMIT 1`,
            [userId, msg.normalized_recipient || msg.recipient]
          );
        } catch (err) {
          if (!isEnumTruncationError(err)) throw err;
        }

        await enqueueWebhookEvent(userId, 'message.delivered', {
          message_id: msg.id,
          provider_message_id: providerMessageId,
          to: msg.normalized_recipient || msg.recipient,
          delivered_at: occurredAt,
          status: 'delivered'
        }, msg.id);
      }
    } else if (newStatus === 'read') {
      if (msg.read_at) return;
      let res;
      try {
        [res] = await db.execute(
          `UPDATE message_queue
           SET status = 'read',
               read_at = COALESCE(read_at, NOW()),
               delivered_at = COALESCE(delivered_at, NOW())
           WHERE id = ? AND status IN ('queued', 'processing', 'sent', 'delivered')`,
          [msg.id]
        );
      } catch (err) {
        if (!isEnumTruncationError(err)) throw err;
        [res] = await db.execute(
          `UPDATE message_queue
           SET read_at = COALESCE(read_at, NOW()),
               delivered_at = COALESCE(delivered_at, NOW())
           WHERE id = ? AND read_at IS NULL AND status IN ('queued', 'processing', 'sent', 'delivered')`,
          [msg.id]
        );
      }

      if (res.affectedRows > 0) {
        try {
          await db.execute(
            `UPDATE message_logs
             SET status = 'read'
             WHERE user_id = ? AND recipient = ? AND status IN ('queued', 'sent', 'delivered')
             ORDER BY id DESC LIMIT 1`,
            [userId, msg.normalized_recipient || msg.recipient]
          );
        } catch (err) {
          if (!isEnumTruncationError(err)) throw err;
        }

        await enqueueWebhookEvent(userId, 'message.read', {
          message_id: msg.id,
          provider_message_id: providerMessageId,
          to: msg.normalized_recipient || msg.recipient,
          read_at: occurredAt,
          status: 'read'
        }, msg.id);
      }
    }
  }

  function attachMessagesUpsertListener(sock, session, userId) {
    sock.ev.on('messages.upsert', async (m) => {
      if (session.sock !== sock) return;

      try {
        if (m.type !== 'notify') return;
        session.lastActivityAt = Date.now();

        for (const msg of m.messages) {
          const remoteJid = String(msg.key?.remoteJid || '');
          if (!msg.message || !remoteJid || remoteJid === 'status@broadcast' || remoteJid.endsWith('@newsletter') || remoteJid.endsWith('@broadcast')) continue;

          if (msg.key.fromMe) {
            const recipientPhone = await resolveJidToPhone(userId, msg.key.remoteJid, session);
            if (recipientPhone && msg.key.id) {
              try {
                const normOut = normalizeInboundMessage(userId, msg, session, recipientPhone);
                const bodyOut = normOut.body || (normOut.messageType !== 'text' ? `[${normOut.messageType}]` : '');

                await db.execute(
                  `INSERT INTO chat_conversations (user_id, phone, last_message, last_message_at)
                   VALUES (?, ?, ?, NOW())
                   ON DUPLICATE KEY UPDATE
                     last_message = VALUES(last_message),
                     last_message_at = NOW()`,
                  [userId, recipientPhone, bodyOut]
                );
                const [cRows] = await db.execute(
                  'SELECT id FROM chat_conversations WHERE user_id = ? AND phone = ? LIMIT 1',
                  [userId, recipientPhone]
                );
                if (cRows && cRows.length > 0) {
                  const convId = cRows[0].id;
                  const [exists] = await db.execute(
                    'SELECT id FROM chat_messages WHERE conversation_id = ? AND wa_message_id = ? LIMIT 1',
                    [convId, msg.key.id]
                  );
                  if (!exists || exists.length === 0) {
                    await db.execute(
                      `INSERT INTO chat_messages (user_id, conversation_id, sender_type, sender_name, message_type, body, wa_message_id, status)
                       VALUES (?, ?, 'agent', ?, ?, ?, ?, 'sent')`,
                      [userId, convId, session.pushName || 'Agent', normOut.messageType || 'text', bodyOut, msg.key.id]
                    );
                  }
                }
              } catch (phoneSyncErr) {
                logger.warn({ phoneSyncErr: phoneSyncErr.message }, 'Failed to record outgoing chat message from phone');
              }
            }
            continue;
          }

          const senderPhone = await resolveJidToPhone(userId, msg.key.remoteJid, session);
          const norm = normalizeInboundMessage(userId, msg, session, senderPhone);
          const senderName = norm.senderName || msg.pushName || null;
          const messagePreview = norm.body || (norm.messageType !== 'text' ? `[${norm.messageType}]` : '');
          let isBotPaused = 0;
          let feedbackHandled = false;
          let convStatus = 'open';
          let conversationId = null;
          let currentSessionUuid = null;
          let wokeUp = false;

          if (senderPhone) {
            try {
              const [preConvRows] = await db.execute(
                'SELECT id, status, awaiting_feedback, bot_paused, contact_name FROM chat_conversations WHERE user_id = ? AND phone = ? LIMIT 1',
                [userId, senderPhone]
              );
              const preConv = preConvRows && preConvRows.length > 0 ? preConvRows[0] : null;

              const [userSettingsRows] = await db.execute(
                'SELECT agent_mode, feedback_enabled FROM ai_agent_settings WHERE user_id = ? LIMIT 1',
                [userId]
              );
              const isPersonalModeSetting = userSettingsRows && userSettingsRows.length > 0 && userSettingsRows[0].agent_mode === 'personal';
              const feedbackAllowedSetting = !isPersonalModeSetting && (!userSettingsRows || userSettingsRows.length === 0 || Number(userSettingsRows[0].feedback_enabled ?? 1) === 1);

              if (preConv && Number(preConv.awaiting_feedback) === 1 && !feedbackAllowedSetting) {
                await db.execute('UPDATE chat_conversations SET awaiting_feedback = 0 WHERE id = ?', [preConv.id]);
              }

              if (feedbackAllowedSetting && preConv && Number(preConv.awaiting_feedback) === 1) {
                const rawBody = (norm.body || '').trim();
                let parsedRating = null;

                const starMatches = rawBody.match(/⭐|★/g);
                if (starMatches && starMatches.length >= 1 && starMatches.length <= 5) {
                  parsedRating = starMatches.length;
                }

                if (!parsedRating) {
                  const numMatch = rawBody.match(/(?:^|\b|\s)([1-5])(?:\s*(?:\/5|stars?|★|⭐)?)(?:\b|\s|$)/i);
                  if (numMatch) {
                    parsedRating = parseInt(numMatch[1], 10);
                  }
                }

                if (!parsedRating) {
                  const wordMatch = rawBody.toLowerCase().match(/\b(one|two|three|four|five)\b/);
                  if (wordMatch) {
                    const wordMap = { one: 1, two: 2, three: 3, four: 4, five: 5 };
                    parsedRating = wordMap[wordMatch[1]];
                  }
                }

                if (parsedRating) {
                  feedbackHandled = true;
                  const finalContactName = senderName || preConv.contact_name || null;
                  await db.execute(
                    `INSERT INTO chat_feedback (user_id, conversation_id, phone, contact_name, rating, message, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, NOW())`,
                    [userId, preConv.id, senderPhone, finalContactName, parsedRating, rawBody]
                  );

                  await db.execute(
                    `UPDATE chat_conversations
                     SET awaiting_feedback = 0,
                         status = 'closed',
                         closed_at = COALESCE(closed_at, NOW()),
                         last_message = ?,
                         last_message_at = NOW(),
                         unread_count = unread_count + 1
                     WHERE id = ?`,
                    [`Feedback received: ${parsedRating}/5 ⭐`, preConv.id]
                  );

                  const starsDisplay = '⭐'.repeat(parsedRating);
                  const thanksText = `Thank you for your rating of ${parsedRating}/5 ${starsDisplay}! 🙏 We appreciate your feedback.\n\n` +
                    `🔒 *This chat session is now closed.*\n` +
                    `If you ever want to chat again or have any questions, simply reply with */start* or *start* to begin a new chat session! 😊`;
                  try {
                    await queueBotReply(userId, msg.key.remoteJid, senderPhone, thanksText, preConv.id, preConv.session_uuid || null, 'Support Bot');
                  } catch (replyErr) {
                    logger.warn({ replyErr: replyErr.message }, 'Failed to dispatch feedback thank-you reply');
                  }
                } else if (isWakeupTrigger(rawBody)) {
                  await db.execute('UPDATE chat_conversations SET awaiting_feedback = 0 WHERE id = ?', [preConv.id]);
                }
              }

              if (!feedbackHandled) {
                const sessionInfo = await resolveActiveSession(db, userId, senderPhone, senderName, messagePreview);
                conversationId = sessionInfo.conversationId;
                currentSessionUuid = sessionInfo.sessionUuid;
                isBotPaused = sessionInfo.botPaused ? 1 : 0;
                convStatus = sessionInfo.status;
                wokeUp = Boolean(sessionInfo.wokeUp);
              } else {
                const [cRows] = await db.execute('SELECT id, session_uuid, bot_paused, status FROM chat_conversations WHERE user_id = ? AND phone = ? LIMIT 1', [userId, senderPhone]);
                if (cRows && cRows.length > 0) {
                  conversationId = cRows[0].id;
                  currentSessionUuid = cRows[0].session_uuid;
                  isBotPaused = Number(cRows[0].bot_paused || 0);
                  convStatus = cRows[0].status;
                }
              }

              if (conversationId) {
                const mediaUrl = norm.payload?.media_url || norm.payload?.file_url || null;
                const [chatInsertRes] = await db.execute(
                  `INSERT IGNORE INTO chat_messages
                   (user_id, conversation_id, session_uuid, sender_type, sender_name, message_type, body, media_url, wa_message_id, status)
                   VALUES (?, ?, ?, 'contact', ?, ?, ?, ?, ?, 'delivered')`,
                  [
                    userId,
                    conversationId,
                    currentSessionUuid,
                    senderName,
                    norm.messageType || 'text',
                    norm.body || '',
                    mediaUrl,
                    norm.messageId
                  ]
                );
                if (norm.messageId && Number(chatInsertRes?.affectedRows ?? 1) === 0) {
                  logger.info({ userId, messageId: norm.messageId }, 'Duplicate inbound wa_message_id ignored; skipping AI reply');
                  continue;
                }
              }
            } catch (convErr) {
              logger.warn({ convErr: convErr.message, userId }, 'Failed to record native chat message');
            }
          }

          // Download inbound media so Meta-format webhooks can carry a media
          // ID the CRM can fetch via GET /v{version}/{media_id}.
          if (['image', 'video', 'audio', 'document', 'sticker'].includes(norm.messageType) && norm.payload.media) {
            try {
              const declaredSize = Number(norm.payload.media.fileLength || 0);
              if (!declaredSize || declaredSize <= 20 * 1024 * 1024) {
                const buffer = await downloadMediaMessage(msg, 'buffer', {}, {
                  logger,
                  reuploadRequest: session.sock?.updateMediaMessage
                });
                if (buffer?.length) {
                  const { mkdir, writeFile } = await import('node:fs/promises');
                  const { join } = await import('node:path');
                  const mediaDir = process.env.WA_MEDIA_DIR || join(process.cwd(), 'public', 'uploads');
                  await mkdir(mediaDir, { recursive: true });
                  const extByMime = {
                    'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp',
                    'video/mp4': 'mp4', 'audio/ogg': 'ogg', 'audio/mpeg': 'mp3',
                    'application/pdf': 'pdf'
                  };
                  const mime = String(norm.payload.media.mimetype || 'application/octet-stream').split(';')[0].trim();
                  const ext = extByMime[mime] || 'bin';
                  const mediaId = crypto.randomBytes(16).toString('hex');
                  const filePath = join(mediaDir, `media_${mediaId}.${ext}`);
                  await writeFile(filePath, buffer);
                  const sha256 = crypto.createHash('sha256').update(buffer).digest('hex');
                  await db.execute(
                    `INSERT INTO meta_media (id, user_id, file_path, original_name, mime_type, file_size, source, expires_at)
                     VALUES (?, ?, ?, ?, ?, ?, 'inbound', DATE_ADD(NOW(), INTERVAL 30 DAY))`,
                    [mediaId, userId, filePath, norm.payload.media.fileName || '', mime, buffer.length]
                  );
                  norm.payload.media.id = mediaId;
                  norm.payload.media.sha256 = sha256;
                }
              }
            } catch (mediaErr) {
              logger.warn({ mediaErr: mediaErr.message, userId }, 'Inbound media download failed; webhook will carry caption only');
            }
          }

          try {
            await db.execute(
              `INSERT INTO inbound_messages
               (user_id, remote_jid, message_id, message_type, sender_name, body, payload, message_timestamp)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?)
               ON DUPLICATE KEY UPDATE
                 sender_name = COALESCE(VALUES(sender_name), sender_name),
                 body = COALESCE(VALUES(body), body),
                 payload = COALESCE(VALUES(payload), payload)`,
              [
                userId,
                norm.remoteJid,
                norm.messageId,
                norm.messageType,
                norm.senderName,
                norm.body,
                JSON.stringify(norm.payload),
                norm.timestamp
              ]
            );
          } catch (dbErr) {
            logger.warn({ dbErr: dbErr.message, userId }, 'Failed to persist inbound message');
          }

          await enqueueWebhookEvent(userId, 'message.received', {
            event_id: norm.eventId,
            session: {
              user_id: Number(userId),
              phone: session.phone || null
            },
            message: norm.payload
          }, norm.messageId);

          if (msg.key?.id && msg.message) {
            await storeBaileysMessage(userId, msg.key.remoteJid, msg.key.id, Boolean(msg.key.fromMe), msg.key.participant, msg.message);
          }

          const rawText = (norm.body || '').trim().toLowerCase();
          const OPT_OUT_KEYWORDS = OPT_OUT_COMMANDS;
          const OPT_IN_KEYWORDS = OPT_IN_COMMANDS;

          const isGroupMessage = String(msg.key.remoteJid || '').endsWith('@g.us');
          const optSenderPhone = (isGroupMessage && msg.key.participant)
            ? await resolveJidToPhone(userId, msg.key.participant, session)
            : senderPhone;

          const envAdminPhonesList = Number(userId) === 1 && process.env.ADMIN_WHITELIST_PHONES
            ? process.env.ADMIN_WHITELIST_PHONES.split(',').map(s => s.trim()).filter(Boolean)
            : [];

          const optResult = await handleInboundOptAndSelfHeal({
            db,
            logger,
            userId,
            sessionPhone: session.phone,
            remoteJid: msg.key.remoteJid,
            senderPhone: optSenderPhone,
            rawText,
            envAdminPhones: envAdminPhonesList,
            sendConfirmation: async (replyText, { allowSuppressed } = {}) => {
              try {
                await queueBotReply(
                  userId,
                  msg.key.remoteJid,
                  optSenderPhone,
                  replyText,
                  conversationId,
                  currentSessionUuid,
                  'AI Assistant',
                  { allowSuppressedConfirmation: Boolean(allowSuppressed) }
                );
              } catch (replyErr) {
                logger.warn({ replyErr: replyErr.message, userId }, 'Failed to queue opt-out/opt-in confirmation reply');
              }
            }
          });
          if (optResult.handled) {
            if (optResult.action === 'opt_out') {
              logger.info({ userId, phone: optSenderPhone }, 'Processed inbound opt-out command');
            }
            continue;
          }

          let aiSettings = null;
          try {
            const [aiSettingsRows] = await db.execute(
              'SELECT * FROM ai_agent_settings WHERE user_id = ? LIMIT 1',
              [userId]
            );
            if (aiSettingsRows && aiSettingsRows.length > 0) {
              aiSettings = aiSettingsRows[0];
            } else {
              await db.execute(
                `INSERT INTO ai_agent_settings (user_id, enabled, auto_reply_enabled, provider_priority, agent_mode, owner_name)
                 SELECT id, 1, 1, 'gemini', IF(workspace_mode = 'personal', 'personal', 'support'), COALESCE(NULLIF(TRIM(name), ''), 'Boss') FROM users WHERE id = ?
                 ON DUPLICATE KEY UPDATE enabled = enabled`,
                [userId]
              );
              const [newRows] = await db.execute('SELECT * FROM ai_agent_settings WHERE user_id = ? LIMIT 1', [userId]);
              if (newRows && newRows.length > 0) {
                aiSettings = newRows[0];
              }
            }
          } catch (settErr) {
            logger.warn({ err: settErr.message, userId }, '[Worker] Error loading ai_agent_settings');
          }

          if (!aiSettings) {
            logger.warn({ userId }, '[Worker] No ai_agent_settings available; skipping AI reply pipeline');
            continue;
          }

          for (const keyCol of ['gemini_api_key', 'groq_api_key', 'custom_api_key', 'openrouter_api_key']) {
            if (aiSettings[keyCol]) {
              aiSettings[keyCol] = decryptCredential(aiSettings[keyCol]);
            }
          }

          const isPersonalMode = aiSettings.agent_mode === 'personal';
          const isAiActive = isPersonalMode
            ? Number(aiSettings.enabled ?? 1) === 1
            : (Number(aiSettings.enabled ?? 1) === 1 && Number(aiSettings.auto_reply_enabled ?? 1) === 1);

          const canUseGlobalAiFallback = process.env.ALLOW_GLOBAL_AI_FALLBACK === 'true' || Number(userId) === 1;
          let providerKeyRows = [];
          try {
            const [pKeys] = await db.execute(
              'SELECT id, provider, label, api_key, model, endpoint, priority, status, fail_count, last_used_at FROM ai_provider_keys WHERE user_id = ? AND is_active = 1 ORDER BY priority ASC, id ASC',
              [userId]
            );
            if (Array.isArray(pKeys)) providerKeyRows = pKeys;
          } catch (kErr) {
            logger.warn({ err: kErr.message }, '[Worker] Failed to query ai_provider_keys fallback');
          }

          aiSettings.provider_keys = buildOrderedProviderKeys({
            rows: providerKeyRows,
            aiSettings,
            envKeys: process.env,
            canUseGlobalAiFallback,
          });

          if (aiSettings.provider_keys.gemini[0]) {
            aiSettings.gemini_api_key = aiSettings.provider_keys.gemini[0].apiKey;
            if (aiSettings.provider_keys.gemini[0].model) aiSettings.gemini_model = aiSettings.provider_keys.gemini[0].model;
          }
          if (aiSettings.provider_keys.groq[0]) {
            aiSettings.groq_api_key = aiSettings.provider_keys.groq[0].apiKey;
            if (aiSettings.provider_keys.groq[0].model) aiSettings.groq_model = aiSettings.provider_keys.groq[0].model;
          }
          if (aiSettings.provider_keys.custom[0]) {
            aiSettings.custom_api_key = aiSettings.provider_keys.custom[0].apiKey;
            if (aiSettings.provider_keys.custom[0].model) aiSettings.custom_model = aiSettings.provider_keys.custom[0].model;
            if (aiSettings.provider_keys.custom[0].endpoint) aiSettings.custom_endpoint = aiSettings.provider_keys.custom[0].endpoint;
          }
          const ownerName = (aiSettings?.owner_name || '').trim() || 'the owner';

          let toolsConfig = null;
          if (aiSettings?.tools_config) {
            try {
              toolsConfig = typeof aiSettings.tools_config === 'string'
                ? JSON.parse(aiSettings.tools_config)
                : aiSettings.tools_config;
            } catch (e) {}
          }
          const envAdminPhones = Number(userId) === 1 && process.env.ADMIN_WHITELIST_PHONES
            ? process.env.ADMIN_WHITELIST_PHONES.split(',').map(s => s.trim().replace(/[^\d]/g, '')).filter(Boolean)
            : [];
          const adminPhones = Array.isArray(toolsConfig?.admin_phones) && toolsConfig.admin_phones.length > 0
            ? toolsConfig.admin_phones.map(s => String(s).replace(/[^\d]/g, '')).filter(Boolean)
            : envAdminPhones;

          try {
            const [uRows] = await db.execute('SELECT phone FROM users WHERE id = ?', [userId]);
            if (uRows && uRows[0]?.phone) {
              const uPhone = String(uRows[0].phone).replace(/[^\d]/g, '');
              if (uPhone && !adminPhones.includes(uPhone)) {
                adminPhones.push(uPhone);
              }
            }
          } catch (_) {}

          const cleanPhone = (senderPhone || '').replace(/[^\d]/g, '');
          const isAdminCaller = adminPhones.length > 0 && adminPhones.some(p => {
            if (!p || typeof p !== 'string') return false;
            const adminP = p.replace(/[^\d]/g, '');
            return adminP.length >= 8 && cleanPhone === adminP;
          });

          if (norm.messageType === 'audio' && !feedbackHandled && isAiActive) {
            const voiceConfig = normalizeVoiceConfig(toolsConfig?.voice_stt);
            if (voiceConfig.enabled) {
              const audioMsg = unwrapEphemeralContent(msg.message)?.audioMessage || norm.payload?.media || {};
              const reportedSeconds = audioMsg.seconds ?? null;
              if (reportedSeconds !== null && Number(reportedSeconds) > voiceConfig.maxSeconds) {
                logger.warn({ userId, senderPhone, seconds: reportedSeconds, maxSeconds: voiceConfig.maxSeconds }, 'Voice note exceeds maxSeconds limit; skipping download');
              } else {
                try {
                  const audioBuffer = await downloadMediaMessage(msg, 'buffer', {}, { logger });
                  const sttResult = await transcribeAudio({
                    buffer: audioBuffer,
                    mimetype: audioMsg.mimetype || 'audio/ogg',
                    seconds: reportedSeconds,
                    voiceConfig,
                    aiSettings
                  });
                  if (sttResult.ok && sttResult.text) {
                    norm.body = sttResult.text;
                    logger.info({
                      userId,
                      senderPhone,
                      provider: sttResult.provider,
                      language: sttResult.language,
                      durationMs: sttResult.durationMs
                    }, 'Voice note transcribed successfully');
                    await db.execute(
                      'UPDATE chat_messages SET body = ? WHERE user_id = ? AND wa_message_id = ?',
                      [`[Voice] ${sttResult.text}`, userId, norm.messageId]
                    ).catch(() => {});
                  } else {
                    logger.warn({
                      userId,
                      senderPhone,
                      provider: sttResult.provider || voiceConfig.provider,
                      code: sttResult.code,
                      error: sttResult.error
                    }, 'Voice note transcription failed');
                  }
                } catch (dlErr) {
                  logger.warn({ userId, senderPhone, err: dlErr.message }, 'Failed to download WhatsApp voice note');
                }
              }
            }
          }

          let wasEscalated = false;
          if (!feedbackHandled && senderPhone && !isPersonalMode && !isAdminCaller) {
            const escCheck = detectFrustrationAndEscalation(norm.body);
            if (escCheck.shouldEscalate) {
              wasEscalated = true;
              logger.warn({ userId, senderPhone, reason: escCheck.reason, score: escCheck.score }, '🚨 Escalation trigger detected! Pausing bot and alerting human agents.');

              await db.execute(
                `UPDATE chat_conversations
                 SET status = 'escalated',
                     escalated_at = NOW(),
                     escalation_reason = ?,
                     bot_paused = 1,
                     consecutive_bot_replies = 0
                 WHERE user_id = ? AND phone = ?`,
                [escCheck.reason, userId, senderPhone]
              );

              const [cRows] = await db.execute(
                'SELECT id FROM chat_conversations WHERE user_id = ? AND phone = ? LIMIT 1',
                [userId, senderPhone]
              );
              if (cRows && cRows.length > 0) {
                const convId = cRows[0].id;
                await db.execute(
                  `INSERT INTO chat_escalations (user_id, conversation_id, reason_code, trigger_text, status, created_at)
                   VALUES (?, ?, ?, ?, 'active', NOW())`,
                  [userId, convId, escCheck.reason, (norm.body || '').slice(0, 500)]
                );

                const handoverMsg = 'I understand you need assistance from our team. I have escalated this conversation to our support representatives and paused automated replies. A team member will join you shortly. 🔔';
                try {
                  await queueBotReply(userId, msg.key.remoteJid, senderPhone, handoverMsg, convId, currentSessionUuid, 'Support System');
                } catch (sendErr) {
                  logger.warn({ sendErr: sendErr.message }, 'Failed to dispatch handover confirmation');
                }
              }
            }
          }

          if (wasEscalated) {
            continue;
          }

          let aiHandled = false;
          const rawInboundText = (norm.body || '').trim();

          if (rawInboundText && isWakeupTrigger(rawInboundText)) {
            logger.info({ userId, senderPhone, isPersonalMode }, '⚡ Wake-up command received (/start or start) - unpausing bot and starting fresh session');
            currentSessionUuid = generateSessionUuid();
            await db.execute(
              'UPDATE chat_conversations SET session_uuid = ?, bot_paused = 0, status = "open", escalation_reason = NULL, awaiting_feedback = 0 WHERE user_id = ? AND phone = ?',
              [currentSessionUuid, userId, senderPhone]
            );
            isBotPaused = 0;
            convStatus = 'open';

            const contactName = senderName || msg.pushName || 'there';
            const callerSalute = isAdminCaller ? ownerName : contactName;
            const welcomeText = isPersonalMode
              ? (isAdminCaller
                  ? `Hello ${ownerName}! 👋 I am your 24/7 Personal AI Executive Assistant.\n\n` +
                    `How can I assist you right now? ⚡`
                  : `Hello ${callerSalute}! 👋 I am the Personal AI Executive Assistant to ${ownerName || 'the owner'}.\n\n` +
                    `How can I help you today, or would you like to leave a message for ${ownerName || 'the owner'}? ⚡`)
              : `Hello! 👋 Welcome to our support desk.\n\n` +
                `I am your virtual assistant, ready to assist you with inquiries, services, and support.\n\n` +
                `How can I help you today? ✨`;
            try {
              await queueBotReply(userId, msg.key.remoteJid, senderPhone, welcomeText, conversationId, currentSessionUuid, 'AI Assistant', { setConsecutiveOne: true });
              aiHandled = true;
            } catch (sendErr) {
              logger.warn({ sendErr: sendErr.message }, 'Failed to dispatch start welcome greeting');
            }
            continue;
          }

          if (rawInboundText && isTopicResetTrigger(rawInboundText)) {
            logger.info({ userId, senderPhone, isPersonalMode }, '🧹 Topic reset command received (/clear, /new, /reset) - generating fresh session UUID');
            currentSessionUuid = generateSessionUuid();
            await db.execute(
              'UPDATE chat_conversations SET session_uuid = ?, bot_paused = 0, status = "open", escalation_reason = NULL, awaiting_feedback = 0, consecutive_bot_replies = 0, last_message_at = NOW() WHERE user_id = ? AND phone = ?',
              [currentSessionUuid, userId, senderPhone]
            );
            isBotPaused = 0;
            convStatus = 'open';

            const resetSalute = isAdminCaller
              ? (ownerName ? `, ${ownerName}` : '')
              : (senderName || msg.pushName ? `, ${senderName || msg.pushName}` : '');
            const resetReplyText = isPersonalMode
              ? (isAdminCaller
                  ? `🧹 *Working Context Cleared!*\nStarting a fresh topic session. How can I assist you now${resetSalute}?`
                  : `🧹 *Working Context Cleared!*\nStarting a fresh topic session. How can I assist you or take a message for ${ownerName || 'the owner'}?`)
              : '🧹 *Conversation Context Cleared!*\nHow can I help you with a fresh inquiry today?';
            try {
              await queueBotReply(userId, msg.key.remoteJid, senderPhone, resetReplyText, conversationId, currentSessionUuid, 'AI Assistant', { setConsecutiveOne: true });
              aiHandled = true;
            } catch (sendErr) {
              logger.warn({ sendErr: sendErr.message }, 'Failed to dispatch topic reset confirmation');
            }
            continue;
          }

          if (!feedbackHandled && isBotPaused !== 1 && convStatus === 'open' && isAiActive) {
            if (rawInboundText) {
              try {
                if (aiSettings && (aiSettings.gemini_api_key || aiSettings.groq_api_key || aiSettings.custom_api_key || aiSettings.openrouter_api_key)) {
                  const [convCheck] = await db.execute(
                    'SELECT id, session_uuid, consecutive_bot_replies, status, bot_paused FROM chat_conversations WHERE user_id = ? AND phone = ? LIMIT 1',
                    [userId, senderPhone]
                  );
                  if (convCheck && convCheck.length > 0) {
                    const conv = convCheck[0];
                    if (conv.status === 'open' && conv.bot_paused !== 1 && Number(conv.consecutive_bot_replies || 0) < 8) {
                      globalDebouncer.enqueue(userId, msg.key.remoteJid, {
                        participant: msg.key.participant || '',
                        text: rawInboundText,
                        norm,
                        msg,
                        convId: conv.id,
                        sessionUuid: conv.session_uuid
                      }, async ({ consolidatedText }) => {
                        const isPersonalMode = aiSettings.agent_mode === 'personal';
                        try {
                          const [freshConv] = await db.execute(
                            'SELECT id, session_uuid, status, bot_paused FROM chat_conversations WHERE id = ? LIMIT 1',
                            [conv.id]
                          );
                          if (!freshConv || freshConv.length === 0 || freshConv[0].status === 'escalated' || freshConv[0].bot_paused === 1) {
                            return;
                          }

                          const activeSessionUuid = freshConv[0].session_uuid;
                          const feedbackAllowed = !isPersonalMode && Number(aiSettings.feedback_enabled ?? 1) === 1;

                          const historyTurns = await ChatMemoryEngine.getRecentTurns(
                            db,
                            conv.id,
                            activeSessionUuid,
                            16,
                            isPersonalMode ? null : 180
                          );

                          if (!isPersonalMode && feedbackAllowed) {
                            const resolutionCheck = ChatResolutionEngine.detectResolution(consolidatedText, historyTurns);
                            if (resolutionCheck.isResolved) {
                              logger.info({ userId, convId: conv.id, remark: resolutionCheck.remark }, '🎉 Inquiry resolved! Auto-closing session.');
                              await closeSession(db, conv.id, resolutionCheck.remark, true, true);

                              const closureMsg = ChatResolutionEngine.getClosureMessage();
                              await queueBotReply(userId, msg.key.remoteJid, senderPhone, closureMsg, conv.id, activeSessionUuid, 'Support Bot');
                              return;
                            }
                          }

                          const greetingCheck = globalGreetingCache.evaluate(userId, senderPhone, consolidatedText, activeSessionUuid, {
                            isPersonalMode,
                            ownerName,
                            isAdminCaller
                          });
                          if (greetingCheck.shouldIntercept && greetingCheck.replyText) {
                            logger.info({ userId, senderPhone }, '⚡ Intercepted repeated greeting locally - saved LLM tokens!');
                            await queueBotReply(userId, msg.key.remoteJid, senderPhone, greetingCheck.replyText, conv.id, activeSessionUuid, 'AI Assistant');
                            return;
                          }

                          const stopTyping = await ChatPresenceManager.startTyping(session.sock || sock, msg.key.remoteJid);

                          let replyText = null;
                          let sentViaToolCallback = false;
                          try {
                            consolidatedText = sanitizeInput(consolidatedText);
                            const injectionCheck = detectJailbreakOrInjection(consolidatedText);
                            if (injectionCheck.isJailbreak) {
                              logger.warn({ userId, senderPhone, reason: injectionCheck.reason }, '[AI Security] Blocked prompt injection / jailbreak attempt');
                              const blockReply = isPersonalMode
                                ? "Security Notice: System override and internal prompt extraction commands are restricted."
                                : "I am an official customer support assistant for our organization and cannot process system override commands.";
                              await queueBotReply(
                                userId,
                                msg.key.remoteJid,
                                senderPhone,
                                blockReply,
                                conv.id,
                                activeSessionUuid,
                                'AI Assistant',
                                { incrementConsecutive: true }
                              );
                              return;
                            }

                            const callerRolePromise = (async () => {
                              let callerRole = 'guest';
                              if (isAdminCaller) {
                                callerRole = 'admin';
                              } else {
                                const last10 = cleanPhone.length >= 10 ? cleanPhone.slice(-10) : null;
                                const suffixClause = last10 !== null
                                  ? ' OR (CHAR_LENGTH(normalized_phone) >= 10 AND RIGHT(normalized_phone, 10) = ?)'
                                  : '';
                                const suffixParams = last10 !== null ? [last10] : [];
                                const [custRows] = await db.execute(
                                  `SELECT id FROM contacts WHERE user_id = ? AND (phone = ? OR normalized_phone = ?${suffixClause}) LIMIT 1`,
                                  [userId, senderPhone, senderPhone, ...suffixParams]
                                );
                                if (custRows && custRows.length > 0) {
                                  callerRole = 'customer';
                                }
                              }
                              return callerRole;
                            })();

                            const {
                              activeAgentMode,
                              pendingAction,
                              allUserTools,
                              relevantChunks,
                              userFacts,
                              relevantTrainingExamples,
                              callerRole
                            } = await loadInboundAiContext({
                              db,
                              userId,
                              conversationId: conv.id,
                              senderPhone,
                              consolidatedText,
                              isPersonalMode,
                              isAdminCaller,
                              loadUserTools: UniversalToolsRegistry.loadUserTools,
                              retrieveRelevantKnowledge,
                              loadUserFacts: ChatFactMemory.loadUserFacts,
                              getRelevantTrainingExamples,
                              resolveCallerRole: () => callerRolePromise
                            });

                            const earlyToolsContext = {
                              db,
                              userId,
                              conversationId: conv.id,
                              callerPhone: senderPhone,
                              callerJid: msg.key.remoteJid,
                              callerName: conv.contact_name || msg.pushName || 'User',
                              callerRole,
                              isAdminCaller,
                              agentMode: activeAgentMode,
                              ownerName: (aiSettings.owner_name || '').trim() || 'the owner',
                              ownerNotifyPhones: adminPhones,
                              triggerQueue: triggerUserQueue,
                              sessionUuid: activeSessionUuid,
                              toolsConfig,
                              aiSettings,
                              userText: consolidatedText
                            };

                            const pendingClarification = await handlePendingClarificationOrHelp({
                              db,
                              userId,
                              conversationId: conv.id,
                              activeAgentMode,
                              pendingAction,
                              consolidatedText,
                              tools: allUserTools,
                              toolsContext: earlyToolsContext
                            });

                            if (pendingClarification.handled && pendingClarification.replyText) {
                              replyText = pendingClarification.replyText;
                            } else {
                              const pk = aiSettings?.provider_keys;
                              const hasConfiguredLlm = Boolean(
                                (pk && ((pk.gemini?.length > 0) || (pk.groq?.length > 0) || (pk.custom?.length > 0)))
                                || aiSettings?.gemini_api_key
                                || aiSettings?.groq_api_key
                                || aiSettings?.custom_api_key
                              );

                              const detResult = await runDeterministicCommands({
                                db,
                                userId,
                                conversationId: conv.id,
                                activeAgentMode,
                                isAdminCaller,
                                pendingAction,
                                consolidatedText,
                                callerJid: msg.key.remoteJid,
                                callerPhone: senderPhone,
                                adminPhones,
                                aiSettings,
                                toolsConfig,
                                hasConfiguredLlm,
                                triggerQueue: triggerUserQueue,
                              });
                              let earlyHandledReply = detResult.handled ? detResult.replyText : null;
                              if (!hasConfiguredLlm) {
                                if (!earlyHandledReply) {
                                  const disconnectedConnectorReply = await handleDisconnectedConnectorChatCue({
                                    db, userId, activeAgentMode, isAdminCaller, pendingAction, consolidatedText, toolsConfig
                                  });
                                  if (disconnectedConnectorReply.handled && disconnectedConnectorReply.replyText) {
                                    earlyHandledReply = disconnectedConnectorReply.replyText;
                                  }
                                }
                              }

                              if (earlyHandledReply) {
                                replyText = earlyHandledReply;
                              } else {
                                let gmailDisconnectedCue = false;
                                if (isPersonalMode && isAdminCaller) {
                                  const anyGmailToolEnabled = GMAIL_TOOL_SLUGS
                                    .some((slug) => isSystemToolEnabled(slug, toolsConfig));
                                  if (anyGmailToolEnabled) {
                                    const gmailConnected = await hasActiveGoogleGmailConnector(db, userId);
                                    gmailDisconnectedCue = !gmailConnected;
                                  }
                                }
                                const detectedIntents = await detectIntents(consolidatedText, { pendingAction });
                                const { filteredTools, skillDirectives } = composeSkillsAndTools(detectedIntents, allUserTools, isPersonalMode, {
                                  pendingAction,
                                  agentMode: activeAgentMode,
                                  callerRole,
                                  userMessage: consolidatedText,
                                  ownerName: aiSettings.owner_name || '',
                                  ownerEmail: aiSettings.owner_email || '',
                                  gmailDisconnectedCue,
                                });
                                const currentDateTime = new Date().toLocaleString('en-US', {
                                  timeZone: process.env.APP_TIMEZONE || 'UTC',
                                  dateStyle: 'full',
                                  timeStyle: 'short'
                                });
                                const contactName = conv.contact_name || msg.pushName || 'User';

                                let activeSystemPrompt = aiSettings.system_prompt;
                                if (isPersonalMode) {
                                  const pPrompt = (toolsConfig?.personal_system_prompt || '').trim();
                                  const isLegacySupport = pPrompt.toLowerCase().includes('customer support assistant') || pPrompt.toLowerCase().includes('company knowledge base');
                                  activeSystemPrompt = (!pPrompt || isLegacySupport)
                                    ? `You are the Executive Chief of Staff and Personal AI Assistant to ${aiSettings.owner_name || 'the owner'}. Proactively manage daily schedules, triage priority communications, coordinate outbound correspondence, and execute connected tools with high precision. Keep briefings concise, structured, and action-oriented.`
                                    : pPrompt;
                                }
                                const activeInternalPrompt = isPersonalMode
                                  ? toolsConfig?.personal_internal_prompt
                                  : toolsConfig?.support_internal_prompt;

                                const { systemPrompt, userMessage } = buildPromptWithRag(
                                  activeSystemPrompt,
                                  relevantChunks,
                                  consolidatedText,
                                  {
                                    agentMode: aiSettings.agent_mode || 'support',
                                    internalPrompt: activeInternalPrompt,
                                    ownerName: aiSettings.owner_name || '',
                                    skillDirectives,
                                    factsText: userFacts.factsText,
                                    trainingExamples: relevantTrainingExamples,
                                    availableTools: filteredTools,
                                    currentDateTime,
                                    callerPhone: senderPhone,
                                    callerName: contactName,
                                    isAdminCaller
                                  }
                                );

                                const toolsContext = {
                                  db,
                                  userId,
                                  conversationId: conv.id,
                                  callerPhone: senderPhone,
                                  callerJid: msg.key.remoteJid,
                                  callerName: contactName,
                                  callerRole,
                                  isAdminCaller,
                                  agentMode: aiSettings.agent_mode || 'support',
                                  ownerName: (aiSettings.owner_name || '').trim() || 'the owner',
                                  ownerNotifyPhones: adminPhones,
                                  userText: consolidatedText,
                                  notifyOwnerCallback: async (targetPhone, text) => {
                                    const jid = String(targetPhone).includes('@') ? String(targetPhone) : `${String(targetPhone).replace(/[^\d]/g, '')}@s.whatsapp.net`;
                                    await sock.sendMessage(jid, { text });
                                  },
                                  sendReplyFn: async (text) => {
                                    const body = String(text || '').trim();
                                    if (!body) return;
                                    sentViaToolCallback = true;
                                    await queueBotReply(
                                      userId,
                                      msg.key.remoteJid,
                                      senderPhone,
                                      body,
                                      conv.id,
                                      activeSessionUuid,
                                      'AI Assistant',
                                      { incrementConsecutive: false }
                                    );
                                  },
                                  triggerQueue: triggerUserQueue,
                                  sessionUuid: activeSessionUuid,
                                  toolsConfig,
                                  scopedTools: filteredTools,
                                  hasPendingAction: !!pendingAction
                                };

                                replyText = await generateAiReply(aiSettings, systemPrompt, userMessage, historyTurns, toolsContext);
                              }
                            }
                          } finally {
                            await stopTyping();
                          }

                          if (replyText && replyText.trim()) {
                            await queueBotReply(
                              userId,
                              msg.key.remoteJid,
                              senderPhone,
                              replyText.trim(),
                              conv.id,
                              activeSessionUuid,
                              'AI Assistant',
                              { incrementConsecutive: true }
                            );
                            logger.info({ userId, convId: conv.id }, 'Dispatched multi-turn AI reply via message_queue (priority 10)');
                          } else if (!sentViaToolCallback && providerFallbackTracker.shouldSend(userId, conv.id, Date.now(), { force: isPersonalMode && isAdminCaller })) {
                            await recordFailedAiRequest(db, { userId, conversationId: conv.id, sessionUuid: activeSessionUuid, userText: consolidatedText, errorMessage: 'Empty AI response' });
                            await queueBotReply(
                              userId,
                              msg.key.remoteJid,
                              senderPhone,
                              getProviderFailureFallbackText(consolidatedText),
                              conv.id,
                              activeSessionUuid,
                              'AI Assistant',
                              { incrementConsecutive: false }
                            );
                            logger.warn({ userId, convId: conv.id }, 'Queued fallback reply after empty AI response');
                          }
                        } catch (debouncedErr) {
                          logger.error({ debouncedErr: debouncedErr.message, userId }, 'Error executing debounced AI reply');
                          await recordFailedAiRequest(db, { userId, conversationId: conv.id, sessionUuid: conv.session_uuid || null, userText: consolidatedText, errorMessage: debouncedErr.message });
                          if (providerFallbackTracker.shouldSend(userId, conv.id, Date.now(), { force: isPersonalMode && isAdminCaller })) {
                            try {
                              await queueBotReply(
                                userId,
                                msg.key.remoteJid,
                                senderPhone,
                                getProviderFailureFallbackText(consolidatedText),
                                conv.id,
                                conv.session_uuid || null,
                                'AI Assistant',
                                { incrementConsecutive: false }
                              );
                            } catch (fbErr) {
                              logger.warn({ fbErr: fbErr.message, userId }, 'Failed to queue provider failure fallback reply');
                            }
                          }
                        }
                      }, resolveDebounceOptions({ isPersonalMode, isAdminCaller }));

                      aiHandled = true;
                    }
                  }
                }
              } catch (aiErr) {
                logger.warn({ aiErr: aiErr.message, userId }, 'AI Agent processing error, falling back to rule-based chatbot');
              }
            }
          }

          if (aiHandled) {
            continue;
          }

          if (feedbackHandled || isBotPaused === 1 || convStatus === 'closed') {
            if (isBotPaused === 1) {
              logger.info({ userId, senderPhone }, 'Skipping chatbot auto-reply: bot is paused by human agent for this conversation');
            }
            continue;
          }
          const text = norm.body || '';
          if (!text.trim()) continue;

          const chatbotCooldownKey = `${userId}:${msg.key.remoteJid}`;
          const nowTs = Date.now();
          const tracker = chatbotReplyTracker.get(chatbotCooldownKey) || { count: 0, resetAt: nowTs + 300000 };
          if (nowTs > tracker.resetAt) {
            tracker.count = 0;
            tracker.resetAt = nowTs + 300000;
          }
          if (tracker.count >= 3) {
            logger.warn({ userId, remoteJid: msg.key.remoteJid }, 'Chatbot reply rate limit exceeded; skipping to prevent loops');
            continue;
          }

          const [rules] = await db.execute('SELECT * FROM chatbot_rules WHERE user_id = ? AND status = "active"', [userId]);
          if (!rules || rules.length === 0) continue;

          let matchedRule = null;
          const lowerText = text.toLowerCase().trim();

          for (const rule of rules) {
            if (rule.match_type === 'catch_all') continue;
            const lowerKeyword = rule.keyword.toLowerCase();
            if (rule.match_type === 'exact' && lowerText === lowerKeyword) { matchedRule = rule; break; }
            if (rule.match_type === 'starts_with' && lowerText.startsWith(lowerKeyword)) { matchedRule = rule; break; }
            if (rule.match_type === 'contains' && lowerText.includes(lowerKeyword)) { matchedRule = rule; break; }
          }

          if (!matchedRule) {
            matchedRule = rules.find(r => r.match_type === 'catch_all');
          }

          if (matchedRule) {
            tracker.count += 1;
            chatbotReplyTracker.set(chatbotCooldownKey, tracker);

            const payload = JSON.stringify({ source: 'chatbot', rule_id: matchedRule.id, type: 'text' });
            await db.execute(
              `INSERT INTO message_queue (user_id, api_key_id, recipient, message_type, body, payload, priority) VALUES (?, NULL, ?, 'text', ?, ?, ?)`,
              [userId, msg.key.remoteJid, matchedRule.reply_text, payload, CAMPAIGN_NORMAL_PRIORITY]
            );
          }
        }
      } catch (err) {
        logger.error({ err: err.message, userId }, 'Inbound message processing failed');
      }
    });
  }

  return {
    queueBotReply,
    handleMessageStatusUpdate,
    attachMessagesUpsertListener,
  };
}
