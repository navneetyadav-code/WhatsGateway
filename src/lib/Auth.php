<?php

declare(strict_types=1);

// Password hashing helpers live here (not Support.php) because Auth.php is
// loaded standalone by tests and the initial-admin bootstrap path.
/**
 * Password hashing: Argon2id (64 MiB, t=3, p=1) when the PHP build supports
 * it, PASSWORD_DEFAULT otherwise. The runtime guard keeps logins working on
 * builds without Argon2id; existing bcrypt hashes verify as before and are
 * upgraded on next successful login (see attempt_login).
 */
function password_hash_algo(): string|int
{
    return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
}

function password_hash_options(): array
{
    return defined('PASSWORD_ARGON2ID')
        ? ['memory_cost' => 65536, 'time_cost' => 3, 'threads' => 1]
        : [];
}

function hash_password(string $password): string
{
    return password_hash($password, password_hash_algo(), password_hash_options());
}

function password_hash_needs_upgrade(string $hash): bool
{
    return $hash !== '' && password_needs_rehash($hash, password_hash_algo(), password_hash_options());
}

/**
 * Fixed dummy hash verified when the account does not exist, so unknown-user
 * and wrong-password logins cost the same. Must match hash_password()'s
 * algorithm/parameters or the timing equalizer leaks account existence.
 */
function dummy_password_hash(): string
{
    return defined('PASSWORD_ARGON2ID')
        ? '$argon2id$v=19$m=65536,t=3,p=1$bWYzTFB1OVpxVEFHa011aQ$rTG+0vjoCETFzwPcd15LumQw1pyfWJT8BFY8db8Tt2E'
        : '$2y$10$abcdefghijklmnopqrstuvABCDEFGHIJKLMNOPQRSTUV0123456789';
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}


function current_user(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    try {
        $stmt = Database::pdo()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch();
    } catch (Throwable) {
        // Fail closed: DB trouble means "not authenticated" (401), not a 500.
        return null;
    }

    return $user ?: null;
}

function is_json_request(): bool
{
    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    $xhr = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    $script = strtolower((string) ($_SERVER['SCRIPT_NAME'] ?? ''));

    return $xhr === 'xmlhttprequest'
        || str_contains($accept, 'application/json')
        || str_contains($contentType, 'application/json')
        || str_ends_with($script, '/session.php')
        || str_contains($script, '/api/');
}

function require_auth(): array
{
    $user = current_user();
    if (!$user) {
        if (is_json_request()) {
            json_response(['ok' => false, 'error' => 'Session expired. Please log in again.'], 401);
        }
        redirect_to('index.php?page=login');
    }

    return $user;
}

function attempt_login(string $email, string $password): bool
{
    $email = mb_strtolower(trim($email));
    if (login_lockout_seconds($email) > 0) {
        return false;
    }
    if ((bool) app_config('app.disable_password_login')) {
        return false;
    }

    $stmt = Database::pdo()->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    // Timing defense against user enumeration: dummy hash matches the real
    // algorithm/parameters (Argon2id where available).
    $dummyHash = dummy_password_hash();
    $hashToVerify = ($user && !empty($user['password_hash'])) ? (string) $user['password_hash'] : $dummyHash;
    $passwordValid = password_verify($password, $hashToVerify);

    if (!$user || !$passwordValid) {
        record_failed_login($email);
        return false;
    }

    clear_failed_logins($email);

    // Transparently upgrade legacy (bcrypt) hashes to Argon2id. Done before
    // the 2FA branch so pending-2FA accounts upgrade too; failure to write
    // must never block a valid login.
    if (!empty($user['password_hash']) && password_hash_needs_upgrade((string) $user['password_hash'])) {
        try {
            Database::pdo()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([hash_password($password), (int) $user['id']]);
        } catch (Throwable) {
        }
    }

    session_regenerate_id(true);
    if (function_exists('rotate_csrf_token')) {
        rotate_csrf_token();
    }

    if (function_exists('get_user_security')) {
        $sec = get_user_security((int) $user['id']);
        if (!empty($sec['totp_enabled'])) {
            $_SESSION['2fa_pending_user_id'] = (int) $user['id'];
            $_SESSION['2fa_pending_started_at'] = time();
            $_SESSION['2fa_failed_attempts'] = 0;
            return true;
        }
    }

    $_SESSION['user_id'] = (int) $user['id'];
    if (function_exists('mark_reauth_verified')) {
        mark_reauth_verified($_SESSION);
    }
    if (class_exists('CrmTeamRepository')) {
        CrmTeamRepository::claimPendingInvitesSafely(Database::pdo(), (int) $user['id'], (string) ($user['email'] ?? ''));
    }
    return true;
}

