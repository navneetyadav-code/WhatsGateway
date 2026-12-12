import crypto from 'node:crypto';

const CIPHER = 'aes-256-gcm';
const PREFIX = 'enc:v1:';
const IV_LEN = 12; // 96 bits for GCM
const TAG_LEN = 16; // 128-bit authentication tag

function getKey() {
  const appEnv = String(process.env.APP_ENV || 'local').trim().toLowerCase();
  const appKey = String(process.env.APP_KEY || '').trim();
  const sysSecret = String(process.env.SYSTEM_API_SECRET || '').trim();
  const workerToken = String(process.env.WORKER_TOKEN || '').trim();
  const usableWorkerToken = (workerToken && workerToken !== 'change-this-worker-token-before-production' && workerToken.length >= 32)
    ? workerToken
    : '';

  let raw = appKey || sysSecret || usableWorkerToken;
  if (!raw) {
    if (appEnv === 'production') {
      throw new Error('APP_KEY (or SYSTEM_API_SECRET / strong WORKER_TOKEN) must be configured in production.');
    }
    raw = workerToken || 'default-whats-gateway-secure-key-32b';
  }
  return crypto.createHash('sha256').update(String(raw)).digest();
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

  try {
    const iv = combined.subarray(0, IV_LEN);
    const tag = combined.subarray(IV_LEN, IV_LEN + TAG_LEN);
    const ciphertext = combined.subarray(IV_LEN + TAG_LEN);

    const key = getKey();
    const decipher = crypto.createDecipheriv(CIPHER, key, iv);
    decipher.setAuthTag(tag);

    const decrypted = Buffer.concat([decipher.update(ciphertext), decipher.final()]);
    return decrypted.toString('utf8');
  } catch (err) {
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
    return data; // Return original on error for non-auth legacy callers
  }
}
