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

echo "security-phase2: all checks passed\n";