function login_lockout_seconds(string $email, ?PDO $pdo = null): int
{
    $maxAttempts = max(1, (int) app_config('security.login_max_attempts'));
    $lockoutMinutes = max(1, (int) app_config('security.login_lockout_minutes'));

    try {
        $email = mb_strtolower(trim($email));
        $pdo = $pdo ?? Database::pdo();
        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $cutoff = $isSqlite ? gmdate('Y-m-d H:i:s', time() - ($lockoutMinutes * 60)) : null;

        // 1. Account-level lockout: protects an account against distributed brute force across rotating IPs
        if ($email !== '') {
            if ($isSqlite) {
                $stmtEmail = $pdo->prepare(
                    'SELECT COUNT(*) FROM login_attempts WHERE email = ? AND attempted_at >= ?'
                );
                $stmtEmail->execute([$email, $cutoff]);
            } else {
                $stmtEmail = $pdo->prepare(
                    'SELECT COUNT(*) FROM login_attempts
                     WHERE email = ? AND attempted_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)'
                );
                $stmtEmail->execute([$email, $lockoutMinutes]);
            }
            if ((int) $stmtEmail->fetchColumn() >= $maxAttempts) {
                return $lockoutMinutes * 60;
            }
        }

        // 2. IP-level lockout: protects against credential spraying across many different accounts from one IP
        $ip = function_exists('client_ip') ? client_ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($ip !== '') {
            if ($isSqlite) {
                $stmtIp = $pdo->prepare(
                    'SELECT COUNT(*) FROM login_attempts WHERE ip_address = ? AND attempted_at >= ?'
                );
                $stmtIp->execute([$ip, $cutoff]);
            } else {
                $stmtIp = $pdo->prepare(
                    'SELECT COUNT(*) FROM login_attempts
                     WHERE ip_address = ? AND attempted_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)'
                );
                $stmtIp->execute([$ip, $lockoutMinutes]);
            }
            if ((int) $stmtIp->fetchColumn() >= ($maxAttempts * 3)) {
                return $lockoutMinutes * 60;
            }
        }
    } catch (Throwable) {
        return 0;
    }

    return 0;
}

function record_failed_login(string $email, ?PDO $pdo = null): void
{
    try {
        $pdo = $pdo ?? Database::pdo();
        $stmt = $pdo->prepare('INSERT INTO login_attempts (email, ip_address) VALUES (?, ?)');
        $stmt->execute([mb_strtolower(trim($email)), client_ip()]);
    } catch (Throwable) {
        // Login throttling is defense-in-depth; do not break authentication if migration is pending.
    }
}

function clear_failed_logins(string $email, ?PDO $pdo = null): void
{
    try {
        $pdo = $pdo ?? Database::pdo();
        $stmt = $pdo->prepare('DELETE FROM login_attempts WHERE email = ?');
        $stmt->execute([mb_strtolower(trim($email))]);
    } catch (Throwable) {
        // See record_failed_login().
    }
}

/**
 * Registration throttle: at most 5 attempts per hour per IP and per email,
 * recorded in login_attempts under a 'register:' sentinel so the login
 * lockout counters (exact email match) are unaffected. Blocked attempts are
 * not recorded, so an attacker cannot inflate the IP row count to trip the
 * IP-level login lockout for everyone behind that address.
 */
function registration_throttled(string $email, ?PDO $pdo = null): bool
{
    try {
        $pdo = $pdo ?? Database::pdo();
        $cutoff = gmdate('Y-m-d H:i:s', time() - 3600);
        $sentinel = 'register:' . mb_strtolower(trim($email));

        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM login_attempts WHERE email = ? AND attempted_at >= ?'
        );
        $stmt->execute([$sentinel, $cutoff]);
        if ((int) $stmt->fetchColumn() >= 5) {
            return true;
        }

        $ip = function_exists('client_ip') ? client_ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($ip !== '') {
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM login_attempts
                 WHERE ip_address = ? AND email LIKE 'register:%' AND attempted_at >= ?"
            );
            $stmt->execute([$ip, $cutoff]);
            if ((int) $stmt->fetchColumn() >= 5) {
                return true;
            }
        }
    } catch (Throwable) {
        return false;
    }

    return false;
}

function record_registration_attempt(string $email, ?PDO $pdo = null): void
{
    try {
        $pdo = $pdo ?? Database::pdo();
        $stmt = $pdo->prepare('INSERT INTO login_attempts (email, ip_address) VALUES (?, ?)');
        $stmt->execute(['register:' . mb_strtolower(trim($email)), function_exists('client_ip') ? client_ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? '')]);
    } catch (Throwable) {
        // Defense-in-depth; never break registration on throttle bookkeeping.
    }
}

