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

// 1. OAuth auth URL strictly requests gmail.readonly scope only
$authUrl = build_google_oauth_auth_url('client-123', 'https://example.com/api/connectors/google-callback.php', 'state-xyz');
$parts = parse_url($authUrl);
parse_str((string) ($parts['query'] ?? ''), $query);
test_assert(($parts['host'] ?? '') === 'accounts.google.com', 'Auth URL host must be accounts.google.com');
test_assert(($query['scope'] ?? '') === 'https://www.googleapis.com/auth/gmail.readonly', 'Phase 1 scope must be strictly gmail.readonly');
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
$catalog = system_tools_catalog();
test_assert(isset($catalog['gmail_search']) && $catalog['gmail_search']['agent_mode'] === 'personal', 'gmail_search must be personal mode');
test_assert(isset($catalog['gmail_read']) && $catalog['gmail_read']['agent_mode'] === 'personal', 'gmail_read must be personal mode');
test_assert(!empty($catalog['gmail_search']['requires_connector']), 'gmail_search must require connector');
test_assert(!empty($catalog['gmail_read']['requires_connector']), 'gmail_read must require connector');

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

echo "All Connectors Phase 0+1 PHP tests passed!\n";
