/**
 * Shared Worker Contacts Repository
 * ---------------------------------
 * Mirrors src/lib/ContactService.php and src/lib/Support.php::normalize_phone()
 * over the single source-of-truth `contacts` table. Every query is strictly scoped by `user_id = ?`.
 */

const COUNTRY_ISO_DIAL_MAP = {
  in: '91', us: '1', ca: '1', gb: '44', uk: '44',
  au: '61', ae: '971', pk: '92', bd: '880', ng: '234',
  br: '55', id: '62', ph: '63', my: '60', sg: '65',
  sa: '966', de: '49', fr: '33', es: '34', it: '39',
  ru: '7', za: '27', ke: '254', eg: '20'
};

export function defaultCountryDialCode() {
  const raw = String(process.env.DEFAULT_COUNTRY_CODE || '1').trim().toLowerCase();
  const mapped = COUNTRY_ISO_DIAL_MAP[raw] || raw.replace(/\D/g, '');
  return mapped || '1';
}

export function normalizeDigits(phone) {
  return String(phone || '').replace(/\D/g, '');
}

export function normalizePhone(phone) {
  const trimmed = String(phone || '').trim();
  if (!trimmed) return '';

  if (trimmed.endsWith('@g.us') || trimmed.endsWith('@lid') || trimmed.endsWith('@s.whatsapp.net')) {
    return /^\d{5,30}(?:-\d{5,20})?@g\.us$|^\d{5,30}@(?:lid|s\.whatsapp\.net)$/.test(trimmed)
      ? trimmed
      : '';
  }

  const countryDial = defaultCountryDialCode();
  const digits = normalizeDigits(trimmed);
  if (!digits) return '';

  if (trimmed.startsWith('+')) return `+${digits}`;
  if (digits.startsWith('00')) return `+${digits.slice(2)}`;
  if (digits.length === 11 && digits.startsWith('0')) return `+${countryDial}${digits.slice(1)}`;
  if (digits.length === 10) return `+${countryDial}${digits}`;
  return `+${digits}`;
}

export function maskPhoneNumber(phone) {
  const digits = normalizeDigits(phone);
  if (digits.length <= 4) return '****';
  if (digits.length <= 6) return `${digits.slice(0, 1)}***${digits.slice(-2)}`;
  return `${digits.slice(0, 2)}${'*'.repeat(digits.length - 6)}${digits.slice(-4)}`;
}

export function escapeLikeWildcards(value) {
  return String(value || '').replace(/[\\%_]/g, '\\$&');
}

function formatContactRow(row) {
  const rawPhone = String(row.normalized_phone || row.phone || '').trim();
  const normalizedPhone = normalizePhone(rawPhone) || rawPhone;
  const digits = normalizeDigits(normalizedPhone);
  return {
    id: Number(row.id),
    user_id: row.user_id !== undefined ? Number(row.user_id) : undefined,
    name: String(row.name || '').trim(),
    phone: String(row.phone || '').trim(),
    normalized_phone: normalizedPhone,
    phone_digits: digits,
    phone_masked: maskPhoneNumber(digits || normalizedPhone),
    opt_in: row.opt_in !== undefined ? Number(row.opt_in) : 1,
    notes: row.notes !== undefined && row.notes !== null ? String(row.notes) : '',
    created_at: row.created_at || null,
    updated_at: row.updated_at || null
  };
}

function scoreContactMatch(contact, rawQuery) {
  const q = String(rawQuery || '').trim();
  if (!q) return 0;
  const qLower = q.toLowerCase();
  const qDigits = normalizeDigits(q);

  const nameLower = contact.name.toLowerCase();
  if (nameLower === qLower) return 1;
  if (nameLower.startsWith(qLower)) return 2;
  if (nameLower.includes(qLower)) return 3;

  if (qDigits.length >= 3) {
    const pDigits = normalizeDigits(contact.phone);
    const nDigits = contact.phone_digits;
    if (pDigits.includes(qDigits) || nDigits.includes(qDigits)) {
      return 4;
    }
  }

  const notesLower = contact.notes.toLowerCase();
  if (notesLower && notesLower.includes(qLower)) {
    return 5;
  }

  return 0;
}

