<?php

declare(strict_types=1);

const API_KEY_ALLOWED_SCOPES = ['*', 'send', 'read', 'chat', 'memory', 'tools', 'contacts', 'groups'];

function normalize_api_key_scopes(array|string $scopes): string
{
    $list = is_array($scopes) ? $scopes : explode(',', $scopes);
    $clean = [];
    foreach ($list as $scope) {
        $s = strtolower(trim((string) $scope));
        if ($s !== '' && in_array($s, API_KEY_ALLOWED_SCOPES, true)) {
            if ($s === '*') {
                return '*';
            }
            $clean[$s] = true;
        }
    }

    if ($clean === []) {
        throw new InvalidArgumentException('At least one valid API key scope must be selected.');
    }

    return implode(',', array_keys($clean));
}

function normalize_api_key_expiry(?string $expiresAt): ?string
{
    $raw = trim((string) $expiresAt);
    if ($raw === '') {
        return null;
    }

    $ts = strtotime($raw);
    if ($ts === false) {
        throw new InvalidArgumentException('Invalid API key expiration timestamp.');
    }
    if ($ts <= time()) {
        throw new InvalidArgumentException('API key expiration timestamp must be in the future.');
    }

    return gmdate('Y-m-d H:i:s', $ts);
}

function create_api_key(int $userId, string $name = 'API key', array|string $scopes = ['send', 'read'], ?string $expiresAt = null): array
{
    // SEC-06: Formalize Single Bearer Token Model.
    // The API token is a high-entropy 192-bit cryptographic secret token ('wa_live_...').
    // It is stored at rest as a SHA-256 hash (key_hash) and serves as the sole authentication secret.
    $apiKey = 'wa_live_' . bin2hex(random_bytes(24));
    $keyHash = hash('sha256', $apiKey);
    $normalizedScopes = normalize_api_key_scopes($scopes);
    $normalizedExpiry = normalize_api_key_expiry($expiresAt);

    $pdo = Database::pdo();
    $stmt = $pdo->prepare(
        'INSERT INTO api_keys (user_id, name, key_hash, key_prefix, secret_hash, scopes, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $userId,
        trim($name) ?: 'API key',
        $keyHash,
        substr($apiKey, 0, 22),
        password_hash($apiKey, PASSWORD_DEFAULT),
        $normalizedScopes,
        $normalizedExpiry,
    ]);

    return [
        'id' => (int) $pdo->lastInsertId(),
        'name' => trim($name) ?: 'API key',
        'api_key' => $apiKey,
        'api_secret' => $apiKey, // Backwards compatibility for callers inspecting credentials array
        'scopes' => $normalizedScopes,
        'expires_at' => $normalizedExpiry,
    ];
}

function revoke_api_key(int $userId, int $keyId): bool
{
    $stmt = Database::pdo()->prepare(
        "UPDATE api_keys SET status = 'disabled', revoked_at = COALESCE(revoked_at, NOW()) WHERE id = ? AND user_id = ?"
    );
    $stmt->execute([$keyId, $userId]);
    return $stmt->rowCount() > 0;
}

function revoke_all_api_keys(int $userId): int
{
    $stmt = Database::pdo()->prepare(
        "UPDATE api_keys SET status = 'disabled', revoked_at = COALESCE(revoked_at, NOW()) WHERE user_id = ? AND (status = 'active' OR revoked_at IS NULL)"
    );
    $stmt->execute([$userId]);
    return $stmt->rowCount();
}

/**
 * Rotates a single API key in place: same row, name, scopes, expiry, rate
 * limits and IP allowlist; only the secret changes. The old secret stops
 * working immediately and every other key is untouched. Returns the new
 * credentials (secret shown once by the caller), or null when the key does
 * not exist, belongs to another user, or is not active.
 */