function register_user(string $name, string $email, string $phone, string $password): array
{
    $pdo = Database::pdo();
    $pdo->beginTransaction();

    try {
        $userId = create_user_records($pdo, $name, $email, $phone, $password);
        $pdo->commit();

        if (class_exists('CrmTeamRepository')) {
            CrmTeamRepository::claimPendingInvitesSafely($pdo, $userId, $email);
        }

        session_regenerate_id(true);
        if (function_exists('rotate_csrf_token')) {
        rotate_csrf_token();
    }
        $_SESSION['user_id'] = $userId;

        return [];
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function create_user_records(PDO $pdo, string $name, string $email, string $phone, string $password): int
{
    // New accounts start in api_only (no auto-reply) until onboarding records
    // an explicit mode choice. Customer Support is never a default.
    $stmt = $pdo->prepare('INSERT INTO users (name, email, phone, password_hash, workspace_mode) VALUES (?, ?, ?, ?, \'api_only\')');
    $stmt->execute([
        trim($name),
        function_exists('mb_strtolower') ? mb_strtolower(trim($email)) : strtolower(trim($email)),
        trim($phone),
        hash_password($password),
    ]);

    $userId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO whatsapp_sessions (user_id) VALUES (?)')->execute([$userId]);
    $pdo->prepare('INSERT INTO webhooks (user_id) VALUES (?)')->execute([$userId]);
    $ownerName = trim($name) !== '' ? trim($name) : 'Boss';
    $toolsConfig = function_exists('default_tools_config') ? json_encode(default_tools_config($ownerName)) : null;
    // Agent stays disabled until onboarding records an explicit mode choice.
    // Never default a new account into an enabled Customer Support agent.
    $pdo->prepare('INSERT IGNORE INTO ai_agent_settings (user_id, enabled, auto_reply_enabled, provider_priority, agent_mode, owner_name, tools_config) VALUES (?, 0, 0, "gemini", "personal", ?, ?)')->execute([$userId, $ownerName, $toolsConfig]);
    return $userId;
}

function create_initial_admin_account(PDO $pdo, string $name, string $email, string $password): string
{
    $name = trim($name);
    $email = function_exists('mb_strtolower') ? mb_strtolower(trim($email)) : strtolower(trim($email));

    if ($name === '' || strlen($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
        throw new InvalidArgumentException('Provide a valid administrator name and email address.');
    }
    if (strlen($password) < 12) {
        throw new InvalidArgumentException('The initial administrator password must contain at least 12 characters.');
    }

    // TiDB supports MySQL-compatible advisory locks. This serializes concurrent
    // bootstrap invocations without changing the application schema.
    $lock = $pdo->prepare('SELECT GET_LOCK(?, ?)');
    $lock->execute(['whatsapp_api_initial_admin_setup', 10]);
    if ((int) $lock->fetchColumn() !== 1) {
        throw new RuntimeException('Could not acquire the initial account setup lock. Retry later.');
    }

    try {
        $pdo->beginTransaction();
        $rows = $pdo->query('SELECT id, email FROM users ORDER BY id ASC LIMIT 2 FOR UPDATE')->fetchAll(PDO::FETCH_ASSOC);
        if ($rows !== []) {
            $pdo->rollBack();
            if (count($rows) === 1 && strtolower((string) $rows[0]['email']) === $email) {
                return 'already_exists';
            }
            throw new RuntimeException('Initial account setup refused because the instance already contains user accounts.');
        }

        create_user_records($pdo, $name, $email, '', $password);
        $pdo->commit();
        return 'created';
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    } finally {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute(['whatsapp_api_initial_admin_setup']);
    }
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], (bool) $params['secure'], (bool) $params['httponly']);
    }
    session_destroy();
}

function is_owner(?array $user): bool
{
    if (!$user || empty($user['id'])) {
        return false;
    }

    $adminEmails = (string) (app_config('app.admin_email') ?? '');
    $adminList = array_filter(array_map(
        static fn (string $item): string => mb_strtolower(trim($item)),
        explode(',', $adminEmails)
    ));

    $userEmail = mb_strtolower(trim((string) ($user['email'] ?? '')));

    // If explicit admin emails are specified in configuration, require strict match
    if (!empty($adminList)) {
        return in_array($userEmail, $adminList, true);
    }

    // No ADMIN_EMAIL configured. In production fail closed: user id 1 is
    // whoever registered first, not proof of ownership. The id=1 fallback
    // remains only as a local/dev convenience.
    $appEnv = function_exists('app_config') ? strtolower(trim((string) (app_config('app.env') ?? ''))) : '';
    if ($appEnv === 'production') {
        static $warned = false;
        if (!$warned) {
            $warned = true;
            log_json('error', 'admin_email_not_configured');
        }
        return false;
    }

    return (int) $user['id'] === 1;
}

function clear_pending_2fa(): void
{
    unset(
        $_SESSION['2fa_pending_user_id'],
        $_SESSION['2fa_pending_started_at'],
        $_SESSION['2fa_failed_attempts']
    );
}

function complete_2fa_login(int $userId): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    if (function_exists('rotate_csrf_token')) {
        rotate_csrf_token();
    }
    if (function_exists('mark_reauth_verified')) {
        mark_reauth_verified($_SESSION);
    }
    $_SESSION['user_id'] = $userId;
    clear_pending_2fa();
    if (class_exists('CrmTeamRepository')) {
        try {
            $uStmt = Database::pdo()->prepare('SELECT email FROM users WHERE id = ? LIMIT 1');
            $uStmt->execute([$userId]);
            $email = (string) ($uStmt->fetchColumn() ?: '');
            if ($email !== '') {
                CrmTeamRepository::claimPendingInvitesSafely(Database::pdo(), $userId, $email);
            }
        } catch (Throwable) {
        }
    }
}
