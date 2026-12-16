import { decryptCredential, encryptCredential } from './crypto-helper.mjs';
import { fenceUntrustedData, sanitizeUntrustedText } from './prompt-guard.mjs';
import { hasActiveEmailConnector } from './email-connector.mjs';
import { isSystemToolEnabled, GMAIL_TOOL_SLUGS } from './system-tools/index.mjs';
import { detectUserLanguage, tDigest } from './digest-i18n.mjs';

const GOOGLE_TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
const GMAIL_API_BASE = 'https://gmail.googleapis.com/gmail/v1/users/me';
export const GOOGLE_GMAIL_READONLY_SCOPE = 'https://www.googleapis.com/auth/gmail.readonly';
export const GOOGLE_GMAIL_SEND_SCOPE = 'https://www.googleapis.com/auth/gmail.send';
export const GOOGLE_GMAIL_MODIFY_SCOPE = 'https://www.googleapis.com/auth/gmail.modify';

function toMysqlUtcDatetime(ms) {
  return new Date(ms).toISOString().slice(0, 19).replace('T', ' ');
}

function parseMysqlUtcMs(val) {
  if (!val) return NaN;
  const s = String(val).trim();
  if (!s) return NaN;
  const iso = s.includes('T') ? s : s.replace(' ', 'T') + 'Z';
  return Date.parse(iso);
}

/**
 * Checks whether the user has an active connected Google OAuth connector with Gmail read scope.
 */
export async function hasActiveGoogleGmailConnector(db, userId) {
  if (!db || !userId) return false;
  try {
    const [rows] = await db.execute(
      `SELECT status, access_token_enc, scopes
       FROM user_oauth_connectors
       WHERE user_id = ? AND provider = 'google'
       LIMIT 1`,
      [userId]
    );
    const row = rows?.[0];
    if (!row || row.status !== 'connected' || !row.access_token_enc) {
      return false;
    }
    const scopes = String(row.scopes || '').trim().split(/\s+/).filter(Boolean);
    return scopes.includes(GOOGLE_GMAIL_READONLY_SCOPE);
  } catch {
    return false;
  }
}

/**
 * Checks whether the user has an active connected Google OAuth connector with Gmail send scope.
 */
export async function hasActiveGoogleGmailSendConnector(db, userId) {
  if (!db || !userId) return false;
  try {
    const [rows] = await db.execute(
      `SELECT status, access_token_enc, scopes
       FROM user_oauth_connectors
       WHERE user_id = ? AND provider = 'google'
       LIMIT 1`,
      [userId]
    );
    const row = rows?.[0];
    if (!row || row.status !== 'connected' || !row.access_token_enc) {
      return false;
    }
    const scopes = String(row.scopes || '').trim().split(/\s+/).filter(Boolean);
    return scopes.includes(GOOGLE_GMAIL_SEND_SCOPE);
  } catch {
    return false;
  }
}

/**
 * Checks whether the user has an active connected Google OAuth connector with Gmail modify scope.
 */
export async function hasActiveGoogleGmailModifyConnector(db, userId) {
  if (!db || !userId) return false;
  try {
    const [rows] = await db.execute(
      `SELECT status, access_token_enc, scopes
       FROM user_oauth_connectors
       WHERE user_id = ? AND provider = 'google'
       LIMIT 1`,
      [userId]
    );
    const row = rows?.[0];
    if (!row || row.status !== 'connected' || !row.access_token_enc) {
      return false;
    }
    const scopes = String(row.scopes || '').trim().split(/\s+/).filter(Boolean);
    return scopes.includes(GOOGLE_GMAIL_MODIFY_SCOPE);
  } catch {
    return false;
  }
}

async function markConnectorStatus(db, userId, status, errorMsg) {
  try {
    await db.execute(
      `UPDATE user_oauth_connectors
       SET status = ?, last_error = ?, updated_at = NOW()
       WHERE user_id = ? AND provider = 'google'`,
      [status, String(errorMsg || '').slice(0, 490), userId]
    );
  } catch {
    // ignore status persistence error
  }
}