function rotate_api_key(int $userId, int $keyId, ?PDO $pdo = null): ?array
{
    $db = $pdo ?? Database::pdo();

    $stmt = $db->prepare(
        'SELECT id, name, key_hash, scopes, expires_at, status, revoked_at
         FROM api_keys WHERE id = ? AND user_id = ? LIMIT 1'
    );
    $stmt->execute([$keyId, $userId]);
    $existing = $stmt->fetch();
    if (!$existing || api_key_is_revoked($existing) || api_key_is_expired($existing)) {
        return null;
    }

    $apiKey = 'wa_live_' . bin2hex(random_bytes(24));

    // Conditional on the old hash so two concurrent rotates cannot both win:
    // the loser updates zero rows and reports failure instead of handing out
    // a secret that was already replaced.
    $update = $db->prepare(
        "UPDATE api_keys
         SET key_hash = ?, key_prefix = ?, secret_hash = ?, last_used_at = NULL
         WHERE id = ? AND user_id = ? AND status = 'active' AND revoked_at IS NULL AND key_hash = ?"
    );
    $update->execute([
        hash('sha256', $apiKey),
        substr($apiKey, 0, 22),
        password_hash($apiKey, PASSWORD_DEFAULT),
        $keyId,
        $userId,
        (string) $existing['key_hash'],
    ]);
    if ($update->rowCount() === 0) {
        return null;
    }

    return [
        'id' => $keyId,
        'name' => (string) $existing['name'],
        'api_key' => $apiKey,
        'api_secret' => $apiKey,
        'scopes' => (string) $existing['scopes'],
        'expires_at' => $existing['expires_at'] ?? null,
        'rotated' => true,
    ];
}

/**
 * Regenerates API credentials for a user, revoking all previously active keys.
 * Breaking change: prior keys are immediately invalidated on regeneration.
 */
