<?php

declare(strict_types=1);

/**
 * Enterprise At-Rest Encryption Helper (AES-256-GCM)
 *
 * Encrypts and decrypts sensitive tenant credentials (AI API keys, SMTP passwords).
 * Employs authenticated encryption with associated data (AEAD) via AES-256-GCM.
 * Compatible with Node.js crypto module.
 */

final class Crypto
{
    private const CIPHER = 'aes-256-gcm';
    private const PREFIX = 'enc:v1:';
    private const IV_LEN = 12; // 96 bits for GCM
    private const TAG_LEN = 16; // 128-bit authentication tag

    // F-SEC-01: Values published in the public repo. They must never be used as
    // key material — the derived key would be SHA-256 of a string anyone can
    // read. Keep in sync with config/app.php, crypto-helper.mjs and
    // media_signing_secret().
    private const DENIED_SECRETS = [
        'change-this-worker-token-before-production',
        'generate-a-strong-secret-token-here',
        'generate-a-strong-secret-token-32-chars-long',
        'generate-a-strong-32-char-encryption-key-for-credentials-at-rest',
        'default-whats-gateway-secure-key-32b',
    ];

    // Per-process ephemeral key used only when no key material is configured
    // outside production (see getKey()).
    private static ?string $ephemeralKey = null;

    /**
     * Resolves the 32-byte binary key derived from APP_KEY or system secrets.
     */
    private static function getKey(): string
    {
        $appEnv = strtolower(trim((string) (getenv('APP_ENV') ?: ($_ENV['APP_ENV'] ?? 'local'))));
        $appKey = trim((string) (getenv('APP_KEY') ?: ($_ENV['APP_KEY'] ?? '')));
        $sysSecret = trim((string) (getenv('SYSTEM_API_SECRET') ?: ($_ENV['SYSTEM_API_SECRET'] ?? '')));
        $workerToken = trim((string) (getenv('WORKER_TOKEN') ?: ($_ENV['WORKER_TOKEN'] ?? '')));

        // F-SEC-01: published placeholder values are not key material.
        if (in_array($appKey, self::DENIED_SECRETS, true)) {
            $appKey = '';
        }
        if (in_array($sysSecret, self::DENIED_SECRETS, true)) {
            $sysSecret = '';
        }
        if (in_array($workerToken, self::DENIED_SECRETS, true)) {
            $workerToken = '';
        }

        if ($appEnv === 'production' && $appKey !== '' && strlen($appKey) < 32) {
            throw new RuntimeException('APP_KEY must be at least 32 characters in production.');
        }

        $usableWorkerToken = ($workerToken !== '' && strlen($workerToken) >= 32)
            ? $workerToken
            : '';

        $raw = $appKey !== ''
            ? $appKey
            : ($sysSecret !== '' ? $sysSecret : $usableWorkerToken);

        if ($raw === '') {
            if ($appEnv === 'production') {
                throw new RuntimeException('APP_KEY (or SYSTEM_API_SECRET / strong WORKER_TOKEN) must be configured in production.');
            }
            // F-SEC-03: never fall back to a published constant key. Use a
            // per-process ephemeral key so credentials encrypted without a
            // configured key cannot be decrypted by anyone holding the repo
            // (they also will not survive a restart — set APP_KEY for
            // persistent encryption).
            if (self::$ephemeralKey === null) {
                self::$ephemeralKey = random_bytes(32);
                error_log('WARNING: No APP_KEY/SYSTEM_API_SECRET/WORKER_TOKEN configured; using an ephemeral in-memory encryption key. Stored credentials will not decrypt after restart. Set APP_KEY for persistent encryption.');
            }
            return self::$ephemeralKey;
        }

        return hash('sha256', (string) $raw, true);
    }

    /**
     * Encrypts plaintext using AES-256-GCM with a fresh random IV.
     * Returns: enc:v1:<base64(iv . tag . ciphertext)>
     */
    public static function encrypt(string $plaintext): string
    {
        if ($plaintext === '') {
            return '';
        }

        $key = self::getKey();
        $iv = random_bytes(self::IV_LEN);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LEN
        );

        if ($ciphertext === false) {
            throw new RuntimeException('Failed to encrypt credential with AES-256-GCM.');
        }

        return self::PREFIX . base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Decrypts AES-256-GCM ciphertext.
     * Gracefully returns unencrypted input if not prefixed with enc:v1: for backward compatibility.
     */
    public static function decrypt(string $data): string
    {
        if ($data === '' || !str_starts_with($data, self::PREFIX)) {
            return $data; // Legacy unencrypted plaintext fallback
        }

        $raw = substr($data, strlen(self::PREFIX));
        $combined = base64_decode($raw, true);
        if ($combined === false || strlen($combined) < (self::IV_LEN + self::TAG_LEN)) {
            return $data;
        }

        $iv = substr($combined, 0, self::IV_LEN);
        $tag = substr($combined, self::IV_LEN, self::TAG_LEN);
        $ciphertext = substr($combined, self::IV_LEN + self::TAG_LEN);

        $key = self::getKey();
        $decrypted = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        return ($decrypted !== false) ? $decrypted : $data;
    }
}

/**
 * Functional helpers for direct access.
 */
function encrypt_credential(string $plaintext): string
{
    return Crypto::encrypt($plaintext);
}

function decrypt_credential(string $data): string
{
    return Crypto::decrypt($data);
}
