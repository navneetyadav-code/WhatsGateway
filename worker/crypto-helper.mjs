import crypto from 'node:crypto';

const CIPHER = 'aes-256-gcm';
const PREFIX = 'enc:v1:';
const IV_LEN = 12; // 96 bits for GCM
const TAG_LEN = 16; // 128-bit authentication tag

// F-SEC-01: values published in the public repo (.env.example,
// docker-compose.yml, config defaults). Never key material.
const DENIED_SECRETS = new Set([
  'change-this-worker-token-before-production',
  'generate-a-strong-secret-token-here',
  'generate-a-strong-secret-token-32-chars-long',
  'generate-a-strong-32-char-encryption-key-for-credentials-at-rest',
  'default-whats-gateway-secure-key-32b',
]);

// Per-process ephemeral key used only when no key material is configured
// outside production (see getKey()).
let ephemeralKey = null;

function getKey() {
  const appEnv = String(process.env.APP_ENV || 'local').trim().toLowerCase();
  const appKeyRaw = String(process.env.APP_KEY || '').trim();
  const sysSecretRaw = String(process.env.SYSTEM_API_SECRET || '').trim();
  const workerTokenRaw = String(process.env.WORKER_TOKEN || '').trim();

  // F-SEC-01: values published in the public repo must never be key material.
  // Keep in sync with config/app.php, Crypto::DENIED_SECRETS and
  // media_signing_secret().
  const appKey = DENIED_SECRETS.has(appKeyRaw) ? '' : appKeyRaw;
  const sysSecret = DENIED_SECRETS.has(sysSecretRaw) ? '' : sysSecretRaw;
  const workerToken = DENIED_SECRETS.has(workerTokenRaw) ? '' : workerTokenRaw;

  if (appEnv === 'production' && appKey !== '' && appKey.length < 32) {
    throw new Error('APP_KEY must be at least 32 characters in production.');
  }

  const usableWorkerToken = (workerToken && workerToken.length >= 32)
    ? workerToken
    : '';

  let raw = appKey || sysSecret || usableWorkerToken;
  if (!raw) {
    if (appEnv === 'production') {
      throw new Error('APP_KEY (or SYSTEM_API_SECRET / strong WORKER_TOKEN) must be configured in production.');
    }
    // F-SEC-03: never fall back to a published constant key. Use a
    // per-process ephemeral key instead (stored credentials will not
    // survive a restart until a real key is configured).
    if (!ephemeralKey) {
      ephemeralKey = crypto.randomBytes(32);
      console.warn('WARNING: No APP_KEY/SYSTEM_API_SECRET/WORKER_TOKEN configured; using an ephemeral in-memory encryption key. Stored credentials will not decrypt after restart. Set APP_KEY for persistent encryption.');
    }
    return ephemeralKey;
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

/**
 * Decrypts an AES-256-GCM encrypted string.
 * Gracefully returns original plaintext if not prefixed with enc:v1: (backward compatibility).
 */
export function decryptCredential(data) {
  if (!data || typeof data !== 'string' || !data.startsWith(PREFIX)) {
    return data || '';
  }

  try {
    const raw = data.slice(PREFIX.length);
    const combined = Buffer.from(raw, 'base64');
    if (combined.length < (IV_LEN + TAG_LEN)) {
      return data;
    }

    const iv = combined.subarray(0, IV_LEN);
    const tag = combined.subarray(IV_LEN, IV_LEN + TAG_LEN);
    const ciphertext = combined.subarray(IV_LEN + TAG_LEN);

    const key = getKey();
    const decipher = crypto.createDecipheriv(CIPHER, key, iv);
    decipher.setAuthTag(tag);

    const decrypted = Buffer.concat([decipher.update(ciphertext), decipher.final()]);
    return decrypted.toString('utf8');
  } catch {
    return data; // Return original on error (prevents crashing if key mismatch)
  }
}
