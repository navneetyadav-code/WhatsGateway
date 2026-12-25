import { structuredConsole } from './structured-log.mjs';
/**
 * WhatsApp Multi-Turn Conversation Memory Engine
 * -----------------------------------------------
 * Retrieves, windows, and structures recent conversation dialogue turns
 * from the database to give the AI engine human-like conversational memory.
 * Preserves multi-hour context continuity while avoiding prompt bloat.
 */

export class ChatMemoryEngine {
  /**
   * Fetch recent dialogue turns for the active working session
   * @param {Object} db - MySQL connection/pool
   * @param {number|string} conversationId
   * @param {string} [sessionUuid]
   * @param {number} [maxTurns=16] - Max historical messages to include
   * @param {number|null} [ttlMinutes=null] - Inactivity decay window in minutes (null = disabled)
   * @returns {Promise<Array<{ senderType: string, body: string, role: string, openAiRole: string }>>}
   */
  static async getRecentTurns(db, conversationId, sessionUuid = null, maxTurns = 16, ttlMinutes = null) {
    if (!conversationId) return [];

    let query = `
      SELECT sender_type, body, created_at
      FROM chat_messages
      WHERE conversation_id = ?
        AND message_type = 'text'
        AND body IS NOT NULL
        AND TRIM(body) != ''
    `;
    const params = [conversationId];

    if (sessionUuid) {
      // Strict session boundary: never bleed turns across /clear, /start, or mode switches
      query += ' AND session_uuid = ?';
      params.push(sessionUuid);
    }

    if (ttlMinutes && Number(ttlMinutes) > 0) {
      query += ' AND created_at >= NOW() - INTERVAL ? MINUTE';
      params.push(Number(ttlMinutes));
    }

    const safeTurns = Math.max(2, Math.min(parseInt(maxTurns, 10) || 16, 30));
    query += ` ORDER BY id DESC LIMIT ${safeTurns}`;

    try {
      const [rows] = await db.execute(query, params);
      if (!rows || rows.length === 0) return [];

      // Reverse to chronological order (oldest to newest)
      const chronological = rows.reverse();

      return chronological.map(r => {
        const isUser = r.sender_type === 'contact';
        return {
          senderType: r.sender_type,
          body: (r.body || '').trim(),
          role: isUser ? 'user' : 'model',
          openAiRole: isUser ? 'user' : 'assistant'
        };
      });
    } catch (err) {
      structuredConsole.warn('[ChatMemoryEngine] Failed to retrieve turns:', err.message);
      return [];
    }
  }

  /**
   * Strip trailing user/contact turns that duplicate currentMessage (exact or debounced line match).
   */
  static stripTrailingCurrentMessage(historyTurns, currentMessage) {
    const cleanTurns = Array.isArray(historyTurns) ? [...historyTurns] : [];
    if (cleanTurns.length === 0 || !currentMessage) return cleanTurns;
    const normCurrent = String(currentMessage).trim().toLowerCase();
    const currentLines = new Set(
      normCurrent.split(/\r?\n/).map(l => l.trim()).filter(Boolean)
    );
    while (cleanTurns.length > 0) {
      const last = cleanTurns[cleanTurns.length - 1];
      const isUserTurn = last.role === 'user' || last.openAiRole === 'user' || last.senderType === 'contact';
      if (!isUserTurn) break;
      const lastNorm = String(last.body || '').trim().toLowerCase();
      if (lastNorm && (lastNorm === normCurrent || currentLines.has(lastNorm))) {
        cleanTurns.pop();
      } else {
        break;
      }
    }
    return cleanTurns;
  }

  /**
   * Enforce a character budget on conversation history so systemPrompt + history + userMessage
   * stay within provider context/TPM limits. Drops oldest turns first.
   */
  static trimHistoryToBudget(historyTurns, maxHistoryChars = 12000) {
    const turns = Array.isArray(historyTurns) ? historyTurns : [];
    if (turns.length === 0 || maxHistoryChars <= 0) return [];
    const kept = [];
    let used = 0;
    for (let i = turns.length - 1; i >= 0; i--) {
      const body = String(turns[i]?.body || '');
      const len = body.length + 24;
      if (used + len > maxHistoryChars) {
        if (kept.length === 0 && maxHistoryChars > 80) {
          kept.unshift({ ...turns[i], body: body.slice(0, maxHistoryChars - 24) });
        }
        break;
      }
      kept.unshift(turns[i]);
      used += len;
    }
    return kept;
  }

