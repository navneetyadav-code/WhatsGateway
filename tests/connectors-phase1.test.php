<?php

declare(strict_types=1);

function test_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

echo "Running Connectors Phase 0+1 PHP tests...\n";

// 1. OAuth auth URL requests gmail.readonly + gmail.send scopes
$authUrl = build_google_oauth_auth_url('client-123', 'https://example.com/api/connectors/google-callback.php', 'state-xyz');
$parts = parse_url($authUrl);
parse_str((string) ($parts['query'] ?? ''), $query);
test_assert(($parts['host'] ?? '') === 'accounts.google.com', 'Auth URL host must be accounts.google.com');
$scopes = preg_split('/\s+/', trim((string) ($query['scope'] ?? ''))) ?: [];
test_assert(in_array('https://www.googleapis.com/auth/gmail.readonly', $scopes, true), 'Scope must include gmail.readonly');
test_assert(in_array('https://www.googleapis.com/auth/gmail.send', $scopes, true), 'Scope must include gmail.send');
test_assert(in_array('https://www.googleapis.com/auth/gmail.modify', $scopes, true), 'Scope must include gmail.modify');
test_assert(count($scopes) === 3, 'Scopes must be strictly gmail.readonly, gmail.send, and gmail.modify');
test_assert(($query['access_type'] ?? '') === 'offline', 'Auth URL must request offline access');
test_assert(($query['state'] ?? '') === 'state-xyz', 'Auth URL must carry CSRF state');

// 2. Credential & token encryption at rest (enc:v1:)
$encSecret = Crypto::encrypt('my-google-client-secret');
test_assert(str_starts_with($encSecret, 'enc:v1:'), 'Encrypted credential must use enc:v1: prefix');
test_assert($encSecret !== 'my-google-client-secret', 'Encrypted credential must not store plaintext');
test_assert(Crypto::decrypt($encSecret) === 'my-google-client-secret', 'Crypto::decrypt must round-trip credential');

// 3. ToolIsolation reserves and registers gmail_search & gmail_read in personal/admin catalog
test_assert(is_reserved_system_tool_slug('gmail_search'), 'gmail_search must be reserved');
test_assert(is_reserved_system_tool_slug('gmail_read'), 'gmail_read must be reserved');
test_assert(is_reserved_system_tool_slug('gmail_send'), 'gmail_send must be reserved');
test_assert(is_reserved_system_tool_slug('gmail_daily_summary'), 'gmail_daily_summary must be reserved');
test_assert(is_reserved_system_tool_slug('gmail_rules'), 'gmail_rules must be reserved');
$catalog = system_tools_catalog();
test_assert(isset($catalog['gmail_search']) && $catalog['gmail_search']['agent_mode'] === 'personal', 'gmail_search must be personal mode');
test_assert(isset($catalog['gmail_read']) && $catalog['gmail_read']['agent_mode'] === 'personal', 'gmail_read must be personal mode');
test_assert(isset($catalog['gmail_send']) && $catalog['gmail_send']['agent_mode'] === 'personal', 'gmail_send must be personal mode');
test_assert(isset($catalog['gmail_daily_summary']) && $catalog['gmail_daily_summary']['agent_mode'] === 'personal', 'gmail_daily_summary must be personal mode');
test_assert(isset($catalog['gmail_rules']) && $catalog['gmail_rules']['agent_mode'] === 'personal', 'gmail_rules must be personal mode');
test_assert(($catalog['gmail_send']['confirmation_mode'] ?? '') === 'always', 'gmail_send must always require confirmation');
test_assert(!empty($catalog['gmail_search']['requires_connector']), 'gmail_search must require connector');
test_assert(!empty($catalog['gmail_read']['requires_connector']), 'gmail_read must require connector');
test_assert(!empty($catalog['gmail_send']['requires_connector']), 'gmail_send must require connector');

// 4. Endpoint CSRF, auth, and one-time state verification checks
$configSrc = (string) file_get_contents(dirname(__DIR__) . '/public/api/connectors/google-config.php');
test_assert(str_contains($configSrc, 'verify_api_csrf()'), 'google-config.php must enforce verify_api_csrf()');
test_assert(str_contains($configSrc, 'current_user()'), 'google-config.php must enforce current_user()');

