import crypto from 'node:crypto';

const CIPHER = 'aes-256-gcm';
const PREFIX = 'enc:v1:';
const IV_LEN = 12; // 96 bits for GCM
const TAG_LEN = 16; // 128-bit authentication tag
const MIN_KEY_LEN = 32;
const PLACEHOLDER_SECRETS = new Set([
  'change-this-worker-token-before-production',
  'generate-a-strong-secret-token-here',
  'generate-a-strong-secret-token-32-chars-long',
  'generate-a-strong-32-char-encryption-key-for-credentials-at-rest',
  'default-whats-gateway-secure-key-32b',
]);

function isValidProductionSecret(secret) {
  return typeof secret === 'string'
    && secret.length >= MIN_KEY_LEN
    && !PLACEHOLDER_SECRETS.has(secret);
}

function getKey() {
  const appEnv = String(process.env.APP_ENV || 'local').trim().toLowerCase();
  const appKey = String(process.env.APP_KEY || '').trim();
  const sysSecret = String(process.env.SYSTEM_API_SECRET || '').trim();
  const candidate = appKey || sysSecret;

  if (appEnv === 'production') {
    if (!isValidProductionSecret(candidate)) {
      throw new Error('A strong non-placeholder APP_KEY (at least 32 characters) must be configured in production.');
    }
    return crypto.createHash('sha256').update(candidate).digest();
  }

  const raw = candidate || 'default-whats-gateway-secure-key-32b';
  return crypto.createHash('sha256').update(raw).digest();
}

/**
 * Encrypts a string using AES-256-GCM.
 * Output: enc:v1:<base64(iv . tag . ciphertext)>
 */
export function encryptCredential(plaintext) {
  if (!plaintext || typeof plaintext !== 'string') {
    return '';
  }

  const key = getKey();
  const iv = crypto.randomBytes(IV_LEN);
  const cipher = crypto.createCipheriv(CIPHER, key, iv);

  const ciphertext = Buffer.concat([cipher.update(plaintext, 'utf8'), cipher.final()]);
  const tag = cipher.getAuthTag();

  const combined = Buffer.concat([iv, tag, ciphertext]);
  return PREFIX + combined.toString('base64');
}

export class CredentialDecryptError extends Error {
  constructor(message) {
    super(message);
    this.name = 'CredentialDecryptError';
  }
}

function getLegacyWorkerKey() {
  const workerToken = String(process.env.WORKER_TOKEN || '').trim();
  if (!isValidProductionSecret(workerToken)) {
    return null;
  }
  return crypto.createHash('sha256').update(workerToken).digest();
}

function decryptWithKey(ciphertext, key, iv, tag) {
  const decipher = crypto.createDecipheriv(CIPHER, key, iv);
  decipher.setAuthTag(tag);
  return Buffer.concat([decipher.update(ciphertext), decipher.final()]).toString('utf8');
}

/**
 * Strictly decrypts an AES-256-GCM encrypted string.
 * Passes through legacy unencrypted values (not prefixed with enc:v1:).
 * Throws CredentialDecryptError on malformed payloads or key mismatches.
 */
export function decryptCredentialStrict(data) {
  if (!data || typeof data !== 'string') {
    return '';
  }
  if (!data.startsWith(PREFIX)) {
    return data;
  }

  const raw = data.slice(PREFIX.length);
  const combined = Buffer.from(raw, 'base64');
  if (combined.length < (IV_LEN + TAG_LEN)) {
    throw new CredentialDecryptError('Encrypted credential payload is truncated or malformed.');
  }

  const iv = combined.subarray(0, IV_LEN);
  const tag = combined.subarray(IV_LEN, IV_LEN + TAG_LEN);
  const ciphertext = combined.subarray(IV_LEN + TAG_LEN);
  const key = getKey();

  try {
    return decryptWithKey(ciphertext, key, iv, tag);
  } catch (err) {
    const legacyKey = getLegacyWorkerKey();
    if (legacyKey && !legacyKey.equals(key)) {
      try {
        return decryptWithKey(ciphertext, legacyKey, iv, tag);
      } catch (_) {
        // Fall through to throw primary error
      }
    }
    throw new CredentialDecryptError(
      `Failed to decrypt credential (APP_KEY / SYSTEM_API_SECRET / WORKER_TOKEN mismatch): ${err.message}`
    );
  }
}

