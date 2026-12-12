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

if ($id <= 0) {
    json_response(['ok' => false, 'error' => 'Valid credential ID is required.'], 422);
}

$pwCheck = verify_user_current_password($userId, $currentPassword);
if ($pwCheck['has_password'] && !$pwCheck['valid']) {
    json_response(['ok' => false, 'error' => 'Current password verification failed.'], 403);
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