$disconnectSrc = (string) file_get_contents(dirname(__DIR__) . '/public/api/connectors/google-disconnect.php');
test_assert(str_contains($disconnectSrc, 'verify_api_csrf()'), 'google-disconnect.php must enforce verify_api_csrf()');
test_assert(str_contains($disconnectSrc, 'disconnect_google_oauth_connector'), 'google-disconnect.php must revoke and delete tokens');

$callbackSrc = (string) file_get_contents(dirname(__DIR__) . '/public/api/connectors/google-callback.php');
test_assert(str_contains($callbackSrc, 'hash_equals($expectedState, $providedState)'), 'google-callback.php must verify OAuth state with hash_equals');
test_assert(str_contains($callbackSrc, "unset(\$_SESSION['google_oauth_state']"), 'google-callback.php must consume OAuth state once');
test_assert(str_contains($callbackSrc, 'safe_curl_request('), 'google-callback.php must use SSRF-safe safe_curl_request');

// 5. Connectors view includes Production/Personal publishing mode warning (7-day Testing token expiry)
$viewSrc = (string) file_get_contents(dirname(__DIR__) . '/src/pages/dashboard/connectors.php');
test_assert(str_contains($viewSrc, '7 days'), 'Connectors page must warn about 7-day Testing mode refresh token expiry');
test_assert(str_contains($viewSrc, 'Google Calendar'), 'Connectors page must show Calendar sub-status inside Google card');

// 6. Dashboard page-load regression test: connectors.data.php + connectors.php must work with $user (no pre-defined $userId)
$pageLoadErrors = [];
set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$pageLoadErrors): bool {
    $pageLoadErrors[] = "{$message} ({$file}:{$line})";
    return true;
});
try {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE user_oauth_connectors (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        provider TEXT NOT NULL,
        client_id_enc TEXT NULL,
        client_secret_enc TEXT NULL,
        access_token_enc TEXT NULL,
        refresh_token_enc TEXT NULL,
        token_expires_at TEXT NULL,
        scopes TEXT NULL,
        connected_email TEXT NULL,
        status TEXT NOT NULL DEFAULT "not_configured",
        last_error TEXT NULL,
        created_at TEXT NULL,
        updated_at TEXT NULL
    )');
    $pdo->exec('CREATE TABLE ai_email_digest_jobs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        status TEXT NOT NULL,
        total_emails INTEGER NOT NULL DEFAULT 0,
        processed_emails INTEGER NOT NULL DEFAULT 0,
        failed_emails INTEGER NOT NULL DEFAULT 0,
        promo_spam_count INTEGER NOT NULL DEFAULT 0,
        error_message TEXT NULL,
        stale_alerted_at TEXT NULL,
        started_at TEXT NULL,
        completed_at TEXT NULL,
        updated_at TEXT NULL,
        created_at TEXT NULL
    )');
    $pdo->exec("INSERT INTO ai_email_digest_jobs (user_id, status, total_emails, processed_emails, updated_at, created_at)
        VALUES (42, 'running', 50, 23, datetime('now'), datetime('now'))");
    $user = ['id' => 42, 'email' => 'owner@example.com'];
    // Intentionally do NOT define $userId to replicate src/pages/dashboard.php context
    require dirname(__DIR__) . '/src/data/dashboard/connectors.data.php';
    ob_start();
    require dirname(__DIR__) . '/src/pages/dashboard/connectors.php';
    $renderedHtml = (string) ob_get_clean();
} finally {
    restore_error_handler();
}
test_assert($pageLoadErrors === [], 'Connectors dashboard page load must emit zero warnings/notices: ' . implode('; ', $pageLoadErrors));
test_assert(str_contains($renderedHtml, 'Setup Required'), 'Rendered Connectors page must show Setup Required badge');
test_assert(str_contains($renderedHtml, 'Google OAuth Client ID'), 'Rendered Connectors page must render OAuth config form');
test_assert(str_contains($renderedHtml, 'Running 23/50'), 'Rendered Connectors page must display active digest job progress');

echo "All Connectors Phase 0+1 PHP tests passed!\n";
