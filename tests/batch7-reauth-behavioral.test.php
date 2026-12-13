<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/lib/Support.php';
require_once dirname(__DIR__) . '/src/lib/ApiCredentials.php';
require_once dirname(__DIR__) . '/src/lib/Auth.php';
require_once dirname(__DIR__) . '/src/lib/Security.php';

$config = [
    'security' => [
        'login_max_attempts' => 5,
        'login_lockout_minutes' => 15,
    ],
];

function assert_true(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

echo "Running Batch 7 behavioral re-auth & throttling tests...\n";

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$pdo->exec(
    'CREATE TABLE users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL,
        password_hash TEXT DEFAULT NULL
    )'
);
$pdo->exec(
    'CREATE TABLE login_attempts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL,
        ip_address TEXT NOT NULL,
        attempted_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )'
);
ensure_security_schema($pdo);

// User 1: has an existing password AND Google linked
$initialHash = password_hash('InitialSecret123!', PASSWORD_BCRYPT, ['cost' => 4]);
$pdo->prepare('INSERT INTO users (id, email, password_hash) VALUES (1, ?, ?)')->execute(['owner@example.test', $initialHash]);
$pdo->prepare('INSERT INTO user_security (user_id, password_set, google_linked, google_id, google_email) VALUES (1, 1, 1, ?, ?)')
    ->execute(['g-123', 'owner@example.test']);

// User 2: Google-only user without a password
$pdo->prepare('INSERT INTO users (id, email, password_hash) VALUES (2, ?, NULL)')->execute(['googleonly@example.test']);
$pdo->prepare('INSERT INTO user_security (user_id, password_set, google_linked, google_id, google_email) VALUES (2, 0, 1, ?, ?)')
    ->execute(['g-456', 'googleonly@example.test']);

$session1 = [];
$session2 = [];

// 1. H1: User with existing password POSTs set_password -> MUST be rejected, password unchanged
$resSetExisting = handle_security_post_action(
    1,
    'owner@example.test',
    'set_password',
    ['new_password' => 'AttackerPass999!', 'confirm_password' => 'AttackerPass999!'],
    $session1,
    'index.php?page=settings&tab=security',
    $pdo
);
assert_true($resSetExisting['status'] === 'error', 'User with password cannot overwrite password via set_password');
$row1 = $pdo->query('SELECT password_hash FROM users WHERE id = 1')->fetch();
assert_true($row1['password_hash'] === $initialHash, 'Password hash must remain unchanged after rejected set_password');

// 2. Google-only user without password POSTs set_password -> MUST still work
$resSetGoogle = handle_security_post_action(
    2,
    'googleonly@example.test',
    'set_password',
    ['new_password' => 'FirstPass123!', 'confirm_password' => 'FirstPass123!'],
    $session2,
    'index.php?page=settings&tab=security',
    $pdo
);
assert_true($resSetGoogle['status'] === 'success', 'Google-only user without password can set initial password');
$row2 = $pdo->query('SELECT password_hash FROM users WHERE id = 2')->fetch();
assert_true(password_verify('FirstPass123!', (string) $row2['password_hash']), 'Google-only user password hash saved');

// 3. confirm_totp must verify current_password when user has a password
$totpSecret = totp_generate_secret();
$validCode = totp_code($totpSecret);
$session1['pending_totp_secret'] = $totpSecret;

$resConfirmNoPw = handle_security_post_action(
    1,
    'owner@example.test',
    'confirm_totp',
    ['totp_code' => $validCode],
    $session1,
    'index.php?page=settings&tab=security',
    $pdo
);
assert_true($resConfirmNoPw['status'] === 'error', 'confirm_totp rejects missing current_password when password exists');
$sec1AfterFail = get_user_security(1, $pdo);
assert_true((int) $sec1AfterFail['totp_enabled'] === 0, 'TOTP must remain disabled after failed confirm_totp');

$resConfirmOk = handle_security_post_action(
    1,
    'owner@example.test',
    'confirm_totp',
    ['current_password' => 'InitialSecret123!', 'totp_code' => $validCode],
    $session1,
    'index.php?page=settings&tab=security',
    $pdo
);
assert_true($resConfirmOk['status'] === 'success', 'confirm_totp succeeds with valid current_password and TOTP code');
$sec1AfterOk = get_user_security(1, $pdo);
assert_true((int) $sec1AfterOk['totp_enabled'] === 1, 'TOTP enabled after valid confirm_totp');

// 4. disable_totp must require current password when user has a password (TOTP alone cannot bypass)
$resDisableNoPw = handle_security_post_action(
    1,
    'owner@example.test',
    'disable_totp',
    ['totp_code' => $validCode],
    $session1,
    'index.php?page=settings&tab=security',
    $pdo
);
assert_true($resDisableNoPw['status'] === 'error', 'disable_totp rejects TOTP-only when user has a password');

// 5. unlink_google must verify current_password
$resUnlinkBadPw = handle_security_post_action(
    1,
    'owner@example.test',
    'unlink_google',
    ['current_password' => 'WrongPassword!'],
    $session1,
    'index.php?page=settings&tab=security',
    $pdo
);
assert_true($resUnlinkBadPw['status'] === 'error', 'unlink_google rejects wrong current_password');
$sec1StillLinked = get_user_security(1, $pdo);
assert_true((int) $sec1StillLinked['google_linked'] === 1, 'Google remains linked after failed unlink_google');

$resUnlinkOk = handle_security_post_action(
    1,
    'owner@example.test',
    'unlink_google',
    ['current_password' => 'InitialSecret123!'],
    $session1,
    'index.php?page=settings&tab=security',
    $pdo
);
assert_true($resUnlinkOk['status'] === 'success', 'unlink_google succeeds with valid current_password');
$sec1Unlinked = get_user_security(1, $pdo);
assert_true((int) $sec1Unlinked['google_linked'] === 0, 'Google unlinked after valid re-auth');

// 6. Re-auth throttling reuses login_attempts and locks out after max attempts
$maxAttempts = max(1, (int) app_config('security.login_max_attempts'));
for ($i = 0; $i < $maxAttempts; $i++) {
    $r = handle_security_post_action(
        2,
        'googleonly@example.test',
        'change_password',
        ['current_password' => 'WrongPass!' . $i, 'new_password' => 'NewPass123!', 'confirm_password' => 'NewPass123!'],
        $session2,
        'index.php?page=settings&tab=security',
        $pdo
    );
    assert_true($r['status'] === 'error', 'Failed change_password returns error');
}

// Now even the CORRECT password must be throttled
$throttledRes = handle_security_post_action(
    2,
    'googleonly@example.test',
    'change_password',
    ['current_password' => 'FirstPass123!', 'new_password' => 'NewPass123!', 'confirm_password' => 'NewPass123!'],
    $session2,
    'index.php?page=settings&tab=security',
    $pdo
);
assert_true($throttledRes['status'] === 'error', 'Re-auth lockout rejects even valid password after max failed attempts');
assert_true(str_contains($throttledRes['message'], 'Too many failed'), 'Lockout error message returned');

echo "All Batch 7 behavioral re-auth & throttling tests passed!\n";