/**
 * Resolves a valid Google OAuth access token, refreshing it automatically when expired.
 * Never fails silently on revoked/expired tokens.
 */
export async function getValidGoogleAccessToken(db, userId, { fetchImpl = fetch, nowMs = Date.now() } = {}) {
  if (!db || !userId) {
    return { error: 'Missing user or database context for Google connector.' };
  }

  let rows;
  try {
    [rows] = await db.execute(
      `SELECT client_id_enc, client_secret_enc, access_token_enc, refresh_token_enc,
              token_expires_at, scopes, connected_email, status
       FROM user_oauth_connectors
       WHERE user_id = ? AND provider = 'google'
       LIMIT 1`,
      [userId]
    );
  } catch (err) {
    return { error: `Google connector lookup failed: ${err.message}` };
  }

  const row = rows?.[0];
  if (!row || row.status === 'not_configured' || row.status === 'configured') {
    return { error: 'Google account is not connected. Please connect it from the Connectors page.' };
  }
  if (row.status === 'revoked' || row.status === 'expired') {
    return { error: 'Google authorization has expired or been revoked. Please reconnect your Google account from the Connectors page.' };
  }
  if (row.status !== 'connected' || !row.access_token_enc) {
    return { error: 'Google connector is unavailable. Please reconnect from the Connectors page.' };
  }

  let accessToken = '';
  try {
    accessToken = decryptCredential(row.access_token_enc);
  } catch {
    accessToken = '';
  }

  const expiresMs = parseMysqlUtcMs(row.token_expires_at);
  const needsRefresh = !accessToken || !Number.isFinite(expiresMs) || (expiresMs - nowMs <= 60_000);

  if (!needsRefresh) {
    return { accessToken, connectedEmail: row.connected_email || null };
  }
  return refreshGoogleAccessTokenLocked(db, userId, row, { fetchImpl, nowMs });
}

const tokenRefreshInFlight = new Map();

async function refreshGoogleAccessTokenLocked(db, userId, row, { fetchImpl = fetch, nowMs = Date.now() } = {}) {
  const key = String(userId);
  if (tokenRefreshInFlight.has(key)) {
    return tokenRefreshInFlight.get(key);
  }
  const p = (async () => {
    let refreshToken = '';
    let clientId = '';
    let clientSecret = '';
    try {
      refreshToken = row.refresh_token_enc ? decryptCredential(row.refresh_token_enc) : '';
      clientId = row.client_id_enc ? decryptCredential(row.client_id_enc) : '';
      clientSecret = row.client_secret_enc ? decryptCredential(row.client_secret_enc) : '';
    } catch {
      refreshToken = '';
    }

    if (!refreshToken || !clientId || !clientSecret) {
      await markConnectorStatus(db, userId, 'expired', 'Refresh token or OAuth client credentials missing. Reconnect Google.');
      return { error: 'Google access token expired and cannot be refreshed. Please reconnect your Google account from the Connectors page.' };
    }

    const body = new URLSearchParams({
      client_id: clientId,
      client_secret: clientSecret,
      refresh_token: refreshToken,
      grant_type: 'refresh_token',
    });

    let resp;
    let data = {};
    try {
      resp = await fetchImpl(GOOGLE_TOKEN_ENDPOINT, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString(),
      });
      data = await resp.json().catch(() => ({}));
    } catch (err) {
      return { error: `Failed to refresh Google access token: ${err.message}` };
    }

    if (!resp.ok || !data.access_token) {
      const errCode = String(data.error || '').toLowerCase();
      const isRevoked = errCode === 'invalid_grant' || resp.status === 400 || resp.status === 401;
      const nextStatus = isRevoked ? 'revoked' : 'expired';
      const msg = data.error_description || data.error || `HTTP ${resp.status}`;
      await markConnectorStatus(db, userId, nextStatus, msg);
      return { error: 'Google authorization expired or was revoked. Please reconnect your Google account from the Connectors page.' };
    }

    const newAccessEnc = encryptCredential(String(data.access_token));
    const newRefreshEnc = data.refresh_token ? encryptCredential(String(data.refresh_token)) : row.refresh_token_enc;
    const expiresIn = Math.max(60, Number(data.expires_in || 3600));
    const nextExpiryUtc = toMysqlUtcDatetime(nowMs + expiresIn * 1000);

    await db.execute(
      `UPDATE user_oauth_connectors
       SET access_token_enc = ?, refresh_token_enc = ?, token_expires_at = ?, status = 'connected', last_error = NULL, updated_at = NOW()
       WHERE user_id = ? AND provider = 'google'`,
      [newAccessEnc, newRefreshEnc, nextExpiryUtc, userId]
    );

    return { accessToken: String(data.access_token), connectedEmail: row.connected_email || null };
  })();

  tokenRefreshInFlight.set(key, p);
  try {
    return await p;
  } finally {
    tokenRefreshInFlight.delete(key);
  }
}