  /**
   * Build Gemini-compatible contents array including history with strict deduplication
   * @param {string} systemPrompt
   * @param {Array<{ role: string, body: string }>} historyTurns
   * @param {string} currentMessage
   * @returns {Array<{ role: string, parts: Array<{ text: string }> }>}
   */
  static buildGeminiContents(systemPrompt, historyTurns, currentMessage, useNativeSystemInstruction = true) {
    const contents = [];
    const systemPrefix = (!useNativeSystemInstruction && systemPrompt) ? `[Instructions]\n${systemPrompt}\n\n` : '';

    // Filter out currentMessage (including debounced multi-line splits) from trailing history
    const cleanTurns = ChatMemoryEngine.stripTrailingCurrentMessage(historyTurns, currentMessage);

    if (cleanTurns.length === 0) {
      contents.push({
        role: 'user',
        parts: [{ text: systemPrefix ? `${systemPrefix}[Customer Message]\n${currentMessage}` : currentMessage }]
      });
      return contents;
    }

    // Append history turns with role alternation normalization
    for (let i = 0; i < cleanTurns.length; i++) {
      const turn = cleanTurns[i];
      let turnText = (turn.body || '').trim();
      if (!turnText) continue;

      if (i === 0 && systemPrefix && turn.role === 'user') {
        turnText = `${systemPrefix}[Customer Message]\n${turnText}`;
      }

      const mappedRole = (turn.role === 'model' || turn.senderType === 'bot') ? 'model' : 'user';

      // Ensure strict alternation in contents (merge consecutive turns of same role)
      if (contents.length > 0 && contents[contents.length - 1].role === mappedRole) {
        contents[contents.length - 1].parts[0].text += `\n${turnText}`;
      } else {
        contents.push({
          role: mappedRole,
          parts: [{ text: turnText }]
        });
      }
    }

    // Ensure contents list does not start with 'model' (Gemini API requirement)
    if (contents.length > 0 && contents[0].role === 'model') {
      contents.unshift({
        role: 'user',
        parts: [{ text: 'Hello' }]
      });
    }

    // Append current message as the final user turn (merge if previous turn was user)
    if (contents.length > 0 && contents[contents.length - 1].role === 'user') {
      contents[contents.length - 1].parts[0].text += `\n${currentMessage}`;
    } else {
      contents.push({
        role: 'user',
        parts: [{ text: currentMessage }]
      });
    }

    return contents;
  }

  /**
   * Build OpenAI / Groq compatible messages array including history with strict deduplication
   * @param {string} systemPrompt
   * @param {Array<{ openAiRole: string, body: string }>} historyTurns
   * @param {string} currentMessage
   * @returns {Array<{ role: string, content: string }>}
   */
  static buildOpenAiMessages(systemPrompt, historyTurns, currentMessage) {
    const messages = [];

    if (systemPrompt) {
      messages.push({ role: 'system', content: systemPrompt });
    }

    // Filter out currentMessage (including debounced multi-line splits) from trailing history
    const cleanTurns = ChatMemoryEngine.stripTrailingCurrentMessage(historyTurns, currentMessage);

    if (cleanTurns.length > 0) {
      for (const turn of cleanTurns) {
        messages.push({
          role: turn.openAiRole || (turn.senderType === 'contact' ? 'user' : 'assistant'),
          content: turn.body
        });
      }
    }

    messages.push({ role: 'user', content: currentMessage });
    return messages;
  }

  /**
   * Format history as a plain-text transcript (useful for prompt injection & RAG)
   * @param {Array<{ senderType: string, body: string }>} historyTurns
   * @returns {string}
   */
  static formatTranscript(historyTurns) {
    if (!historyTurns || historyTurns.length === 0) return '';
    return historyTurns
      .map(t => `${t.senderType === 'contact' ? 'Customer' : 'Assistant'}: ${t.body}`)
      .join('\n');
  }
}
