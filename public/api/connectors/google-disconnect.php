<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
ApiHelper::requireMethod('POST', 'Disconnecting Google connector requires POST.');

$user = current_user();
if (!$user) {
    json_response(['ok' => false, 'error' => 'Unauthorized. Please log in to disconnect connectors.'], 401);
}

verify_api_csrf();

$userId = (int) $user['id'];
$pdo = Database::pdo();

$res = disconnect_google_oauth_connector($pdo, $userId);
$summary = summarize_google_connector_for_ui(get_user_oauth_connector($pdo, $userId, 'google'));

json_response([
    'ok' => true,
    'revoked' => (bool) ($res['revoked'] ?? false),
    'connector' => $summary,
]);
