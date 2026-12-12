<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
header('Cache-Control: no-store, no-cache, must-revalidate');
ApiHelper::requireMethod('POST', 'Credential reveal requires POST.');

$user = ApiHelper::requireSession(false);
verify_api_csrf();
$userId = (int) $user['id'];
$input = ApiHelper::jsonInput();

$type = trim((string) ($input['type'] ?? 'ai_key'));
$id = (int) ($input['id'] ?? 0);
$currentPassword = (string) ($input['current_password'] ?? '');
$totpCode = trim((string) ($input['totp_code'] ?? ''));

if ($id <= 0) {
    json_response(['ok' => false, 'error' => 'Valid credential ID is required.'], 422);
}

$lockKey = "reveal:user:{$userId}";
$lockedFor = login_lockout_seconds($lockKey);
if ($lockedFor > 0) {
    json_response([
        'ok' => false,
        'error' => 'Too many failed verification attempts. Try again in about ' . (int) ceil($lockedFor / 60) . ' minutes.',
    ], 429);
}

$pwCheck = verify_user_current_password($userId, $currentPassword);
if ($pwCheck['has_password']) {
    if (!$pwCheck['valid']) {
        record_failed_login($lockKey);
        json_response(['ok' => false, 'error' => 'Current password verification failed.'], 403);
    }
    clear_failed_logins($lockKey);
} else {
    $sec = get_user_security($userId);
    if (!empty($sec['totp_enabled']) && !empty($sec['totp_secret'])) {
        if ($totpCode === '' || !totp_verify((string) $sec['totp_secret'], $totpCode)) {
            record_failed_login($lockKey);
            json_response(['ok' => false, 'error' => 'Two-factor verification code is required.'], 403);
        }
        clear_failed_logins($lockKey);
    }
    // Passwordless, TOTP-less Google-only account: relies on authenticated session + CSRF.
}

$pdo = Database::pdo();
if ($type === 'ai_key') {
    $stmt = $pdo->prepare('SELECT api_key FROM ai_provider_keys WHERE id = ? AND user_id = ? LIMIT 1');
    $stmt->execute([$id, $userId]);
    $raw = $stmt->fetchColumn();
    if ($raw === false) {
        json_response(['ok' => false, 'error' => 'AI provider key not found.'], 404);
    }
    json_response(['ok' => true, 'secret' => decrypt_credential((string) $raw)]);
}

if ($type === 'smtp_password') {
    $stmt = $pdo->prepare('SELECT password FROM user_smtp_credentials WHERE id = ? AND user_id = ? LIMIT 1');
    $stmt->execute([$id, $userId]);
    $raw = $stmt->fetchColumn();
    if ($raw === false) {
        json_response(['ok' => false, 'error' => 'SMTP credential not found.'], 404);
    }
    json_response(['ok' => true, 'secret' => decrypt_credential((string) $raw)]);
}

json_response(['ok' => false, 'error' => 'Unsupported credential type.'], 422);
