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
    // A mask may carry the header/scheme it was rendered with, e.g.
    // "Bearer ********" or "Authorization: Bearer ********". Strip those
    // prefixes before checking, or the mask gets sent as the credential.
    while (preg_match('/^(?:authorization|proxy-authorization|x-api-key|api-key)\s*:\s*/i', $trimmed, $m)
        || preg_match('/^bearer\s+/i', $trimmed, $m)) {
        $trimmed = trim(substr($trimmed, strlen($m[0])));
    }
    return $trimmed === ''
        || $trimmed === '__REDACTED__'
        || (bool) preg_match('/^\*+$/', $trimmed)
        || str_starts_with($trimmed, '••••');
}

/**
 * Normalise an auth header name/value pair.
 *
 * Raw-header entry often pastes the whole line ("Authorization: Bearer
 * wa_live_…") as the VALUE of an Authorization header, which then goes out
 * as "Authorization: Authorization: Bearer …" and every API rejects it.
 * Strip any leading header-name prefix (repeatedly), honour the header the
 * prefix named, and route bare WhatsGateway keys to X-API-Key while
 * "Bearer wa_live_…" stays Authorization.
 *
 * @return array{0:string,1:string} [header name, header value]
 */
function normalize_auth_header_pair(string $name, string $value): array
{
    $canonical = [
        'authorization' => 'Authorization',
        'proxy-authorization' => 'Proxy-Authorization',
        'x-api-key' => 'X-API-Key',
        'api-key' => 'Api-Key',
    ];
    $headerName = trim($name);
    $headerValue = trim($value);
    // Strip header-name and Bearer prefixes in any order/repetition. The
    // dashboard Bearer field prepends "Bearer " to whatever was pasted, so
    // pasting the whole line stores "Bearer Authorization: Bearer wa_live_…"
    // — that must collapse to a single "Bearer wa_live_…", or the target
    // API extracts "Authorization" as the token and rejects it (Meta 190).
    $hadBearer = false;
    $explicitName = null;
    while (true) {
        if (preg_match('/^(authorization|proxy-authorization|x-api-key|api-key)\s*:\s*/i', $headerValue, $m)) {
            $explicitName = $canonical[strtolower($m[1])];
            $headerValue = trim(substr($headerValue, strlen($m[0])));
        } elseif (preg_match('/^bearer\s+/i', $headerValue, $m)) {
            $hadBearer = true;
            $headerValue = trim(substr($headerValue, strlen($m[0])));
        } else {
            break;
        }
    }
    if ($explicitName !== null) {
        $headerName = $explicitName;
    }
    $isWaKey = (bool) preg_match('/^wa_(?:live|test)_[A-Za-z0-9]+$/', $headerValue);
    if (in_array(strtolower($headerName), ['x-api-key', 'api-key'], true)) {
        if ($explicitName === null && $hadBearer && $isWaKey) {
            return ['Authorization', 'Bearer ' . $headerValue];
        }
        return [$headerName, $headerValue];
    }
    if (strtolower($headerName) === 'authorization') {
        if ($isWaKey && !$hadBearer) {
            return ['X-API-Key', $headerValue];
        }
        if ($hadBearer) {
            return [$headerName, 'Bearer ' . $headerValue];
        }
    }
    return [$headerName, $headerValue];
}

/**
 * Repair malformed auth headers inside an execution_config (see
 * normalize_auth_header_pair). Applied on save and again at execution time
 * so already-stored malformed values are fixed on send.
 */
