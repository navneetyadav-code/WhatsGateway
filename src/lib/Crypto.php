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

    /**
     * Resolves the 32-byte binary key derived from APP_KEY or system secrets.
     */
    private static function getKey(): string
    {
        $appEnv = strtolower(trim((string) (getenv('APP_ENV') ?: ($_ENV['APP_ENV'] ?? 'local'))));
        $appKey = trim((string) (getenv('APP_KEY') ?: ($_ENV['APP_KEY'] ?? '')));
        $sysSecret = trim((string) (getenv('SYSTEM_API_SECRET') ?: ($_ENV['SYSTEM_API_SECRET'] ?? '')));
        $workerToken = trim((string) (getenv('WORKER_TOKEN') ?: ($_ENV['WORKER_TOKEN'] ?? '')));

        $usableWorkerToken = ($workerToken !== '' && $workerToken !== 'change-this-worker-token-before-production' && strlen($workerToken) >= 32)
            ? $workerToken
            : '';

        $raw = $appKey !== ''
            ? $appKey
            : ($sysSecret !== '' ? $sysSecret : $usableWorkerToken);

        if ($raw === '') {
            if ($appEnv === 'production') {
                throw new RuntimeException('APP_KEY (or SYSTEM_API_SECRET / strong WORKER_TOKEN) must be configured in production.');
            }
            $raw = $workerToken !== '' ? $workerToken : 'default-whats-gateway-secure-key-32b';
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
     * Strictly decrypts AES-256-GCM ciphertext.
     * Passes through legacy unencrypted values (not prefixed with enc:v1:).
     * Throws RuntimeException on malformed payloads or key mismatches.
     */
    public static function decryptStrict(string $data): string
    {
        if ($data === '' || !str_starts_with($data, self::PREFIX)) {
            return $data; // Legacy unencrypted plaintext fallback
        }

        $raw = substr($data, strlen(self::PREFIX));
        $combined = base64_decode($raw, true);
        if ($combined === false || strlen($combined) < (self::IV_LEN + self::TAG_LEN)) {
            throw new RuntimeException('Encrypted credential payload is truncated or malformed.');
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

        if ($decrypted === false) {
            throw new RuntimeException('Failed to decrypt credential (APP_KEY / SYSTEM_API_SECRET / WORKER_TOKEN mismatch).');
        }

        return $decrypted;
    }

    /**
     * Decrypts AES-256-GCM ciphertext.
     * Gracefully returns original input on failure or if not prefixed with enc:v1: for backward compatibility.
     */
    public static function decrypt(string $data): string
    {
        try {
            return self::decryptStrict($data);
        } catch (\Throwable $e) {
            return $data;
        }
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

function decrypt_credential_strict(string $data): string
{
    return Crypto::decryptStrict($data);
}
