<?php

declare(strict_types=1);

// Phase 2 security hardening: behavioral checks with synthetic data only.
// Sections are added per hardening commit; every check must pass offline
// (sqlite in-memory where a database is needed).

function p2_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

// --- Argon2id password hashing ---
$hash = hash_password('correct horse battery staple');
if (defined('PASSWORD_ARGON2ID')) {
    p2_assert(str_starts_with($hash, '$argon2id$'), 'hash_password produces Argon2id');
    p2_assert(str_contains($hash, 'm=65536,t=3,p=1'), 'Argon2id params are 64MiB/t3/p1');
    p2_assert(str_starts_with(dummy_password_hash(), '$argon2id$'), 'dummy hash is Argon2id (timing parity)');
} else {
    p2_assert(password_verify('correct horse battery staple', $hash), 'fallback hash verifies');
}
p2_assert(password_verify('correct horse battery staple', $hash), 'hash_password verifies');
p2_assert(!password_verify('wrong password', $hash), 'wrong password rejected');
p2_assert(!password_verify('anything', dummy_password_hash()), 'dummy hash never verifies');

$legacyBcrypt = password_hash('correct horse battery staple', PASSWORD_BCRYPT);
p2_assert(password_verify('correct horse battery staple', $legacyBcrypt), 'legacy bcrypt still verifies');
if (defined('PASSWORD_ARGON2ID')) {
    p2_assert(password_hash_needs_upgrade($legacyBcrypt), 'legacy bcrypt flagged for rehash-on-login');
    p2_assert(!password_hash_needs_upgrade($hash), 'current Argon2id not flagged for rehash');
}