function regenerate_api_credentials(int $userId, array|string|null $scopes = null, ?string $expiresAt = null): array
{
    $pdo = Database::pdo();
    $startedTx = !$pdo->inTransaction();
    if ($startedTx) {
        $pdo->beginTransaction();
    }

    try {
        if ($scopes === null || $scopes === [] || $scopes === '') {
            // Preserve the union of the scopes being revoked so an emergency
            // regeneration never silently widens (or narrows) access.
            $stmt = $pdo->prepare(
                "SELECT scopes FROM api_keys WHERE user_id = ? AND status = 'active' AND revoked_at IS NULL"
            );
            $stmt->execute([$userId]);
            $union = [];
            foreach ($stmt->fetchAll() as $row) {
                foreach (explode(',', (string) ($row['scopes'] ?? '')) as $scope) {
                    $scope = strtolower(trim($scope));
                    if ($scope !== '') {
                        $union[$scope] = true;
                    }
                }
            }
            $scopes = $union === [] ? ['send', 'read'] : array_keys($union);
        }
        revoke_all_api_keys($userId);
        $creds = create_api_key($userId, 'Generated key', $scopes, $expiresAt);
        if ($startedTx) {
            $pdo->commit();
        }
        return $creds;
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function list_api_keys(int $userId): array
{
    $stmt = Database::pdo()->prepare(
        'SELECT id, name, key_prefix, status, scopes, expires_at, revoked_at, ip_allowlist, rate_per_minute, rate_per_hour, rate_per_day, last_used_at, created_at, allow_humanize
         FROM api_keys WHERE user_id = ? ORDER BY id DESC'
    );
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function api_key_is_revoked(array $apiKey): bool
{
    return ($apiKey['status'] ?? '') !== 'active' || !empty($apiKey['revoked_at']);
}

function api_key_is_expired(array $apiKey, ?int $nowTs = null): bool
{
    $expiresAt = trim((string) ($apiKey['expires_at'] ?? ''));
    if ($expiresAt === '') {
        return false;
    }

    $ts = strtotime($expiresAt . ' UTC');
    if ($ts === false) {
        $ts = strtotime($expiresAt);
    }
    return $ts !== false && $ts <= ($nowTs ?? time());
}

function api_key_has_scope(array $apiKey, string $requiredScope): bool
{
    $required = strtolower(trim($requiredScope));
    if ($required === '' || $required === '*') {
        return true;
    }

    if (!array_key_exists('scopes', $apiKey)) {
        return true; // Session-emulated contexts without an API key scopes field
    }

    $rawScopes = trim((string) $apiKey['scopes']);
    if ($rawScopes === '') {
        return false; // Fail closed on empty scopes
    }
    if ($rawScopes === '*') {
        return true;
    }

    $granted = array_map(static fn (string $s): string => strtolower(trim($s)), explode(',', $rawScopes));
    return in_array('*', $granted, true) || in_array($required, $granted, true);
}

function require_api_scope(array $apiKey, string $requiredScope): void
{
    if (!api_key_has_scope($apiKey, $requiredScope)) {
        json_response([
            'ok' => false,
            'error' => "API key lacks required scope: {$requiredScope}",
        ], 403);
    }
}

function update_api_key_status(int $userId, int $keyId, string $status): void
{
    if (!in_array($status, ['active', 'disabled'], true)) {
        return;
    }

    $stmt = Database::pdo()->prepare('UPDATE api_keys SET status = ? WHERE id = ? AND user_id = ?');
    $stmt->execute([$status, $keyId, $userId]);
}

function delete_api_key(int $userId, int $keyId): void
{
    $stmt = Database::pdo()->prepare('DELETE FROM api_keys WHERE id = ? AND user_id = ?');
    $stmt->execute([$keyId, $userId]);
}

function update_api_key_limits(int $userId, int $keyId, array $data): void
{
    $minute = max(1, min(300, (int) ($data['rate_per_minute'] ?? 20)));
    $hour = max($minute, min(5000, (int) ($data['rate_per_hour'] ?? 300)));
    $day = max($hour, min(50000, (int) ($data['rate_per_day'] ?? 1000)));
    $allowlist = trim((string) ($data['ip_allowlist'] ?? ''));
    $allowHumanize = empty($data['allow_humanize']) ? 0 : 1;

    $stmt = Database::pdo()->prepare(
        'UPDATE api_keys SET rate_per_minute = ?, rate_per_hour = ?, rate_per_day = ?, ip_allowlist = ?, allow_humanize = ? WHERE id = ? AND user_id = ?'
    );
    $stmt->execute([$minute, $hour, $day, $allowlist ?: null, $allowHumanize, $keyId, $userId]);
}

function authenticate_api_request(): ?array
{
    // SEC-06: Single Bearer Token Model.
    // The API token is a high-entropy 192-bit cryptographic secret token ('wa_live_...').
    $key = $_SERVER['HTTP_X_API_KEY'] ?? '';
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';

    if (!$authorization && function_exists('apache_request_headers')) {
        $headers = apache_request_headers();
        $authorization = $headers['Authorization'] ?? $headers['authorization'] ?? '';
        if (!$key) {
            $key = $headers['X-Api-Key'] ?? $headers['x-api-key'] ?? '';
        }
    }

    // Single Bearer Token format (Authorization: Bearer <token>)
    if (!$key && str_starts_with($authorization, 'Bearer ')) {
        $token = substr($authorization, 7);
        // Backwards compatibility: if legacy key:secret was passed, extract the key
        if (str_contains($token, ':')) {
            $token = explode(':', $token, 2)[0];
        }
        $key = trim($token);
    }

    // Fallback: check POST body or guarded query params for single-key authentication
    if (!$key) {
        // Priority 1: Request POST body payload (safe from access logs)
        $key = $_POST['api_key'] ?? $_POST['key'] ?? $_POST['access_token'] ?? '';

        // Priority 2: JSON payload if POST body was json
        if (!$key && !empty($_SERVER['CONTENT_TYPE']) && str_contains($_SERVER['CONTENT_TYPE'], 'application/json')) {
            $jsonData = request_json();
            $key = $jsonData['api_key'] ?? $jsonData['key'] ?? $jsonData['access_token'] ?? '';
        }

        // Query-string keys are never accepted: URLs leak into access logs,
        // proxies and browser history. Use a header (preferred) or POST body.
    }

    if (!is_string($key) || $key === '') {
        return null;
    }

    try {
        $stmt = Database::pdo()->prepare(
            'SELECT api_keys.*, users.email, users.name AS user_name
             FROM api_keys
             JOIN users ON users.id = api_keys.user_id
             WHERE api_keys.key_hash = ? LIMIT 1'
        );
        $stmt->execute([hash('sha256', $key)]);
        $apiKey = $stmt->fetch();
    } catch (Throwable) {
        // Fail closed: an unreachable/misconfigured database must reject the
        // request as unauthenticated (401), never leak a 500 to API clients.
        return null;
    }

    if (!$apiKey || api_key_is_revoked($apiKey) || api_key_is_expired($apiKey)) {
        return null;
    }

    if (!api_key_ip_allowed($apiKey, client_ip())) {
        return null;
    }

    try {
        // Throttled bookkeeping (Phase 5): auth runs on every API
        // request, but last_used_at only needs ~5-minute resolution.
        // The conditional UPDATE is a no-op (0 rows, no row lock held
        // beyond the check) when the stamp is already fresh.
        Database::pdo()->prepare(
            'UPDATE api_keys SET last_used_at = NOW()
             WHERE id = ? AND (last_used_at IS NULL OR last_used_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))'
        )->execute([$apiKey['id']]);
    } catch (Throwable) {
        // last_used_at bookkeeping must not fail an otherwise valid request.
    }

    return $apiKey;
}

function api_key_ip_allowed(array $apiKey, string $ip): bool
{
    $allowlist = trim((string) ($apiKey['ip_allowlist'] ?? ''));
    if ($allowlist === '') {
        return true;
    }

    $allowed = array_filter(array_map('trim', preg_split('/[\s,]+/', $allowlist) ?: []));
    return in_array($ip, $allowed, true);
}

function cloudflare_ip_ranges(): array
{
    return [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];
}

function ip_in_cidr(string $ip, string $cidr): bool
{
    if (!str_contains($cidr, '/')) {
        return $ip === $cidr;
    }
    [$subnet, $bits] = explode('/', $cidr, 2);
    $bits = (int) $bits;
    $ipBin = @inet_pton($ip);
    $subBin = @inet_pton($subnet);
    if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
        return false;
    }
    $fullBytes = intdiv($bits, 8);
    $remBits = $bits % 8;
    if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subBin, 0, $fullBytes)) {
        return false;
    }
    if ($remBits > 0) {
        $mask = (0xFF << (8 - $remBits)) & 0xFF;
        if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subBin[$fullBytes]) & $mask)) {
            return false;
        }
    }
    return true;
}

