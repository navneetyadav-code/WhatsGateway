<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
ApiHelper::requireMethod('POST', 'Reordering email connectors requires POST.');

$user = current_user();
if (!$user) {
    json_response(['ok' => false, 'error' => 'Unauthorized. Please log in.'], 401);
    exit;
}

verify_api_csrf();

$input = ApiHelper::jsonInput();
ApiHelper::reorderOwnedPriorities('user_smtp_credentials', (int) $user['id'], (array) ($input['ordered_ids'] ?? []), 'Email connector');
