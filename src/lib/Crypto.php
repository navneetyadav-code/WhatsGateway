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
    private const MIN_KEY_LEN = 32;
    private const PLACEHOLDER_SECRETS = [
        'change-this-worker-token-before-production',
        'generate-a-strong-secret-token-here',
        'generate-a-strong-secret-token-32-chars-long',
        'generate-a-strong-32-char-encryption-key-for-credentials-at-rest',
        'default-whats-gateway-secure-key-32b',
    ];

    private static function isValidProductionSecret(string $secret): bool
    {
        return strlen($secret) >= self::MIN_KEY_LEN
            && !in_array($secret, self::PLACEHOLDER_SECRETS, true);
    }

    /**
     * Resolves the 32-byte binary key derived from APP_KEY (or legacy SYSTEM_API_SECRET).
     * Decoupled from WORKER_TOKEN so rotating the worker token never breaks stored credentials.
     */
    private static function getKey(): string
    {
        $appEnv = strtolower(trim((string) (getenv('APP_ENV') ?: ($_ENV['APP_ENV'] ?? 'local'))));
        $appKey = trim((string) (getenv('APP_KEY') ?: ($_ENV['APP_KEY'] ?? '')));
        $sysSecret = trim((string) (getenv('SYSTEM_API_SECRET') ?: ($_ENV['SYSTEM_API_SECRET'] ?? '')));

        $candidate = $appKey !== '' ? $appKey : $sysSecret;

        if ($appEnv === 'production') {
            if (!self::isValidProductionSecret($candidate)) {
                throw new RuntimeException(
                    'A strong non-placeholder APP_KEY (at least 32 characters) must be configured in production.'
                );
            }
            return hash('sha256', $candidate, true);
        }

        $raw = $candidate !== '' ? $candidate : 'default-whats-gateway-secure-key-32b';
        return hash('sha256', $raw, true);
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
     * Resolves the legacy WORKER_TOKEN-derived key for read-only backward compatibility
     * when upgrading existing installs that previously encrypted credentials without APP_KEY.
     */
    private static function getLegacyWorkerKey(): ?string
    {
        $workerToken = trim((string) (getenv('WORKER_TOKEN') ?: ($_ENV['WORKER_TOKEN'] ?? '')));
        if (!self::isValidProductionSecret($workerToken)) {
            return null;
        }
        return hash('sha256', $workerToken, true);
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
            $legacyKey = self::getLegacyWorkerKey();
            if ($legacyKey !== null && !hash_equals($key, $legacyKey)) {
                $decrypted = openssl_decrypt(
                    $ciphertext,
                    self::CIPHER,
                    $legacyKey,
                    OPENSSL_RAW_DATA,
                    $iv,
                    $tag
                );
            }
        }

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

function is_encrypted_credential(?string $value): bool
{
    return is_string($value) && str_starts_with($value, 'enc:v1:');
}

function encrypt_credential_if_plain(?string $value): ?string
{
    if ($value === null || $value === '') {
        return $value;
    }
    return is_encrypted_credential($value) ? $value : encrypt_credential($value);
}

function is_masked_secret_value(?string $value): bool
{
    if ($value === null) {
        return true;
    }
    $trimmed = trim($value);
    return $trimmed === ''
        || $trimmed === '__REDACTED__'
        || (bool) preg_match('/^\*+$/', $trimmed)
        || str_starts_with($trimmed, '••••');
}

function is_sensitive_header_name(string $name): bool
{
    $lower = strtolower(trim($name));
    if (in_array($lower, ['authorization', 'proxy-authorization', 'x-api-key', 'api-key', 'x-auth-token', 'cookie', 'set-cookie'], true)) {
        return true;
    }
    return (bool) preg_match('/(token|secret|password|api[-_]?key)/i', $lower);
}

/**
 * Encrypt sensitive headers/tokens in tool execution_config, preserving masked values from $existingConfig.
 */
function encrypt_execution_config_secrets(array $config, ?array $existingConfig = null): array
{
    if (!empty($config['headers']) && is_array($config['headers'])) {
        $existingHeaders = is_array($existingConfig['headers'] ?? null) ? $existingConfig['headers'] : [];
        foreach ($config['headers'] as $name => $val) {
            if (!is_string($name) || !is_scalar($val) || !is_sensitive_header_name($name)) {
                continue;
            }
            $strVal = (string) $val;
            if (is_masked_secret_value($strVal)) {
                if (isset($existingHeaders[$name]) && is_scalar($existingHeaders[$name]) && (string) $existingHeaders[$name] !== '') {
                    $config['headers'][$name] = encrypt_credential_if_plain((string) $existingHeaders[$name]);
                }
            } else {
                $config['headers'][$name] = encrypt_credential_if_plain($strVal);
            }
        }
    }

    foreach (['auth_token', 'api_key', 'bearer_token', 'secret'] as $keyField) {
        if (!isset($config[$keyField]) || !is_scalar($config[$keyField])) {
            continue;
        }
        $strVal = (string) $config[$keyField];
        if (is_masked_secret_value($strVal)) {
            if (isset($existingConfig[$keyField]) && is_scalar($existingConfig[$keyField]) && (string) $existingConfig[$keyField] !== '') {
                $config[$keyField] = encrypt_credential_if_plain((string) $existingConfig[$keyField]);
            }
        } else {
            $config[$keyField] = encrypt_credential_if_plain($strVal);
        }
    }

    return $config;
}

/**
 * Decrypt sensitive headers/tokens in tool execution_config for outbound execution.
 */
function decrypt_execution_config_secrets(array $config): array
{
    if (!empty($config['headers']) && is_array($config['headers'])) {
        foreach ($config['headers'] as $name => $val) {
            if (is_string($name) && is_scalar($val) && is_sensitive_header_name($name)) {
                $config['headers'][$name] = decrypt_credential((string) $val);
            }
        }
    }

    foreach (['auth_token', 'api_key', 'bearer_token', 'secret'] as $keyField) {
        if (isset($config[$keyField]) && is_scalar($config[$keyField])) {
            $config[$keyField] = decrypt_credential((string) $config[$keyField]);
        }
    }

    return $config;
}

/**
 * Mask or redact sensitive headers/tokens in tool execution_config for UI/JSON or ZIP export.
 */
function mask_execution_config_secrets(array $config, string $mask = '********'): array
{
    if (!empty($config['headers']) && is_array($config['headers'])) {
        foreach ($config['headers'] as $name => $val) {
            if (is_string($name) && is_scalar($val) && is_sensitive_header_name($name) && trim((string) $val) !== '') {
                $config['headers'][$name] = $mask;
            }
        }
    }

    foreach (['auth_token', 'api_key', 'bearer_token', 'secret'] as $keyField) {
        if (isset($config[$keyField]) && is_scalar($config[$keyField]) && trim((string) $config[$keyField]) !== '') {
            $config[$keyField] = $mask;
        }
    }

    return $config;
}
