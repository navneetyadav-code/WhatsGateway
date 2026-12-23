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
    copy.headers = decHeaders;
  }
  for (const field of ['auth_token', 'api_key', 'bearer_token', 'secret', 'auth_header', 'raw_header']) {
    if (typeof copy[field] === 'string' && copy[field] !== '') {
      copy[field] = decryptCredential(copy[field]);
    }
  }
  return copy;
}

function isMaskedSecretValue(value) {
  const trimmed = String(value ?? '').trim();
  return trimmed === '' || trimmed === '__REDACTED__' || /^\*+$/.test(trimmed) || trimmed.startsWith('••••');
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
    const value = token || rawHeader;
    if (!value) return {};
    return { Authorization: /^bearer\s+/i.test(value) ? value : `Bearer ${value}` };
  }
  if (type === 'x_api_key' || type === 'api_key' || type === 'x-api-key') {
    const value = token || rawHeader;
    return value ? { 'X-API-Key': value } : {};
  }
  if (type === 'raw') {
    const value = rawHeader || token;
    if (!value) return {};
    const match = value.match(/^([!#$%&'*+\-.^_`|~0-9A-Za-z]+)\s*:\s*(.+)$/);
    return match ? { [match[1].trim()]: match[2].trim() } : { Authorization: value };
  }
  return {};
}