// --- Rate limiting counted from api_request_logs + register throttle ---
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "SKIP: pdo_sqlite unavailable locally (CI runs this section)\n";
} else {
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    // Note: no message_queue table at all. Contacts rate limiting must count
    // real requests from api_request_logs, never queued sends.
    $pdo->exec('CREATE TABLE api_request_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL,
        api_key_id INTEGER, endpoint TEXT NOT NULL, ip_address TEXT NOT NULL,
        status_code INTEGER NOT NULL, request_id TEXT NOT NULL,
        error_message TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
    $pdo->exec('CREATE TABLE login_attempts (
        id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL,
        ip_address TEXT NOT NULL, attempted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');

    $limits = ['per_minute' => 3, 'per_hour' => 100, 'per_day' => 1000];
    $status = api_request_rate_status(7, 42, 'contacts', $limits, $pdo);
    p2_assert($status['allowed'] && $status['counts']['per_minute'] === 0, 'contacts allowed with zero prior requests');

    for ($i = 0; $i < 3; $i++) {
        log_api_request(7, 42, 'contacts', 200, null, $pdo);
    }
    $status = api_request_rate_status(7, 42, 'contacts', $limits, $pdo);
    p2_assert(!$status['allowed'] && $status['counts']['per_minute'] === 3, 'contacts 429 after limit with zero sends queued');

    // A different key and a different endpoint have separate buckets.
    p2_assert(api_request_rate_status(7, 43, 'contacts', $limits, $pdo)['allowed'], 'other API key not throttled');
    p2_assert(api_request_rate_status(7, 42, 'groups', $limits, $pdo)['allowed'], 'other endpoint not throttled');

    // Session traffic (api_key_id NULL) is counted per user, not skipped.
    for ($i = 0; $i < 3; $i++) {
        log_api_request(9, null, 'chat', 200, null, $pdo);
    }
    p2_assert(!api_request_rate_status(9, null, 'chat', $limits, $pdo)['allowed'], 'session requests throttled (no id=0 bypass)');
    p2_assert(api_request_rate_status(10, null, 'chat', $limits, $pdo)['allowed'], 'other session user not throttled');

    // Register throttle: 5/hour per email and per IP.
    $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
    for ($i = 0; $i < 5; $i++) {
        p2_assert(!registration_throttled('new@example.com', $pdo), "registration attempt {$i} allowed");
        record_registration_attempt('new@example.com', $pdo);
    }
    p2_assert(registration_throttled('new@example.com', $pdo), 'registration throttled after 5 attempts (email)');
    p2_assert(registration_throttled('other@example.com', $pdo), 'registration throttled after 5 attempts (IP)');
    $_SERVER['REMOTE_ADDR'] = '203.0.113.11';
    p2_assert(!registration_throttled('other@example.com', $pdo), 'fresh IP + fresh email allowed');
}


// --- CSRF: no X-API-Key-presence or XHR bypass; token rotation ---
$_SESSION['csrf_token'] = 'phase2-test-token';
$before = csrf_token();
$after = rotate_csrf_token();
p2_assert($before !== $after && csrf_token() === $after, 'CSRF token rotates on auth transition');

$csrfProbe = static function (array $server): string {
    $code = 'require ' . var_export(dirname(__DIR__) . '/src/lib/Support.php', true) . ';'
        . '$_SESSION["csrf_token"] = "phase2-test-token";'
        . '$_SERVER = ' . var_export($server, true) . ';'
        . '$_POST = []; verify_api_csrf(); echo "ALLOWED";';
    return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>/dev/null');
};
$bogusKey = $csrfProbe(['HTTP_X_API_KEY' => 'wa_live_bogus', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
p2_assert(str_contains($bogusKey, 'CSRF validation failed'), 'bogus X-API-Key + XHR + session cookie, no token: 403');
$goodToken = $csrfProbe(['HTTP_X_CSRF_TOKEN' => 'phase2-test-token']);
p2_assert(str_contains($goodToken, 'ALLOWED'), 'valid CSRF token allowed');

// --- Security headers ---
$htmlHttps = implode("\n", security_headers_list(false, true));
p2_assert(str_contains($htmlHttps, 'Strict-Transport-Security: max-age=31536000; includeSubDomains'), 'HSTS on HTTPS');
p2_assert(!str_contains($htmlHttps, 'preload'), 'HSTS without preload');
p2_assert(str_contains($htmlHttps, 'Content-Security-Policy-Report-Only:'), 'CSP report-only on HTML');
p2_assert(str_contains($htmlHttps, 'https://cdn.tailwindcss.com'), 'CSP inventory includes Tailwind CDN');
$htmlHttp = implode("\n", security_headers_list(false, false));
p2_assert(!str_contains($htmlHttp, 'Strict-Transport-Security'), 'no HSTS on plain HTTP');
$apiHttps = implode("\n", security_headers_list(true, true));
p2_assert(str_contains($apiHttps, 'Strict-Transport-Security'), 'HSTS on API HTTPS');
p2_assert(!str_contains($apiHttps, 'Content-Security-Policy'), 'no CSP on API JSON responses');


// --- is_owner fails closed in production without ADMIN_EMAIL ---
$savedConfig = $GLOBALS['config'] ?? [];
$GLOBALS['config']['app']['admin_email'] = '';
$GLOBALS['config']['app']['env'] = 'production';
p2_assert(is_owner(['id' => 1, 'email' => 'first@example.com']) === false, 'production + no ADMIN_EMAIL: id=1 is not owner');
$GLOBALS['config']['app']['env'] = 'local';
p2_assert(is_owner(['id' => 1, 'email' => 'first@example.com']) === true, 'local dev fallback keeps id=1 owner');
p2_assert(is_owner(['id' => 2, 'email' => 'second@example.com']) === false, 'local fallback only for id=1');
$GLOBALS['config']['app']['env'] = 'production';
$GLOBALS['config']['app']['admin_email'] = 'owner@example.com';
p2_assert(is_owner(['id' => 9, 'email' => 'Owner@Example.com']) === true, 'ADMIN_EMAIL match is owner (case-insensitive)');
p2_assert(is_owner(['id' => 1, 'email' => 'first@example.com']) === false, 'ADMIN_EMAIL set: id=1 non-match is not owner');
$GLOBALS['config'] = $savedConfig;


// --- APP_KEY rotation: dual-key decrypt (PHP side) ---
putenv('APP_ENV=production');
putenv('APP_KEY=phase2-new-key-0123456789abcdef0123456789');
$_ENV['APP_KEY'] = 'phase2-new-key-0123456789abcdef0123456789';
$cipher = encrypt_credential('synthetic-secret');
putenv('APP_KEY=phase2-rotated-key-0123456789abcdef01234');
$_ENV['APP_KEY'] = 'phase2-rotated-key-0123456789abcdef01234';
putenv('APP_KEY_PREVIOUS=phase2-new-key-0123456789abcdef0123456789');
$_ENV['APP_KEY_PREVIOUS'] = 'phase2-new-key-0123456789abcdef0123456789';
p2_assert(decrypt_credential_strict($cipher) === 'synthetic-secret', 'APP_KEY_PREVIOUS decrypts pre-rotation value');
putenv('APP_KEY_PREVIOUS=');
unset($_ENV['APP_KEY_PREVIOUS']);
$threw = false;
try {
    decrypt_credential_strict($cipher);
} catch (Throwable) {
    $threw = true;
}
p2_assert($threw, 'without APP_KEY_PREVIOUS old value fails closed');
$cipher2 = encrypt_credential('synthetic-secret-2');
p2_assert(decrypt_credential_strict($cipher2) === 'synthetic-secret-2', 'new writes use rotated APP_KEY');
putenv('APP_KEY=');
putenv('APP_ENV=');
unset($_ENV['APP_KEY']);


// --- Plaintext credential fallback can be closed by operator flag ---
p2_assert(decrypt_credential_strict('legacy-plain') === 'legacy-plain', 'legacy plaintext passes through by default');
putenv('REQUIRE_ENCRYPTED_CREDENTIALS=true');
$threw = false;
try {
    decrypt_credential_strict('legacy-plain');
} catch (Throwable) {
    $threw = true;
}
p2_assert($threw, 'REQUIRE_ENCRYPTED_CREDENTIALS rejects plaintext credentials');
putenv('REQUIRE_ENCRYPTED_CREDENTIALS=');

echo "security-phase2: all checks passed\n";
