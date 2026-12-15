<?php

declare(strict_types=1);

/**
 * Per-user OAuth Connector Helpers (Google unified OAuth for Gmail + Calendar).
 * Phase 1: gmail.readonly scope only; client credentials and tokens encrypted at rest via Crypto.
 */

const GOOGLE_GMAIL_READONLY_SCOPE = 'https://www.googleapis.com/auth/gmail.readonly';
const GOOGLE_GMAIL_SEND_SCOPE = 'https://www.googleapis.com/auth/gmail.send';
const GOOGLE_GMAIL_MODIFY_SCOPE = 'https://www.googleapis.com/auth/gmail.modify';

function google_oauth_requested_scopes(): string
{
    return GOOGLE_GMAIL_READONLY_SCOPE . ' ' . GOOGLE_GMAIL_SEND_SCOPE . ' ' . GOOGLE_GMAIL_MODIFY_SCOPE;
}

function google_oauth_redirect_uri(): string
{
    $publicUrl = trim((string) (getenv('APP_PUBLIC_URL') ?: ($_ENV['APP_PUBLIC_URL'] ?? '')));
    if ($publicUrl !== '') {
        return rtrim($publicUrl, '/') . '/api/connectors/google-callback.php';
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    return $scheme . '://' . $host . '/api/connectors/google-callback.php';
}

function get_user_oauth_connector(PDO $pdo, int $userId, string $provider = 'google'): ?array
{
    try {
        $stmt = $pdo->prepare(
            'SELECT id, user_id, provider, client_id_enc, client_secret_enc, access_token_enc, refresh_token_enc,
                    token_expires_at, scopes, connected_email, status, last_error, created_at, updated_at
             FROM user_oauth_connectors
             WHERE user_id = ? AND provider = ?
             LIMIT 1'
        );
        $stmt->execute([$userId, $provider]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        return null;
    }
}

function save_google_oauth_client_config(PDO $pdo, int $userId, string $clientId, string $clientSecret = ''): array
{
    $cleanId = trim($clientId);
    $cleanSecret = trim($clientSecret);
    if ($cleanId === '') {
        return ['ok' => false, 'error' => 'Google OAuth Client ID is required.'];
    }

    $existing = get_user_oauth_connector($pdo, $userId, 'google');
    $existingSecretEnc = (string) ($existing['client_secret_enc'] ?? '');
    if ($cleanSecret === '' && $existingSecretEnc === '') {
        return ['ok' => false, 'error' => 'Google OAuth Client Secret is required.'];
    }

    $clientIdEnc = Crypto::encrypt($cleanId);
    $clientSecretEnc = $cleanSecret !== '' ? Crypto::encrypt($cleanSecret) : $existingSecretEnc;
    $currentStatus = (string) ($existing['status'] ?? 'not_configured');
    $nextStatus = ($currentStatus === 'connected' && !empty($existing['access_token_enc'])) ? 'connected' : 'configured';

    $stmt = $pdo->prepare(
        'INSERT INTO user_oauth_connectors (user_id, provider, client_id_enc, client_secret_enc, status, last_error)
         VALUES (?, ?, ?, ?, ?, NULL)
         ON DUPLICATE KEY UPDATE
           client_id_enc = VALUES(client_id_enc),
           client_secret_enc = VALUES(client_secret_enc),
           status = ?,
           last_error = NULL,
           updated_at = NOW()'
    );
    $stmt->execute([$userId, 'google', $clientIdEnc, $clientSecretEnc, $nextStatus, $nextStatus]);

    return ['ok' => true, 'status' => $nextStatus];
}

function get_google_oauth_client_credentials(PDO $pdo, int $userId): ?array
{
    $row = get_user_oauth_connector($pdo, $userId, 'google');
    if (!$row || empty($row['client_id_enc']) || empty($row['client_secret_enc'])) {
        return null;
    }
    try {
        $clientId = Crypto::decrypt((string) $row['client_id_enc']);
        $clientSecret = Crypto::decrypt((string) $row['client_secret_enc']);
    } catch (Throwable $e) {
        return null;
    }
    if ($clientId === '' || $clientSecret === '') {
        return null;
    }
    return ['client_id' => $clientId, 'client_secret' => $clientSecret];
}

function build_google_oauth_auth_url(string $clientId, string $redirectUri, string $state): string
{
    $params = [
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'scope' => google_oauth_requested_scopes(),
        'access_type' => 'offline',
        'prompt' => 'consent',
        'include_granted_scopes' => 'true',
        'state' => $state,
    ];
    return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

function save_google_oauth_tokens(PDO $pdo, int $userId, array $tokenData): void
{
    $accessToken = trim((string) ($tokenData['access_token'] ?? ''));
    $refreshToken = trim((string) ($tokenData['refresh_token'] ?? ''));
    $expiresIn = (int) ($tokenData['expires_in'] ?? 3600);
    $scopes = trim((string) ($tokenData['scope'] ?? google_oauth_requested_scopes()));
    $connectedEmail = trim((string) ($tokenData['connected_email'] ?? ''));

    $existing = get_user_oauth_connector($pdo, $userId, 'google');
    $accessTokenEnc = $accessToken !== '' ? Crypto::encrypt($accessToken) : ($existing['access_token_enc'] ?? null);
    $refreshTokenEnc = $refreshToken !== '' ? Crypto::encrypt($refreshToken) : ($existing['refresh_token_enc'] ?? null);
    $expiresAtUtc = gmdate('Y-m-d H:i:s', time() + max(60, $expiresIn));

    $stmt = $pdo->prepare(
        'UPDATE user_oauth_connectors
         SET access_token_enc = ?,
             refresh_token_enc = ?,
             token_expires_at = ?,
             scopes = ?,
             connected_email = ?,
             status = ?,
             last_error = NULL,
             updated_at = NOW()
         WHERE user_id = ? AND provider = ?'
    );
    $stmt->execute([
        $accessTokenEnc,
        $refreshTokenEnc,
        $expiresAtUtc,
        $scopes,
        $connectedEmail !== '' ? $connectedEmail : ($existing['connected_email'] ?? null),
        'connected',
        $userId,
        'google',
    ]);
}

function mark_google_oauth_error(PDO $pdo, int $userId, string $status, string $errorMessage): void
{
    $allowed = ['expired', 'revoked', 'error', 'configured'];
    $safeStatus = in_array($status, $allowed, true) ? $status : 'error';
    $stmt = $pdo->prepare(
        'UPDATE user_oauth_connectors SET status = ?, last_error = ?, updated_at = NOW() WHERE user_id = ? AND provider = ?'
    );
    $stmt->execute([$safeStatus, mb_substr(trim($errorMessage), 0, 490), $userId, 'google']);
}

function disconnect_google_oauth_connector(PDO $pdo, int $userId, ?callable $revokeHttp = null): array
{
    $row = get_user_oauth_connector($pdo, $userId, 'google');
    if (!$row) {
        return ['ok' => true, 'revoked' => false, 'status' => 'not_configured'];
    }

    $tokenToRevoke = '';
    try {
        if (!empty($row['refresh_token_enc'])) {
            $tokenToRevoke = Crypto::decrypt((string) $row['refresh_token_enc']);
        } elseif (!empty($row['access_token_enc'])) {
            $tokenToRevoke = Crypto::decrypt((string) $row['access_token_enc']);
        }
    } catch (Throwable $e) {
        $tokenToRevoke = '';
    }

    $revokedRemotely = false;
    if ($tokenToRevoke !== '') {
        try {
            if ($revokeHttp !== null) {
                $revokedRemotely = (bool) $revokeHttp('https://oauth2.googleapis.com/revoke', ['token' => $tokenToRevoke]);
            } elseif (function_exists('safe_curl_request')) {
                $resp = safe_curl_request('https://oauth2.googleapis.com/revoke', [
                    'method' => 'POST',
                    'headers' => ['Content-Type: application/x-www-form-urlencoded'],
                    'body' => http_build_query(['token' => $tokenToRevoke]),
                    'timeout' => 10,
                ]);
                $revokedRemotely = (($resp['status'] ?? 0) >= 200 && ($resp['status'] ?? 0) < 300);
            }
        } catch (Throwable $e) {
            $revokedRemotely = false;
        }
    }

    $nextStatus = (!empty($row['client_id_enc']) && !empty($row['client_secret_enc'])) ? 'configured' : 'not_configured';
    $stmt = $pdo->prepare(
        'UPDATE user_oauth_connectors
         SET access_token_enc = NULL,
             refresh_token_enc = NULL,
             token_expires_at = NULL,
             scopes = NULL,
             connected_email = NULL,
             status = ?,
             last_error = NULL,
             updated_at = NOW()
         WHERE user_id = ? AND provider = ?'
    );
    $stmt->execute([$nextStatus, $userId, 'google']);

    return ['ok' => true, 'revoked' => $revokedRemotely, 'status' => $nextStatus];
}

function summarize_google_connector_for_ui(?array $row): array
{
    if (!$row) {
        return [
            'configured' => false,
            'connected' => false,
            'status' => 'not_configured',
            'connected_email' => null,
            'scopes' => [],
            'gmail_enabled' => false,
            'gmail_send_enabled' => false,
            'calendar_status' => 'Phase 2 (Coming Soon)',
            'last_error' => null,
            'token_expires_at' => null,
        ];
    }

    $hasClient = !empty($row['client_id_enc']) && !empty($row['client_secret_enc']);
    $status = (string) ($row['status'] ?? 'not_configured');
    $scopesRaw = trim((string) ($row['scopes'] ?? ''));
    $scopes = $scopesRaw !== '' ? preg_split('/\s+/', $scopesRaw) : [];
    $isConnected = ($status === 'connected' && !empty($row['access_token_enc']));
    $hasGmailRead = $isConnected && in_array(GOOGLE_GMAIL_READONLY_SCOPE, $scopes, true);
    $hasGmailSend = $isConnected && in_array(GOOGLE_GMAIL_SEND_SCOPE, $scopes, true);

    return [
        'configured' => $hasClient,
        'connected' => $isConnected,
        'status' => $status,
        'connected_email' => $row['connected_email'] ?: null,
        'scopes' => $scopes,
        'gmail_enabled' => $hasGmailRead,
        'gmail_send_enabled' => $hasGmailSend,
        'gmail_modify_enabled' => $isConnected && in_array(GOOGLE_GMAIL_MODIFY_SCOPE, $scopes, true),
        'calendar_status' => 'Phase 2 (Coming Soon)',
        'last_error' => $row['last_error'] ?: null,
        'token_expires_at' => $row['token_expires_at'] ?: null,
    ];
}