export async function searchContacts(db, userId, query, limit = 10) {
  if (!db || !userId) return [];
  const cleanQuery = String(query || '').trim().slice(0, 100);
  if (!cleanQuery) return [];

  const safeLimit = Math.min(Math.max(Math.trunc(Number(limit)) || 10, 1), 50);
  const fetchLimit = Math.min(safeLimit * 5, 100);

  const escaped = escapeLikeWildcards(cleanQuery);
  const term = `%${escaped}%`;
  const lowerTerm = `%${escaped.toLowerCase()}%`;
  const digits = normalizeDigits(cleanQuery);
  const digitTerm = digits.length >= 3 ? `%${escapeLikeWildcards(digits)}%` : term;

  const [rows] = await db.execute(
    `SELECT id, user_id, name, phone, normalized_phone, opt_in, notes, created_at, updated_at
     FROM contacts
     WHERE user_id = ?
       AND (LOWER(name) LIKE ? OR phone LIKE ? OR normalized_phone LIKE ? OR LOWER(notes) LIKE ?)
     ORDER BY id DESC
     LIMIT ${fetchLimit}`,
    [userId, lowerTerm, term, digitTerm, lowerTerm]
  );

  if (!Array.isArray(rows) || rows.length === 0) return [];

  const ranked = [];
  for (const row of rows) {
    if (row.user_id !== undefined && Number(row.user_id) !== Number(userId)) {
      continue;
    }
    const contact = formatContactRow(row);
    const rank = scoreContactMatch(contact, cleanQuery);
    if (rank > 0) {
      ranked.push({ contact, rank });
    }
  }

  ranked.sort((a, b) => {
    if (a.rank !== b.rank) return a.rank - b.rank;
    return b.contact.id - a.contact.id;
  });

  const seenPhones = new Set();
  const deduped = [];
  for (const item of ranked) {
    const dedupeKey = item.contact.phone_digits || item.contact.normalized_phone || `id:${item.contact.id}`;
    if (seenPhones.has(dedupeKey)) continue;
    seenPhones.add(dedupeKey);
    deduped.push(item.contact);
    if (deduped.length >= safeLimit) break;
  }

  return deduped;
}

export async function getContactById(db, userId, id) {
  if (!db || !userId || !id) return null;
  const contactId = Number(id);
  if (!Number.isInteger(contactId) || contactId <= 0) return null;

  const [rows] = await db.execute(
    `SELECT id, user_id, name, phone, normalized_phone, opt_in, notes, created_at, updated_at
     FROM contacts
     WHERE user_id = ? AND id = ?
     LIMIT 1`,
    [userId, contactId]
  );

  if (!Array.isArray(rows) || rows.length === 0) return null;
  const row = rows[0];
  if (row.user_id !== undefined && Number(row.user_id) !== Number(userId)) return null;
  return formatContactRow(row);
}

export async function getContactByPhone(db, userId, phone) {
  if (!db || !userId) return null;
  const raw = String(phone || '').trim();
  const normalized = normalizePhone(raw);
  const digits = normalizeDigits(raw);
  if (!normalized && !digits) return null;

  const [rows] = await db.execute(
    `SELECT id, user_id, name, phone, normalized_phone, opt_in, notes, created_at, updated_at
     FROM contacts
     WHERE user_id = ?
       AND (normalized_phone = ? OR phone = ? OR normalized_phone = ? OR phone = ?)
     LIMIT 1`,
    [userId, normalized || raw, raw, digits || normalized, digits || raw]
  );

  if (!Array.isArray(rows) || rows.length === 0) return null;
  const row = rows[0];
  if (row.user_id !== undefined && Number(row.user_id) !== Number(userId)) return null;
  return formatContactRow(row);
}

export async function listContacts(db, userId, limit = 20, offset = 0) {
  if (!db || !userId) return [];
  const safeLimit = Math.min(Math.max(Math.trunc(Number(limit)) || 20, 1), 50);
  const safeOffset = Math.max(Math.trunc(Number(offset)) || 0, 0);

  const [rows] = await db.execute(
    `SELECT id, user_id, name, phone, normalized_phone, opt_in, notes, created_at, updated_at
     FROM contacts
     WHERE user_id = ?
     ORDER BY id DESC
     LIMIT ${safeLimit} OFFSET ${safeOffset}`,
    [userId]
  );

  if (!Array.isArray(rows)) return [];
  return rows
    .filter(r => r.user_id === undefined || Number(r.user_id) === Number(userId))
    .map(formatContactRow);
}

export async function countContacts(db, userId) {
  if (!db || !userId) return { total: 0, opted_in: 0 };

  const [rows] = await db.execute(
    `SELECT COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN opt_in = 1 THEN 1 ELSE 0 END), 0) AS opted_in
     FROM contacts
     WHERE user_id = ?`,
    [userId]
  );

  const row = rows?.[0] || {};
  return {
    total: Number(row.total ?? 0),
    opted_in: Number(row.opted_in ?? 0)
  };
}
