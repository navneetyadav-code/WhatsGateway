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
    /**
     * Previous APP_KEY during rotation: decrypt-only fallback so values
     * written before rotation keep working while new writes use APP_KEY.
     * Set APP_KEY=<new> and APP_KEY_PREVIOUS=<old>, deploy, then remove
     * APP_KEY_PREVIOUS once old values have been re-encrypted or expired
     * (see docs/SECURITY_PHASE2.md). Weak/placeholder values are ignored.
     */
    private static function getPreviousKey(): ?string
    {
        $previous = trim((string) (getenv('APP_KEY_PREVIOUS') ?: ($_ENV['APP_KEY_PREVIOUS'] ?? '')));
        if (!self::isValidProductionSecret($previous)) {
            return null;
        }
        return hash('sha256', $previous, true);
    }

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
            // Legacy unencrypted plaintext fallback. Operators who have
            // re-saved every credential can close it with
            // REQUIRE_ENCRYPTED_CREDENTIALS=true (strict paths then throw;
            // lenient decrypt() returns the raw value to its caller).
            $requireEncrypted = strtolower(trim((string) (getenv('REQUIRE_ENCRYPTED_CREDENTIALS') ?: '')));
            if ($data !== '' && in_array($requireEncrypted, ['1', 'true', 'yes', 'on'], true)) {
                throw new RuntimeException('Plaintext credential rejected: REQUIRE_ENCRYPTED_CREDENTIALS is enabled. Re-save this credential to encrypt it.');
            }
            return $data;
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
            foreach ([self::getPreviousKey(), self::getLegacyWorkerKey()] as $fallbackKey) {
                if ($fallbackKey === null || hash_equals($key, $fallbackKey)) {
                    continue;
                }
                $decrypted = openssl_decrypt(
                    $ciphertext,
                    self::CIPHER,
                    $fallbackKey,
                    OPENSSL_RAW_DATA,
                    $iv,
                    $tag
                );
                if ($decrypted !== false) {
                    break;
                }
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

/**
 * Idempotently encrypts any remaining plaintext secrets across:
 * 1) ai_agent_settings (gemini_api_key, groq_api_key, custom_api_key, openrouter_api_key)
 * 2) ai_custom_tools (execution_config sensitive headers/tokens)
 * 3) webhooks (secret, secret_alt)
 *
 * Safe to re-run: values already prefixed with enc:v1: are never double-encrypted.
 *
 * @return array{ai_agent_settings: int, ai_custom_tools: int, webhooks: int}
 */
function backfill_encrypt_legacy_secrets(PDO $pdo): array
{
    $counts = [
        'ai_agent_settings' => 0,
        'ai_custom_tools' => 0,
        'webhooks' => 0,
    ];

    // 1. ai_agent_settings legacy AI keys
    $aiRows = $pdo->query('SELECT user_id, gemini_api_key, groq_api_key, custom_api_key, openrouter_api_key FROM ai_agent_settings')->fetchAll(PDO::FETCH_ASSOC);
    $aiUpdate = $pdo->prepare(
        'UPDATE ai_agent_settings
         SET gemini_api_key = ?, groq_api_key = ?, custom_api_key = ?, openrouter_api_key = ?
         WHERE user_id = ?'
    );
    foreach ($aiRows as $row) {
        $changed = false;
        $vals = [];
        foreach (['gemini_api_key', 'groq_api_key', 'custom_api_key', 'openrouter_api_key'] as $col) {
            $raw = $row[$col] ?? null;
            if (is_string($raw) && $raw !== '' && !is_encrypted_credential($raw)) {
                $vals[$col] = encrypt_credential($raw);
                $changed = true;
            } else {
                $vals[$col] = $raw;
            }
        }
        if ($changed) {
            $aiUpdate->execute([
                $vals['gemini_api_key'],
                $vals['groq_api_key'],
                $vals['custom_api_key'],
                $vals['openrouter_api_key'],
                $row['user_id'],
            ]);
            $counts['ai_agent_settings']++;
        }
    }

    // 2. ai_custom_tools.execution_config sensitive headers/tokens
    $toolRows = $pdo->query('SELECT id, execution_config FROM ai_custom_tools')->fetchAll(PDO::FETCH_ASSOC);
    $toolUpdate = $pdo->prepare('UPDATE ai_custom_tools SET execution_config = ? WHERE id = ?');
    foreach ($toolRows as $row) {
        $rawJson = (string) ($row['execution_config'] ?? '');
        if ($rawJson === '') {
            continue;
        }
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded)) {
            continue;
        }
        $encrypted = encrypt_execution_config_secrets($decoded);
        $newJson = json_encode($encrypted, JSON_UNESCAPED_SLASHES);
        if ($newJson !== false && $encrypted !== $decoded) {
            $toolUpdate->execute([$newJson, $row['id']]);
            $counts['ai_custom_tools']++;
        }
    }

    // 3. webhooks.secret & webhooks.secret_alt
    $whRows = $pdo->query('SELECT user_id, secret, secret_alt FROM webhooks')->fetchAll(PDO::FETCH_ASSOC);
    $whUpdate = $pdo->prepare('UPDATE webhooks SET secret = ?, secret_alt = ? WHERE user_id = ?');
    foreach ($whRows as $row) {
        $changed = false;
        $secret = $row['secret'] ?? null;
        $secretAlt = $row['secret_alt'] ?? null;
        if (is_string($secret) && $secret !== '' && !is_encrypted_credential($secret)) {
            $secret = encrypt_credential($secret);
            $changed = true;
        }
        if (is_string($secretAlt) && $secretAlt !== '' && !is_encrypted_credential($secretAlt)) {
            $secretAlt = encrypt_credential($secretAlt);
            $changed = true;
        }
        if ($changed) {
            $whUpdate->execute([$secret, $secretAlt, $row['user_id']]);
            $counts['webhooks']++;
        }
    }

    return $counts;
}