/**
 * Decrypts an AES-256-GCM encrypted string.
 * Gracefully returns original plaintext if not prefixed with enc:v1: (backward compatibility).
 */
export function decryptCredential(data) {
  if (!data || typeof data !== 'string' || !data.startsWith(PREFIX)) {
    return data || '';
  }

  try {
    return decryptCredentialStrict(data);
  } catch {
    // Never hand ciphertext to callers as if it were the secret.
    return '';
  }
}

/**
 * Signs an outbound webhook payload with HMAC-SHA256 over "<timestamp>.<bodyString>"
 * to bind the timestamp to the payload and prevent replay attacks.
 */
export function signWebhookPayload(secret, timestamp, bodyString) {
  return crypto
    .createHmac('sha256', String(secret))
    .update(`${String(timestamp)}.${String(bodyString)}`)
    .digest('hex');
}

export function isSensitiveHeaderName(name) {
  const lower = String(name || '').trim().toLowerCase();
  if (['authorization', 'proxy-authorization', 'x-api-key', 'api-key', 'x-auth-token', 'cookie', 'set-cookie'].includes(lower)) {
    return true;
  }
  return /(token|secret|password|api[-_]?key)/i.test(lower);
}

/**
 * Returns a shallow-cloned execution_config with sensitive headers/tokens decrypted.
 */
export function decryptExecutionConfigSecrets(config) {
  if (!config || typeof config !== 'object') {
    return config;
  }
  const copy = { ...config };
  if (copy.headers && typeof copy.headers === 'object' && !Array.isArray(copy.headers)) {
    const decHeaders = { ...copy.headers };
    for (const [name, val] of Object.entries(decHeaders)) {
      if (typeof val === 'string' && isSensitiveHeaderName(name)) {
        decHeaders[name] = decryptCredential(val);
      }
    }
    // Execution-time repair of already-stored malformed auth headers.
    copy.headers = normalizeExecutionConfigAuthHeaders(decHeaders);
  }
  for (const field of ['auth_token', 'api_key', 'bearer_token', 'secret', 'auth_header', 'raw_header']) {
    if (typeof copy[field] === 'string' && copy[field] !== '') {
      copy[field] = decryptCredential(copy[field]);
    }
  }
  return copy;
}

function isMaskedSecretValue(value) {
  let trimmed = String(value ?? '').trim();
  // "Bearer ********" / "Authorization: Bearer ********" are masks too.
  let prefix;
  while ((prefix = trimmed.match(/^(?:authorization|proxy-authorization|x-api-key|api-key)\s*:\s*/i))
    || (prefix = trimmed.match(/^bearer\s+/i))) {
    trimmed = trimmed.slice(prefix[0].length).trim();
  }
  return trimmed === '' || trimmed === '__REDACTED__' || /^\*+$/.test(trimmed) || trimmed.startsWith('••••');
}

/**
 * Normalise an auth header name/value pair. Mirrors
 * normalize_auth_header_pair() in src/lib/Crypto.php: strip a leading
 * header-name prefix pasted into the value ("Authorization: Bearer …"
 * stored as an Authorization value), route bare wa_live_/wa_test_ keys to
 * X-API-Key, keep "Bearer wa_live_…" as Authorization.
 */
export function normalizeAuthHeaderPair(name, value) {
  const canonical = {
    'authorization': 'Authorization',
    'proxy-authorization': 'Proxy-Authorization',
    'x-api-key': 'X-API-Key',
    'api-key': 'Api-Key'
  };
  let headerName = String(name || '').trim();
  let headerValue = String(value ?? '').trim();
  // Strip header-name and Bearer prefixes in any order/repetition:
  // "Bearer Authorization: Bearer wa_live_…" (whole line pasted into the
  // Bearer field, UI prepends "Bearer ") must collapse to one Bearer.
  let hadBearer = false;
  let explicitName = null;
  let prefix;
  while (true) {
    if ((prefix = headerValue.match(/^(authorization|proxy-authorization|x-api-key|api-key)\s*:\s*/i))) {
      explicitName = canonical[prefix[1].toLowerCase()];
      headerValue = headerValue.slice(prefix[0].length).trim();
    } else if ((prefix = headerValue.match(/^bearer\s+/i))) {
      hadBearer = true;
      headerValue = headerValue.slice(prefix[0].length).trim();
    } else {
      break;
    }
  }
  if (explicitName) headerName = explicitName;
  const isWaKey = /^wa_(?:live|test)_[A-Za-z0-9]+$/.test(headerValue);
  if (['x-api-key', 'api-key'].includes(headerName.toLowerCase())) {
    if (!explicitName && hadBearer && isWaKey) return ['Authorization', `Bearer ${headerValue}`];
    return [headerName, headerValue];
  }
  if (headerName.toLowerCase() === 'authorization') {
    if (isWaKey && !hadBearer) return ['X-API-Key', headerValue];
    if (hadBearer) return [headerName, `Bearer ${headerValue}`];
  }
  return [headerName, headerValue];
}