export async function handleGmailApiAuthOrQuotaError(db, userId, resp, contextLabel = 'Gmail API') {
  if (!resp || (resp.status !== 401 && resp.status !== 403)) return null;
  if (resp.status === 401) {
    await markConnectorStatus(db, userId, 'revoked', `${contextLabel} returned HTTP 401`);
    return { error: `Google ${contextLabel} access was revoked or expired. Please reconnect your Google account from the Connectors page.` };
  }
  const errBody = await resp.json().catch(() => ({}));
  const reason = String(errBody?.error?.errors?.[0]?.reason || errBody?.error?.status || errBody?.error?.message || '').toLowerCase();
  if (/ratelimit|userratelimit|quotaexceeded|dailylimit/.test(reason)) {
    return { error: 'Google Gmail rate limit reached. Please try again in a moment.' };
  }
  if (/insufficientpermissions|scope_insufficient|insufficient/.test(reason)) {
    return { error: 'Google Gmail permission scope missing. Please reconnect Google with the required permission on the Connectors page.' };
  }
  await markConnectorStatus(db, userId, 'revoked', `${contextLabel} returned HTTP 403`);
  return { error: `Google ${contextLabel} access was revoked or denied. Please reconnect your Google account from the Connectors page.` };
}

function getHeader(headers = [], name) {
  const target = String(name).toLowerCase();
  const found = (Array.isArray(headers) ? headers : []).find(
    (h) => String(h?.name || '').toLowerCase() === target
  );
  return found ? String(found.value || '') : '';
}

function decodeBase64Url(str) {
  if (!str) return '';
  const b64 = String(str).replace(/-/g, '+').replace(/_/g, '/');
  try {
    return Buffer.from(b64, 'base64').toString('utf8');
  } catch {
    return '';
  }
}

export function decodeHtmlEntities(str) {
  return String(str || '')
    .replace(/&amp;/gi, '&')
    .replace(/&lt;/gi, '<')
    .replace(/&gt;/gi, '>')
    .replace(/&quot;/gi, '"')
    .replace(/&#39;|&apos;/gi, "'")
    .replace(/&nbsp;/gi, ' ')
    .replace(/&#(\d+);/g, (_, code) => {
      const n = Number(code);
      return Number.isFinite(n) && n > 0 && n < 0x10ffff ? String.fromCodePoint(n) : '';
    })
    .replace(/&#x([0-9a-f]+);/gi, (_, hex) => {
      const n = parseInt(hex, 16);
      return Number.isFinite(n) && n > 0 && n < 0x10ffff ? String.fromCodePoint(n) : '';
    });
}

function extractAttachments(payload) {
  const names = [];
  const queue = payload ? [payload] : [];
  while (queue.length > 0) {
    const part = queue.shift();
    if (!part) continue;
    const filename = String(part.filename || '').trim();
    if (filename && (part.body?.attachmentId || part.body?.size > 0)) {
      names.push(sanitizeUntrustedText(decodeHtmlEntities(filename), 120));
    }
    if (Array.isArray(part.parts)) {
      queue.push(...part.parts);
    }
  }
  return names;
}

