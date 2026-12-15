<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
ApiHelper::requireMethod('POST', 'Reordering AI keys requires POST.');

$user = current_user();
if (!$user) {
    json_response(['ok' => false, 'error' => 'Unauthorized. Please log in.'], 401);
    exit;
}

verify_api_csrf();

$input = ApiHelper::jsonInput();
ApiHelper::reorderOwnedPriorities('ai_provider_keys', (int) $user['id'], (array) ($input['ordered_ids'] ?? []), 'AI key');
