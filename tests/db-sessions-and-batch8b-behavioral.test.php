<?php

declare(strict_types=1);

putenv('APP_KEY=base64:' . base64_encode(str_repeat('K', 32)));
$_ENV['APP_KEY'] = getenv('APP_KEY');

require_once dirname(__DIR__) . '/src/lib/Support.php';
require_once dirname(__DIR__) . '/src/lib/Crypto.php';
require_once dirname(__DIR__) . '/src/lib/DatabaseSessionHandler.php';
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

echo "Running behavioral DB-session & Batch 8B tests...\n";

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$pdo->exec(
    'CREATE TABLE web_sessions (
        id_hash TEXT PRIMARY KEY,
        user_id INTEGER DEFAULT NULL,
        payload TEXT NOT NULL,
        last_activity TEXT NOT NULL,
        expires_at TEXT NOT NULL
    )'
);
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, password_hash TEXT DEFAULT NULL)');
$pdo->exec('CREATE TABLE login_attempts (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, ip_address TEXT NOT NULL, attempted_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
ensure_security_schema($pdo);

$pwHash = password_hash('OwnerPass123!', PASSWORD_BCRYPT, ['cost' => 4]);
$pdo->prepare('INSERT INTO users (id, email, password_hash) VALUES (1, ?, ?)')->execute(['owner@example.test', $pwHash]);
$pdo->prepare('INSERT INTO user_security (user_id, password_set) VALUES (1, 1)')->execute();

$handler = new DatabaseSessionHandler(static fn(): PDO => $pdo, 604800, 172800, 300);

// 1. Hashed ID & Encrypted payload at rest
$sidA = 'raw-session-id-alpha-12345';
$secretPayload = 'user_id|i:1;pending_totp_secret|s:16:"JBSWY3DPEHPK3PXP";';
$_SESSION['user_id'] = 1;
assert_true($handler->write($sidA, $secretPayload) === true, 'write() succeeds');

$rowA = $pdo->query('SELECT * FROM web_sessions')->fetch();
assert_true($rowA !== false, 'Session row stored in DB');
assert_true($rowA['id_hash'] === hash('sha256', $sidA), 'id_hash is SHA-256 of session ID');
assert_true(!str_contains($rowA['id_hash'], $sidA), 'Raw session ID is never stored');
assert_true(!str_contains($rowA['payload'], 'JBSWY3DPEHPK3PXP'), 'Session payload is encrypted at rest');
assert_true((int) $rowA['user_id'] === 1, 'user_id is indexed on session row');
assert_true($handler->read($sidA) === $secretPayload, 'read() decrypts and returns original payload');

// 2. Throttle unchanged write within 300s
$pdo->exec("UPDATE web_sessions SET last_activity = '2000-01-01 00:00:00'");
// Fresh handler reads the old timestamp, so next write WILL update; then immediate repeat write skips
$handler2 = new DatabaseSessionHandler(static fn(): PDO => $pdo, 604800, 172800, 300);
$pdo->exec("UPDATE web_sessions SET last_activity = '" . gmdate('Y-m-d H:i:s', time() - 10) . "'");
assert_true($handler2->read($sidA) === $secretPayload, 'read() succeeds within idle window');
$beforeTs = $pdo->query('SELECT last_activity FROM web_sessions')->fetchColumn();
assert_true($handler2->write($sidA, $secretPayload) === true, 'unchanged write() returns true');
$afterTs = $pdo->query('SELECT last_activity FROM web_sessions')->fetchColumn();
assert_true($beforeTs === $afterTs, 'unchanged write() within throttle window skips DB UPDATE');

// 3. Server-side expiry & idle timeout enforcement
$sidExpired = 'expired-session-id';
$handler->write($sidExpired, 'user_id|i:1;');
$expiredHash = DatabaseSessionHandler::hashSessionId($sidExpired);
$pdo->prepare("UPDATE web_sessions SET expires_at = '2000-01-01 00:00:00' WHERE id_hash = ?")->execute([$expiredHash]);
assert_true($handler->read($sidExpired) === '', 'Expired session returns empty string');
$cntExpired = (int) $pdo->query("SELECT COUNT(*) FROM web_sessions WHERE id_hash = '{$expiredHash}'")->fetchColumn();
assert_true($cntExpired === 0, 'Expired session row deleted on read');

$sidIdle = 'idle-session-id';
$handler->write($sidIdle, 'user_id|i:1;');
$idleHash = DatabaseSessionHandler::hashSessionId($sidIdle);
$pdo->prepare("UPDATE web_sessions SET last_activity = '2000-01-01 00:00:00' WHERE id_hash = ?")->execute([$idleHash]);
assert_true($handler->read($sidIdle) === '', 'Idle-timed-out session returns empty string');

// 4. Fail closed when DB is unreachable
$brokenHandler = new DatabaseSessionHandler(static function (): PDO {
    throw new RuntimeException('DB down');
});
assert_true($brokenHandler->read($sidA) === '', 'Fail closed: DB outage returns empty session');

// 5. Session invalidation on password change (delete other sessions for user)
$sidB = 'other-device-session-beta';
$handler->write($sidB, 'user_id|i:1;');
$deleted = invalidate_user_sessions(1, $sidA, $pdo);
assert_true($deleted === 1, 'invalidate_user_sessions deletes other device session');
assert_true($handler->read($sidB) === '', 'Invalidated session is rejected');
assert_true($handler->read($sidA) === $secretPayload, 'Current session remains valid');

// 6. Re-auth gate for high-authority actions
$staleSession = ['user_id' => 1];
$failReauth = verify_action_reauth(1, 'owner@example.test', ['current_password' => 'wrong'], $staleSession, $pdo);
assert_true($failReauth['ok'] === false, 'Stale session with wrong password is rejected');

$okReauth = verify_action_reauth(1, 'owner@example.test', ['current_password' => 'OwnerPass123!'], $staleSession, $pdo);
assert_true($okReauth['ok'] === true, 'Valid current_password passes re-auth gate');
assert_true(has_recent_reauth($staleSession) === true, 'Session marked as recently re-authenticated');

$cachedReauth = verify_action_reauth(1, 'owner@example.test', [], $staleSession, $pdo);
assert_true($cachedReauth['ok'] === true, 'Recent re-auth window allows follow-up action without re-prompt');

echo "All behavioral DB-session & Batch 8B tests passed!\n";