function normalize_execution_config_auth_headers(array $config): array
{
    if (empty($config['headers']) || !is_array($config['headers'])) {
        return $config;
    }
    $authNames = ['authorization', 'proxy-authorization', 'x-api-key', 'api-key'];
    $headers = [];
    foreach ($config['headers'] as $name => $val) {
        if (!is_string($name) || !is_scalar($val)
            || !in_array(strtolower(trim($name)), $authNames, true)) {
            $headers[$name] = $val;
            continue;
        }
        [$normName, $normValue] = normalize_auth_header_pair($name, (string) $val);
        foreach (array_keys($headers) as $existingName) {
            if (is_string($existingName) && strcasecmp($existingName, $normName) === 0) {
                unset($headers[$existingName]);
            }
        }
        $headers[$normName] = $normValue;
    }
    $config['headers'] = $headers;
    return $config;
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
    // Repair malformed auth headers ("Authorization: Bearer …" stored as a
    // value, bare wa_live_ under Authorization) before they are persisted.
    $config = normalize_execution_config_auth_headers($config);
    if (!empty($config['headers']) && is_array($config['headers'])) {
        $existingHeaders = is_array($existingConfig['headers'] ?? null) ? $existingConfig['headers'] : [];
        $existingByLower = [];
        foreach ($existingHeaders as $eName => $eVal) {
            if (is_string($eName) && is_scalar($eVal)) {
                $existingByLower[strtolower(trim($eName))] = (string) $eVal;
            }
        }
        foreach ($config['headers'] as $name => $val) {
            if (!is_string($name) || !is_scalar($val) || !is_sensitive_header_name($name)) {
                continue;
            }
            $strVal = (string) $val;
            if (is_masked_secret_value($strVal)) {
                $existingVal = $existingByLower[strtolower(trim($name))] ?? '';
                if ($existingVal !== '') {
                    $config['headers'][$name] = encrypt_credential_if_plain($existingVal);
                }
            } else {
                $config['headers'][$name] = encrypt_credential_if_plain($strVal);
            }
        }
    }

    foreach (['auth_token', 'api_key', 'bearer_token', 'secret', 'auth_header', 'raw_header'] as $keyField) {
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

    foreach (['auth_token', 'api_key', 'bearer_token', 'secret', 'auth_header', 'raw_header'] as $keyField) {
        if (isset($config[$keyField]) && is_scalar($config[$keyField])) {
            $config[$keyField] = decrypt_credential((string) $config[$keyField]);
        }
    }

    // Execution-time repair: already-stored malformed auth headers
    // ("Authorization: Authorization: Bearer …") are fixed on send.
    return normalize_execution_config_auth_headers($config);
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

    foreach (['auth_token', 'api_key', 'bearer_token', 'secret', 'auth_header', 'raw_header'] as $keyField) {
        if (isset($config[$keyField]) && is_scalar($config[$keyField]) && trim((string) $config[$keyField]) !== '') {
            $config[$keyField] = $mask;
        }
    }

    return $config;
}


/**
 * True when a config still carries masked (******** / __REDACTED__) secret
 * values that were never restored from the stored tool. Such a config must
 * never be executed as-is: the mask would be sent as the credential.
 */
function execution_config_has_masked_secrets(array $config): bool
{
    // A value still carrying enc:v1: after decrypt_execution_config_secrets()
    // means decryption failed (key mismatch); sending the ciphertext as the
    // credential only produces a confusing 401, so flag it like a mask.
    $unusable = static fn (string $val): bool => trim($val) !== ''
        && (is_masked_secret_value($val) || is_encrypted_credential(trim($val)));
    if (!empty($config['headers']) && is_array($config['headers'])) {
        foreach ($config['headers'] as $name => $val) {
            if (is_string($name) && is_scalar($val) && is_sensitive_header_name($name)
                && $unusable((string) $val)) {
                return true;
            }
        }
    }
    foreach (['auth_token', 'api_key', 'bearer_token', 'secret', 'auth_header', 'raw_header'] as $keyField) {
        if (isset($config[$keyField]) && is_scalar($config[$keyField])
            && $unusable((string) $config[$keyField])) {
            return true;
        }
    }
    return false;
}

/**
 * Build outbound auth headers from explicit execution_config auth fields
 * (auth_type: bearer | x_api_key | api_key | raw | none, plus
 * auth_token / api_key / bearer_token / auth_header / raw_header).
 * The dashboard UI stores auth inside headers.Authorization / X-API-Key,
 * but API/imported tools may carry these fields instead; execution must
 * honour both. Masked values are skipped, never sent.
 *
 * @return array<string,string> header name => value
 */
function execution_config_auth_headers(array $config): array
{
    $type = strtolower(trim((string) ($config['auth_type'] ?? '')));
    $token = '';
    foreach (['auth_token', 'bearer_token', 'api_key', 'secret'] as $field) {
        $candidate = trim((string) ($config[$field] ?? ''));
        if ($candidate !== '' && !is_masked_secret_value($candidate)) {
            $token = $candidate;
            if ($type === '') {
                $type = $field === 'api_key' ? 'x_api_key' : 'bearer';
            }
            break;
        }
    }
    $rawHeader = '';
    foreach (['auth_header', 'raw_header'] as $field) {
        $candidate = trim((string) ($config[$field] ?? ''));
        if ($candidate !== '' && !is_masked_secret_value($candidate)) {
            $rawHeader = $candidate;
            if ($type === '') {
                $type = 'raw';
            }
            break;
        }
    }

    if ($type === '' || $type === 'none') {
        return [];
    }
    if ($type === 'bearer') {
        $value = $token !== '' ? $token : $rawHeader;
        if ($value === '') {
            return [];
        }
        // "Authorization: Bearer …" pasted as the token must not double up.
        [, $value] = normalize_auth_header_pair('Authorization', $value);
        if (preg_match('/^wa_(?:live|test)_[A-Za-z0-9]+$/', $value) && $token === '' && $rawHeader !== '') {
            return ['X-API-Key' => $value];
        }
        return ['Authorization' => preg_match('/^bearer\s+/i', $value) ? $value : 'Bearer ' . $value];
    }
    if ($type === 'x_api_key' || $type === 'api_key' || $type === 'x-api-key') {
        $value = $token !== '' ? $token : $rawHeader;
        if ($value === '') {
            return [];
        }
        [, $value] = normalize_auth_header_pair('X-API-Key', $value);
        $value = (string) preg_replace('/^bearer\s+/i', '', $value);
        return ['X-API-Key' => $value];
    }
    if ($type === 'raw') {
        $value = $rawHeader !== '' ? $rawHeader : $token;
        if ($value === '') {
            return [];
        }
        if (preg_match('/^(authorization|proxy-authorization|x-api-key|api-key)\s*:/i', $value)
            || preg_match('/^bearer\s+(?:authorization|proxy-authorization|x-api-key|api-key)\s*:/i', $value)
            || preg_match('/^bearer\s+bearer\s+/i', $value)) {
            [$rawName, $rawValue] = normalize_auth_header_pair('Authorization', $value);
            return [$rawName => $rawValue];
        }
        if (preg_match('/^([!#$%&\'*+\-.^_`|~0-9A-Za-z]+)\s*:\s*(.+)$/', $value, $m)) {
            return [trim($m[1]) => trim($m[2])];
        }
        return ['Authorization' => $value];
    }
    return [];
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
