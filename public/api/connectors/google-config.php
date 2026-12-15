<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
ApiHelper::requireMethod('POST', 'Google OAuth configuration requires POST.');

$user = current_user();
if (!$user) {
    json_response(['ok' => false, 'error' => 'Unauthorized. Please log in to configure connectors.'], 401);
}

verify_api_csrf();

$input = ApiHelper::jsonInput();
$clientId = trim((string) ($input['client_id'] ?? ''));
$clientSecret = trim((string) ($input['client_secret'] ?? ''));

$userId = (int) $user['id'];
$pdo = Database::pdo();

$res = save_google_oauth_client_config($pdo, $userId, $clientId, $clientSecret);
if (!$res['ok']) {
    json_response(['ok' => false, 'error' => $res['error'] ?? 'Could not save Google OAuth settings.'], 422);
}

$summary = summarize_google_connector_for_ui(get_user_oauth_connector($pdo, $userId, 'google'));
json_response(['ok' => true, 'connector' => $summary]);
