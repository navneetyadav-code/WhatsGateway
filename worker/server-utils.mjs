import { existsSync, readFileSync } from 'node:fs';

export const ISO_TO_DIAL = {
  in: '91', us: '1', ca: '1', gb: '44', uk: '44', au: '61',
  ae: '971', pk: '92', bd: '880', ng: '234', br: '55', id: '62',
  ph: '63', my: '60', sg: '65', sa: '966', de: '49', fr: '33',
  es: '34', it: '39', ru: '7', za: '27', ke: '254', eg: '20'
};

export function loadEnv(envPath) {
  if (!existsSync(envPath)) {
    return;
  }

  const lines = readFileSync(envPath, 'utf8').split(/\r?\n/);
  for (const line of lines) {
    const trimmed = line.trim();
    if (!trimmed || trimmed.startsWith('#') || !trimmed.includes('=')) {
      continue;
    }

    const [key, ...rest] = trimmed.split('=');
    if (!process.env[key]) {
      process.env[key] = rest.join('=').trim().replace(/^["']|["']$/g, '');
    }
  }
}

export function safeErrorMessage(error, secretValues = []) {
  let message = String(error?.message || 'Unknown database error');
  for (const secret of secretValues) {
    if (secret) message = message.split(secret).join('[redacted]');
  }
  return message.replace(/(password|passwd|token|secret)=([^\s;]+)/ig, '$1=[redacted]');
}

export function resolveDefaultCountryCode(val) {
  const raw = String(val || process.env.DEFAULT_COUNTRY_CODE || '').trim().toLowerCase();
  if (ISO_TO_DIAL[raw]) {
    return ISO_TO_DIAL[raw];
  }
  const digits = raw.replace(/\D/g, '');
  return digits || (process.env.DEFAULT_COUNTRY_CODE ? String(process.env.DEFAULT_COUNTRY_CODE).replace(/\D/g, '') : '1');
}

export function isMissingSleepingColumnError(error) {
  return error?.code === 'ER_BAD_FIELD_ERROR'
    && typeof error?.sqlMessage === 'string'
    && error.sqlMessage.includes('sleeping');
}

export function zonedParts(date, timeZone) {
  const formatter = new Intl.DateTimeFormat('en-CA', {
    timeZone,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hourCycle: 'h23'
  });

  const parts = {};
  for (const part of formatter.formatToParts(date)) {
    if (part.type !== 'literal') {
      parts[part.type] = Number(part.value);
    }
  }

  return {
    year: parts.year,
    month: parts.month,
    day: parts.day,
    hour: parts.hour,
    minute: parts.minute,
    second: parts.second
  };
}

export function zonedTimeToUtc({ year, month, day, hour, minute, second }, timeZone) {
  const approx = new Date(Date.UTC(year, month - 1, day, hour, minute, second));
  const observed = zonedParts(approx, timeZone);
  const observedUtc = Date.UTC(
    observed.year,
    observed.month - 1,
    observed.day,
    observed.hour,
    observed.minute,
    observed.second
  );
  const targetUtc = Date.UTC(year, month - 1, day, hour, minute, second);
  return new Date(approx.getTime() + (targetUtc - observedUtc));
}

export function parseEmojiPool(rawValue) {
  if (!rawValue) {
    return [];
  }

  if (Array.isArray(rawValue)) {
    return rawValue.filter((item) => typeof item === 'string' && item.trim() !== '').map((item) => item.trim());
  }

  if (typeof rawValue === 'string') {
    try {
      const parsed = JSON.parse(rawValue);
      return parseEmojiPool(parsed);
    } catch {
      return rawValue.split(/[\r\n,]+/).map((item) => item.trim()).filter(Boolean);
    }
  }

  return [];
}

export function normalizeRecipient(value, defaultCountryCode = '1') {
  const raw = String(value || '').trim();
  if (!raw) {
    return { jid: '', normalizedTo: '', isGroup: false, isLid: false };
  }

  if (raw.endsWith('@g.us')) {
    return { jid: raw, normalizedTo: raw, isGroup: true, isLid: false };
  }

  if (raw.endsWith('@lid')) {
    const normalizedTo = raw.replace('@lid', '');
    return { jid: raw, normalizedTo, isGroup: false, isLid: true };
  }

  if (raw.endsWith('@s.whatsapp.net')) {
    const normalizedTo = raw.replace('@s.whatsapp.net', '');
    return { jid: raw, normalizedTo, isGroup: false, isLid: false };
  }

  let digits = raw.replace(/[^\d]/g, '');
  if (digits.startsWith('00')) {
    digits = digits.slice(2);
  }

  if (digits.length === 11 && digits.startsWith('0') && defaultCountryCode) {
    digits = `${defaultCountryCode}${digits.slice(1)}`;
  }

  if (digits.length === 10 && defaultCountryCode) {
    digits = `${defaultCountryCode}${digits}`;
  }

  if (digits.length < 8 || digits.length > 15) {
    return { jid: '', normalizedTo: digits, isGroup: false };
  }

  return { jid: `${digits}@s.whatsapp.net`, normalizedTo: digits, isGroup: false };
}