/** Repair malformed auth headers inside an execution_config headers map. */
export function normalizeExecutionConfigAuthHeaders(headers) {
  if (!headers || typeof headers !== 'object' || Array.isArray(headers)) return headers;
  const authNames = ['authorization', 'proxy-authorization', 'x-api-key', 'api-key'];
  const out = {};
  for (const [name, val] of Object.entries(headers)) {
    if (typeof val !== 'string' || !authNames.includes(name.trim().toLowerCase())) {
      out[name] = val;
      continue;
    }
    const [normName, normValue] = normalizeAuthHeaderPair(name, val);
    for (const existingName of Object.keys(out)) {
      if (existingName.toLowerCase() === normName.toLowerCase()) delete out[existingName];
    }
    out[normName] = normValue;
  }
  return out;
}

/**
 * Build outbound auth headers from explicit execution_config auth fields
 * (auth_type: bearer | x_api_key | api_key | raw | none). Mirrors
 * execution_config_auth_headers() in src/lib/Crypto.php. Masked values
 * are skipped, never sent.
 */
export function executionConfigAuthHeaders(config) {
  if (!config || typeof config !== 'object') return {};
  let type = String(config.auth_type ?? '').trim().toLowerCase();
  let token = '';
  for (const field of ['auth_token', 'bearer_token', 'api_key', 'secret']) {
    const candidate = String(config[field] ?? '').trim();
    if (candidate !== '' && !isMaskedSecretValue(candidate)) {
      token = candidate;
      if (type === '') type = field === 'api_key' ? 'x_api_key' : 'bearer';
      break;
    }
  }
  let rawHeader = '';
  for (const field of ['auth_header', 'raw_header']) {
    const candidate = String(config[field] ?? '').trim();
    if (candidate !== '' && !isMaskedSecretValue(candidate)) {
      rawHeader = candidate;
      if (type === '') type = 'raw';
      break;
    }
  }
  if (type === '' || type === 'none') return {};
  if (type === 'bearer') {
    const rawValue = token || rawHeader;
    if (!rawValue) return {};
    const [, value] = normalizeAuthHeaderPair('Authorization', rawValue);
    if (/^wa_(?:live|test)_[A-Za-z0-9]+$/.test(value) && !token && rawHeader) {
      return { 'X-API-Key': value };
    }
    return { Authorization: /^bearer\s+/i.test(value) ? value : `Bearer ${value}` };
  }
  if (type === 'x_api_key' || type === 'api_key' || type === 'x-api-key') {
    const rawValue = token || rawHeader;
    if (!rawValue) return {};
    const [, stripped] = normalizeAuthHeaderPair('X-API-Key', rawValue);
    return { 'X-API-Key': stripped.replace(/^bearer\s+/i, '') };
  }
  if (type === 'raw') {
    const value = rawHeader || token;
    if (!value) return {};
    if (/^(authorization|proxy-authorization|x-api-key|api-key)\s*:/i.test(value)
      || /^bearer\s+(?:authorization|proxy-authorization|x-api-key|api-key)\s*:/i.test(value)
      || /^bearer\s+bearer\s+/i.test(value)) {
      const [rawName, rawValue] = normalizeAuthHeaderPair('Authorization', value);
      return { [rawName]: rawValue };
    }
    const match = value.match(/^([!#$%&'*+\-.^_`|~0-9A-Za-z]+)\s*:\s*(.+)$/);
    return match ? { [match[1].trim()]: match[2].trim() } : { Authorization: value };
  }
  return {};
}