function stripHtmlTags(html) {
  return String(html || '')
    .replace(/<style[\s\S]*?<\/style>/gi, ' ')
    .replace(/<script[\s\S]*?<\/script>/gi, ' ')
    .replace(/<[^>]+>/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

function extractEmailBody(payload) {
  if (!payload || typeof payload !== 'object') return '';

  const queue = [payload];
  let htmlFallback = '';
  while (queue.length > 0) {
    const part = queue.shift();
    if (!part) continue;
    const mime = String(part.mimeType || '').toLowerCase();
    if (mime === 'text/plain' && part.body?.data) {
      const text = decodeBase64Url(part.body.data).trim();
      if (text) return text;
    }
    if (mime === 'text/html' && part.body?.data && !htmlFallback) {
      htmlFallback = stripHtmlTags(decodeBase64Url(part.body.data));
    }
    if (Array.isArray(part.parts)) {
      queue.push(...part.parts);
    }
  }
  if (payload.body?.data) {
    return decodeBase64Url(payload.body.data).trim();
  }
  return htmlFallback;
}

/**
 * Searches Gmail messages using Gmail API q syntax and returns untrusted-fenced metadata.
 */
export async function gmailSearchMessages(db, userId, {
  query = '',
  maxResults = 5,
  fetchImpl = fetch,
  nowMs = Date.now(),
} = {}) {
  const auth = await getValidGoogleAccessToken(db, userId, { fetchImpl, nowMs });
  if (auth.error) return { error: auth.error };

  const limit = Math.min(Math.max(Number(maxResults) || 5, 1), 10);
  const params = new URLSearchParams({ maxResults: String(limit) });
  if (String(query || '').trim()) {
    params.set('q', String(query).trim());
  }

  let listResp;
  try {
    listResp = await fetchImpl(`${GMAIL_API_BASE}/messages?${params.toString()}`, {
      headers: { Authorization: `Bearer ${auth.accessToken}` },
    });
  } catch (err) {
    return { error: `Gmail search request failed: ${err.message}` };
  }

  const authErr = await handleGmailApiAuthOrQuotaError(db, userId, listResp, 'Gmail');
  if (authErr) return authErr;
  if (!listResp.ok) {
    return { error: `Gmail search failed with HTTP ${listResp.status}.` };
  }

  const listData = await listResp.json().catch(() => ({}));
  const refs = Array.isArray(listData.messages) ? listData.messages.slice(0, limit) : [];
  if (refs.length === 0) {
    return {
      success: true,
      count: 0,
      messages: [],
      fenced_summary: fenceUntrustedData('gmail_search_results', 'No matching emails found.', 500),
    };
  }

  const items = [];
  for (const ref of refs) {
    const id = String(ref?.id || '').trim();
    if (!id) continue;
    try {
      const metaUrl = `${GMAIL_API_BASE}/messages/${encodeURIComponent(id)}?format=metadata&metadataHeaders=Subject&metadataHeaders=From&metadataHeaders=Date`;
      const mResp = await fetchImpl(metaUrl, {
        headers: { Authorization: `Bearer ${auth.accessToken}` },
      });
      if (!mResp.ok) continue;
      const mData = await mResp.json().catch(() => ({}));
      const hdrs = mData.payload?.headers || [];
      items.push({
        id,
        from: sanitizeUntrustedText(getHeader(hdrs, 'From') || '(unknown sender)', 180),
        subject: sanitizeUntrustedText(getHeader(hdrs, 'Subject') || '(no subject)', 220),
        date: sanitizeUntrustedText(getHeader(hdrs, 'Date') || '', 80),
        snippet: sanitizeUntrustedText(mData.snippet || '', 300),
      });
    } catch {
      // skip single failed metadata fetch
    }
  }

  const formattedLines = items.map((m, i) =>
    `${i + 1}. [id:${m.id}] From: ${m.from} | Subject: ${m.subject} | Date: ${m.date}\n   Snippet: ${m.snippet}`
  ).join('\n');

  return {
    success: true,
    count: items.length,
    messages: items,
    fenced_results: fenceUntrustedData('gmail_search_results', formattedLines, 3500),
  };
}

/**
 * Reads a single Gmail message by ID and fences headers + body as untrusted data.
 */
export async function gmailReadMessage(db, userId, {
  messageId,
  fetchImpl = fetch,
  nowMs = Date.now(),
} = {}) {
  const id = String(messageId || '').trim();
  if (!id) return { error: 'message_id is required to read an email.' };

  const auth = await getValidGoogleAccessToken(db, userId, { fetchImpl, nowMs });
  if (auth.error) return { error: auth.error };

  let resp;
  try {
    resp = await fetchImpl(`${GMAIL_API_BASE}/messages/${encodeURIComponent(id)}?format=full`, {
      headers: { Authorization: `Bearer ${auth.accessToken}` },
    });
  } catch (err) {
    return { error: `Gmail read request failed: ${err.message}` };
  }

  const authErr = await handleGmailApiAuthOrQuotaError(db, userId, resp, 'Gmail');
  if (authErr) return authErr;
  if (resp.status === 404) {
    return { error: `Email "${id}" was not found.` };
  }
  if (!resp.ok) {
    return { error: `Gmail read failed with HTTP ${resp.status}.` };
  }

  const data = await resp.json().catch(() => ({}));
  const hdrs = data.payload?.headers || [];
  const from = sanitizeUntrustedText(decodeHtmlEntities(getHeader(hdrs, 'From') || '(unknown)'), 200);
  const to = sanitizeUntrustedText(decodeHtmlEntities(getHeader(hdrs, 'To') || ''), 200);
  const subject = sanitizeUntrustedText(decodeHtmlEntities(getHeader(hdrs, 'Subject') || '(no subject)'), 250);
  const date = sanitizeUntrustedText(decodeHtmlEntities(getHeader(hdrs, 'Date') || ''), 100);
  const rawBody = decodeHtmlEntities(extractEmailBody(data.payload) || data.snippet || '');
  const attachments = extractAttachments(data.payload);

  const fencedEmail = fenceUntrustedData(
    'gmail_email_body',
    `From: ${from}\nTo: ${to}\nDate: ${date}\nSubject: ${subject}` +
    (attachments.length ? `\nAttachments: ${attachments.join(', ')}` : '') +
    `\n\n${rawBody}`,
    4000
  );

  return {
    success: true,
    id,
    from,
    to,
    subject,
    date,
    attachments,
    body_text: sanitizeUntrustedText(rawBody, 3000),
    fenced_email: fencedEmail,
  };
}

function sanitizeHeaderValue(val) {
  return String(val || '').replace(/[\r\n]+/g, ' ').trim();
}

/**
 * Sends an email via Gmail API users.messages.send using the owner's connected Google OAuth token.
 */
export async function gmailSendMessage(db, userId, {
  to,
  subject,
  body,
  fetchImpl = fetch,
  nowMs = Date.now(),
} = {}) {
  const cleanTo = sanitizeHeaderValue(to);
  const cleanSubject = sanitizeHeaderValue(subject);
  const cleanBody = String(body || '').trim();

  if (!cleanTo || !/^[^\s@<>]+@[^\s@<>]+\.[^\s@<>]+$/.test(cleanTo)) {
    return { error: 'A valid recipient email address is required.' };
  }
  if (!cleanSubject) {
    return { error: 'Email subject is required.' };
  }
  if (!cleanBody) {
    return { error: 'Email body is required.' };
  }

  const hasSendScope = await hasActiveGoogleGmailSendConnector(db, userId);
  if (!hasSendScope) {
    return { error: 'Google Gmail send permission is not connected. Please connect or reconnect Google on the Connectors page.' };
  }

  const auth = await getValidGoogleAccessToken(db, userId, { fetchImpl, nowMs });
  if (auth.error) return { error: auth.error };

  const mimeLines = [
    ...(auth.connectedEmail ? [`From: ${sanitizeHeaderValue(auth.connectedEmail)}`] : []),
    `To: ${cleanTo}`,
    `Subject: ${cleanSubject}`,
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    '',
    cleanBody
  ];
  const raw = Buffer.from(mimeLines.join('\r\n'), 'utf8').toString('base64url');

  let resp;
  try {
    resp = await fetchImpl(`${GMAIL_API_BASE}/messages/send`, {
      method: 'POST',
      headers: {
        Authorization: `Bearer ${auth.accessToken}`,
        'Content-Type': 'application/json',
      },
      body: JSON.stringify({ raw }),
    });
  } catch (err) {
    return { error: `Gmail send request failed: ${err.message}` };
  }

  const authErr = await handleGmailApiAuthOrQuotaError(db, userId, resp, 'Gmail send');
  if (authErr) return authErr;
  if (!resp.ok) {
    const errData = await resp.json().catch(() => ({}));
    const errMsg = errData?.error?.message || `HTTP ${resp.status}`;
    return { error: `Gmail send failed: ${errMsg}` };
  }

  const data = await resp.json().catch(() => ({}));
  return {
    success: true,
    ok: true,
    sent: true,
    message_id: data.id || null,
    thread_id: data.threadId || null,
    to: cleanTo,
    subject: cleanSubject,
    message: `✅ *Email Sent via Gmail*\nTo: ${cleanTo}\nSubject: ${cleanSubject}`,
  };
}

/**
 * Low-level Gmail label modify with an already-resolved access token.
 * Throws on HTTP failure so callers decide how to report it.
 */
export async function modifyGmailLabels(accessToken, messageId, { addLabelIds = [], removeLabelIds = [], fetchImpl = fetch } = {}) {
  const resp = await fetchImpl(`${GMAIL_API_BASE}/messages/${encodeURIComponent(messageId)}/modify`, {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${accessToken}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({ addLabelIds, removeLabelIds }),
    signal: typeof AbortSignal?.timeout === 'function' ? AbortSignal.timeout(15000) : undefined,
  });
  if (!resp.ok) {
    throw new Error(`Gmail modify failed with HTTP ${resp.status}`);
  }
}

/**
 * Returns the Gmail label id for a name, creating the label when missing.
 */
export async function ensureGmailLabelId(accessToken, labelName, { fetchImpl = fetch } = {}) {
  const target = String(labelName || '').trim();
  if (!target) throw new Error('Label name is empty.');

  const listResp = await fetchImpl(`${GMAIL_API_BASE}/labels`, {
    headers: { Authorization: `Bearer ${accessToken}` },
    signal: typeof AbortSignal?.timeout === 'function' ? AbortSignal.timeout(15000) : undefined,
  });
  if (listResp.ok) {
    const data = await listResp.json().catch(() => ({}));
    const existing = (Array.isArray(data.labels) ? data.labels : []).find(
      (l) => String(l.name || '').toLowerCase() === target.toLowerCase()
    );
    if (existing?.id) return existing.id;
  }

  const createResp = await fetchImpl(`${GMAIL_API_BASE}/labels`, {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${accessToken}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({
      name: target,
      labelListVisibility: 'labelShow',
      messageListVisibility: 'show',
    }),
    signal: typeof AbortSignal?.timeout === 'function' ? AbortSignal.timeout(15000) : undefined,
  });
  if (!createResp.ok) {
    throw new Error(`Could not create Gmail label "${target}" (HTTP ${createResp.status})`);
  }
  const created = await createResp.json().catch(() => ({}));
  return created.id;
}

/**
 * Modifies one Gmail message's labels for the connected owner.
 * Enforces gmail.modify scope before any API call; never deletes/trashes.
 * Pass labelName to resolve/create a user label and add it.
 */
export async function gmailModifyMessage(db, userId, {
  messageId,
  addLabelIds = [],
  removeLabelIds = [],
  labelName = null,
  fetchImpl = fetch,
  nowMs = Date.now(),
} = {}) {
  const id = String(messageId || '').trim();
  if (!id) return { error: 'message_id is required to modify an email.' };

  const hasModifyScope = await hasActiveGoogleGmailModifyConnector(db, userId);
  if (!hasModifyScope) {
    return { error: 'Gmail modify permission is not connected yet. Please open the Connectors page and Reconnect Google so mark-read/archive actions can work.' };
  }

  const auth = await getValidGoogleAccessToken(db, userId, { fetchImpl, nowMs });
  if (auth.error) return { error: auth.error };

  try {
    const add = [...addLabelIds];
    if (labelName) {
      add.push(await ensureGmailLabelId(auth.accessToken, labelName, { fetchImpl }));
    }
    await modifyGmailLabels(auth.accessToken, id, { addLabelIds: add, removeLabelIds, fetchImpl });
  } catch (err) {
    return { error: err.message || 'Gmail modify failed.' };
  }
  return { success: true, message_id: id };
}

/**
 * Classifies whether a user message is asking for Gmail/email summary, search, read, or send.
 * Returns { matched: true, isSendOnly: boolean } or null.
 */
export function parseGmailPersonalIntent(text) {
  const raw = String(text || '').trim();
  if (!raw) return null;

  const hasMailWord = /\b(mail|mails|email|emails|gmail|inbox)\b/i.test(raw);
  if (!hasMailWord) return null;

  const isReadOrSearchOrSummary = /\b(summary|summarize|digest|saar|batao|bata|dikhao|dikha|check|padh|padho|read|search|dhund|dhundho|find|list|kya\s+aaya|aaj\s+ke|today|unread|important)\b/i.test(raw);
  const isSend = /\b(send|bhej|bhejo|reply|likh|likho|compose|draft)\b/i.test(raw);

  if (!isReadOrSearchOrSummary && !isSend) return null;
  return {
    matched: true,
    isSendOnly: isSend && !isReadOrSearchOrSummary,
  };
}

/**
 * Deterministic handler when Personal+admin owner asks for email summary/search/read/send
 * while Google connector is disconnected/expired/revoked.
 * Never discloses tool names/slugs, never triggers for support/guest, and respects toggle-off.
 */
export async function handleDisconnectedConnectorChatCue({
  db,
  userId,
  activeAgentMode,
  isAdminCaller,
  pendingAction = null,
  consolidatedText = '',
  toolsConfig = null,
} = {}) {
  if (!db || !userId || activeAgentMode !== 'personal' || !isAdminCaller) {
    return { handled: false };
  }
  if (pendingAction && pendingAction.status === 'pending') {
    return { handled: false };
  }

  const intent = parseGmailPersonalIntent(consolidatedText);
  if (!intent) return { handled: false };

  // If Google Gmail is already connected, let the LLM invoke the active Gmail tools.
  const gmailConnected = await hasActiveGoogleGmailConnector(db, userId);
  if (gmailConnected) {
    return { handled: false };
  }

  // If this is a send-only request and SMTP/HTTP email connector is active, let send_mail handle it.
  if (intent.isSendOnly) {
    const smtpActive = await hasActiveEmailConnector(db, userId);
    if (smtpActive) {
      return { handled: false };
    }
  }

  // Respect owner tool toggles: if all Gmail tools are explicitly disabled, do not intercept.
  const anyGmailToolEnabled = GMAIL_TOOL_SLUGS
    .some((slug) => isSystemToolEnabled(slug, toolsConfig));
  if (!anyGmailToolEnabled) {
    return { handled: false };
  }

  const lang = detectUserLanguage(consolidatedText);
  return {
    handled: true,
    replyText: tDigest(lang, 'disconnected'),
  };
}