function remote_is_cloudflare_ip(string $remote): bool
{
    foreach (cloudflare_ip_ranges() as $range) {
        if (ip_in_cidr($remote, $range)) {
            return true;
        }
    }
    return false;
}

function client_ip(): string
{
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

    // SEC-07: Configurable trusted proxies with safe default for container/loopback environments
    $customProxies = function_exists('app_config')
        ? app_config('security.trusted_proxies')
        : (getenv('TRUSTED_PROXIES') ?: null);
    if (($customProxies === null || $customProxies === '') && getenv('TRUSTED_PROXIES') !== false) {
        $customProxies = (string) getenv('TRUSTED_PROXIES');
    }

    $trustedList = [];
    if ($customProxies !== null && $customProxies !== '') {
        $trustedList = array_filter(array_map('trim', explode(',', (string) $customProxies)));
    }
    $isTrustedProxy = in_array($remote, $trustedList, true);
    $isProxy = $isTrustedProxy;
    if (!$isProxy) {
        $isProxy = in_array($remote, ['127.0.0.1', '::1'], true)
            || str_starts_with($remote, '10.')
            || (filter_var($remote, FILTER_VALIDATE_IP) !== false && filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false)
            || str_starts_with($remote, '192.168.');
    }

    // 1. Cloudflare Connecting IP — only trusted from Cloudflare ranges or explicitly configured proxies
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP']) && ($isTrustedProxy || remote_is_cloudflare_ip($remote))) {
        $cfIp = trim((string) $_SERVER['HTTP_CF_CONNECTING_IP']);
        if (filter_var($cfIp, FILTER_VALIDATE_IP)) {
            return $cfIp;
        }
    }

    if ($isProxy) {
        // 2. X-Forwarded-For: Right-to-left evaluation to prevent client header injection
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $rawIps = array_filter(array_map('trim', explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'])));
            if (!empty($rawIps)) {
                $selectedIp = null;
                for ($i = count($rawIps) - 1; $i >= 0; $i--) {
                    $candidate = $rawIps[$i];
                    if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                        $selectedIp = $candidate;
                        if (function_exists('is_private_ip') && !is_private_ip($candidate)) {
                            return $candidate;
                        }
                    }
                }
                if ($selectedIp !== null) {
                    return $selectedIp;
                }
            }
        }
    }

    // 3. X-Real-IP and Client-IP only trusted from explicitly configured proxies
    if ($isTrustedProxy) {
        if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
            $realIp = trim((string) $_SERVER['HTTP_X_REAL_IP']);
            if (filter_var($realIp, FILTER_VALIDATE_IP)) {
                return $realIp;
            }
        }

        if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
            $clientIp = trim((string) $_SERVER['HTTP_CLIENT_IP']);
            if (filter_var($clientIp, FILTER_VALIDATE_IP)) {
                return $clientIp;
            }
        }
    }

    return $remote;
}
