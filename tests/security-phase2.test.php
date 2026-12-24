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

echo "security-phase2: all checks passed\n";
